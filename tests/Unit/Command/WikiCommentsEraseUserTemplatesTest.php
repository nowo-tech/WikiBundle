<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Command;

use Nowo\WikiBundle\Command\WikiCommentsEraseUserCommand;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Service\WikiAuthorResolver;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (templates.enabled, REQ-DATA-004): wiki:comments:erase-user exports the space templates a person created and
 * unlinks them from the templates, with no other wiki data switched on.
 */
final class WikiCommentsEraseUserTemplatesTest extends TestCase
{
    public function testTheTemplatesAloneAreExportedAndUnlinked(): void
    {
        $em    = SqliteWikiEntityManager::create();
        $space = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        foreach ([$space, new TestUserEntity('ana')] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->getConnection()->executeStatement(
            "INSERT INTO wiki_page_templates (id, space_id, slot, purpose, title, icon, body_markdown, created_by, created_at, updated_at, version) VALUES ('00000000-0000-4000-8000-000000000001', ?, 1, NULL, 'Weekly', NULL, 'x', 'ana', '2027-01-02 09:30:00', '2027-01-02 09:30:00', 1)",
            [$space->getId()],
        );
        $store  = new DoctrineWikiTemplateStore(new WikiTransactionRunner($em, backoffBaseMilliseconds: 0));
        $tester = new CommandTester(new WikiCommentsEraseUserCommand(new WikiAuthorResolver($em, TestUserEntity::class), templates: $store));

        self::assertSame(Command::SUCCESS, $tester->execute(['user' => 'ana', '--export' => true]));
        $export = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['id' => '00000000-0000-4000-8000-000000000001', 'space_id' => $space->getId(), 'title' => 'Weekly']], $export['templates']);

        self::assertSame(Command::SUCCESS, $tester->execute(['user' => 'ana', '--force' => true]));
        self::assertStringContainsString('1 space template(s) unlinked from their creator.', $tester->getDisplay());
        self::assertNull($em->getConnection()->fetchOne('SELECT created_by FROM wiki_page_templates'));
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_templates'), 'the template stays with the space');
    }
}
