<?php

namespace App\Paperclip;

use App\Alert\SafeText;
use App\Entity\PaperclipSettings;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs after the checks of /monitor/run (RunCycle::afterChecks). Each incident (service DOWN) gets one Paperclip
 * issue, status todo, assigned to the responsible agent of the settings screen. The issue id is kept in the
 * incident (var/monitor/paperclip/incidents.json), so no second issue is opened while the service stays DOWN.
 * When the service is back, the issue gets the post-recovery report (RecoveryReport) and only then the incident is closed.
 * A Paperclip failure is recorded on the incident and retried on the next run; the idempotency key of the
 * issue and the request id of the comment keep a retry from duplicating anything.
 */
class IncidentReporter
{
    public const SECONDS_PER_CALL = 6;
    private const TIMEZONE = 'America/Sao_Paulo';
    /** Issue states that mean "someone is on it": the reporter stays silent. */
    public const OPEN_STATUSES = ['backlog', 'todo', 'in_progress', 'in_review', 'waiting', 'blocked'];
    /** Issue states that mean "closed": a service still DOWN gets a comment. */
    public const CLOSED_STATUSES = ['done', 'cancelled', 'archived'];
    /** The issue state is looked up at most this often per incident. */
    public const LOOKUP_INTERVAL = 300;
    /** A grouped drop that lasts this long is no longer "part of the oscillation": it gets its own issue. */
    public const GROUPED_MAX_DOWN = 600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaperclipClient $paperclip,
        private readonly SecretBox $box,
        private readonly StateStore $states,
        private readonly JsonFileStore $files,
        private readonly ?GithubIssueClient $github = null,
        private readonly ?FlapTracker $flaps = null,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName = 'monitor',
        #[Autowire(env: 'int:MONITOR_INCIDENT_ESCALATE_SECONDS')]
        private readonly int $escalateSeconds = 1800,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $transitions from StateStore::apply
     * @param array<string, array<string, mixed>> $clients client configs (ClientCatalog)
     * @return array{paperclip: array<string, int|bool>}
     */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $incidents = $this->files->read('paperclip', 'incidents');
        $now = time();
        $owed = $this->flaps?->finished($now) ?? [];
        if (!$transitions && !$incidents && !$owed) {
            return ['paperclip' => ['open' => 0]];
        }
        $settings = $this->settings();
        $github = null !== $this->github && $this->github->enabled();
        if (null === $settings && !$github) {
            return ['paperclip' => ['configured' => false]]; // nothing is tracked until the connection is ready
        }

        $reports = $this->reportOscillations($owed, $settings, $deadline);
        foreach ($transitions as $t) {
            $key = $t['client'] . '/' . $t['id'];
            if (StateStore::DOWN === $t['to'] && !isset($incidents[$key])) {
                $incidents[$key] = [
                    'client' => $t['client'],
                    'id' => $t['id'],
                    'opened_at' => (int) ($t['state']['since'] ?? $now),
                    'issue_id' => null,
                    'issue_identifier' => null,
                    'notified_at' => null,
                    'recovered_at' => null,
                    'attempts' => 0,
                    'last_error' => null,
                ];
                // Oscillation (api-monitor#13): the Nth drop in the window is the "unstable" incident, the next ones join it.
                $flap = $this->flaps?->drop($key, $now);
                if ('unstable' === ($flap['state'] ?? null)) {
                    $incidents[$key]['unstable'] = $flap['count'];
                } elseif ('grouped' === ($flap['state'] ?? null)) {
                    $incidents[$key]['grouped'] = true;
                }
            } elseif (StateStore::DOWN === $t['from'] && StateStore::DOWN !== $t['to'] && isset($incidents[$key])) {
                $incidents[$key]['recovered_at'] ??= $now;
            }
        }

