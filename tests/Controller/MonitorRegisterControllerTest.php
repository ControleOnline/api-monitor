<?php

namespace App\Tests\Controller;

use App\Controller\MonitorRegisterController;
use App\Entity\Company;
use App\Monitor\RegistrationStore;
use App\Monitor\Storage\JsonFileStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class MonitorRegisterControllerTest extends TestCase
{
    private string $dir;
    private MonitorRegisterController $controller;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/regc-' . bin2hex(random_bytes(4));
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturnCallback(
            static fn (string $sql, array $params) => Company::hashToken('good-token') === $params['hash'] ? 'acme' : false,
        );
        $this->controller = new MonitorRegisterController($db, new RegistrationStore(new JsonFileStore($this->dir)));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function call(?string $token, array $payload): array
    {
        $req = Request::create('/monitor/register', 'POST', content: json_encode($payload));
        if (null !== $token) {
            $req->headers->set('Authorization', 'Bearer ' . $token);
        }
        $res = ($this->controller)($req);

        return [$res->getStatusCode(), json_decode((string) $res->getContent(), true)];
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['url' => 'https://app.example.com/health', 'name' => 'App', 'client' => 'acme', 'version' => '1.0.0', 'sdk' => ['name' => 'controleonline/healthcheck-sdk', 'version' => '1.2.0']];
    }

    public function testInvalidOrMissingTokenIs401(): void
    {
        $this->assertSame(401, $this->call('bad', $this->payload())[0]);
        $this->assertSame(401, $this->call(null, $this->payload())[0]);
    }

    public function testCreatesThenUpdatesWithoutDuplicating(): void
    {
        [$s1, $b1] = $this->call('good-token', $this->payload());
        [$s2, $b2] = $this->call('good-token', $this->payload(['version' => '1.1.0']));
        $this->assertSame(201, $s1);
        $this->assertSame(200, $s2);
        $this->assertSame($b1['id'], $b2['id']);
    }

    public function testMigrationAnswersMigrated(): void
    {
        $this->call('good-token', $this->payload());
        [$s, $b] = $this->call('good-token', $this->payload(['url' => 'https://new.example.com/health']));
        $this->assertSame(200, $s);
        $this->assertSame('migrated', $b['status']);
    }

    public function testTokenOfAnotherClientIs403AndBadPayloadIs422(): void
    {
        $this->assertSame(403, $this->call('good-token', $this->payload(['client' => 'other']))[0]);
        $this->assertSame(422, $this->call('good-token', ['url' => 'x'])[0])
        ;
    }
}
