<?php

namespace App\Security\Monitor;

use App\Entity\Company;
use App\Entity\MonitorUser;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who is calling the monitor API: the api-community user of the request (login /token, API-KEY header or MCP
 * OAuth token) and their monitor access (monitor_users). Company isolation: a user only reaches data of their
 * own company; super-admins and system accesses reach every company; only super-admins administer companies.
 */
final class MonitorAccess
{
    public function __construct(private readonly Security $security, private readonly EntityManagerInterface $em)
    {
    }

    public function current(): ?MonitorUser
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return null;
        }
        $access = $this->em->getRepository(MonitorUser::class)->findOneBy(['userId' => $user->getId()]);

        return $access instanceof MonitorUser && $access->isActive() ? $access : null;
    }

    /** The caller's access, or 403 when the api-community user has no active monitor access. */
    public function require(): MonitorUser
    {
        return $this->current() ?? throw new AccessDeniedHttpException('Sem acesso ao monitor.');
    }

    public function canView(MonitorUser $me, Company $company): bool
    {
        return $me->isSuperAdmin() || $me->isSystem() || $me->belongsTo($company);
    }

    public function canManage(MonitorUser $me, Company $company): bool
    {
        return $me->isSuperAdmin() || ($me->isCompanyAdmin() && $me->belongsTo($company));
    }

    public function canEditUser(MonitorUser $me, MonitorUser $other): bool
    {
        return $me->isSuperAdmin() || ($me->isCompanyAdmin() && !$other->isSuperAdmin() && !$other->isSystem() && $me->belongsTo($other->getCompany()));
    }

    /** Company the caller may see, or 404 (never reveals companies of others). */
    public function company(int $id, bool $manage = false): Company
    {
        $me = $this->require();
        $company = $this->em->find(Company::class, $id);
        if (!$company instanceof Company || !$this->canView($me, $company)) {
            throw new NotFoundHttpException('Empresa não encontrada.');
        }
        if ($manage && !$this->canManage($me, $company)) {
            throw new AccessDeniedHttpException('Somente administradores da empresa.');
        }

        return $company;
    }

    /** @return list<Company> */
    public function companies(): array
    {
        $me = $this->require();
        if ($me->isSuperAdmin() || $me->isSystem()) {
            return $this->em->getRepository(Company::class)->findBy([], ['name' => 'ASC']);
        }

        return $me->getCompany() ? [$me->getCompany()] : [];
    }

    public function requireSuperAdmin(): MonitorUser
    {
        $me = $this->require();
        if (!$me->isSuperAdmin()) {
            throw new AccessDeniedHttpException('Somente super-administradores.');
        }

        return $me;
    }
}
