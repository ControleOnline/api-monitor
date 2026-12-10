<?php

namespace App\Monitor;

use App\Entity\Company;
use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The company (people) of a monitored company: a new company is created in the people model and linked to the
 * main company as client, so the CO rules (PeopleRoleService) give access to the people linked to it and to
 * the main company's team. Its people are managed with the CO people/employee screens and endpoints.
 */
final class CompanyPeople
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $em,
        private readonly PeopleRoleService $roles,
    ) {
    }

    public function attach(Company $company): void
    {
        if ($company->getPeople() instanceof People) {
            return;
        }
        $main = (int) $this->roles->getMainCompany()->getId();
        $this->connection->insert('people', [
            'name' => mb_substr($company->getName(), 0, 255),
            'alias' => mb_substr($company->getName(), 0, 64),
            'enable' => 1,
            'people_type' => 'J',
            'language_id' => (int) $this->connection->fetchOne('SELECT id FROM `language` ORDER BY id LIMIT 1'),
            'other_informations' => json_encode(['source' => 'c3po']),
        ]);
        $people = (int) $this->connection->lastInsertId();
        $this->connection->insert('people_link', ['company_id' => $main, 'people_id' => $people, 'link_type' => 'client', 'enable' => 1]);
        $company->setPeople($this->em->getReference(People::class, $people));
    }

    /** Keeps the name of the company (people) in step with the monitored company. */
    public function rename(Company $company): void
    {
        $people = $company->getPeople();
        if ($people instanceof People && $people->getId() !== (int) $this->roles->getMainCompany()->getId()) {
            $this->connection->update('people', ['name' => mb_substr($company->getName(), 0, 255), 'alias' => mb_substr($company->getName(), 0, 64)], ['id' => $people->getId()]);
        }
    }
}
