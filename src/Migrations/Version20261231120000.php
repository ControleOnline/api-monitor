<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** api-monitor#75: services published on the public status page (no row = internal). */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create monitor_public_services.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE monitor_public_services (id INT AUTO_INCREMENT NOT NULL, company_id INT NOT NULL, service_id VARCHAR(190) NOT NULL, UNIQUE INDEX public_services_unique (company_id, service_id), PRIMARY KEY(id), CONSTRAINT FK_public_services_company FOREIGN KEY (company_id) REFERENCES monitor_companies (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE monitor_public_services');
    }
}
