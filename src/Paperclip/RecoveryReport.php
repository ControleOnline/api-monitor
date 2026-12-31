<?php

namespace App\Paperclip;

use App\Alert\SafeText;

/**
 * Post-recovery report of an incident (agents-brain-community#394). While the incident lasts, observe() folds the checks of the
 * service history (already sanitized by the checker) into $incident['evidence'], so a long outage is not limited to
 * the last StateStore::HISTORY_LIMIT checks. When the service is back, render() builds the comment delivered to the
 * SysAdmin task: start, end, duration, timezone, checks, errors/timeouts/HTTP, flaps, escalation and what is left.
 * The incident is only removed from incidents.json after this comment is delivered (IncidentReporter).
 */
final class RecoveryReport
{
    public const TIMEZONE = 'America/Sao_Paulo';
    /** Distinct error texts kept per incident; the rest is counted under "outros". */
    public const ERROR_KINDS = 10;

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state service state (StateStore), history newest first
     * @return array<string, mixed> the incident with its evidence updated
     */
    public static function observe(array $incident, array $state): array
    {
        $from = (int) $incident['opened_at'];
        $to = null === $incident['recovered_at'] ? PHP_INT_MAX : (int) $incident['recovered_at'];
        $e = ($incident['evidence'] ?? []) + ['seen_until' => 0, 'checks' => 0, 'failed' => 0, 'timeouts' => 0, 'errors' => [], 'http' => [], 'max_ms' => null];

        $entries = array_reverse($state['history'] ?? []);
        foreach ($entries as $h) {
            $at = (int) ($h['at'] ?? 0);
            if ($at <= $e['seen_until'] || $at < $from || $at > $to) {
                continue;
            }
            $e['seen_until'] = $at;
            ++$e['checks'];
            if (isset($h['response_ms'])) {
                $e['max_ms'] = max((int) $e['max_ms'], (int) $h['response_ms']);
            }
            if (!empty($h['ok'])) {
                continue;
            }
            ++$e['failed'];
            $error = (string) ($h['error'] ?? '') ?: 'falha sem descrição';
            if (str_contains(strtolower($error), 'timeout') || str_contains(strtolower($error), 'timed out')) {
                ++$e['timeouts'];
            }
            $kind = isset($e['errors'][$error]) || count($e['errors']) < self::ERROR_KINDS ? $error : 'outros';
            $e['errors'][$kind] = ($e['errors'][$kind] ?? 0) + 1;
            if (isset($h['http_status'])) {
                $code = (string) $h['http_status'];
                $e['http'][$code] = ($e['http'][$code] ?? 0) + 1;
            }
        }
        $incident['evidence'] = $e;

        return $incident;
    }

    /**
     * @param array<string, mixed> $incident recovered incident (recovered_at set)
     * @param array<string, mixed> $state
     * @param string $channel where this report is delivered ("Paperclip · issue X" or "GitHub · issue #n")
     */
    public static function render(array $incident, array $state, string $company, string $channel): string
    {
        $from = (int) $incident['opened_at'];
        $to = (int) $incident['recovered_at'];
        $e = $incident['evidence'] ?? [];
        $target = $state['target'] ?? [];

        $lines = [
            'Relatório pós-recuperação do C3PO: o serviço **normalizou**.',
            '',
            '- **Serviço:** ' . ($target['name'] ?? $incident['id']) . ' (' . $company . ')',
            '- **URL:** ' . (SafeText::url((string) ($target['url'] ?? '')) ?: 'não informada'),
            '- **Incidente:** ' . $incident['client'] . '/' . $incident['id'],
            '- **Início da queda:** ' . self::when($from),
            '- **Recuperação:** ' . self::when($to),
            '- **Duração total:** ' . IncidentReporter::duration(max(0, $to - $from)),
            '- **Fuso horário:** ' . self::TIMEZONE . ' (Brasília)',
            sprintf('- **Checks no período:** %d, dos quais %d falharam', (int) ($e['checks'] ?? 0), (int) ($e['failed'] ?? 0)),
            '- **Erros observados:** ' . (self::counted($e['errors'] ?? [], '') ?: 'nenhum registrado no histórico'),
            '- **HTTP observados:** ' . (self::counted($e['http'] ?? [], 'HTTP ') ?: 'nenhum'),
            '- **Timeouts:** ' . (int) ($e['timeouts'] ?? 0),
            '- **Maior tempo de resposta:** ' . (isset($e['max_ms']) ? $e['max_ms'] . ' ms' : 'não medido'),
            '- **Oscilação:** ' . (isset($incident['unstable'])
                ? sprintf('incidente de instabilidade (%d quedas na janela); as quedas seguintes recebem o relatório de oscilação nesta mesma task', (int) $incident['unstable'])
                : 'sem oscilação agrupada neste incidente'),
            '- **Escalada:** ' . $channel . (isset($incident['previous_issue']) ? ' (issue anterior fechada: ' . $incident['previous_issue'] . ')' : ''),
            '- **Falhas de envio do aviso:** ' . ((int) ($incident['attempts'] ?? 0) > 0
                ? $incident['attempts'] . ' tentativa(s) falha(s); último erro: ' . ($incident['last_error'] ?? 'não informado')
                : 'nenhuma'),
            '',
            '**O que falta:** registrar nesta task a causa raiz e a correção aplicada para a queda não repetir. O C3PO só encerra o incidente depois de entregar este relatório.',
        ];

        return implode("\n", $lines);
    }

    /** @param array<string, int> $counts */
    private static function counted(array $counts, string $prefix): string
    {
        arsort($counts);

        return implode('; ', array_map(static fn ($k, $n) => $prefix . $k . ' ×' . $n, array_keys($counts), $counts));
    }

    private static function when(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i:s') . ' (Brasília)';
    }
}
