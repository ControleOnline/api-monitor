<?php

namespace App\Tests\Monitor;

use App\Monitor\ServiceVisibilityStore;
use App\Monitor\StateStore;
use App\Monitor\StatusPage;
use App\Monitor\Storage\JsonFileStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class StatusPageTest extends TestCase
{
    private const NOW = 1797000000;

    private string $dir;
    private JsonFileStore $files;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/status-page-' . bin2hex(random_bytes(4));
        $this->files = new JsonFileStore($this->dir);
        $this->files->write('state', 'acme', [
            'api' => ['status' => 'down', 'last_check_at' => self::NOW, 'target' => ['name' => 'API', 'url' => 'https://10.0.0.7/x'],
                'last_result' => ['error' => 'SQLSTATE 10.0.0.7'], 'days' => ['2026-12-01' => [3, 4]],
                'outages' => [['from' => self::NOW - 120, 'to' => null]]],
            'secret' => ['status' => 'up', 'target' => ['name' => 'Internal thing']],
        ]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function page(array $public): StatusPage
    {
        $visibility = $this->createStub(ServiceVisibilityStore::class);
        $visibility->method('all')->willReturn($public);

        return new StatusPage(new StateStore($this->files), $visibility, $this->files);
    }

    public function testNothingIsPublicByDefault(): void
    {
        $doc = $this->page([])->get(self::NOW);

        self::assertSame([], $doc['services']);
        self::assertSame([], $doc['incidents']);
        self::assertSame('desconhecido', $doc['status']);
    }

    public function testOnlyPublicServicesWithoutInternalData(): void
    {
        $doc = $this->page(['acme' => ['api']])->get(self::NOW);

        self::assertSame(['API'], array_column($doc['services'], 'name'));
        self::assertSame(75.0, $doc['services'][0]['uptime_percent']);
        self::assertSame('fora', $doc['status']);
        self::assertSame(120, $doc['incidents'][0]['duration_seconds']);
        foreach (['10.0.0.7', 'SQLSTATE', 'acme', 'Internal thing'] as $secret) {
            self::assertStringNotContainsString($secret, json_encode($doc));
        }
    }

    public function testDocumentIsCached(): void
    {
        $this->page(['acme' => ['api']])->get(self::NOW);

        self::assertCount(1, $this->page([])->get(self::NOW + 30)['services']);
        self::assertCount(0, $this->page([])->get(self::NOW + 61)['services']);
    }
}
