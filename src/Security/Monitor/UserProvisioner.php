<?php

namespace App\Security\Monitor;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates or finds the api-community login (people + users) of a monitor user. The password hash is the
 * native one ("auto"), so a hash moved from the old C3PO keeps working. The person is linked to the main
 * company of this api (people_domain of APP_DOMAIN): "owner" for super-admins, "employee" for the others, so
 * the api-community grants ROLE_HUMAN (MCP, OAuth) and, to super-admins, ROLE_SUPER.
 */
final class UserProvisioner
{
    public function __construct(
        private readonly Connection $connection,
        #[Autowire(env: 'APP_DOMAIN')]
        private readonly string $domain,
    ) {
    }

    /** Returns users.id; creates people and users when the username does not exist yet. */
    public function ensure(string $email, string $name, string $hash): int
    {
        $existing = $this->connection->fetchOne('SELECT id FROM users WHERE username = :u', ['u' => $email]);
        if (false !== $existing) {
            return (int) $existing;
        }
        $language = $this->connection->fetchOne('SELECT id FROM `language` ORDER BY id LIMIT 1');
        if (false === $language) {
            throw new \RuntimeException('Tabela language vazia: rode as migrações do api-community antes.');
        }
        $this->connection->insert('people', [
            'name' => mb_substr($name, 0, 255),
            'alias' => mb_substr($name, 0, 64),
            'enable' => 1,
            'people_type' => 'F',
            'language_id' => (int) $language,
            'other_informations' => json_encode(['source' => 'c3po']),
        ]);
        $people = (int) $this->connection->lastInsertId();
        $this->connection->insert('users', [
            'username' => $email,
            'hash' => $hash,
            'api_key' => bin2hex(random_bytes(30)),
            'people_id' => $people,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /** Link of the person to the main company; the link type follows the monitor role. */
    public function link(int $userId, string $role): void
    {
        $people = $this->connection->fetchOne('SELECT people_id FROM users WHERE id = :id', ['id' => $userId]);
        $company = $this->connection->fetchOne('SELECT people_id FROM people_domain WHERE domain = :d LIMIT 1', ['d' => $this->domain]);
        if (false === $people || false === $company) {
            return;
        }
        $type = 'super_admin' === $role ? 'owner' : 'employee';
        $this->connection->executeStatement("DELETE FROM people_link WHERE company_id = :c AND people_id = :p AND link_type IN ('owner', 'employee') AND link_type <> :t", ['c' => $company, 'p' => $people, 't' => $type]);
        if (false === $this->connection->fetchOne('SELECT id FROM people_link WHERE company_id = :c AND people_id = :p AND link_type = :t', ['c' => $company, 'p' => $people, 't' => $type])) {
            $this->connection->insert('people_link', ['company_id' => (int) $company, 'people_id' => (int) $people, 'link_type' => $type, 'enable' => 1]);
        }
    }

    public function setPassword(int $userId, string $hash): void
    {
        $this->connection->update('users', ['hash' => $hash], ['id' => $userId]);
    }

    public function setEnabled(int $userId, bool $enabled): void
    {
        $this->connection->executeStatement('UPDATE people p JOIN users u ON u.people_id = p.id SET p.enable = :e WHERE u.id = :id', ['e' => $enabled ? 1 : 0, 'id' => $userId]);
    }
}
