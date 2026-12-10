<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Limits of the /health warnings per company (HealthWarnings): JSON {metric: {warning, critical}}.
 */
final class Version20261211091000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add monitor_alert_policies.health_thresholds.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_alert_policies ADD health_thresholds JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_alert_policies DROP health_thresholds');
    }
}
