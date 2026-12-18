<?php

namespace App\Paperclip;

use App\Monitor\Storage\JsonFileStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Groups an oscillating service into one "unstable" incident (api-monitor#13). Each DOWN of a service is counted in
 * a window (MONITOR_FLAP_WINDOW seconds, default 30 min); at MONITOR_FLAP_THRESHOLD drops (default 3) the incident is
 * the "unstable" one, with its own issue, and every further drop while the oscillation lasts (the window is renewed by
 * each drop) is grouped into it: no issue and no recovery comment of its own.
 */
final class FlapTracker
{
    public function __construct(
        private readonly JsonFileStore $files,
        #[Autowire(env: 'int:MONITOR_FLAP_THRESHOLD')]
        private readonly int $threshold = 3,
        #[Autowire(env: 'int:MONITOR_FLAP_WINDOW')]
        private readonly int $window = 1800,
    ) {
    }

    /**
     * Counts a new drop of the service.
     *
     * @return array{count: int, state: 'normal'|'unstable'|'grouped'} unstable = this drop opens the unstable incident,
     *         grouped = an unstable incident is already open and takes this drop
     */
    public function drop(string $key, int $now): array
    {
        if ($this->threshold < 1 || $this->window < 1) {
            return ['count' => 1, 'state' => 'normal']; // grouping off
        }
        $result = ['count' => 1, 'state' => 'normal'];
        $this->files->update('paperclip', 'flaps', function (array $all) use ($key, $now, &$result): array {
            $f = $all[$key] ?? ['drops' => [], 'unstable_until' => 0];
            if (!empty($f['issue']) && $f['unstable_until'] <= $now) {
                unset($f['issue'], $f['grouped']); // previous oscillation is over; its report is sent from finished()
            }
            $f['drops'] = [...array_values(array_filter($f['drops'], fn (int $t) => $now - $t < $this->window)), $now];
            $result['count'] = count($f['drops']);
            if ($f['unstable_until'] > $now) {
                $result['state'] = 'grouped';
                $f['unstable_until'] = $now + $this->window;
            } elseif ($result['count'] >= $this->threshold) {
                $result['state'] = 'unstable';
                $f['unstable_until'] = $now + $this->window;
            }
            $all[$key] = $f;
            // forget the services quiet for longer than the window
            foreach ($all as $k => $v) {
                if (empty($v['issue']) && end($v['drops']) < $now - $this->window && $v['unstable_until'] <= $now) {
                    unset($all[$k]);
                }
            }

            return $all;
        });

        return $result;
    }

    /** Remembers the issue of the unstable incident, so the closing report of the oscillation goes there. */
    public function attach(string $key, string $channel, string $ref, int $since): void
    {
        $this->files->update('paperclip', 'flaps', function (array $all) use ($key, $channel, $ref, $since): array {
            if (isset($all[$key])) {
                $all[$key]['issue'] ??= ['channel' => $channel, 'ref' => $ref, 'since' => $since];
            }

            return $all;
        });
    }

    /** Registers a drop that was grouped into the unstable incident (it has no issue of its own). */
    public function addGrouped(string $key, int $from, int $to): void
    {
        $this->files->update('paperclip', 'flaps', function (array $all) use ($key, $from, $to): array {
            if (isset($all[$key])) {
                $all[$key]['grouped'][] = [$from, $to];
            }

            return $all;
        });
    }

    /**
     * Oscillations over (quiet for a whole window) that still owe their closing report. The entry stays until forget().
     *
     * @return array<string, array{channel: string, ref: string, since: int, grouped: list<array{int, int}>}>
     */
    public function finished(int $now): array
    {
        $out = [];
        foreach ($this->files->read('paperclip', 'flaps') as $key => $f) {
            if (!empty($f['issue']) && ($f['unstable_until'] ?? 0) <= $now) {
                $out[$key] = $f['issue'] + ['grouped' => $f['grouped'] ?? [], 'last' => (int) (end($f['drops']) ?: $now)];
            }
        }

        return $out;
    }

    public function forget(string $key): void
    {
        $this->files->update('paperclip', 'flaps', static function (array $all) use ($key): array {
            unset($all[$key]);

            return $all;
        });
    }

    public function window(): int
    {
        return $this->window;
    }
}
