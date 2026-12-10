<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Access of a user to the monitor (C3PO): role and company. Login and password belong to the api-community
 * user (table users, column user_id); this row only says what that user sees in the monitor. Super-admins may
 * have no company; every other user belongs to exactly one company. Role "system" is a read-only access for
 * another system (for example the MCP of the api-community, api-community#539) with its own credential.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_users')]
#[ORM\UniqueConstraint(name: 'users_email_unique', columns: ['email'])]
#[ORM\UniqueConstraint(name: 'monitor_users_user_unique', columns: ['user_id'])]
#[ORM\Index(name: 'users_company_id_idx', columns: ['company_id'])]
class MonitorUser
{
    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_COMPANY_ADMIN = 'company_admin';
    public const ROLE_USER = 'user';
    public const ROLE_SYSTEM = 'system';
    public const ROLES = [self::ROLE_SUPER_ADMIN, self::ROLE_COMPANY_ADMIN, self::ROLE_USER, self::ROLE_SYSTEM];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** api-community users.id (login, password, API key). */
    #[ORM\Column(name: 'user_id', nullable: true)]
    private ?int $userId = null;

    #[ORM\Column(length: 180)]
    private string $email = '';

    #[ORM\Column(length: 120)]
    private string $name = '';

    /** Hash of the old C3PO login, kept only until the old admin is retired; the api-community user has it now. */
    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    #[ORM\Column(length: 20)]
    private string $role = self::ROLE_USER;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Company $company = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUserId(): ?int { return $this->userId; }
    public function setUserId(?int $userId): static { $this->userId = $userId; return $this; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): static { $this->email = strtolower(trim($email)); return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = trim($name); return $this; }
    public function getRole(): string { return $this->role; }

    public function setRole(string $role): static
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Papel inválido.');
        }
        $this->role = $role;

        return $this;
    }

    public function isSuperAdmin(): bool { return self::ROLE_SUPER_ADMIN === $this->role; }
    public function isCompanyAdmin(): bool { return self::ROLE_COMPANY_ADMIN === $this->role; }
    public function isSystem(): bool { return self::ROLE_SYSTEM === $this->role; }
    public function getCompany(): ?Company { return $this->company; }
    public function setCompany(?Company $company): static { $this->company = $company; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Same company as the given one (never true for a null company). */
    public function belongsTo(?Company $company): bool
    {
        return null !== $company && null !== $this->company && $this->company->getId() === $company->getId();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'role' => $this->role,
            'company' => $this->company ? ['id' => $this->company->getId(), 'name' => $this->company->getName(), 'slug' => $this->company->getSlug()] : null,
            'active' => $this->active,
            'created_at' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
