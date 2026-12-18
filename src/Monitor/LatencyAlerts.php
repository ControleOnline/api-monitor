<?php

namespace App\Monitor;

use App\Alert\ConditionAlerts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Latency alert (api-monitor#13): a service that answers but is slower than its limit in the last
 * MONITOR_LATENCY_CONFIRM checks in a row. Runs after the checks of /monitor/run (RunCycle::afterChecks).
 * MONITOR_LATENCY_LIMITS: milliseconds per service, "default:3000,acme/site:1500" (key "client/id"); a service
 * without a limit and no "default" is not watched. One alert when it gets slow, one when it is back.
 */
final class LatencyAlerts
{
    public function __construct(
        private readonly StateStore $states,
        private readonly ConditionAlerts $conditions,
        #[Autowire(env: 'MONITOR_LATENCY_LIMITS')]
        private readonly string $limits = '',
        #[Autowire(env: 'int:MONITOR_LATENCY_CONFIRM')]
        private readonly int $confirm = 3,
    ) {
    }

    /** @return array{latency: array<string, int>} */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $limits = self::parse($this->limits);
        $confirm = max(1, $this->confirm);
        $active = [];
        foreach ($limits ? array_keys($clients) : [] as $slug) {
            foreach ($this->states->forClient($slug) as $id => $state) {
                $limit = $limits[$slug . '/' . $id] ?? $limits['default'] ?? null;
                if (null === $limit || StateStore::UP !== ($state['status'] ?? null)) {
                    continue;
                }
                $recent = array_slice($state['history'] ?? [], 0, $confirm);
                $slow = array_filter($recent, static fn (array $h) => ($h['ok'] ?? false) && ($h['response_ms'] ?? 0) > $limit);
                if (count($recent) === $confirm && count($slow) === $confirm) {
                    $active[$slug . '/' . $id] = [
                        'client' => $slug, 'id' => $id, 'label' => 'lento',
                        'detail' => sprintf('resposta em %d ms, acima do limite de %d ms nas últimas %d checagens', (int) $recent[0]['response_ms'], $limit, $confirm),
                        'state' => $state,
                    ];
                }
            }
        }
        // Always synced, even with no limit left: a condition that was on is closed instead of staying forever.
        $r = $this->conditions->sync('latency', $active, time());

        return ['latency' => ['slow' => count($active), 'opened' => count($r['opened']), 'cleared' => count($r['cleared'])]];
    }

    /** @return array<string, int> "client/id" or "default" => limit in ms; invalid items are ignored */
    public static function parse(string $spec): array
    {
        $limits = [];
        foreach (explode(',', $spec) as $item) {
            [$key, $value] = array_pad(explode(':', trim($item), 2), 2, '');
            if ('' !== trim($key) && ctype_digit(trim($value)) && (int) $value > 0) {
                $limits[trim($key)] = (int) $value;
            }
        }

        return $limits;
    }
}
