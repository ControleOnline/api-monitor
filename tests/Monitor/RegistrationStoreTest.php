<?php

namespace App\Tests\Monitor;

use App\Monitor\RegistrationStore;
use App\Monitor\Storage\JsonFileStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class RegistrationStoreTest extends TestCase
{
    private string $dir;
    private RegistrationStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/reg-' . bin2hex(random_bytes(4));
        $this->store = new RegistrationStore(new JsonFileStore($this->dir));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function p(string $url, string $name = 'API', array $extra = []): array
    {
        return ['url' => $url, 'name' => $name] + $extra;
    }

    public function testRepeatedRegistrationNeverDuplicates(): void
    {
        $a = $this->store->register('acme', $this->p('https://a.example.com/health', 'API', ['version' => '1']));
        $b = $this->store->register('acme', $this->p('HTTPS://A.example.com:443/health/#x', 'API', ['version' => '2']));
        $this->assertTrue($a['created']);
        $this->assertFalse($b['created']);
        $this->assertSame($a['id'], $b['id']);
        $all = $this->store->forClient('acme');
        $this->assertCount(1, $all);
        $this->assertSame('2', $all[$a['id']]['version']);
    }

    public function testMigrationUpdatesOldRecord(): void
    {
        $a = $this->store->register('acme', $this->p('https://old.example.com/health', 'API', ['environment' => 'production']));
        $registeredAt = $this->store->forClient('acme')[$a['id']]['registered_at'];
        $b = $this->store->register('acme', $this->p('https://new.example.com/health', 'api', ['environment' => 'production']));
        $this->assertTrue($b['migrated']);
        $all = $this->store->forClient('acme');
        $this->assertCount(1, $all);
        $this->assertSame('https://new.example.com/health', $all[$b['id']]['url']);
        $this->assertSame($registeredAt, $all[$b['id']]['registered_at']);
    }

    public function testDifferentEnvironmentOrNameIsAnotherService(): void
    {
        $this->store->register('acme', $this->p('https://a.example.com/health', 'API', ['environment' => 'production']));
        $this->store->register('acme', $this->p('https://b.example.com/health', 'API', ['environment' => 'staging']));
        $this->store->register('acme', $this->p('https://c.example.com/health', 'Web', ['environment' => 'production']));
        $this->assertCount(3, $this->store->forClient('acme'));
    }

    public function testLegacyRecordIdIsKept(): void
    {
        (new JsonFileStore($this->dir))->write('registrations', 'acme', ['sdk-old' => ['id' => 'sdk-old', 'url' => 'https://a.example.com/health', 'name' => 'API', 'registered_at' => '2026-01-01T00:00:00+00:00']]);
        $r = $this->store->register('acme', $this->p('https://a.example.com/health/'));
        $this->assertSame('sdk-old', $r['id']);
        $this->assertFalse($r['created']);
        $this->assertCount(1, $this->store->forClient('acme'));
    }
}
