<?php

namespace App\Tests\Paperclip;

use App\Paperclip\RecoveryReport;
use PHPUnit\Framework\TestCase;

/** Post-recovery report of an incident (agents-brain-community#394). */
final class RecoveryReportTest extends TestCase
{
    public function testObserveCountsOnlyChecksInsideTheOutageAndNeverTwice(): void
    {
        $incident = ['client' => 'acme', 'id' => 'site', 'opened_at' => 1000, 'recovered_at' => null];
        $state = ['history' => [ // newest first, like StateStore
            ['at' => 1120, 'ok' => false, 'error' => 'HTTP 502', 'http_status' => 502, 'response_ms' => 340],
            ['at' => 1060, 'ok' => false, 'error' => 'connection timeout', 'response_ms' => 10000],
            ['at' => 1000, 'ok' => false, 'error' => 'connection failed'],
            ['at' => 940, 'ok' => false, 'error' => 'connection failed'], // before the incident: confirm_failures
        ]];

        $incident = RecoveryReport::observe($incident, $state);
        $incident = RecoveryReport::observe($incident, $state); // same history on the next run: not counted again

        $e = $incident['evidence'];
        self::assertSame(3, $e['checks']);
        self::assertSame(3, $e['failed']);
        self::assertSame(1, $e['timeouts']);
        self::assertEquals(['HTTP 502' => 1, 'connection timeout' => 1, 'connection failed' => 1], $e['errors']);
        self::assertSame(['502' => 1], $e['http']);
        self::assertSame(10000, $e['max_ms']);
    }

    public function testObserveKeepsCountingBeyondTheHistoryWindowAndStopsAtRecovery(): void
    {
        $incident = ['client' => 'acme', 'id' => 'site', 'opened_at' => 1000, 'recovered_at' => null];
        $incident = RecoveryReport::observe($incident, ['history' => [['at' => 1060, 'ok' => false, 'error' => 'HTTP 503', 'http_status' => 503]]]);
        $incident['recovered_at'] = 1180;
        // Older entries were rotated out of the history; the recovery check and a later one are in.
        $incident = RecoveryReport::observe($incident, ['history' => [
            ['at' => 1240, 'ok' => true, 'response_ms' => 99999],
            ['at' => 1180, 'ok' => true, 'response_ms' => 80],
            ['at' => 1120, 'ok' => false, 'error' => 'HTTP 503', 'http_status' => 503],
        ]]);

        self::assertSame(3, $incident['evidence']['checks']);
        self::assertSame(2, $incident['evidence']['failed']);
        self::assertSame(['503' => 2], $incident['evidence']['http']);
        self::assertSame(80, $incident['evidence']['max_ms']);
    }

    public function testDistinctErrorsAreCappedUnderOutros(): void
    {
        $history = [];
        for ($i = 0; $i < RecoveryReport::ERROR_KINDS + 3; ++$i) {
            $history[] = ['at' => 2000 - $i, 'ok' => false, 'error' => 'erro ' . $i];
        }
        $incident = RecoveryReport::observe(['client' => 'a', 'id' => 'b', 'opened_at' => 1, 'recovered_at' => null], ['history' => $history]);

        self::assertCount(RecoveryReport::ERROR_KINDS + 1, $incident['evidence']['errors']);
        self::assertSame(3, $incident['evidence']['errors']['outros']);
    }

    public function testRenderHasEveryRequiredSectionWithoutSecrets(): void
    {
        $incident = [
            'client' => 'acme', 'id' => 'site', 'opened_at' => 1_765_630_000, 'recovered_at' => 1_765_630_000 + 3725,
            'unstable' => 3, 'attempts' => 1, 'last_error' => 'Paperclip HTTP 503', 'previous_issue' => 'FTC-1',
            'evidence' => ['checks' => 60, 'failed' => 58, 'timeouts' => 4, 'errors' => ['connection failed' => 54, 'connection timeout' => 4], 'http' => [], 'max_ms' => 10000],
        ];
        $state = ['target' => ['name' => 'Paperclip', 'url' => 'https://user:pass@paperclip.test/health?token=abc']];

        $text = RecoveryReport::render($incident, $state, 'Acme', 'GitHub · issue #7');

        foreach (['normalizou', 'Início da queda:', 'Recuperação:', 'Duração total:** 1 h 2 min', 'America/Sao_Paulo',
            'Checks no período:** 60, dos quais 58 falharam', 'connection failed ×54', 'Timeouts:** 4', 'Maior tempo de resposta:** 10000 ms',
            '3 quedas na janela', 'GitHub · issue #7', 'FTC-1', '1 tentativa(s) falha(s)', 'O que falta:'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
        self::assertStringContainsString('https://paperclip.test/health', $text);
        self::assertStringNotContainsString('pass', $text);
        self::assertStringNotContainsString('token', $text);
    }

    public function testRenderWithoutEvidenceSaysSoInsteadOfInventing(): void
    {
        $text = RecoveryReport::render(['client' => 'acme', 'id' => 'site', 'opened_at' => 100, 'recovered_at' => 130], [], 'Acme', 'Paperclip · issue FTC-1');

        self::assertStringContainsString('Duração total:** 30 s', $text);
        self::assertStringContainsString('nenhum registrado no histórico', $text);
        self::assertStringContainsString('Maior tempo de resposta:** não medido', $text);
        self::assertStringContainsString('Falhas de envio do aviso:** nenhuma', $text);
        self::assertStringContainsString('sem oscilação agrupada', $text);
    }
}
