<?php

namespace App\Monitor;

use App\Alert\ConditionAlerts;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\GithubIssueClient;
use App\Paperclip\GithubIssueException;

/**
 * Host alert (api-monitor#13): the /health warnings for load, memory and swap (HealthWarnings, same limits as the
 * panel, per company) stop being only a panel badge. Runs after the checks of /monitor/run (RunCycle::afterChecks):
 * one alert per channel when a metric crosses its limit and one when it is back; a critical level also opens one
 * GitHub issue (label agent:sysadmin, when the independent channel is configured) and comments on it when it ends.
 */
final class HostAlerts
{
    /** Warnings that become alerts (disk: 85% warning, 90% critical, agents-brain-community#394); the rest (I/O wait, logs, stale data) stay in the panel. */
    public const METRICS = ['cpu_load_percent', 'memory_used_percent', 'swap_used_percent', 'disk_used_percent'];
    /** Disk alert of the monitor's own host clears only below this (hysteresis, api-monitor#12). */
    public const DISK_RECOVERY_PERCENT = 80;
    /** Pseudo client of the monitor's own host in the alert keys. */
    public const LOCAL_CLIENT = '_monitor';

    public function __construct(
        private readonly StateStore $states,
        private readonly ConditionAlerts $conditions,
        private readonly JsonFileStore $files,
        private readonly ?GithubIssueClient $github = null,
        private readonly ?LocalHostMetrics $local = null,
    ) {
    }

    /** @return array{host: array<string, int>} */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $active = [];
        foreach ($clients as $slug => $config) {
            foreach ($this->states->forClient($slug) as $id => $state) {
                if (StateStore::UP !== ($state['status'] ?? null)) {
                    continue; // DOWN already alerts; its last metrics are old
                }
                foreach (HealthWarnings::evaluate($state['metrics'] ?? null, $config['alerts']['health_thresholds'] ?? null) as $w) {
                    if (!in_array($w['metric'], self::METRICS, true)) {
                        continue;
                    }
                    $active[$slug . '/' . $id . '/' . $w['metric']] = [
                        'client' => $slug, 'id' => $id, 'level' => $w['level'], 'state' => $state,
                        'label' => 'host: ' . mb_strtolower($w['label']),
                        'detail' => sprintf('%s em %s%s (limite %s: %s%s)', $w['label'], round($w['value'], 1), $w['unit'], 'critical' === $w['level'] ? 'crítico' : 'de atenção', $w['limit'], $w['unit']),
                    ];
                }
            }
        }
        $active += $this->localHost();
        $r = $this->conditions->sync('host', $active, time());
        $issues = $this->escalate($r['cleared'], $active, $deadline);

        return ['host' => ['active' => count($active), 'opened' => count($r['opened']), 'cleared' => count($r['cleared']), 'issues' => $issues]];
    }

    /**
     * @param list<string> $cleared
     * @param array<string, array<string, mixed>> $active
     */
    private function escalate(array $cleared, array $active, float $deadline): int
    {
        if (null === $this->github || !$this->github->enabled()) {
            return 0;
        }
        $opened = 0;
        $issues = $this->files->read('alerts', 'host-issues');
        $levels = $this->files->read('alerts', 'host-issue-levels');
        foreach ($active as $key => $c) {
            // A critical condition without an issue gets one; a failure is retried on the next run.
            // The monitor's own host has no company channel: a warning already opens the SysAdmin issue.
            $local = self::LOCAL_CLIENT === $c['client'];
            if ($deadline - microtime(true) < \App\Paperclip\IncidentReporter::SECONDS_PER_CALL) {
                continue;
            }
            if ($local && isset($issues[$key]) && 'critical' === $c['level'] && 'critical' !== ($levels[$key] ?? null)) {
                try {
                    $this->github->comment((int) $issues[$key], "O C3PO escalou a condição para **crítico**: {$c['detail']}.");
                    $levels[$key] = 'critical';
                } catch (GithubIssueException) {
                    // retried on the next run
                }
                continue;
            }
            if (('critical' !== $c['level'] && !$local) || isset($issues[$key])) {
                continue;
            }
            try {
                $name = $c['state']['target']['name'] ?? $c['id'];
                $issues[$key] = $this->github->createIssue(
                    sprintf('[C3PO] Host %s: %s — %s', 'critical' === $c['level'] ? 'crítico' : 'em atenção', $name, $c['label']),
                    "> Alerta de host do C3PO (api-monitor#13).\n\n- **Serviço:** {$name} ({$c['client']}/{$c['id']})\n- **Condição:** {$c['detail']}\n\nQuando voltar ao normal, o C3PO comenta aqui.",
                );
                $levels[$key] = $c['level'];
                ++$opened;
            } catch (GithubIssueException) {
                // retried on the next run
            }
        }
        foreach ($cleared as $key) {
            if (!isset($issues[$key])) {
                continue;
            }
            if ($deadline - microtime(true) >= \App\Paperclip\IncidentReporter::SECONDS_PER_CALL) {
                try {
                    $this->github->comment((int) $issues[$key], 'O C3PO confirmou que a condição de host **normalizou**.');
                } catch (GithubIssueException) {
                    // best effort: the issue stays open for the humans
                }
            }
            unset($issues[$key], $levels[$key]); // a new occurrence opens a new issue
        }
        $this->files->write('alerts', 'host-issues', $issues);
        $this->files->write('alerts', 'host-issue-levels', array_intersect_key($levels, $issues));

        return $opened;
    }

    /**
     * The host the monitor runs on (api-monitor#12): not a monitored service, so its own metrics are read here.
     * Disk keeps a hysteresis: once alerted, the condition only clears below DISK_RECOVERY_PERCENT.
     *
     * @return array<string, array<string, mixed>>
     */
    private function localHost(): array
    {
        if (null === $this->local) {
            return [];
        }
        $metrics = $this->local->read();
        $previous = $this->files->read('alerts', 'local-host');
        $active = [];
        foreach (HealthWarnings::evaluate($metrics, null) as $w) {
            if (in_array($w['metric'], self::METRICS, true)) {
                $active[$w['metric']] = $w;
            }
        }
        $disk = $metrics['disk']['used_percent'] ?? null;
        if (!isset($active['disk_used_percent']) && isset($previous['disk_used_percent']) && (is_int($disk) || is_float($disk)) && $disk >= self::DISK_RECOVERY_PERCENT) {
            $active['disk_used_percent'] = ['level' => 'warning', 'value' => $disk] + $previous['disk_used_percent'];
        }
        $this->files->write('alerts', 'local-host', $active);

        $out = [];
        foreach ($active as $metric => $w) {
            $out[self::LOCAL_CLIENT . '/host/' . $metric] = [
                'client' => self::LOCAL_CLIENT, 'id' => 'host', 'level' => $w['level'],
                'state' => ['target' => ['name' => 'Host do monitor C3PO']],
                'label' => 'host do monitor: ' . mb_strtolower($w['label']),
                'detail' => sprintf('%s em %s%s no host do próprio monitor (limite %s: %s%s)', $w['label'], round($w['value'], 1), $w['unit'], 'critical' === $w['level'] ? 'crítico' : 'de atenção', $w['limit'], $w['unit']),
            ];
        }

        return $out;
    }
}
