<?php

namespace App\Controller\Monitor;

use App\Entity\Company;
use App\Entity\MonitorUser;
use App\Security\Monitor\MonitorAccess;
use App\Security\Monitor\UserProvisioner;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Monitor users. Super-admins manage everybody; company-admins manage the users of their company (never
 * super-admins nor system accesses). The login is the api-community user (same e-mail); the password set
 * here is the one of /token. Nobody disables or changes the role of their own user.
 */
#[Route('/monitor/users')]
final class UserApiController
{
    use JsonApi;

    public function __construct(
        private readonly MonitorAccess $access,
        private readonly EntityManagerInterface $em,
        private readonly UserProvisioner $provisioner,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    #[Route('', name: 'monitor_api_users', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $me = $this->access->require();
        if (!$me->isSuperAdmin() && !$me->isCompanyAdmin()) {
            throw new AccessDeniedHttpException('Somente administradores.');
        }
        $qb = $this->em->getRepository(MonitorUser::class)->createQueryBuilder('u')->leftJoin('u.company', 'c')->addSelect('c')->orderBy('u.name');
        if (!$me->isSuperAdmin()) {
            $qb->andWhere('u.company = :company')->setParameter('company', $me->getCompany());
        }
        $q = trim((string) $request->query->get('q'));
        if ('' !== $q) {
            $qb->andWhere('u.name LIKE :q OR u.email LIKE :q OR c.name LIKE :q')->setParameter('q', '%' . addcslashes($q, '%_') . '%');
        }

        return new JsonResponse(['items' => array_map(static fn (MonitorUser $u) => $u->toArray(), $qb->getQuery()->getResult())]);
    }

    #[Route('', name: 'monitor_api_user_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $me = $this->access->require();
        if (!$me->isSuperAdmin() && !$me->isCompanyAdmin()) {
            throw new AccessDeniedHttpException('Somente administradores.');
        }
        $data = $this->body($request);
        $user = new MonitorUser();
        $errors = $this->apply($me, $user, $data, true);
        if ($errors) {
            return $this->invalid($errors);
        }
        $hash = $this->hasher->hashPassword(new User(), (string) $data['password']);
        $user->setUserId($this->provisioner->ensure($user->getEmail(), $user->getName(), $hash));
        if ($this->em->getRepository(MonitorUser::class)->findOneBy(['userId' => $user->getUserId()])) {
            return $this->invalid(['email' => ['Este login já tem acesso ao monitor.']]);
        }
        $this->em->persist($user);
        $this->em->flush();
        $this->provisioner->link($user->getUserId(), $user->getRole());

        return new JsonResponse($user->toArray(), 201);
    }

    #[Route('/{id}', name: 'monitor_api_user_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function update(Request $request, int $id): JsonResponse
    {
        $me = $this->access->require();
        $user = $this->em->find(MonitorUser::class, $id);
        if (!$user instanceof MonitorUser || !$this->access->canEditUser($me, $user)) {
            throw new NotFoundHttpException('Usuário não encontrado.');
        }
        $data = $this->body($request);
        unset($data['email']); // the e-mail is the login of the api-community user
        $errors = $this->apply($me, $user, $data, false);
        if ($errors) {
            $this->em->refresh($user);

            return $this->invalid($errors);
        }
        if (null !== $user->getUserId()) {
            if ('' !== (string) ($data['password'] ?? '')) {
                $this->provisioner->setPassword($user->getUserId(), $this->hasher->hashPassword(new User(), (string) $data['password']));
            }
            if (array_key_exists('active', $data)) {
                $this->provisioner->setEnabled($user->getUserId(), $user->isActive());
            }
            $this->provisioner->link($user->getUserId(), $user->getRole());
        }
        $this->em->flush();

        return new JsonResponse($user->toArray());
    }

    /**
     * Applies name, e-mail (new users), role, company, active and checks the rules. Returns errors by field.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, list<string>>
     */
    private function apply(MonitorUser $me, MonitorUser $user, array $data, bool $isNew): array
    {
        $errors = [];
        $originalRole = $user->getRole();
        if ($isNew || array_key_exists('name', $data)) {
            $user->setName((string) ($data['name'] ?? ''));
            if ('' === $user->getName() || mb_strlen($user->getName()) > 120) {
                $errors['name'][] = 'Informe o nome (até 120 caracteres).';
            }
        }
        if ($isNew) {
            $user->setEmail((string) ($data['email'] ?? ''));
            if (!filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL) || strlen($user->getEmail()) > 50) {
                $errors['email'][] = 'Informe um e-mail válido (até 50 caracteres).';
            } elseif ($this->em->getRepository(MonitorUser::class)->findOneBy(['email' => $user->getEmail()])) {
                $errors['email'][] = 'Já existe um usuário com este e-mail.';
            }
        }
        $password = (string) ($data['password'] ?? '');
        if (($isNew || '' !== $password) && mb_strlen($password) < 8) {
            $errors['password'][] = 'A senha deve ter pelo menos 8 caracteres.';
        }
        if (array_key_exists('role', $data) || $isNew) {
            $role = (string) ($data['role'] ?? MonitorUser::ROLE_USER);
            if (!in_array($role, MonitorUser::ROLES, true) || (!$me->isSuperAdmin() && in_array($role, [MonitorUser::ROLE_SUPER_ADMIN, MonitorUser::ROLE_SYSTEM], true))) {
                $errors['role'][] = 'Papel não permitido.';
            } else {
                $user->setRole($role);
            }
        }
        if ($me->isSuperAdmin()) {
            if (array_key_exists('company', $data)) {
                $company = null === $data['company'] || '' === $data['company'] ? null : $this->em->find(Company::class, (int) (is_array($data['company']) ? ($data['company']['id'] ?? 0) : $data['company']));
                if (null !== $data['company'] && '' !== $data['company'] && null === $company) {
                    $errors['company'][] = 'Empresa não encontrada.';
                }
                $user->setCompany($company);
            }
            if (!$user->isSuperAdmin() && !$user->isSystem() && null === $user->getCompany()) {
                $errors['company'][] = 'Escolha a empresa do usuário.';
            }
        } else {
            // Never trust the request: company-admins stay inside their company.
            $user->setCompany($me->getCompany());
        }
        if (array_key_exists('active', $data)) {
            $user->setActive((bool) $data['active']);
        }
        if (!$isNew && $user->getId() === $me->getId() && (!$user->isActive() || $user->getRole() !== $originalRole)) {
            $errors[''][] = 'Você não pode desativar nem mudar o papel do próprio usuário.';
        }

        return $errors;
    }
}