        $count = ['created' => 0, 'commented' => 0, 'escalated' => 0, 'closed' => 0, 'failed' => 0, 'open' => 0, 'github' => 0, 'reports' => $reports];
        $states = [];
        foreach ($incidents as $key => $incident) {
            $states[$incident['client']] ??= $this->states->forClient($incident['client']);
            $state = $states[$incident['client']][$incident['id']] ?? null;
            // Service gone from the sources or no longer DOWN without a transition seen here: the incident is over.
            if (null === $incident['recovered_at'] && StateStore::DOWN !== ($state['status'] ?? null)) {
                $incident['recovered_at'] = $now;
            }
            // Evidence for the post-recovery report (agents-brain-community#394): folded on every run, so nothing is lost.
            $incident = RecoveryReport::observe($incident, $state ?? []);

            // Drop grouped into an unstable incident: silent, gone on recovery (or its own issue if it lasts).
            if (!empty($incident['grouped'])) {
                if (null !== $incident['recovered_at']) {
                    // not silent in the end: the closing report of the oscillation counts it
                    $this->flaps?->addGrouped($key, (int) $incident['opened_at'], (int) $incident['recovered_at']);
                    unset($incidents[$key]);
                    continue;
                }
                if ($now - (int) $incident['opened_at'] < self::GROUPED_MAX_DOWN) {
                    $incidents[$key] = $incident;
                    continue;
                }
                unset($incident['grouped']);
            }

            // Orchestrator down (or an incident already escalated on GitHub): the independent channel, not Paperclip.
            if ($github && (isset($incident['github_issue']) || $this->github->isOrchestrator($key, $state['target'] ?? []))) {
                if ($deadline - microtime(true) < self::SECONDS_PER_CALL) {
                    $incidents[$key] = $incident;
                    continue;
                }
                $incident = $this->followGithub($incident, $key, $state ?? [], $clients, $count);
                if (null === $incident) {
                    unset($incidents[$key]);
                } else {
                    $incidents[$key] = $incident;
                }
                continue;
            }
            if (null === $settings) {
                $incidents[$key] = $incident; // Paperclip not configured: kept for when it is
                continue;
            }

            // A short incident (back before the issue existed) is still registered, with its duration, after the fact.
            $stillDown = null === $incident['recovered_at'] && null !== $incident['issue_id'];
            if ($stillDown && empty($incident['escalated_at']) && $this->escalateSeconds > 0
                && $now - (int) $incident['opened_at'] >= $this->escalateSeconds
                && $deadline - microtime(true) >= self::SECONDS_PER_CALL) {
                // Deadline passed without resolution: escalate once on the SysAdmin
                // issue (deduplicated by request id), never spam (api-monitor#59).
                try {
                    $this->paperclip->comment(
                        $settings['base_url'], $settings['key'], $incident['issue_id'],
                        $this->escalationComment($incident),
                        self::uuid('c3po-escalation:' . $key . '@' . $incident['opened_at']),
                    );
                    $incident['escalated_at'] = $now;
                    ++$count['escalated'];
                    $this->record($incident, null);
                } catch (PaperclipException $e) {
                    $incident['last_error'] = $e->getMessage();
                    ++$count['failed'];
                }
                $incidents[$key] = $incident;
                continue;
            }
            if ($stillDown && null !== ($lookup = $this->dueLookup($incident, $now))) {
                // Still DOWN with an issue: the real state of the issue decides (open = silence, closed = comment).
                if ($deadline - microtime(true) < self::SECONDS_PER_CALL) {
                    $incidents[$key] = $incident;
                    continue;
                }
                try {
                    $incident = $this->followIssue($incident, $key, $state ?? [], $clients, $settings, $now, $count);
                } catch (PaperclipException $e) {
                    $incident['last_lookup_error'] = $e->getMessage(); // silence this round, retry on the next lookup
                    $incident['issue_status_checked_at'] = $now;
                    ++$count['failed'];
                }
                $incidents[$key] = $incident;
                continue;
            }
            if ($stillDown) {
                $incidents[$key] = $incident; // issue open (or checked recently), service still DOWN: nothing to do
                continue;
            }
            if ($deadline - microtime(true) < self::SECONDS_PER_CALL) {
                $incidents[$key] = $incident;
                continue; // no time left in this run: next call
            }

            try {
                if (null === $incident['issue_id']) {
                    $issue = $this->paperclip->createIssue(
                        $settings['base_url'], $settings['key'], $settings['company_id'], $settings['agent_id'],
                        $this->title($incident, $state ?? [], $clients),
                        $this->description($incident, $state ?? [], $clients),
                        'c3po-incident-' . hash('sha256', $key . '@' . $incident['opened_at']),
                    );
                    $incident['issue_id'] = $issue['id'];
                    $incident['issue_identifier'] = $issue['identifier'];
                    // Read by GET /monitor/status/public (api-monitor#12): proves the incident became a task.
                    $incident['notified_at'] = time();
                    $incident['last_error'] = null;
                    ++$count['created'];
                    if (isset($incident['unstable'])) {
                        $this->flaps?->attach($key, 'paperclip', (string) $issue['id'], (int) $incident['opened_at']);
                    }
                    $this->record($incident, null);
                } else {
                    $this->paperclip->comment(
                        $settings['base_url'], $settings['key'], $incident['issue_id'],
                        $this->recoveryComment($incident, $state ?? [], $clients, 'Paperclip · issue ' . ($incident['issue_identifier'] ?? $incident['issue_id'])),
                        self::uuid('c3po-recovery:' . $key . '@' . $incident['opened_at']),
                    );
                    ++$count['commented'];
                    try {
                        $this->paperclip->closeIssue($settings['base_url'], $settings['key'], $incident['issue_id']);
                        ++$count['closed'];
                    } catch (PaperclipException $e) {
                        $incident['last_error'] = 'Fechamento recusado: ' . $e->getMessage();
                    }
                    $this->record($incident, null);
                    unset($incidents[$key]);
                    continue;
                }
            } catch (PaperclipException $e) {
                ++$incident['attempts'];
                $incident['last_error'] = $e->getMessage();
                ++$count['failed'];
                if (1 === $incident['attempts']) {
                    $this->record($incident, $e->getMessage() . ' Nova tentativa na próxima rodada.');
                }
                if ($github && null === $incident['issue_id'] && null === $incident['recovered_at']) {
                    // Paperclip refused or is unreachable: escalate through GitHub, once for this incident.
                    $incident = $this->followGithub($incident, $key, $state ?? [], $clients, $count) ?? $incident;
                }
            }
            $incidents[$key] = $incident;
        }

