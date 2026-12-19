<?php

namespace App\Monitor;

use App\Client\ClientCatalog;
use App\Paperclip\IncidentReporter;
use App\Version;

/**
 * GET /monitor/status/public (api-monitor#12): sanitized snapshot for the redundancy hook of the CTO agent (no
 * credential). It answers "is the monitor alive, is anything down, and did each open incident become a Paperclip
 * task?". Never a service or company name, URL, IP, raw error, token or database name: incidents are anonymous and
 * carry only times, the Paperclip identifier and a short error category. Read-only, no check is triggered.
 */
final class RedundancyStatus
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const CRITICAL = 'critical';
    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly StateStore $states,
        private readonly ClientCatalog $catalog,
        private readonly IncidentReporter $incidents,
        private readonly Heartbeat $heartbeat,
        private readonly LocalHostMetrics $host,
        private readonly Version $version,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(?int $now = null): array
    {
        $now ??= time();
        $states = [];
        foreach (array_keys($this->catalog->all()) as $slug) {
            $states[(string) $slug] = $this->states->forClient((string) $slug);
        }

        return self::build($states, $this->incidents->incidents(), $this->heartbeat->status($now), null !== $this->incidents->settings(), $this->host->read(), $this->version->get(), $now);
    }

    /**
     * Pure transformation (no I/O).
     *
     * @param array<string, array<string, array<string, mixed>>> $states client => service id => stored state
     * @param array<string, array<string, mixed>> $incidents "client/id" => incident (IncidentReporter)
     * @param array{ok: bool, last_run_at: int|null} $heartbeat
     * @param array<string, mixed> $host LocalHostMetrics::read()
     *
     * @return array<string, mixed>
     */
    public static function build(array $states, array $incidents, array $heartbeat, bool $paperclipConfigured, array $host, string $version, int $now): array
    {
        $counts = ['services' => 0, 'up' => 0, 'degraded' => 0, 'down' => 0, 'unknown' => 0];
        $open = [];
        foreach ($states as $client => $byId) {
            foreach ($byId as $id => $s) {
                ++$counts['services'];
                $status = $s['status'] ?? StateStore::UNKNOWN;
                if (StateStore::UP === $status) {
                    ++$counts[[] === HealthWarnings::evaluate($s['metrics'] ?? null, null) ? 'up' : 'degraded'];
                } elseif (StateStore::DOWN === $status) {
                    ++$counts['down'];
                    $incident = $incidents[$client . '/' . $id] ?? null;
                    // A service down without an incident is the gap the redundancy hook looks for.
                    $open[] = self::incident(is_array($incident) ? $incident : ['opened_at' => $s['since'] ?? null], $paperclipConfigured);
                } else {
                    ++$counts['unknown'];
                }
            }
        }
        usort($open, static fn (array $a, array $b) => [$a['opened_at'] ?? ''] <=> [$b['opened_at'] ?? '']);

        $warnings = [];
        $runStale = !$heartbeat['ok'];
        if ($runStale) {
            $warnings[] = ['code' => 'run_stale', 'level' => self::CRITICAL, 'message' => null === $heartbeat['last_run_at'] ? 'O monitor ainda não completou nenhuma rodada.' : 'O monitor não completa uma rodada há mais tempo que o limite.'];
        }
        if (!$paperclipConfigured) {
            $warnings[] = ['code' => 'paperclip_not_configured', 'level' => self::WARNING, 'message' => 'Integração com o Paperclip não configurada: incidentes não viram tarefa.'];
        }
        foreach ($open as $i) {
            if ('notified' !== $i['notification_status']) {
                $warnings[] = ['code' => 'incident_not_notified', 'level' => 'failed' === $i['notification_status'] ? self::CRITICAL : self::WARNING, 'message' => 'Serviço fora do ar sem tarefa aberta no Paperclip.'];
            }
        }
        if ($counts['down'] > 0) {
            $warnings[] = ['code' => 'service_down', 'level' => self::CRITICAL, 'message' => sprintf('%d serviço(s) fora do ar.', $counts['down'])];
        }
        if ($counts['degraded'] > 0) {
            $warnings[] = ['code' => 'service_degraded', 'level' => self::WARNING, 'message' => sprintf('%d serviço(s) com alerta de saúde.', $counts['degraded'])];
        }
        foreach (HealthWarnings::evaluate($host, null) as $w) {
            $warnings[] = ['code' => 'host_' . $w['metric'], 'level' => $w['level'], 'message' => sprintf('Host do monitor: %s em %s%s.', mb_strtolower($w['label']), round($w['value'], 1), $w['unit'])];
        }

        $levels = array_column($warnings, 'level');
        $status = match (true) {
            null === $heartbeat['last_run_at'] => self::UNKNOWN,
            in_array(self::CRITICAL, $levels, true) => self::CRITICAL,
            in_array(self::WARNING, $levels, true) => self::WARNING,
            default => self::OK,
        };

        return [
            'generated_at' => self::time($now),
            'status' => $status,
            'monitor' => [
                'installed' => true,
                'version' => $version,
                'paperclip_configured' => $paperclipConfigured,
                'last_run_at' => self::time($heartbeat['last_run_at']),
                'run_stale' => $runStale,
            ],
            'counts' => $counts + ['incidents_open' => count($open)],
            'incidents_open' => $open,
            'host' => [
                'disk_used_percent' => $host['disk']['used_percent'] ?? null,
                'disk_free_bytes' => $host['disk']['free_bytes'] ?? null,
                'memory_used_percent' => $host['memory']['system_used_percent'] ?? null,
                'load_1m' => $host['cpu']['load_1m'] ?? null,
                'load_percent' => $host['cpu']['load_percent'] ?? null,
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * notified: a Paperclip task exists; failed: tried and refused; pending: not tried yet;
     * not_configured: Paperclip is not configured, so nothing is tracked.
     *
     * @param array<string, mixed> $i
     */
    public static function notificationStatus(array $i, bool $paperclipConfigured): string
    {
        return match (true) {
            !empty($i['issue_id']) => 'notified',
            !$paperclipConfigured => 'not_configured',
            (int) ($i['attempts'] ?? 0) > 0 => 'failed',
            default => 'pending',
        };
    }

    /** Short, stable category of a raw Paperclip error (which may carry a URL or a token): never the message itself. */
    public static function errorCategory(mixed $error): ?string
    {
        if (!is_string($error) || '' === trim($error)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/time[d ]?\s?out/i', $error) => 'timeout',
            (bool) preg_match('/\b(401|403)\b|unauthori[sz]ed|forbidden/i', $error) => 'auth',
            (bool) preg_match('/\b5\d\d\b/', $error) => 'http_5xx',
            (bool) preg_match('/\b4\d\d\b/', $error) => 'http_4xx',
            (bool) preg_match('/resolve|connect|curl|network|ssl/i', $error) => 'network',
            default => 'other',
        };
    }

    /** @param array<string, mixed> $i */
    private static function incident(array $i, bool $paperclipConfigured): array
    {
        $status = self::notificationStatus($i, $paperclipConfigured);
        $identifier = $i['issue_identifier'] ?? null;

        return [
            'opened_at' => self::time($i['opened_at'] ?? null),
            'notified_at' => self::time($i['notified_at'] ?? null),
            'notification_status' => $status,
            'notification_attempts' => (int) ($i['attempts'] ?? 0),
            'notification_error' => 'notified' === $status ? null : self::errorCategory($i['last_error'] ?? null),
            // Only the "CON-123" shape: the identifier lets the hook find the task, anything else is dropped.
            'paperclip_identifier' => is_string($identifier) && preg_match('/^[A-Z][A-Z0-9]{1,9}-\d{1,7}$/', $identifier) ? $identifier : null,
        ];
    }

    /** ISO-8601 in UTC, so a consumer can show "updated X min ago" without timezone guessing. */
    private static function time(mixed $ts): ?string
    {
        return is_int($ts) || is_float($ts) ? gmdate('Y-m-d\TH:i:s\Z', (int) $ts) : null;
    }
}
