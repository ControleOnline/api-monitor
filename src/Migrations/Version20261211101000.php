<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** api-monitor#7: monitor_users is gone; access comes from people_link (moved by Version20261211100000). */
final class Version20261211101000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop monitor_users.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS monitor_users');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('monitor_users was replaced by people_link.');
    }
}
