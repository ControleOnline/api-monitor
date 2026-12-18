<?php

namespace App\Paperclip;

use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;

/**
 * Runs after the checks of /monitor/run (RunCycle::afterChecks). When the /health of a service carries the optional
 * errors_500 block (healthcheck-sdk 1.2) with a time newer than the last one seen for that service, one Paperclip
 * issue is opened for the new errors: service and times only, never error details. The newest time handled is kept
 * per service (var/monitor/paperclip/errors500.json) and only moves forward after Paperclip accepted the issue, so
 * the same error is never reported twice and a Paperclip failure is retried on the next run (the idempotency key
 * keeps a retry from duplicating the issue). A service without the block behaves as before.
 */
final class Errors500Reporter
{
    public function __construct(
        private readonly IncidentReporter $incidents,
        private readonly PaperclipClient $paperclip,
        private readonly StateStore $states,
        private readonly JsonFileStore $files,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $transitions unused: the state of every client is read
     * @param array<string, array<string, mixed>> $clients client configs (ClientCatalog)
     * @return array{errors500: array<string, int|bool>}
     */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $seen = $this->files->read('paperclip', 'errors500');
        $pending = [];
        foreach (array_keys($clients) as $slug) {
            foreach ($this->states->forClient($slug) as $id => $state) {
                $times = self::times($state['metrics']['errors_500']['last'] ?? null);
                $key = $slug . '/' . $id;
                $new = array_values(array_filter($times, static fn (int $t) => $t > (int) ($seen[$key] ?? 0)));
                if ($new) {
                    $pending[$key] = ['client' => $slug, 'id' => $id, 'state' => $state, 'new' => $new];
                }
            }
        }
        if (!$pending) {
            return ['errors500' => ['reported' => 0]];
        }
        $settings = $this->incidents->settings();
        if (null === $settings) {
            return ['errors500' => ['configured' => false]]; // nothing is marked as seen until Paperclip is ready
        }

        $count = ['reported' => 0, 'failed' => 0];
        foreach ($pending as $key => $item) {
            if ($deadline - microtime(true) < IncidentReporter::SECONDS_PER_CALL) {
                break; // next run
            }
            $newest = max($item['new']);
            try {
                $this->paperclip->createIssue(
                    $settings['base_url'], $settings['key'], $settings['company_id'], $settings['agent_id'],
                    $this->title($item, $clients),
                    $this->description($item, $clients),
                    'c3po-errors500-' . hash('sha256', $key . '@' . $newest),
                );
                $seen[$key] = $newest;
                ++$count['reported'];
            } catch (PaperclipException) {
                ++$count['failed'];
            }
        }
        $this->files->write('paperclip', 'errors500', $seen);

        return ['errors500' => $count];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, array<string, mixed>> $clients
     */
    private function title(array $item, array $clients): string
    {
        $name = $item['state']['target']['name'] ?? $item['id'];
        $company = $clients[$item['client']]['name'] ?? $item['client'];

        return mb_substr(sprintf('[C3PO] Erro 500: %s (%s)', $name, $company), 0, 200);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, array<string, mixed>> $clients
     */
    public function description(array $item, array $clients): string
    {
        $lines = [
            'O C3PO leu no /health deste serviço novos erros 500. Investigue a causa nos logs do serviço.',
            '',
            '- **Serviço:** ' . ($item['state']['target']['name'] ?? $item['id']),
            '- **Empresa no C3PO:** ' . ($clients[$item['client']]['name'] ?? $item['client']),
            '- **Horários (UTC, mais novo primeiro):**',
        ];
        foreach ($item['new'] as $time) {
            $lines[] = '  - ' . gmdate('Y-m-d\TH:i:s\Z', $time);
        }

        return implode("\n", $lines);
    }

    /** @return list<int> unix times, newest first */
    private static function times(mixed $last): array
    {
        $times = [];
        foreach (is_array($last) ? $last : [] as $time) {
            if (is_string($time) && false !== ($t = strtotime($time))) {
                $times[] = $t;
            }
        }
        rsort($times);

        return $times;
    }
}
