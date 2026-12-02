<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Event\WikiTrashRestoreCheckEvent;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleInterface;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiPageRepository;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Support\RecordingQuotaListener;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_map;

/**
 * 2.4 (Beacon spec 274 block C): the trash in the REST API — `POST …/pages/{page}/trash`, `GET …/trash`,
 * `POST …/trash/{batch}/restore` (no purge, ever), the levels and rights (Delete, as archive: own pages at Edit), the
 * plan limits and the restore check, the audit; and a space in the trash, absent from every API read.
 */
final class ApiTrashTest extends ApiTestCase
{
    /** @var array<string, mixed> */
    protected static array $wikiConfig = ['trash' => ['enabled' => true]];

    public function testTrashListAndRestoreAPage(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $this->page($this->eng, 'Chapter', 'y', $page);

        $trashed = $this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash');

        self::assertSame(200, $trashed->getStatusCode(), (string) $trashed->getContent());
        $entry = $this->json($trashed);
        self::assertSame(['page', 'eng', $page->getId(), 'Guide', 2], [$entry['kind'], $entry['wiki'], $entry['page'], $entry['title'], $entry['pages']]);
        self::assertSame(30 * 86400 * 1000, $entry['purge_on'] - $entry['trashed_at']);
        // A trashed page is archived, as in 1.14: readable only by who may archive (as the archived list), never trashed twice.
        self::assertTrue($this->json($this->call('GET', '/wikis/eng/pages/' . $page->getId()))['archived']);
        $this->token('reader', 'u-bob', WikiApiLevel::Read);
        $this->assertRefusal($this->call('GET', '/wikis/eng/pages/' . $page->getId(), 'reader'), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'), 404, 'ACCESS_001');

        $list = $this->json($this->call('GET', '/wikis/eng/trash'));
        self::assertSame([$entry['batch_id']], array_map(static fn (array $batch): string => $batch['batch_id'], $list['batches']));

        $restored = $this->call('POST', '/wikis/eng/trash/' . $entry['batch_id'] . '/restore');

        self::assertSame(200, $restored->getStatusCode(), (string) $restored->getContent());
        self::assertSame($entry['batch_id'], $this->json($restored)['batch_id']);
        self::assertFalse($this->json($this->call('GET', '/wikis/eng/pages/' . $page->getId()))['archived']);
        self::assertSame(['page.trash', 'page.trash_restore'], array_map(static fn (WikiApiWriteEvent $event): string => $event->operation, ApiAuditRecorder::$events));
        self::assertSame([WikiQuotaCheckEvent::TRASH_RESTORE], array_map(static fn (WikiQuotaCheckEvent $event): string => $event->action, RecordingQuotaListener::$seen));
        self::assertSame([], $this->json($this->call('GET', '/wikis/eng/trash'))['batches']);
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $entry['batch_id'] . '/restore'), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/00000000-0000-4000-8000-000000000000/restore'), 404, 'ACCESS_001');
    }

