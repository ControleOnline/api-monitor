<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * api-monitor#7: monitor access comes from the people model of the CO. Each monitored company points to a
 * company (people): the first one to the main company of this api (people_domain of APP_DOMAIN), the others to
 * a company linked to it as client. The roles of monitor_users become people_link: super_admin = owner and
 * system = employee of the main company; company_admin = owner and user = employee of the monitored company.
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'monitor_companies.people_id; monitor_users roles become people_link.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_companies ADD people_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE monitor_companies ADD CONSTRAINT FK_MONITOR_COMPANIES_PEOPLE FOREIGN KEY (people_id) REFERENCES people (id)');
        $this->addSql('CREATE INDEX IDX_MONITOR_COMPANIES_PEOPLE ON monitor_companies (people_id)');
    }

    public function postUp(Schema $schema): void
    {
        $domain = (string) ($_ENV['APP_DOMAIN'] ?? $_SERVER['APP_DOMAIN'] ?? getenv('APP_DOMAIN'));
        $main = $this->connection->fetchOne('SELECT people_id FROM people_domain WHERE domain = :d LIMIT 1', ['d' => $domain]);
        if (false === $main) {
            $this->write('Sem empresa principal para APP_DOMAIN; empresas e acessos não migrados.');

            return;
        }
        $main = (int) $main;
        $language = (int) $this->connection->fetchOne('SELECT id FROM `language` ORDER BY id LIMIT 1');
        $mainUsed = false !== $this->connection->fetchOne('SELECT id FROM monitor_companies WHERE people_id = :p', ['p' => $main]);

        foreach ($this->connection->fetchAllAssociative('SELECT id, name FROM monitor_companies WHERE people_id IS NULL ORDER BY id') as $company) {
            if (!$mainUsed) {
                $people = $main;
                $mainUsed = true;
                // The main company was created with the domain as its name; it is the monitored company now.
                $this->connection->executeStatement('UPDATE people SET name = :n, alias = :a WHERE id = :id AND name = :d', ['n' => $company['name'], 'a' => mb_substr((string) $company['name'], 0, 64), 'id' => $main, 'd' => $domain]);
            } else {
                $this->connection->insert('people', [
                    'name' => mb_substr((string) $company['name'], 0, 255),
                    'alias' => mb_substr((string) $company['name'], 0, 64),
                    'enable' => 1,
                    'people_type' => 'J',
                    'language_id' => $language,
                    'other_informations' => json_encode(['source' => 'c3po']),
                ]);
                $people = (int) $this->connection->lastInsertId();
                $this->link($main, $people, 'client');
            }
            $this->connection->update('monitor_companies', ['people_id' => $people], ['id' => $company['id']]);
        }

        if (false === $this->connection->fetchOne("SHOW TABLES LIKE 'monitor_users'")) {
            return;
        }
        $sql = 'SELECT mu.role, mu.active, us.people_id, mc.people_id AS company_people FROM monitor_users mu JOIN users us ON us.id = mu.user_id LEFT JOIN monitor_companies mc ON mc.id = mu.company_id';
        foreach ($this->connection->fetchAllAssociative($sql) as $row) {
            if (!$row['active'] || !$row['people_id']) {
                continue;
            }
            [$company, $type] = match ($row['role']) {
                'super_admin' => [$main, 'owner'],
                'system' => [$main, 'employee'],
                'company_admin' => [$row['company_people'], 'owner'],
                default => [$row['company_people'], 'employee'],
            };
            if ($company) {
                $this->link((int) $company, (int) $row['people_id'], $type);
            }
        }
    }

    private function link(int $company, int $people, string $type): void
    {
        if (false === $this->connection->fetchOne('SELECT id FROM people_link WHERE company_id = :c AND people_id = :p AND link_type = :t', ['c' => $company, 'p' => $people, 't' => $type])) {
            $this->connection->insert('people_link', ['company_id' => $company, 'people_id' => $people, 'link_type' => $type, 'enable' => 1]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_companies DROP FOREIGN KEY FK_MONITOR_COMPANIES_PEOPLE');
        $this->addSql('DROP INDEX IDX_MONITOR_COMPANIES_PEOPLE ON monitor_companies');
        $this->addSql('ALTER TABLE monitor_companies DROP people_id');
    }
}
