<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Template;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiCommentAuthorErasedEvent;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Template\WikiTemplateErasureListener;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * 2.19 (REQ-DATA-004): a person's erasure through the comment service unlinks them from the templates they created; a
 * person without a usable id changes nothing.
 */
final class WikiTemplateErasureListenerTest extends TestCase
{
    public function testTheErasedPersonIsUnlinkedFromTheirTemplates(): void
    {
        $em    = SqliteWikiEntityManager::create();
        $space = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        $ana   = new TestUserEntity('ana');
        foreach ([$space, $ana, new TestUserEntity('bob')] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        foreach (['ana' => 1, 'bob' => 2] as $creator => $slot) {
            $em->getConnection()->executeStatement(
                "INSERT INTO wiki_page_templates (id, space_id, slot, title, body_markdown, created_by, created_at, updated_at, version) VALUES (?, ?, ?, 'T', 'x', ?, '2027-01-02 09:30:00', '2027-01-02 09:30:00', 1)",
                ['00000000-0000-4000-8000-00000000000' . $slot, $space->getId(), $slot, $creator],
            );
        }
        $listener = new WikiTemplateErasureListener(new DoctrineWikiTemplateStore(new WikiTransactionRunner($em, backoffBaseMilliseconds: 0)));

        $listener->onAuthorErased(new WikiCommentAuthorErasedEvent(new stdClass(), 0, false));
        $listener->onAuthorErased(new WikiCommentAuthorErasedEvent($ana, 2, true));

        self::assertSame([null, 'bob'], $em->getConnection()->fetchFirstColumn('SELECT created_by FROM wiki_page_templates ORDER BY slot'));
    }
}