        $count['open'] = count($incidents);
        $this->files->write('paperclip', 'incidents', $incidents);

        return ['paperclip' => $count];
    }

    /**
     * GitHub channel (api-monitor#13): one issue per incident (kept in the incident, so no repeat on each run), one
     * comment when the service is back. Returns null when the incident is finished.
     *
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     * @param array<string, int> $count
     * @return array<string, mixed>|null
     */
    private function followGithub(array $incident, string $key, array $state, array $clients, array &$count): ?array
    {
        try {
            if (!isset($incident['github_issue'])) {
                // Recovered before any issue existed: the short incident is registered now, the next run comments the duration.
                $body = "> Canal independente do orquestrador (api-monitor#13): issue aberta pelo C3PO porque o Paperclip está fora ou recusou o aviso.\n\n" . $this->description($incident, $state, $clients);
                $incident['github_issue'] = $this->github->createIssue($this->title($incident, $state, $clients), $body);
                if (isset($incident['unstable'])) {
                    $this->flaps?->attach($key, 'github', (string) $incident['github_issue'], (int) $incident['opened_at']);
                }
                $incident['last_error'] = null;
                ++$count['github'];
                $this->recordGithub($incident, null);
            } elseif (null !== $incident['recovered_at']) {
                $this->github->comment((int) $incident['github_issue'], $this->recoveryComment($incident, $state, $clients, 'GitHub · issue #' . $incident['github_issue']));
                ++$count['commented'];
                $this->recordGithub($incident, null);

                return null;
            }
        } catch (GithubIssueException $e) {
            ++$incident['attempts'];
            $incident['last_error'] = $e->getMessage();
            ++$count['failed'];
            if (1 === $incident['attempts']) {
                $this->recordGithub($incident, $e->getMessage() . ' Nova tentativa na próxima rodada.');
            }
        }

        return $incident;
    }

    /** @param array<string, mixed> $incident */
    private function recordGithub(array $incident, ?string $error): void
    {
        $this->states->recordAlert($incident['client'], $incident['id'], [
            'at' => time(),
            'event' => null === $incident['recovered_at'] ? 'down' : 'up',
            'to' => 'GitHub' . (isset($incident['github_issue']) ? ' · issue #' . $incident['github_issue'] : ''),
            'result' => null === $error ? 'sent' : 'failed',
            'error' => $error,
            'monitor' => $this->monitorName,
        ]);
    }

    /** Null when the issue state was checked less than LOOKUP_INTERVAL ago. */
    private function dueLookup(array $incident, int $now): ?bool
    {
        return $now - (int) ($incident['issue_status_checked_at'] ?? 0) >= self::LOOKUP_INTERVAL ? true : null;
    }

    /**
     * Service still DOWN, issue known: ask Paperclip for its state. Open = silence. Closed = one comment per closure
     * (or a new issue, tagged with previous_issue, when Paperclip refuses comments on a closed issue).
     *
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     * @param array{base_url: string, key: string, company_id: string, agent_id: string} $settings
     * @param array<string, int> $count
     * @return array<string, mixed>
     */
    private function followIssue(array $incident, string $key, array $state, array $clients, array $settings, int $now, array &$count): array
    {
        $issue = $this->paperclip->getIssue($settings['base_url'], $settings['key'], $incident['issue_id']);
        $incident['issue_status'] = $issue['status'];
        $incident['issue_status_checked_at'] = $now;
        $incident['last_lookup_error'] = null;

        if (!in_array($issue['status'], self::CLOSED_STATUSES, true)) {
            unset($incident['closed_commented_at']); // open again (or never closed): silence, ready for the next closure
            return $incident;
        }
        if (isset($incident['closed_commented_at'])) {
            return $incident; // this closure was already reported
        }

        $round = (int) ($incident['still_down_comments'] ?? 0) + 1;
        try {
            $this->paperclip->comment(
                $settings['base_url'], $settings['key'], $incident['issue_id'],
                $this->stillDownComment($incident, $state, $issue['status']),
                self::uuid('c3po-still-down:' . $key . '@' . $incident['opened_at'] . '#' . $round),
            );
            $incident['still_down_comments'] = $round;
            $incident['closed_commented_at'] = $now;
            ++$count['commented'];
            $this->record($incident, null);
        } catch (PaperclipException $e) {
            if (!in_array($e->status, [409, 422], true)) {
                throw $e; // transient or credential problem: retried on the next lookup
            }
            // Paperclip refuses comments on a closed issue: open a new one and keep the link to the old.
            $new = $this->paperclip->createIssue(
                $settings['base_url'], $settings['key'], $settings['company_id'], $settings['agent_id'],
                $this->title($incident, $state, $clients),
                $this->description($incident, $state, $clients) . "\n\nIssue anterior (fechada): " . ($incident['issue_identifier'] ?? $incident['issue_id']),
                'c3po-incident-' . hash('sha256', $key . '@' . $incident['opened_at'] . '#' . $round),
            );
            $incident['previous_issue'] = $incident['issue_identifier'] ?? $incident['issue_id'];
            $incident['issue_id'] = $new['id'];
            $incident['issue_identifier'] = $new['identifier'];
            $incident['notified_at'] = time();
            $incident['issue_status'] = 'todo';
            $incident['still_down_comments'] = $round;
            unset($incident['closed_commented_at']);
            ++$count['created'];
            $this->record($incident, null);
        }

        return $incident;
    }

    /** @param array<string, mixed> $incident @param array<string, mixed> $state */
    private function stillDownComment(array $incident, array $state, string $status): string
    {
        $error = $state['last_result']['error'] ?? null;

        return sprintf(
            'O C3PO verificou que esta issue está **%s**, mas o serviço **continua fora do ar** (desde %s, %s).%s Reabra a issue ou trate a causa.',
            $status,
            self::when((int) $incident['opened_at']),
            self::duration(max(0, time() - (int) $incident['opened_at'])),
            $error ? ' Último erro: ' . $error . '.' : '',
        );
    }

    /**
     * Closing report of the oscillations that ended (agents-brain-community#394): the grouped drops were silent while it lasted, so
     * the unstable issue gets one comment with start, end, duration and the number of grouped drops. A failure keeps the
     * report owed for the next run.
     *
     * @param array<string, array{channel: string, ref: string, since: int, grouped: list<array{int, int}>, last: int}> $owed
     * @param array{base_url: string, key: string, company_id: string, agent_id: string}|null $settings
     */
    private function reportOscillations(array $owed, ?array $settings, float $deadline): int
    {
        $sent = 0;
        foreach ($owed as $key => $o) {
            if ($deadline - microtime(true) < self::SECONDS_PER_CALL) {
                break;
            }
            $down = array_sum(array_map(static fn (array $g) => max(0, $g[1] - $g[0]), $o['grouped']));
            $end = max([$o['last'], ...array_map(static fn (array $g) => $g[1], $o['grouped'])]);
            $text = sprintf(
                "Relatório pós-recuperação da oscilação: o serviço **parou de oscilar**.\n\n- **Início:** %s\n- **Última queda/volta:** %s\n- **Duração da oscilação:** %s\n- **Quedas agrupadas depois da primeira:** %d (%s fora do ar somadas)",
                self::when($o['since']),
                self::when($end),
                self::duration(max(0, $end - $o['since'])),
                count($o['grouped']),
                self::duration($down),
            );
            try {
                if ('github' === $o['channel']) {
                    $this->github?->comment((int) $o['ref'], $text);
                } elseif (null !== $settings) {
                    $this->paperclip->comment($settings['base_url'], $settings['key'], $o['ref'], $text, self::uuid('c3po-flap-report:' . $key . '@' . $o['since']));
                } else {
                    continue;
                }
                $this->flaps?->forget($key);
                ++$sent;
            } catch (PaperclipException|GithubIssueException) {
                // owed until the next run
            }
        }

        return $sent;
    }

    /** Open incidents (for the admin): keyed by "client/id". */
    public function incidents(): array
    {
        return $this->files->read('paperclip', 'incidents');
    }

    /** @return array{base_url: string, key: string, company_id: string, agent_id: string}|null */
    public function settings(): ?array
    {
        try {
            $settings = $this->em->getRepository(PaperclipSettings::class)->findOneBy([]);
        } catch (\Throwable) {
            return null; // monitor database unavailable: the checks still run
        }
        if (null === $settings || !$settings->isReady() || !$this->box->isConfigured()) {
            return null;
        }

        return [
            'base_url' => $settings->getBaseUrl(),
            'key' => $this->box->reveal((string) $settings->getApiKeyEncrypted()),
            'company_id' => (string) $settings->getCompanyId(),
            'agent_id' => (string) $settings->getAgentId(),
        ];
    }

    /** Shown in the alert list of the service page, like the channel deliveries. */
    private function record(array $incident, ?string $error): void
    {
        $issue = $incident['issue_identifier'] ?? $incident['issue_id'];
        $this->states->recordAlert($incident['client'], $incident['id'], [
            'at' => time(),
            'event' => null === $incident['recovered_at'] ? 'down' : 'up',
            'to' => 'Paperclip' . (null !== $issue ? ' · issue ' . $issue : ''),
            'result' => null === $error ? 'sent' : 'failed',
            'error' => $error,
            'monitor' => $this->monitorName,
        ]);
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     */
    private function title(array $incident, array $state, array $clients): string
    {
        $name = $state['target']['name'] ?? $incident['id'];
        $company = $clients[$incident['client']]['name'] ?? $incident['client'];

        if (isset($incident['unstable'])) {
            return mb_substr(sprintf('[C3PO] Instável: %s (%s) — %d quedas em %d min', $name, $company, $incident['unstable'], max(1, intdiv($this->flaps?->window() ?? 1800, 60))), 0, 200);
        }

        $prefix = 'webhook' === ($state['target']['type'] ?? null) ? '[C3PO] Webhook sem recebimento' : '[C3PO] Fora do ar';

        return mb_substr(sprintf('%s: %s (%s)', $prefix, $name, $company), 0, 200);
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     */
    public function description(array $incident, array $state, array $clients): string
    {
        $target = $state['target'] ?? [];
        $result = $state['last_result'] ?? [];
        $error = $result['error'] ?? null;
        if (isset($result['http_status'])) {
            $error = trim(($error ?? '') . ' (HTTP ' . $result['http_status'] . ')');
        }
        $minutes = max(1, (int) ceil(((int) ($target['min_interval'] ?? 60)) / 60));

        $lines = [
            isset($incident['unstable'])
                ? sprintf('O C3PO detectou que este serviço está **instável**: %d quedas em %d min. As próximas quedas desta oscilação ficam agrupadas aqui, sem novas issues. Investigue a causa e corrija.', $incident['unstable'], max(1, intdiv($this->flaps?->window() ?? 1800, 60)))
                : ('webhook' === ($target['type'] ?? null)
                    ? 'O C3PO detectou **ausência de recebimento neste webhook** além do limiar configurado. SysAdmin: investigue a causa (endpoint, autenticação/token, fila/cron/consumer, registro do webhook no marketplace) e corrija. O Luiz só deve ser acionado se houver bloqueador humano exato ou decisão dele.'
                    : 'O C3PO detectou que este serviço está **fora do ar**. SysAdmin: investigue a causa e corrija. O Luiz só deve ser acionado se houver bloqueador humano exato ou decisão dele.'),
            '',
            '- **Serviço:** ' . ($target['name'] ?? $incident['id']),
            '- **URL:** ' . SafeText::url((string) ($target['url'] ?? '')),
            '- **Empresa no C3PO:** ' . ($clients[$incident['client']]['name'] ?? $incident['client']),
            '- **Erro:** ' . ($error ?: 'não informado'),
            '- **Fora do ar desde:** ' . self::when((int) $incident['opened_at']),
            '- **Tipo:** ' . ($target['type'] ?? null ?: 'não informado'),
            '- **Frequência de checagem:** a cada ' . $minutes . ' min',
        ];
        if (isset($result['response_ms'])) {
            $lines[] = '- **Tempo de resposta:** ' . $result['response_ms'] . ' ms';
        }
        if (isset($target['webhook_max_age_seconds'])) {
            $lines[] = '- **Limiar de ausência:** ' . $target['webhook_max_age_seconds'] . ' s sem recebimento';
        }
        if (!empty($state['metrics']['last_received_at'])) {
            $lines[] = '- **Último recebimento:** ' . $state['metrics']['last_received_at'];
        }
        $lines[] = '- **Prazo de escalação:** se não resolver em ' . self::duration(max(0, $this->escalateSeconds)) . ', o C3PO escala nesta issue.';
        $lines[] = '- **Incidente:** ' . $incident['client'] . '/' . $incident['id'];
        $lines[] = '';
        if (!empty($state['metrics'])) {
            $lines[] = 'Dados do /health (última leitura válida):';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = (string) json_encode($state['metrics'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '```';
        } else {
            $lines[] = 'Sem dados do /health para este serviço.';
        }
        $lines[] = '';
        $lines[] = 'Quando o serviço voltar, o C3PO comenta nesta issue com o relatório pós-recuperação do período fora do ar.';

        return implode("\n", $lines);
    }

    /**
     * Post-recovery report delivered to the SysAdmin task (agents-brain-community#394); the incident stays open until it is sent.
     *
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     */
    private function escalationComment(array $incident): string
    {
        return sprintf(
            "**Escalação do C3PO:** o incidente continua aberto há %s (desde %s), além do prazo de %s. SysAdmin: priorize a correção; se houver bloqueador humano, registre aqui o passo exato para o Luiz destravar.",
            self::duration(max(0, time() - (int) $incident['opened_at'])),
            self::when((int) $incident['opened_at']),
            self::duration(max(0, $this->escalateSeconds)),
        );
    }

    private function recoveryComment(array $incident, array $state, array $clients, string $channel): string
    {
        return RecoveryReport::render($incident, $state, (string) ($clients[$incident['client']]['name'] ?? $incident['client']), $channel);
    }

    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = array_filter([$days ? $days . ' d' : null, $hours ? $hours . ' h' : null, $minutes ? $minutes . ' min' : null]);

        return implode(' ', $parts) ?: '0 min';
    }

    private static function when(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i:s') . ' (Brasília)';
    }

    /** Deterministic RFC 4122 style UUID (v5 layout over SHA-1) from a name. */
    private static function uuid(string $name): string
    {
        $hash = sha1($name);

        return sprintf('%s-%s-5%s-%x%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), (hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80, substr($hash, 18, 2), substr($hash, 20, 12));
    }
}
