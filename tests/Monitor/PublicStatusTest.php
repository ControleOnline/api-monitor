<?php

namespace App\Tests\Monitor;

use App\Cache\StaleCache;
use App\Client\ClientCatalog;
use App\Monitor\PublicStatus;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\IncidentReporter;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

final class PublicStatusTest extends TestCase
{
    private const NOW = 1797000000;

    /** Everything an internal state/incident can carry that must never reach the public document. */
    private const SECRETS = ['10.0.0.7', 'db.internal.example', 'token=abc123', 'abc123', 'SQLSTATE', 'tenant_db_prod', 'Bearer', 'CON-1144', 'acme-corp', '/var/log/app.log'];

    private function dirty(array $extra): array
    {
        return $extra + [
            'last_result' => ['error' => 'SQLSTATE connect 10.0.0.7 Bearer abc123', 'http_status' => 500],
            'history' => [['at' => self::NOW, 'error' => '10.0.0.7']],
        ];
    }

    private function states(): array
    {
        $url = 'https://db.internal.example/health?token=abc123';

        return ['acme-corp' => [
            'api' => $this->dirty(['status' => 'up', 'last_check_at' => self::NOW - 30, 'target' => ['name' => 'API', 'url' => $url, 'database' => 'tenant_db_prod']]),
            'web' => $this->dirty(['status' => 'down', 'last_check_at' => self::NOW - 10, 'target' => ['name' => 'Site', 'url' => $url]]),
            'raw' => $this->dirty(['status' => 'up', 'last_check_at' => self::NOW - 5, 'target' => ['name' => 'https://10.0.0.7/health']]),
            'hot' => $this->dirty(['status' => 'up', 'last_check_at' => self::NOW, 'target' => ['name' => 'Banco'], 'metrics' => ['disk' => ['used_percent' => 97]]]),
            'new' => ['target' => ['name' => 'Novo']],
        ]];
    }

    private function incidents(): array
    {
        return ['acme-corp/web' => [
            'client' => 'acme-corp', 'id' => 'web', 'opened_at' => self::NOW - 600, 'issue_id' => 'uuid-1', 'issue_identifier' => 'CON-1144',
            'last_error' => 'SQLSTATE 10.0.0.7 /var/log/app.log', 'attempts' => 2,
        ]];
    }

    public function testFormatAndStates(): void
    {
        $doc = PublicStatus::build($this->states(), $this->incidents(), self::NOW);
        $by = array_column($doc['services'], null, 'name');

        self::assertSame('fora', $doc['status']);
        self::assertSame(['generated_at', 'status', 'services'], array_keys($doc));
        self::assertSame('fora', $by['Site']['status']);
        self::assertSame('ok', $by['API']['status']);
        self::assertSame('degradado', $by['Banco']['status']);
        self::assertSame('desconhecido', $by['Novo']['status']);
        self::assertNull($by['Novo']['last_check_at']);
        self::assertSame(date(DATE_ATOM, self::NOW - 600), $by['Site']['last_incident_at']);
        self::assertNull($by['API']['last_incident_at']);
        self::assertSame('fora', $doc['services'][0]['status'], 'down first');
        foreach ($doc['services'] as $s) {
            self::assertSame(['name', 'status', 'last_check_at', 'last_incident_at'], array_keys($s));
        }
    }

    public function testNoSensitiveFieldLeaks(): void
    {
        $json = json_encode(PublicStatus::build($this->states(), $this->incidents(), self::NOW), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $json, "leaked: $secret");
        }
        self::assertStringContainsString('Serviço', $json, 'URL-like name replaced by a neutral label');
    }

    public function testEmptyIsUnknown(): void
    {
        self::assertSame(['generated_at' => date(DATE_ATOM, self::NOW), 'status' => 'desconhecido', 'services' => []], PublicStatus::build([], [], self::NOW));
    }

    /** Regression (api-monitor#12): the disk cache write used bare constants and threw on the first uncached call. */
    public function testGetWritesAndServesTheDiskCache(): void
    {
        $dir = sys_get_temp_dir() . '/pubstatus-' . bin2hex(random_bytes(4));
        $files = new JsonFileStore($dir);
        $db = $this->createStub(Connection::class);
        $db->method('fetchAllAssociative')->willThrowException(new \RuntimeException('offline'));
        $incidents = $this->createStub(IncidentReporter::class);
        $incidents->method('incidents')->willReturn([]);
        $status = new PublicStatus(new StateStore($files), new ClientCatalog(new StaleCache(new ArrayAdapter(), new NullLogger()), $db), $incidents, $files);

        try {
            $first = $status->get(self::NOW);
            self::assertSame(self::NOW, $files->read('public', 'status')['generated_ts']);
            self::assertSame($first, $status->get(self::NOW + 30), 'served from the cache');
            self::assertSame(date(DATE_ATOM, self::NOW + PublicStatus::CACHE_SECONDS), $status->get(self::NOW + PublicStatus::CACHE_SECONDS)['generated_at'], 'rebuilt after the TTL');
        } finally {
            (new Filesystem())->remove($dir);
        }
    }
}
