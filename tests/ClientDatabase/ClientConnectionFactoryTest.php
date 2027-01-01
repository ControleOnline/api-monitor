<?php

namespace App\Tests\ClientDatabase;

use App\ClientDatabase\ClientConnectionFactory;
use App\ClientDatabase\ServerReader;
use App\Security\SecretBox;
use PHPUnit\Framework\TestCase;

final class ClientConnectionFactoryTest extends TestCase
{
    private const VARIABLES = [
        'TENANCY_REGISTRY', 'TENANCY_MYSQL_NAME', 'TENANCY_PG_HOST', 'TENANCY_PG_PORT', 'TENANCY_PG_NAME',
        'TENANCY_PG_USER', 'TENANCY_PG_PASSWORD', 'TENANCY_PG_SSLMODE',
    ];

    private array $previous = [];
    private SecretBox $box;

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->previous[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name]);
        }
        $this->box = new SecretBox(SecretBox::generateKey());
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            unset($_ENV[$name]);
            if (null !== $value) {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testWithoutTheFlagTheRegisteredMysqlIsUsed(): void
    {
        self::assertSame([
            'driver' => 'pdo_mysql',
            'host' => 'db.example.com',
            'port' => 3306,
            'dbname' => 'control2_mt',
            'user' => 'reader',
            'password' => 'mysql-secret',
            'charset' => 'utf8mb4',
            'driverOptions' => [\PDO::ATTR_TIMEOUT => 5],
        ], $this->factory()->params($this->db('control2_mt')));
    }

    public function testWithTheFlagOnlyTheCentralRegistryMovesToPostgres(): void
    {
        $_ENV['TENANCY_REGISTRY'] = 'pgsql';
        $_ENV['TENANCY_PG_HOST'] = 'pooler.example.com';
        $_ENV['TENANCY_PG_PORT'] = '6543';
        $_ENV['TENANCY_PG_USER'] = 'postgres.ref';
        $_ENV['TENANCY_PG_PASSWORD'] = 'pg-secret';

        $registry = $this->factory()->params($this->db('control2_mt'));
        self::assertSame(['pdo_pgsql', 'pooler.example.com', 6543, 'postgres', 'postgres.ref', 'pg-secret', 'require'], [
            $registry['driver'], $registry['host'], $registry['port'], $registry['dbname'], $registry['user'], $registry['password'], $registry['sslmode'],
        ]);
        self::assertTrue($registry['driverOptions'][\PDO::ATTR_EMULATE_PREPARES]);

        $other = $this->factory()->params($this->db('other_company'));
        self::assertSame(['pdo_mysql', 'other_company', 'mysql-secret'], [$other['driver'], $other['dbname'], $other['password']]);
    }

    /** Runs in CI against a Postgres service (TENANCY_PG_TEST_PASSWORD). */
    public function testReadsTheServicesFromPostgres(): void
    {
        $password = (string) getenv('TENANCY_PG_TEST_PASSWORD');
        if ('' === $password) {
            self::markTestSkipped('Needs the Postgres service of the CI.');
        }
        $_ENV['TENANCY_REGISTRY'] = 'pgsql';
        $_ENV['TENANCY_PG_HOST'] = '127.0.0.1';
        $_ENV['TENANCY_PG_USER'] = 'postgres';
        $_ENV['TENANCY_PG_PASSWORD'] = $password;
        $_ENV['TENANCY_PG_SSLMODE'] = 'disable';
        $connection = $this->factory()->connect($this->db('control2_mt'));
        // Same column types as api-platform-multi-tenancy/scripts/mysql-to-pgsql/schema.sql.
        $connection->executeStatement('DROP TABLE IF EXISTS tenancies, servers');
        $connection->executeStatement('CREATE TABLE servers (id integer PRIMARY KEY, driver text NOT NULL, health_uri text, monitor_frequency integer NOT NULL DEFAULT 1, monitor_type text)');
        $connection->executeStatement("CREATE TABLE tenancies (id integer PRIMARY KEY, server_id integer, app_host text NOT NULL, installation_status text NOT NULL, monitored boolean NOT NULL DEFAULT true, monitor_frequency integer NOT NULL DEFAULT 1, monitor_type text)");
        $connection->executeStatement("INSERT INTO servers VALUES (3, 'pdo_mysql', NULL, 1, NULL), (4, 'ssh', 'https://infra.example.com/health', 5, 'app')");
        $connection->executeStatement("INSERT INTO tenancies VALUES (1, 3, 'api.example.com', 'installed', true, 2, NULL), (2, 3, 'crm.example.com', 'installed', false, 1, NULL), (3, 3, 'new.example.com', 'pending', true, 1, NULL)");

        $services = (new ServerReader($this->factory()))->read($this->db('control2_mt') + ['only_installed' => true, 'url_template' => 'https://{app_host}/']);

        self::assertSame(['tenancy-1' => true, 'tenancy-2' => false, 'server-4' => true], array_column($services, 'monitored', 'id'));
        self::assertSame(['https://api.example.com/health', 'https://crm.example.com/', 'https://infra.example.com/health'], array_column($services, 'url'));
        self::assertSame([2, 1, 5], array_column($services, 'frequency'));
    }

    private function factory(): ClientConnectionFactory
    {
        return new ClientConnectionFactory($this->box);
    }

    private function db(string $name): array
    {
        return ['host' => 'db.example.com', 'port' => 3306, 'db_name' => $name, 'username' => 'reader', 'password' => $this->box->encrypt('mysql-secret')];
    }
}
