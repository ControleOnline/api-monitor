<?php

namespace App\Monitor;

use App\Client\ClientCatalog;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\IncidentReporter;

/**
 * Public, sanitized view of the monitor for GET /monitor/status. Whitelist only: friendly service name, state
 * (ok | degradado | fora | desconhecido), time of the last check and, when there is one, time of the last incident.
 * Never a URL, host, IP, error text, token, database name, company or Paperclip data. The document is cached on
 * disk for CACHE_SECONDS so polling cannot turn into load.
 */
final class PublicStatus
{
    public const CACHE_SECONDS = 60;
    public const OK = 'ok';
    public const DEGRADED = 'degradado';
    public const DOWN = 'fora';
    public const UNKNOWN = 'desconhecido';

    public function __construct(
        private readonly StateStore $states,
        private readonly ClientCatalog $catalog,
        private readonly IncidentReporter $incidents,
        private readonly JsonFileStore $files,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(?int $now = null): array
    {
        $now ??= time();
        $cached = $this->files->read('public', 'status');
        $at = $cached['generated_ts'] ?? null;
        if (is_int($at) && $now - $at >= 0 && $now - $at < self::CACHE_SECONDS && isset($cached['body']) && is_array($cached['body'])) {
            return $cached['body'];
        }

        $states = [];
        foreach (array_keys($this->catalog->all()) as $slug) {
            $states[(string) $slug] = $this->states->forClient((string) $slug);
        }
        $body = self::build($states, $this->incidents->incidents(), $now);
        $this->files->write('public', 'status', ['generated_ts' => $now, 'body' => $body]);

        return $body;
    }

    /**
     * Pure transformation (no I/O).
     *
     * @param array<string, array<string, array<string, mixed>>> $states client => service id => stored state
     * @param array<string, array<string, mixed>> $incidents "client/id" => incident
     *
     * @return array{generated_at: string, status: string, services: list<array<string, mixed>>}
     */
    public static function build(array $states, array $incidents, int $now): array
    {
        $services = [];
        $n = 0;
        foreach ($states as $client => $byId) {
            foreach ($byId as $id => $s) {
                ++$n;
                $last = $incidents[$client . '/' . $id]['opened_at'] ?? null;
                $services[] = [
                    'name' => self::name($s['target']['name'] ?? null, $n),
                    'status' => self::state($s),
                    'last_check_at' => self::time($s['last_check_at'] ?? null),
                    'last_incident_at' => self::time($last),
                ];
            }
        }
        usort($services, static fn (array $a, array $b) => [self::rank($a['status']), $a['name']] <=> [self::rank($b['status']), $b['name']]);

        $states = array_column($services, 'status');
        $overall = match (true) {
            [] === $services => self::UNKNOWN,
            in_array(self::DOWN, $states, true) => self::DOWN,
            in_array(self::DEGRADED, $states, true) => self::DEGRADED,
            in_array(self::OK, $states, true) => self::OK,
            default => self::UNKNOWN,
        };

        return ['generated_at' => date(DATE_ATOM, $now), 'status' => $overall, 'services' => $services];
    }

    /** @param array<string, mixed> $s */
    private static function state(array $s): string
    {
        return match ($s['status'] ?? null) {
            StateStore::DOWN => self::DOWN,
            StateStore::UP => [] === HealthWarnings::evaluate($s['metrics'] ?? null, null) ? self::OK : self::DEGRADED,
            default => self::UNKNOWN,
        };
    }

    private static function rank(string $status): int
    {
        return [self::DOWN => 0, self::DEGRADED => 1, self::UNKNOWN => 2, self::OK => 3][$status];
    }

    /** A name that looks like a URL, address or e-mail is not friendly (and may leak): use a neutral label. */
    private static function name(mixed $name, int $n): string
    {
        $name = trim((string) $name);
        if ('' === $name || preg_match('~://|@|^\d{1,3}(\.\d{1,3}){3}|^[\w-]+(\.[\w-]+)+(:\d+)?(/|$)~', $name)) {
            return 'Serviço ' . $n;
        }

        return mb_substr($name, 0, 80);
    }

    private static function time(mixed $ts): ?string
    {
        return is_int($ts) || is_float($ts) ? date(DATE_ATOM, (int) $ts) : null;
    }
}
