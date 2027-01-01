<?php

namespace App\Monitor;

use App\Entity\Company;
use App\Entity\PublicService;
use App\Monitor\Storage\JsonFileStore;
use Doctrine\ORM\EntityManagerInterface;

/** Which services are public. Changing it drops the cached public page at once. */
class ServiceVisibilityStore
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly JsonFileStore $files)
    {
    }

    /** @return list<string> ids of the public services of a company */
    public function publicIds(Company $company): array
    {
        return array_values(array_map(
            static fn (PublicService $p) => $p->getServiceId(),
            $this->em->getRepository(PublicService::class)->findBy(['company' => $company]),
        ));
    }

    /** @return array<string, list<string>> company slug => public service ids */
    public function all(): array
    {
        $all = [];
        foreach ($this->em->getRepository(PublicService::class)->findAll() as $p) {
            $all[$p->getCompany()->getSlug()][] = $p->getServiceId();
        }

        return $all;
    }

    public function set(Company $company, string $serviceId, bool $public): void
    {
        $row = $this->em->getRepository(PublicService::class)->findOneBy(['company' => $company, 'serviceId' => $serviceId]);
        if ($public && null === $row) {
            $this->em->persist(new PublicService($company, $serviceId));
        } elseif (!$public && null !== $row) {
            $this->em->remove($row);
        }
        $this->em->flush();
        $this->files->write('public', 'page', []);
    }
}
