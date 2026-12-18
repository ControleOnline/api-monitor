<?php

namespace App\Monitor;

/**
 * Lightweight validation of the healthcheck contract (healthcheck-sdk schema/health.schema.json, 1.0 and 1.1):
 * required status/version/timestamp and well-typed optional metric blocks. Contract 1.1 adds the host and logs
 * blocks, collected_at / collected_age_seconds and null for a value that is not available; they are kept too,
 * so the service detail shows the server (disk, I/O, memory, load, logs) and its warnings (HealthWarnings).
 */
final class ContractValidator
{
    private const STATUSES = ['ok', 'degraded', 'down'];
    private const METRIC_BLOCKS = ['memory', 'cpu', 'disk', 'host'];

    /** @return array{valid: bool, status: ?string, metrics: ?array<string, mixed>} */
    public function validate(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)
            || !in_array($data['status'] ?? null, self::STATUSES, true)
            || !is_string($data['version'] ?? null) || '' === $data['version']
            || !is_string($data['timestamp'] ?? null) || false === strtotime($data['timestamp'])) {
            return ['valid' => false, 'status' => null, 'metrics' => null];
        }

        $metrics = [];
        foreach (self::METRIC_BLOCKS as $block) {
            if (!isset($data[$block])) {
                continue;
            }
            if (!is_array($data[$block])) {
                return ['valid' => false, 'status' => $data['status'], 'metrics' => null];
            }
            foreach ($data[$block] as $key => $value) {
                if (is_string($key) && (is_int($value) || is_float($value) || null === $value || ('host' === $block && is_string($value) && strlen($value) <= 80))) {
                    $metrics[$block][$key] = $value;
                }
            }
        }
        if (isset($data['logs']) && is_array($data['logs'])) {
            $metrics['logs'] = self::logs($data['logs']);
        }
        foreach (['collected_age_seconds' => 'is_numeric', 'collected_at' => 'is_string', 'contract' => 'is_string'] as $key => $check) {
            if (isset($data[$key]) && $check($data[$key]) && strlen((string) $data[$key]) <= 40) {
                $metrics[$key] = is_string($data[$key]) && 'is_numeric' === $check ? (float) $data[$key] : $data[$key];
            }
        }
        if (null !== ($errors = self::errors500($data['errors_500'] ?? null))) {
            $metrics['errors_500'] = $errors;
        }
        if (isset($data['checks']) && is_array($data['checks'])) {
            foreach ($data['checks'] as $name => $check) {
                if (is_string($name) && in_array($check['status'] ?? null, self::STATUSES, true)) {
                    $metrics['checks'][$name] = $check['status'];
                }
            }
        }

        return ['valid' => true, 'status' => $data['status'], 'metrics' => $metrics ?: null];
    }

    /**
     * Optional errors_500 block (sdk 1.2): count and the newest times (UTC ISO 8601, newest first, up to 20).
     * Anything that is not a well-formed time is dropped; no error details are kept.
     *
     * @return array{count: int, last: list<string>}|null
     */
    private static function errors500(mixed $block): ?array
    {
        if (!is_array($block) || !is_int($block['count'] ?? null) || $block['count'] < 0) {
            return null;
        }
        $last = [];
        foreach (is_array($block['last'] ?? null) ? $block['last'] : [] as $time) {
            if (is_string($time) && strlen($time) <= 40 && false !== strtotime($time)) {
                $last[] = $time;
            }
            if (count($last) >= 20) {
                break;
            }
        }

        return ['count' => $block['count'], 'last' => $last];
    }

    /**
     * Logs block of contract 1.1: totals and, per item (up to 20), bytes / files / largest file / truncated.
     *
     * @param array<mixed> $logs
     *
     * @return array<string, mixed>
     */
    private static function logs(array $logs): array
    {
        $out = [];
        if (array_key_exists('total_bytes', $logs) && (is_int($logs['total_bytes']) || null === $logs['total_bytes'])) {
            $out['total_bytes'] = $logs['total_bytes'];
        }
        foreach (array_slice(is_array($logs['items'] ?? null) ? $logs['items'] : [], 0, 20, true) as $name => $item) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $name) || !is_array($item)) {
                continue;
            }
            foreach (['bytes', 'files', 'largest_file_bytes'] as $key) {
                if (array_key_exists($key, $item) && (is_int($item[$key]) || null === $item[$key])) {
                    $out['items'][$name][$key] = $item[$key];
                }
            }
            $out['items'][$name]['truncated'] = true === ($item['truncated'] ?? false);
        }

        return $out;
    }
}
