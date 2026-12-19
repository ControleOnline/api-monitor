<?php

namespace App\Tests\Monitor;

use App\Monitor\RedundancyStatus;
use PHPUnit\Framework\TestCase;

/** GET /monitor/status/public (api-monitor#12): redundancy snapshot, anonymous and sanitized. */
final class RedundancyStatusTest extends TestCase
{
    private const NOW = 1797000000;
    private const SECRETS = ['10.0.0.7', 'db.internal.example', 'token=abc123', 'abc123', 'SQLSTATE', 'tenant_db_prod', 'Bearer', 'acme-corp', 'Site', 'API', '/var/log/app.log', 'uuid-1', 'https://'];
    private const ALIVE = ['ok' => true, 'last_run_at' => self::NOW - 60];
    private const HOST = ['disk' => ['used_percent' => 40.0, 'free_bytes' => 10], 'memory' => ['system_used_percent' => 30.0], 'cpu' => ['load_1m' => 0.5, 'load_percent' => 25.0]];

    private function states(): array
    {
        $url = 'https://db.internal.example/health?token=abc123';
        $dirty = ['last_result' => ['error' => 'SQLSTATE 10.0.0.7 Bearer abc123'], 'history' => [['error' => '10.0.0.7']]];

        return ['acme-corp' => [
            'api' => $dirty + ['status' => 'up', 'last_check_at' => self::NOW, 'target' => ['name' => 'API', 'url' => $url, 'database' => 'tenant_db_prod']],
            'web' => $dirty + ['status' => 'down', 'since' => self::NOW - 600, 'target' => ['name' => 'Site', 'url' => $url]],
            'db' => $dirty + ['status' => 'down', 'since' => self::NOW - 300, 'target' => ['name' => 'Banco']],
            'hot' => ['status' => 'up', 'target' => ['name' => 'Hot'], 'metrics' => ['disk' => ['used_percent' => 97]]],
            'new' => ['target' => ['name' => 'Novo']],
        ]];
    }

    private function incidents(): array
    {
        return [
            'acme-corp/web' => ['opened_at' => self::NOW - 600, 'issue_id' => 'uuid-1', 'issue_identifier' => 'CON-1144', 'notified_at' => self::NOW - 590, 'attempts' => 0, 'last_error' => null],
            'acme-corp/db' => ['opened_at' => self::NOW - 300, 'issue_id' => null, 'issue_identifier' => null, 'attempts' => 3, 'last_error' => 'cURL error 28: Operation timed out https://ia.example/api?key=abc123'],
        ];
    }

    public function testFormatCountsAndNotificationSignal(): void
    {
        $doc = RedundancyStatus::build($this->states(), $this->incidents(), self::ALIVE, true, self::HOST, '0.2.11', self::NOW);

        self::assertSame(['generated_at', 'status', 'monitor', 'counts', 'incidents_open', 'host', 'warnings'], array_keys($doc));
        self::assertSame('critical', $doc['status']);
        self::assertSame(['installed' => true, 'version' => '0.2.11', 'paperclip_configured' => true, 'last_run_at' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 60), 'run_stale' => false], $doc['monitor']);
        self::assertSame(['services' => 5, 'up' => 1, 'degraded' => 1, 'down' => 2, 'unknown' => 1, 'incidents_open' => 2], $doc['counts']);

        [$web, $db] = $doc['incidents_open'];
        self::assertSame('notified', $web['notification_status']);
        self::assertSame('CON-1144', $web['paperclip_identifier']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW - 590), $web['notified_at']);
        self::assertSame('failed', $db['notification_status'], 'down without task: the redundancy signal');
        self::assertSame(3, $db['notification_attempts']);
        self::assertSame('timeout', $db['notification_error']);
        self::assertContains('incident_not_notified', array_column($doc['warnings'], 'code'));
    }

    public function testNoSensitiveFieldLeaks(): void
    {
        $json = json_encode(RedundancyStatus::build($this->states(), $this->incidents(), self::ALIVE, true, self::HOST, 'v', self::NOW), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $json, "leaked: $secret");
        }
    }

    public function testPaperclipNotConfiguredAndDownWithoutIncident(): void
    {
        $doc = RedundancyStatus::build($this->states(), [], self::ALIVE, false, self::HOST, 'v', self::NOW);

        self::assertFalse($doc['monitor']['paperclip_configured']);
        self::assertSame(['not_configured', 'not_configured'], array_column($doc['incidents_open'], 'notification_status'));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW - 600), $doc['incidents_open'][0]['opened_at'], 'opened_at from the state when there is no incident');
        self::assertContains('paperclip_not_configured', array_column($doc['warnings'], 'code'));
        self::assertSame('pending', RedundancyStatus::notificationStatus(['attempts' => 0], true));
    }

    public function testStaleRunHostWarningsAndUnknown(): void
    {
        $host = ['disk' => ['used_percent' => 88.0, 'free_bytes' => 5], 'memory' => [], 'cpu' => []];
        $doc = RedundancyStatus::build([], [], ['ok' => false, 'last_run_at' => self::NOW - 3600], true, $host, 'v', self::NOW);
        self::assertTrue($doc['monitor']['run_stale']);
        self::assertSame('critical', $doc['status']);
        self::assertSame(['run_stale', 'host_disk_used_percent'], array_column($doc['warnings'], 'code'));
        self::assertSame(88.0, $doc['host']['disk_used_percent']);

        $ok = RedundancyStatus::build([], [], self::ALIVE, true, self::HOST, 'v', self::NOW);
        self::assertSame('ok', $ok['status']);
        self::assertSame([], $ok['warnings']);

        self::assertSame('unknown', RedundancyStatus::build([], [], ['ok' => false, 'last_run_at' => null], true, self::HOST, 'v', self::NOW)['status']);
    }

    public function testErrorCategoriesAndIdentifierShape(): void
    {
        self::assertSame('auth', RedundancyStatus::errorCategory('HTTP 401 Unauthorized'));
        self::assertSame('http_5xx', RedundancyStatus::errorCategory('Paperclip respondeu 502'));
        self::assertSame('http_4xx', RedundancyStatus::errorCategory('Paperclip respondeu 422'));
        self::assertSame('network', RedundancyStatus::errorCategory('Could not resolve host'));
        self::assertSame('other', RedundancyStatus::errorCategory('boom'));
        self::assertNull(RedundancyStatus::errorCategory(null));

        $doc = RedundancyStatus::build(['c' => ['x' => ['status' => 'down']]], ['c/x' => ['issue_id' => 'u', 'issue_identifier' => 'https://evil/abc123']], self::ALIVE, true, self::HOST, 'v', self::NOW);
        self::assertNull($doc['incidents_open'][0]['paperclip_identifier']);
    }
}
