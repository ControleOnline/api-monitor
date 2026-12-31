<?php

namespace App\Monitor;

use App\Monitor\Storage\JsonFileStore;

/**
 * Public status/SLA document of GET /monitor/status/page: only services marked public, with friendly name, state,
 * uptime of the stored days and recent outages. Never URL, host, IP, id, company or error text. Cached on disk for
 * PublicStatus::CACHE_SECONDS; when the database is down the last document is served with stale = true.
 */
final class StatusPage
{
    private const INCIDENT_LIMIT = 20;

    public function __construct(
        private readonly StateStore $states,
        private readonly ServiceVisibilityStore $visibility,
        private readonly JsonFileStore $files,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(?int $now = null): array
    {
        $now ??= time();
        $cached = $this->files->read('public', 'page');
        $body = is_array($cached['body'] ?? null) ? $cached['body'] : null;
        $age = $now - (int) ($cached['generated_ts'] ?? 0);
        if (null !== $body && $age >= 0 && $age < PublicStatus::CACHE_SECONDS) {
            return $body;
        }

        try {
            $public = $this->visibility->all();
        } catch (\Throwable $e) {
            return null !== $body ? ['stale' => true] + $body : throw $e;
        }
        $visible = [];
        foreach ($public as $client => $ids) {
            array_push($visible, ...array_values(array_intersect_key($this->states->forClient((string) $client), array_flip($ids))));
        }
        $body = self::build($visible, $now);
        $this->files->write('public', 'page', ['generated_ts' => $now, 'body' => $body]);

        return $body;
    }

    /**
     * Pure transformation (no I/O).
     *
     * @param list<array<string, mixed>> $visible stored states of the public services
     *
     * @return array<string, mixed>
     */
    public static function build(array $visible, int $now): array
    {
        $services = [];
        $incidents = [];
        foreach ($visible as $n => $s) {
            $name = PublicStatus::name($s['target']['name'] ?? null, $n + 1);
            $ok = array_sum(array_column($s['days'] ?? [], 0));
            $total = array_sum(array_column($s['days'] ?? [], 1));
            $services[] = [
                'name' => $name,
                'status' => PublicStatus::state($s),
                'uptime_percent' => $total > 0 ? round(100 * $ok / $total, 2) : null,
                'uptime_days' => count($s['days'] ?? []),
                'last_check_at' => isset($s['last_check_at']) ? date(DATE_ATOM, (int) $s['last_check_at']) : null,
            ];
            foreach ($s['outages'] ?? [] as $o) {
                $incidents[] = [
                    'service' => $name,
                    'started_at' => date(DATE_ATOM, (int) $o['from']),
                    'ended_at' => null === $o['to'] ? null : date(DATE_ATOM, (int) $o['to']),
                    'duration_seconds' => ($o['to'] ?? $now) - $o['from'],
                ];
            }
        }
        usort($services, static fn (array $a, array $b) => [PublicStatus::rank($a['status']), $a['name']] <=> [PublicStatus::rank($b['status']), $b['name']]);
        usort($incidents, static fn (array $a, array $b) => strtotime($b['started_at']) <=> strtotime($a['started_at']));

        return [
            'generated_at' => date(DATE_ATOM, $now),
            'stale' => false,
            // Services are sorted worst first.
            'status' => $services[0]['status'] ?? PublicStatus::UNKNOWN,
            'services' => $services,
            'incidents' => array_slice($incidents, 0, self::INCIDENT_LIMIT),
        ];
    }
}