    public function testLevelsAndRights(): void
    {
        $mine   = $this->page($this->eng, 'Mine', 'x');
        $theirs = $this->page($this->eng, 'Theirs', 'x', null, $this->bob);
        $this->token('reader', 'u-ana', WikiApiLevel::Read);
        $this->token('editor', 'u-ana', WikiApiLevel::Edit);
        $this->token('bob', 'u-bob', WikiApiLevel::Full);

        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $mine->getId() . '/trash', 'reader'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('GET', '/wikis/eng/trash', 'reader'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/trash', 'editor'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $mine->getId() . '/trash', 'bob'), 403, 'ACCESS_002');
        $this->assertRefusal($this->call('GET', '/wikis/eng/trash', 'bob'), 403, 'ACCESS_002');

        $batch = $this->json($this->call('POST', '/wikis/eng/pages/' . $mine->getId() . '/trash', 'editor'))['batch_id'];
        $other = $this->json($this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/trash'))['batch_id'];
        // Restore: the same right, re-checked: Edit on one's own pages only, nobody without Delete.
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $other . '/restore', 'editor'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $batch . '/restore', 'bob'), 403, 'ACCESS_002');
        ApiTestHost::$grants['u-ana']['eng'] = [WikiAction::View, WikiAction::Edit];
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $batch . '/restore', 'editor'), 403, 'ACCESS_002');
        ApiTestHost::$grants['u-ana']['eng'] = ApiTestHost::all();
        self::assertSame(200, $this->call('POST', '/wikis/eng/trash/' . $batch . '/restore', 'editor')->getStatusCode());
        // An archived wiki refuses writes; an unopened one has an empty trash.
        ApiTestHost::$wikis['eng']['archived'] = true;
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $other . '/restore'), 403, 'WIKI_002');
        ApiTestHost::$wikis['new'] = ['unopened' => true];
        self::assertSame(['batches' => []], $this->json($this->call('GET', '/wikis/new/trash')));
        $this->assertRefusal($this->call('POST', '/wikis/new/trash/' . $other . '/restore'), 404, 'ACCESS_001');
    }

    public function testTheHostMayRefuseARestore(): void
    {
        $page  = $this->page($this->eng, 'Guide', 'x');
        $batch = $this->json($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'))['batch_id'];

        RecordingQuotaListener::$denyWith = 'Your plan is full.';
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $batch . '/restore'), 403, 'PLAN_002');
        RecordingQuotaListener::$denyWith = null;

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(WikiEvents::TRASH_RESTORE_CHECK, static function (WikiTrashRestoreCheckEvent $event): void {
            $event->refuse('No more pages on this plan.');
        });
        $refused = $this->call('POST', '/wikis/eng/trash/' . $batch . '/restore');
        $this->assertRefusal($refused, 403, 'PLAN_002');
        self::assertSame('No more pages on this plan.', $this->json($refused)['err'] ?? null);
        self::assertTrue($this->json($this->call('GET', '/wikis/eng/pages/' . $page->getId()))['archived'], 'Still in the trash.');
    }

    public function testRacesWithAnotherRequestAnswerNotFound(): void
    {
        // Another request put the page in the trash between the read and the space lock (only its trash row is seen).
        $page                              = $this->page($this->eng, 'Guide', 'x');
        $connection                        = $this->wikiEm()->getConnection();
        ApiPageRepository::$beforeFindById = static function (string $id) use ($connection): void {
            $connection->insert('wiki_page_trash', ['id' => '00000000-0000-4000-8000-0000000000aa', 'page_id' => $id, 'batch_id' => '00000000-0000-4000-8000-0000000000bb', 'is_root' => true, 'was_archived' => false, 'deleted_at' => '2026-12-01 10:00:00'], ['is_root' => 'boolean', 'was_archived' => 'boolean']);
        };
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'), 404, 'ACCESS_001');
        $connection->executeStatement('DELETE FROM wiki_page_trash');

        // Another request restored (or purged) the batch between the check and the restore.
        $batch      = $this->json($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'))['batch_id'];
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(WikiEvents::TRASH_RESTORE_CHECK, static function () use ($connection): void {
            $connection->executeStatement('DELETE FROM wiki_page_trash');
        });
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/' . $batch . '/restore'), 404, 'ACCESS_001');
    }

    public function testATrashedSpaceIsAbsentFromTheApi(): void
    {
        $page = $this->page($this->eng, 'Guide', 'needle');
        self::assertSame(200, $this->call('GET', '/wikis/eng')->getStatusCode());
        $lifecycle = self::getContainer()->get(WikiSpaceLifecycleInterface::class);
        self::assertInstanceOf(WikiSpaceLifecycleInterface::class, $lifecycle);

        $lifecycle->trashSpace($this->eng->getId());

        $this->assertRefusal($this->call('GET', '/wikis/eng'), 404, 'ACCESS_001');
        self::assertNotContains('eng', array_map(static fn (array $wiki): string => $wiki['slug'], $this->json($this->call('GET', '/wikis'))['wikis']));
        $this->assertRefusal($this->call('GET', '/wikis/eng/pages'), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('GET', '/wikis/eng/pages/' . $page->getId()), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('GET', '/wikis/eng/trash'), 404, 'ACCESS_001');
        self::assertSame([], $this->json($this->call('GET', '/search?q=needle'))['hits']);
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'), 404, 'ACCESS_001');
        self::assertInstanceOf(WikiPage::class, $this->wikiEm()->find(WikiPage::class, $page->getId()), 'The rows stay until the retention purges them.');
    }
}
