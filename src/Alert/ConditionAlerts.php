<?php

namespace App\Alert;

use App\Monitor\Storage\JsonFileStore;

/**
 * Remembers which conditions (slow service, host over a limit) are active and alerts only on the change: one alert
 * when a condition starts (or gets worse), one when it ends. The state is a small file, so a condition that stays
 * on is silent.
 */
final class ConditionAlerts
{
    public function __construct(
        private readonly AlertDispatcher $dispatcher,
        private readonly JsonFileStore $files,
    ) {
    }

    /**
     * @param string $kind group of conditions ("latency", "host"): only entries of this kind are compared
     * @param array<string, array{client: string, id: string, label: string, detail: string, level?: string, state?: array<string, mixed>}> $active
     *        conditions on right now, keyed by an unique key inside the kind
     * @return array{opened: list<string>, cleared: list<string>, escalated: list<string>} keys changed; "escalated"
     *         = started now or raised from warning to critical
     */
    public function sync(string $kind, array $active, int $now): array
    {
        $result = ['opened' => [], 'cleared' => [], 'escalated' => []];
        $this->files->update('alerts', 'conditions', function (array $stored) use ($kind, $active, $now, &$result): array {
            foreach ($active as $key => $c) {
                $id = $kind . '|' . $key;
                $level = $c['level'] ?? 'warning';
                $before = $stored[$id] ?? null;
                if (null !== $before && ($before['level'] === $level || 'critical' !== $level)) {
                    continue; // already alerted (only a worse level alerts again)
                }
                $stored[$id] = ['client' => $c['client'], 'id' => $c['id'], 'level' => $level, 'since' => $before['since'] ?? $now, 'label' => $c['label'], 'detail' => $c['detail']];
                $this->dispatcher->raiseCondition($c['client'], $c['id'], $kind . ':' . $key, true, $c['label'], $c['detail'], $c['state'] ?? []);
                if (null === $before) {
                    $result['opened'][] = $key;
                }
                if (null === $before || 'critical' === $level) {
                    $result['escalated'][] = $key;
                }
            }
            foreach ($stored as $id => $c) {
                $key = substr($id, strlen($kind) + 1);
                if (!str_starts_with($id, $kind . '|') || isset($active[$key])) {
                    continue;
                }
                $this->dispatcher->raiseCondition($c['client'], $c['id'], $kind . ':' . $key, false, $c['label'], $c['detail'], []);
                $result['cleared'][] = $key;
                unset($stored[$id]);
            }

            return $stored;
        });

        return $result;
    }
}
