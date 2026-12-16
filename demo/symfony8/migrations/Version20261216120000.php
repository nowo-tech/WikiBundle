<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WikiBundle 2.3 published_spaces (enabled by the demo in 2.13): publication columns (UPGRADING "To 2.3.0")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_spaces ADD published_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE wiki_pages ADD published_at DATETIME DEFAULT NULL, ADD publish_version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_pages DROP published_at, DROP publish_version');
        $this->addSql('ALTER TABLE wiki_spaces DROP published_at');
    }
}
