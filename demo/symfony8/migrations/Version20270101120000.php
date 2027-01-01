<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WikiBundle 2.18: a slot per favourite, unique per person, and the backfill of the existing rows (UPGRADING "To 2.18.0")';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE wiki_page_favourites ADD slot SMALLINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX wiki_page_favourite_slot ON wiki_page_favourites (user_id, slot)');
        $this->addSql('UPDATE wiki_page_favourites f JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY created_at, id) AS n FROM wiki_page_favourites) r ON r.id = f.id SET f.slot = r.n');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX wiki_page_favourite_slot ON wiki_page_favourites');
        $this->addSql('ALTER TABLE wiki_page_favourites DROP slot');
    }
}
