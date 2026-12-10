<?php

namespace App\Security\Monitor;

use App\Entity\Company;
use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who reaches what in the monitor, from the people model of the CO (PeopleRoleService, the same rules as the
 * company selector of the apps). Each monitored company is a company (people) of the main company's chain:
 * - any human link to the company (employee, owner, director, manager, ...) sees it; the people linked to the
 *   main company reach every client company through the commercial chain;
 * - owner/manager of the company (or super) manage it: standalone services, policy, channels, AIs, database;
 * - super (owner/manager of the main company) also administers companies and the Paperclip settings.
 * A user who sees no monitored company has no monitor access (403).
 */
final class MonitorAccess
{
    public function __construct(private readonly PeopleRoleService $roles, private readonly EntityManagerInterface $em)
    {
    }

    public function people(): ?People
    {
        return $this->roles->getCurrentPeople();
    }

    public function isSuperAdmin(): bool
    {
        return null !== $this->people() && $this->roles->isSuperAdmin();
    }

    public function canView(Company $company): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        $people = $company->getPeople();

        return $people instanceof People && $this->roles->canAccessCompany($people);
    }

    public function canManage(Company $company): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        $people = $company->getPeople();

        return $people instanceof People && $this->canView($company) && $this->roles->canAdministerCompany($people);
    }

    /** True when the caller sees at least one monitored company. */
    public function hasAccess(): bool
    {
        return null !== $this->people() && [] !== $this->companies(false);
    }

    /** 403 when the logged-in person reaches no monitored company. */
    public function require(): People
    {
        $people = $this->people();
        if (null === $people || !$this->hasAccess()) {
            throw new AccessDeniedHttpException('Sem acesso ao monitor.');
        }

        return $people;
    }

    /** Company the caller may see, or 404 (never reveals companies of others). */
    public function company(int $id, bool $manage = false): Company
    {
        $this->require();
        $company = $this->em->find(Company::class, $id);
        if (!$company instanceof Company || !$this->canView($company)) {
            throw new NotFoundHttpException('Empresa não encontrada.');
        }
        if ($manage && !$this->canManage($company)) {
            throw new AccessDeniedHttpException('Somente administradores da empresa.');
        }

        return $company;
    }

    /** @return list<Company> */
    public function companies(bool $check = true): array
    {
        if ($check) {
            $this->require();
        }
        $all = $this->em->getRepository(Company::class)->findBy([], ['name' => 'ASC']);

        return array_values(array_filter($all, fn (Company $c) => $this->canView($c)));
    }

    public function requireSuperAdmin(): People
    {
        $people = $this->require();
        if (!$this->isSuperAdmin()) {
            throw new AccessDeniedHttpException('Somente super-administradores.');
        }

        return $people;
    }
}
