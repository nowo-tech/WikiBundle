<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WikiBundle 2.16: comment thread index led by resolved_at, so the page foreign key is checked on MySQL 9.7 (UPGRADING "To 2.16.0")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_comment_threads DROP INDEX wiki_comment_thread_page, ADD INDEX wiki_comment_thread_resolved_page (resolved_at, page_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_comment_threads DROP INDEX wiki_comment_thread_resolved_page, ADD INDEX wiki_comment_thread_page (page_id, resolved_at)');
    }
}
