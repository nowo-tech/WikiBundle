<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Template;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;

/**
 * 2.19 (audit ZWC-3): with `templates.enabled` off the store still exports and erases a person's templates while the
 * table exists (it stays in the schema), and does nothing once it is gone.
 */
final class DoctrineWikiTemplateStoreTableTest extends TestCase
{
    public function testTheErasureCoversTheTableOnlyWhileItExists(): void
    {
        $em    = SqliteWikiEntityManager::create();
        $space = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        $ana   = new TestUserEntity('ana');
        $em->persist($space);
        $em->persist($ana);
        $em->flush();
        $em->getConnection()->executeStatement(
            "INSERT INTO wiki_page_templates (id, space_id, slot, title, body_markdown, created_by, created_at, updated_at, version) VALUES ('00000000-0000-4000-8000-000000000001', ?, 1, 'Weekly', 'x', 'ana', '2027-01-02 09:30:00', '2027-01-02 09:30:00', 1)",
            [$space->getId()],
        );
        $runner = new WikiTransactionRunner($em, backoffBaseMilliseconds: 0);
        $off    = new DoctrineWikiTemplateStore($runner, onlyIfTableExists: true);

        self::assertTrue((new DoctrineWikiTemplateStore($runner))->tableIsThere(), 'templates.enabled: no check');
        self::assertTrue($off->tableIsThere());
        self::assertSame([['id' => '00000000-0000-4000-8000-000000000001', 'space_id' => $space->getId(), 'title' => 'Weekly']], $off->createdBy('ana'));
        self::assertSame(1, $off->forgetCreator('ana'));

        $em->getConnection()->executeStatement('DROP TABLE wiki_page_templates');
        self::assertFalse($off->tableIsThere());
        self::assertSame([], $off->createdBy('ana'));
        self::assertSame(0, $off->forgetCreator('ana'));
    }
}
