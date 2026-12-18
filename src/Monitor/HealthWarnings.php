<?php

namespace App\Monitor;

/**
 * Warnings about the server behind a service, from the /health 1.1 metrics kept by the last check: disk, memory,
 * load, I/O wait, log sizes and stale data (collected_age_seconds). Limits come from the company's alert policy
 * (monitor_alert_policies.health_thresholds); a limit left out uses the default below, the limits suggested by
 * the healthcheck-sdk contract. Null in a limit turns that warning off.
 */
final class HealthWarnings
{
    /** metric => [label, warning, critical, unit] */
    public const DEFAULTS = [
        'disk_used_percent' => ['Disco usado', 85, 95, '%'],
        'memory_used_percent' => ['Memória usada', 90, 97, '%'],
        'swap_used_percent' => ['Swap usado', 50, 80, '%'],
        'cpu_load_percent' => ['Carga da CPU', 100, 200, '%'],
        'cpu_iowait_percent' => ['Espera de I/O', 20, 50, '%'],
        'collected_age_seconds' => ['Idade dos dados', 300, 900, 's'],
        'log_bytes' => ['Tamanho de um log', null, null, 'bytes'],
    ];

    /**
     * Effective limits: defaults merged with the company's overrides.
     *
     * @param array<string, mixed>|null $overrides metric => {warning, critical}
     *
     * @return array<string, array{label: string, warning: int|float|null, critical: int|float|null, unit: string}>
     */
    public static function limits(?array $overrides): array
    {
        $limits = [];
        foreach (self::DEFAULTS as $metric => [$label, $warning, $critical, $unit]) {
            $o = is_array($overrides[$metric] ?? null) ? $overrides[$metric] : [];
            $limits[$metric] = [
                'label' => $label,
                'warning' => array_key_exists('warning', $o) ? self::number($o['warning']) : $warning,
                'critical' => array_key_exists('critical', $o) ? self::number($o['critical']) : $critical,
                'unit' => $unit,
            ];
        }

        return $limits;
    }

    /**
     * Validates limits sent by the admin; returns the clean array or throws with a message in Portuguese.
     *
     * @param array<mixed> $input
     *
     * @return array<string, array{warning: int|float|null, critical: int|float|null}>
     */
    public static function sanitize(array $input): array
    {
        $clean = [];
        foreach ($input as $metric => $limit) {
            if (!isset(self::DEFAULTS[$metric]) || !is_array($limit)) {
                throw new \InvalidArgumentException(sprintf('Limite desconhecido: %s.', is_string($metric) ? $metric : '?'));
            }
            $warning = self::number($limit['warning'] ?? null);
            $critical = self::number($limit['critical'] ?? null);
            if ((null !== $warning && $warning < 0) || (null !== $critical && $critical < 0)) {
                throw new \InvalidArgumentException(sprintf('%s: os limites não podem ser negativos.', self::DEFAULTS[$metric][0]));
            }
            if (null !== $warning && null !== $critical && $critical < $warning) {
                throw new \InvalidArgumentException(sprintf('%s: o limite crítico deve ser maior ou igual ao de atenção.', self::DEFAULTS[$metric][0]));
            }
            $clean[$metric] = ['warning' => $warning, 'critical' => $critical];
        }

        return $clean;
    }

    /**
     * @param array<string, mixed>|null $metrics   metrics of the last check (ContractValidator)
     * @param array<string, mixed>|null $overrides company limits
     *
     * @return list<array{metric: string, level: string, label: string, value: int|float, limit: int|float, unit: string, item?: string}>
     */
    public static function evaluate(?array $metrics, ?array $overrides): array
    {
        if (!$metrics) {
            return [];
        }
        $limits = self::limits($overrides);
        $values = [
            'disk_used_percent' => $metrics['disk']['used_percent'] ?? null,
            'memory_used_percent' => $metrics['memory']['system_used_percent'] ?? null,
            'swap_used_percent' => self::swapPercent($metrics['memory'] ?? []),
            'cpu_load_percent' => $metrics['cpu']['load_percent'] ?? null,
            'cpu_iowait_percent' => $metrics['cpu']['iowait_percent'] ?? null,
            'collected_age_seconds' => $metrics['collected_age_seconds'] ?? null,
        ];
        $warnings = [];
        foreach ($values as $metric => $value) {
            if (null !== ($w = self::check($metric, $value, $limits[$metric]))) {
                $warnings[] = $w;
            }
        }
        foreach ($metrics['logs']['items'] ?? [] as $name => $item) {
            if (null !== ($w = self::check('log_bytes', $item['bytes'] ?? null, $limits['log_bytes']))) {
                $warnings[] = $w + ['item' => (string) $name];
            }
        }

        return $warnings;
    }

    /** Swap in use as a percentage; null when the host reports no swap (or none configured). */
    private static function swapPercent(mixed $memory): int|float|null
    {
        $total = $memory['swap_total_bytes'] ?? null;
        $used = $memory['swap_used_bytes'] ?? null;
        if (!is_numeric($total) || !is_numeric($used) || $total <= 0) {
            return null;
        }

        return round($used / $total * 100, 1);
    }

    /** @param array{label: string, warning: int|float|null, critical: int|float|null, unit: string} $limit */
    private static function check(string $metric, mixed $value, array $limit): ?array
    {
        if (!is_int($value) && !is_float($value)) {
            return null; // not reported (null in contract 1.1)
        }
        foreach (['critical', 'warning'] as $level) {
            if (null !== $limit[$level] && $value >= $limit[$level]) {
                return ['metric' => $metric, 'level' => $level, 'label' => $limit['label'], 'value' => $value, 'limit' => $limit[$level], 'unit' => $limit['unit']];
            }
        }

        return null;
    }

    private static function number(mixed $value): int|float|null
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Os limites devem ser números.');
        }

        return $value + 0;
    }
}
