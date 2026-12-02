<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WikiBundle 2.4: space trash columns on wiki_spaces and deleted_by on wiki_page_trash (UPGRADING "To 2.4.0")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_spaces ADD trashed_at DATETIME DEFAULT NULL, ADD trashed_by VARCHAR(128) DEFAULT NULL, ADD trash_batch_id VARCHAR(36) DEFAULT NULL, ADD trash_was_archived TINYINT(1) DEFAULT 0 NOT NULL, ADD trash_page_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE wiki_page_trash ADD deleted_by VARCHAR(128) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_page_trash DROP deleted_by');
        $this->addSql('ALTER TABLE wiki_spaces DROP trashed_at, DROP trashed_by, DROP trash_batch_id, DROP trash_was_archived, DROP trash_page_count');
    }
}
