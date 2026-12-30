<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * api-monitor#69: the production WebSocket server is shut down in favor of Firebase, so the WS (handshake) monitors
 * would only turn red. monitor_monitors has no dependent tables, so the rows are simply deleted.
 */
final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Delete monitors with method 'WS'.";
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM monitor_monitors WHERE method = 'WS'");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The deleted WS monitors cannot be restored.');
    }
}
