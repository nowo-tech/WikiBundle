<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WikiBundle 2.19: the space page templates table (templates.enabled; UPGRADING "To 2.19.0")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE wiki_page_templates (id VARCHAR(36) NOT NULL, purpose VARCHAR(32) DEFAULT NULL, icon VARCHAR(64) DEFAULT NULL, body_markdown MEDIUMTEXT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, version INT DEFAULT 1 NOT NULL, slot SMALLINT NOT NULL, title VARCHAR(255) NOT NULL, space_id VARCHAR(36) NOT NULL, created_by INT DEFAULT NULL, INDEX wiki_template_created_by (created_by), UNIQUE INDEX wiki_template_space_slot (space_id, slot), UNIQUE INDEX wiki_template_space_purpose (space_id, purpose), INDEX IDX_8A096FCB23575340 (space_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE wiki_page_templates ADD CONSTRAINT FK_8A096FCB23575340 FOREIGN KEY (space_id) REFERENCES wiki_spaces (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE wiki_page_templates ADD CONSTRAINT FK_8A096FCBDE12AB56 FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE wiki_page_templates');
    }
}
