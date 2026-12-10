<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * api-monitor (monitor-service#40): monitor users log in with the api-community user (people + users).
 * monitor_users keeps only the monitor access (role, company) and points to users.id; each existing monitor
 * user gets an api-community login with the same e-mail and the same password hash.
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link monitor_users to the api-community users (login moves to /token).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_users ADD user_id INT DEFAULT NULL, MODIFY password VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX monitor_users_user_unique ON monitor_users (user_id)');
    }

    public function postUp(Schema $schema): void
    {
        $language = $this->connection->fetchOne('SELECT id FROM `language` ORDER BY id LIMIT 1');
        $domain = (string) ($_ENV['APP_DOMAIN'] ?? $_SERVER['APP_DOMAIN'] ?? getenv('APP_DOMAIN'));
        $mainCompany = $this->connection->fetchOne('SELECT people_id FROM people_domain WHERE domain = :d LIMIT 1', ['d' => $domain]);
        foreach ($this->connection->fetchAllAssociative('SELECT id, email, name, password, role FROM monitor_users WHERE user_id IS NULL') as $row) {
            $userId = $this->connection->fetchOne('SELECT id FROM users WHERE username = :u', ['u' => $row['email']]);
            if (false === $userId) {
                $this->connection->insert('people', [
                    'name' => mb_substr((string) $row['name'], 0, 255),
                    'alias' => mb_substr((string) $row['name'], 0, 64),
                    'enable' => 1,
                    'people_type' => 'F',
                    'language_id' => (int) $language,
                    'other_informations' => json_encode(['source' => 'c3po']),
                ]);
                $this->connection->insert('users', [
                    'username' => $row['email'],
                    'hash' => $row['password'],
                    'api_key' => bin2hex(random_bytes(30)),
                    'people_id' => (int) $this->connection->lastInsertId(),
                ]);
                $userId = $this->connection->lastInsertId();
            }
            $this->connection->update('monitor_users', ['user_id' => (int) $userId], ['id' => $row['id']]);
            // Link to the main company: ROLE_HUMAN for MCP/OAuth; super-admins also get ROLE_SUPER (owner).
            $people = $this->connection->fetchOne('SELECT people_id FROM users WHERE id = :id', ['id' => $userId]);
            $type = 'super_admin' === $row['role'] ? 'owner' : 'employee';
            if (false !== $mainCompany && false === $this->connection->fetchOne('SELECT id FROM people_link WHERE company_id = :c AND people_id = :p AND link_type = :t', ['c' => $mainCompany, 'p' => $people, 't' => $type])) {
                $this->connection->insert('people_link', ['company_id' => (int) $mainCompany, 'people_id' => (int) $people, 'link_type' => $type, 'enable' => 1]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX monitor_users_user_unique ON monitor_users');
        $this->addSql('ALTER TABLE monitor_users DROP user_id');
    }
}
