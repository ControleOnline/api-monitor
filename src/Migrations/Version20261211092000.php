<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Standalone services of a company (monitor_monitors: Paperclip, TeamPass, site, wiki, docs, n8n...) get a type,
 * like the tenancies/servers of the client database. The six services once read from config/clients/*.yaml
 * get the type they had in the old file.
 */
final class Version20261211092000 extends AbstractMigration
{
    private const TYPES = ['ia' => 'paperclip', 'pass' => 'teampass', 'site' => 'site', 'wiki' => 'wiki', 'docs' => 'docs', 'n8n' => 'n8n'];

    public function getDescription(): string
    {
        return 'Add monitor_monitors.type.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_monitors ADD type VARCHAR(40) DEFAULT NULL');
        foreach (self::TYPES as $code => $type) {
            $this->addSql('UPDATE monitor_monitors SET type = :type WHERE code = :code AND type IS NULL', ['type' => $type, 'code' => $code]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitor_monitors DROP type');
    }
}
