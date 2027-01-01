<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Service published on the public status page. A service without a row is internal (the default). The service
 * itself lives in its source (client database or monitor); only the publication is stored here.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_public_services')]
#[ORM\UniqueConstraint(name: 'public_services_unique', columns: ['company_id', 'service_id'])]
class PublicService
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: 190)]
    private string $serviceId;

    public function __construct(Company $company, string $serviceId)
    {
        $this->company = $company;
        $this->serviceId = $serviceId;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getServiceId(): string { return $this->serviceId; }
}
