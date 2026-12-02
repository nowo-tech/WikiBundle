<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use LogicException;
use Nowo\WikiBundle\Ai\WikiContextRetriever;
use Nowo\WikiBundle\Backlink\WikiBacklinks;
use Nowo\WikiBundle\Comment\WikiCommentService;
use Nowo\WikiBundle\Entity\WikiComment;
use Nowo\WikiBundle\Entity\WikiCommentThread;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiPageReference;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiCommentAuthorErasedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Event\WikiTrashEvent;
use Nowo\WikiBundle\Event\WikiTrashRestoreCheckEvent;
use Nowo\WikiBundle\History\WikiAuthorLabel;
use Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface;
use Nowo\WikiBundle\Markdown\Milkdown\WikiMilkdownPageResolver;
use Nowo\WikiBundle\Markdown\WikiMarkdownReferenceExtractor;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Published\WikiPagePublication;
use Nowo\WikiBundle\Published\WikiPublicationOperations;
use Nowo\WikiBundle\Published\WikiPublishedPages;
use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Query\WikiPageCriteria;
use Nowo\WikiBundle\Query\WikiPageQuery;
use Nowo\WikiBundle\Query\WikiSpaceCriteria;
use Nowo\WikiBundle\Query\WikiSpaceQuery;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccessStore;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\QuickAccess\WikiViewerScope;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiCommentRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRevisionRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiTrashRepository;
use Nowo\WikiBundle\Security\WikiArchivedSpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Security\WikiPageAccess;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Service\WikiPageOperations;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiSearchService;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceLifecycle;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Space\WikiSpacePurger;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\LoadReadinessFactory;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiConfiguredTrashRetention;
use Nowo\WikiBundle\Trash\WikiPageInTrashException;
use Nowo\WikiBundle\Trash\WikiTrashBatch;
use Nowo\WikiBundle\Trash\WikiTrashErasureListener;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\Trash\WikiTrashRestoreRefusedException;
use Nowo\WikiBundle\Trash\WikiTrashRetentionInterface;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function count;
use function in_array;
use function is_string;
use function str_contains;

/**
 * 2.4 (Beacon spec 274 block B, WK-TRASH): the space trash on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL,
 * MariaDB and PostgreSQL. Trash and restore (rights asked of the application's checker whatever the state, a restore
 * check, the archived state kept), page batches kept, the purge through the space purger, the retention per space, the
 * host's common list, the personal-data erasure and export, and one test per read path the trashed space must leave:
 * search and `content_text`, backlinks and the reference index, favourites and recents, page links and mentions, AI,
 * published articles and the host read ports (the export and the REST API have their own tests).
 */
final class WikiSpaceTrashTest extends TestCase
{
    private EntityManager $em;

    private WikiTransactionRunner $runner;

    private EventDispatcher $dispatcher;

    private WikiSpace $eng;

    private WikiSpace $keep;

    private WikiSpace $other;

    private TestUserEntity $author;

    private WikiUserRef $ana;

    private WikiUserRef $bob;

    private WikiUserRef $eve;

    /** @var list<string> "event:kind:pages" */
    private array $events = [];

    /** @var array<string, array<string, list<WikiAction>>> user identifier => space slug => actions */
    private array $grants = [];

    /** @var array<string, int> space slug => retention days */
    private array $retention = [];

    /** Runs whenever the retention resolver is asked (another request between a read and a write). */
    private ?Closure $onRetention = null;

    protected function setUp(): void
    {
        $this->em         = WikiTestDatabase::create();
        $this->runner     = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $this->dispatcher = new EventDispatcher();
        foreach ([WikiEvents::PAGE_TRASHED, WikiEvents::TRASH_RESTORED, WikiEvents::TRASH_PURGED] as $name) {
            $this->dispatcher->addListener($name, function (WikiTrashEvent $event) use ($name): void {
                $this->events[] = $name . ':' . $event->kind->value . ':' . count($event->pageIds);
            });
        }
        $this->author = new TestUserEntity('u-author');
        $this->eng    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $this->keep   = new WikiSpace('keep', 'Keep', WikiSpaceOwnerScope::Team, 'team-1');
        $this->other  = new WikiSpace('other', 'Other tenant', WikiSpaceOwnerScope::Team, 'team-9');
        foreach ([$this->author, $this->eng, $this->keep, $this->other] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->ana    = WikiUserRefs::fromUser(new TestUser('u-ana', 'ana'));
        $this->bob    = WikiUserRefs::fromUser(new TestUser('u-bob', 'bob'));
        $this->eve    = WikiUserRefs::fromUser(new TestUser('u-eve', 'eve'));
        $all          = [WikiAction::View, WikiAction::Edit, WikiAction::Manage, WikiAction::Delete, WikiAction::Purge, WikiAction::AskAi, WikiAction::Export];
        $this->grants = [
            'ana' => ['eng' => $all, 'keep' => $all],
            'bob' => ['eng' => [WikiAction::View, WikiAction::Edit], 'keep' => [WikiAction::View]],
            'dan' => ['eng' => [WikiAction::View, WikiAction::Manage]],
            'eve' => ['other' => $all],
        ];
    }

    public function testTrashHidesTheSpaceAndRestoreBringsItBack(): void
    {
        $this->page($this->eng, 'roadmap', 'Roadmap');
        $lifecycle = $this->lifecycle();

        $batch = $lifecycle->trashSpace($this->eng->getId(), $this->ana, 1);

        self::assertSame(WikiTrashKind::Space, $batch->kind);
        self::assertSame($this->eng->getId(), $batch->spaceId);
        self::assertSame('eng', $batch->spaceSlug);
        self::assertSame('Engineering', $batch->title);
        self::assertSame(1, $batch->pageCount);
        self::assertSame('u-ana', $batch->trashedBy);
        self::assertNull($batch->rootPageId);
        self::assertSame($batch->trashedAt->modify('+30 days')->format('c'), $batch->purgeOn->format('c'));
        self::assertSame([WikiEvents::PAGE_TRASHED . ':space:1'], $this->events);
        $space = $this->fresh($this->eng);
        self::assertTrue($space->isTrashed());
        self::assertTrue($space->isArchived());
        self::assertFalse($space->trashWasArchived());
        self::assertSame(2, $space->getVersion());
        self::assertTrue(WikiSnapshots::space($space)->isTrashed());
        $checker = $this->checker();
        foreach ([WikiAction::View, WikiAction::Manage, WikiAction::Delete, WikiAction::Export, WikiAction::History] as $action) {
            self::assertFalse($checker->isGranted(new TestUser('u-ana', 'ana'), $action, $space), 'Nobody, managers included: ' . $action->value);
        }
        self::assertSame($batch->batchId, $lifecycle->trashedSpace($batch->batchId)?->getTrashBatchId());
        self::assertNull($lifecycle->trashedSpace('not-a-uuid'));
        self::assertNull($lifecycle->trashedSpace('00000000-0000-4000-8000-000000000000'));

        // A retry after a lost answer: the same batch, nothing written, no event.
        self::assertSame($batch->batchId, $lifecycle->trashSpace($this->eng->getId(), $this->ana)->batchId);
        self::assertCount(1, $this->events);
        // Unarchiving would leave the trash state behind: refused.
        try {
            $lifecycle->unarchiveSpace($this->eng->getId());
            self::fail('Expected the trashed state refusal.');
        } catch (WikiSpaceStateException $state) {
            self::assertSame(WikiSpaceStateException::TRASHED, $state->reason);
            self::assertSame('Restore the space from the trash first.', $state->getMessage());
        }

        $restored = $lifecycle->restoreSpace($batch->batchId, $this->ana);

        self::assertFalse($restored->isTrashed());
        self::assertFalse($restored->isArchived());
        self::assertSame(3, $restored->version);
        self::assertSame([WikiEvents::PAGE_TRASHED . ':space:1', WikiEvents::TRASH_RESTORED . ':space:1'], $this->events);
        $space = $this->fresh($this->eng);
        self::assertNull($space->getTrashBatchId());
        self::assertNull($space->getTrashedBy());
        self::assertSame(0, $space->getTrashPageCount());
        self::assertTrue($this->checker()->isGranted(new TestUser('u-bob', 'bob'), WikiAction::View, $space));

        $this->expectException(WikiSpaceNotFoundException::class);
        $lifecycle->restoreSpace($batch->batchId, $this->ana);
    }

    public function testAnArchivedSpaceComesBackArchivedAndUnpublished(): void
    {
        $lifecycle = $this->lifecycle();
        $lifecycle->archiveSpace($this->eng->getId());
        $batch = $lifecycle->trashSpace($this->eng->getId());
        self::assertNull($batch->trashedBy, 'A trusted call has no actor.');
        self::assertTrue($this->fresh($this->eng)->trashWasArchived());

        $restored = $lifecycle->restoreSpace($batch->batchId);

        self::assertTrue($restored->isArchived(), 'It was archived before: it stays so.');
        self::assertFalse($restored->isTrashed());
        self::assertFalse($restored->isPublished());
    }

    public function testRightsAreAskedOfTheApplicationsCheckerWhateverTheState(): void
    {
        $lifecycle = $this->lifecycle();
        $id        = $this->eng->getId();
        foreach ([[$this->bob, WikiSpaceAccessDeniedException::class], [WikiUserRefs::fromUser(new TestUser('u-dan', 'dan')), WikiSpaceAccessDeniedException::class], [$this->eve, WikiSpaceNotFoundException::class]] as [$actor, $expected]) {
            try {
                $lifecycle->trashSpace($id, $actor);
                self::fail('Expected a refusal.');
            } catch (WikiSpaceAccessDeniedException|WikiSpaceNotFoundException $refusal) {
                self::assertInstanceOf($expected, $refusal);
            }
        }
        try {
            $lifecycle->trashSpace('00000000-0000-4000-8000-000000000000', $this->ana);
            self::fail('Expected not found.');
        } catch (WikiSpaceNotFoundException) {
        }
        self::assertFalse($this->fresh($this->eng)->isTrashed());

        // An archived space is trashed by its manager (the archived rule would refuse Delete on it).
        $lifecycle->archiveSpace($id, $this->ana);
        $batch = $lifecycle->trashSpace($id, $this->ana);

        // Restore: the same rights, re-checked; another tenant's batch is unknown.
        try {
            $lifecycle->restoreSpace($batch->batchId, $this->eve);
            self::fail('Expected not found.');
        } catch (WikiSpaceNotFoundException) {
        }
        try {
            $lifecycle->restoreSpace($batch->batchId, $this->bob);
            self::fail('Expected access denied.');
        } catch (WikiSpaceAccessDeniedException $denied) {
            self::assertSame(WikiSpaceLifecycleAction::Restore, $denied->action);
        }

        // A listener may widen or narrow the default.
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHECK, static function (WikiSpaceAccessCheckEvent $event): void {
            if ($event->action === WikiSpaceLifecycleAction::Restore) {
                self::assertTrue($event->space->isTrashed());
                $event->actor->identifier === 'bob' ? $event->grant() : $event->deny();
            }
        });
        try {
            $lifecycle->restoreSpace($batch->batchId, $this->ana);
            self::fail('Expected access denied.');
        } catch (WikiSpaceAccessDeniedException) {
        }
        self::assertTrue($lifecycle->restoreSpace($batch->batchId, $this->bob)->isArchived());
    }

    public function testAnApplicationCheckerWithoutTheArchivedRuleIsAskedAsItIs(): void
    {
        $lifecycle = fn (WikiAction ...$granted): WikiSpaceLifecycle => new WikiSpaceLifecycle(
            $this->runner,
            new DoctrineOrmWikiSpaceRepository($this->em),
            new WikiSpacePurger($this->runner, ['trash' => true]),
            new WikiSlugger(),
            CallbackSpaceAccessChecker::allowing(...$granted),
            $this->dispatcher,
            trashEnabled: true,
        );
        try {
            $lifecycle(WikiAction::View, WikiAction::Manage)->trashSpace($this->eng->getId(), $this->ana);
            self::fail('Expected access denied without Delete.');
        } catch (WikiSpaceAccessDeniedException $denied) {
            self::assertSame(WikiSpaceLifecycleAction::Trash, $denied->action);
        }
        $batch = $lifecycle(WikiAction::View, WikiAction::Manage, WikiAction::Delete)->trashSpace($this->eng->getId(), $this->ana);
        self::assertSame($batch->trashedAt->modify('+30 days')->format('c'), $batch->purgeOn->format('c'), 'Without a resolver: 30 days.');
    }

    public function testARestoreCheckListenerMayRefuseIt(): void
    {
        $this->page($this->eng, 'a', 'A');
        $this->page($this->eng, 'b', 'B');
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId(), $this->ana);
        $checks    = [];
        $this->dispatcher->addListener(WikiEvents::TRASH_RESTORE_CHECK, static function (WikiTrashRestoreCheckEvent $event) use (&$checks): void {
            $checks[] = [$event->kind, $event->space->slug, $event->title, $event->pageCount, $event->actorId(), $event->batchId];
            $event->refuse('Your plan allows 1 wiki.');
        });

        try {
            $lifecycle->restoreSpace($batch->batchId, $this->ana);
            self::fail('Expected the refusal.');
        } catch (WikiTrashRestoreRefusedException $refused) {
            self::assertSame('Your plan allows 1 wiki.', $refused->getMessage());
        }

        self::assertSame([[WikiTrashKind::Space, 'eng', 'Engineering', 2, 'u-ana', $batch->batchId]], $checks);
        self::assertTrue($this->fresh($this->eng)->isTrashed(), 'Nothing written.');
    }

    public function testARestoreThatLostTheRaceAnswersNotFound(): void
    {
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId());
        // Another request restored the space and trashed it again between the check and the lock: another batch.
        $this->dispatcher->addListener(WikiEvents::TRASH_RESTORE_CHECK, function (): void {
            $this->em->getConnection()->executeStatement("UPDATE wiki_spaces SET trash_batch_id = '00000000-0000-4000-8000-0000000000cc' WHERE slug = 'eng'");
        });

        $this->expectException(WikiSpaceNotFoundException::class);
        $lifecycle->restoreSpace($batch->batchId);
    }

    public function testPagesAlreadyInThePageTrashKeepTheirOwnBatch(): void
    {
        $lone      = $this->page($this->eng, 'lone', 'Lone');
        $live      = $this->page($this->eng, 'live', 'Live');
        $trash     = $this->trash();
        $pageBatch = $trash->delete($lone, new TestUser('u-ana', 'ana'));
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId(), $this->ana);
        $space     = $this->fresh($this->eng);

        // Not restorable on its own while its space is in the trash; listed with the space, not alone.
        self::assertNull($trash->restore($space, $pageBatch));
        self::assertSame([WikiTrashKind::Space], array_map(static fn (WikiTrashBatch $b): WikiTrashKind => $b->kind, $trash->entriesOf([$space->getId()])));

        $lifecycle->restoreSpace($batch->batchId, $this->ana);

        // Audit ZHB-L-3: the space's event page lists leave the page of its own batch out.
        self::assertSame([WikiEvents::PAGE_TRASHED . ':page:1', WikiEvents::PAGE_TRASHED . ':space:1', WikiEvents::TRASH_RESTORED . ':space:1'], $this->events);
        self::assertSame(1, $batch->pageCount);
        $space = $this->fresh($this->eng);
        self::assertTrue($this->fresh($lone)->isArchived(), 'Still in the page trash.');
        self::assertFalse($this->fresh($live)->isArchived());
        self::assertSame([$pageBatch], array_map(static fn (WikiTrashEntry $root): string => $root->getBatchId(), $trash->roots($space)));
        self::assertSame('lone', $trash->restore($space, $pageBatch)?->getSlug());
    }

    public function testAPurgeThatReadTheSpaceBeforeARestoreKeepsTheSpace(): void
    {
        // Audit ZHB-H-1: the retention read the expired space, then a restore committed, then the purge ran.
        $this->retention = ['eng' => 30];
        $this->page($this->eng, 'a', 'A');
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId());
        $this->age(40);
        $restored          = false;
        $this->onRetention = static function () use ($lifecycle, $batch, &$restored): void {
            if (!$restored) {
                $restored = true;
                $lifecycle->restoreSpace($batch->batchId);
            }
        };
        $trash = $this->trash($lifecycle);

        self::assertSame(['batches' => 1, 'pages' => 0], $trash->purgeExpired(new DateTimeImmutable()));

        $space = $this->fresh($this->eng);
        self::assertFalse($space->isTrashed());
        self::assertSame(1, $this->rows(WikiPage::class));
        self::assertNotContains(WikiEvents::TRASH_PURGED . ':space:1', $this->events);
    }

    public function testAPurgeWithAStaleBatchIdDoesNothing(): void
    {
        // Audit ZHB-H-1: restored, then trashed again under another batch; the old batch id purges nothing.
        $this->page($this->eng, 'a', 'A');
        $lifecycle = $this->lifecycle();
        $stale     = $lifecycle->trashSpace($this->eng->getId());
        $stuck     = $this->fresh($this->eng); // what the purging request read
        $lifecycle->restoreSpace($stale->batchId);
        $current = $lifecycle->trashSpace($this->eng->getId());

        $result = $lifecycle->purgeTrashed($this->eng->getId(), $stale->batchId);
        self::assertFalse($result->found);
        self::assertFalse($result->finished);
        self::assertSame(0, $this->trash($lifecycle)->purge($stuck, $stale->batchId));
        $space = $this->fresh($this->eng);
        self::assertTrue($space->isTrashed());
        self::assertSame($current->batchId, $space->getTrashBatchId());
        self::assertSame(1, $this->rows(WikiPage::class));

        // A person needs Purge; a space gone answers not found to a person, "nothing" to a trusted call.
        try {
            $lifecycle->purgeTrashed($this->eng->getId(), $current->batchId, WikiUserRefs::fromUser(new TestUser('u-dan', 'dan')));
            self::fail('Expected access denied.');
        } catch (WikiSpaceAccessDeniedException) {
        }
        self::assertSame(1, $this->trash($lifecycle)->purge($space, $current->batchId, new TestUser('u-ana', 'ana')));
        self::assertFalse($lifecycle->purgeTrashed($this->eng->getId(), $current->batchId)->found);
        $this->expectException(WikiSpaceNotFoundException::class);
        $lifecycle->purgeTrashed($this->eng->getId(), $current->batchId, $this->ana);
    }

    public function testAnUnarchiveLocksTheSpaceFirstAndRefusesAPageOfATrashedSpace(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $sql = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                if (is_string($context['sql'] ?? null)) {
                    $this->sql[] = $context['sql'];
                }
            }
        };
        $em     = WikiTestDatabase::create($logger);
        $runner = new WikiTransactionRunner($em, backoffBaseMilliseconds: 0);
        $space  = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 'team-1');
        $page   = new WikiPage($space, 'old', 'Old');
        $page->archive();
        $em->persist($space);
        $em->persist($page);
        $em->flush();
        $pages   = new DoctrineOrmWikiPageRepository($em);
        $service = new WikiPageService($pages, new DoctrineOrmWikiPageRevisionRepository($em), new WikiSlugger(), new WikiHtmlSanitizer(), new EventDispatcher(), runner: $runner, trash: new DoctrineOrmWikiTrashRepository($em));

        // Audit ZHC-L-1: the space row first, then the page row (the order of the trash's delete).
        $logger->sql = [];
        $service->unarchive($page);
        self::assertFalse($page->isArchived());
        $spaceLock = array_key_first(array_filter($logger->sql, static fn (string $sql): bool => str_contains($sql, 'FROM wiki_spaces')));
        $pageLock  = array_key_first(array_filter($logger->sql, static fn (string $sql): bool => str_contains($sql, 'FROM wiki_pages')));
        self::assertNotNull($spaceLock);
        self::assertNotNull($pageLock);
        self::assertLessThan($pageLock, $spaceLock);

        // ZHB-M-1 through the host port: a page of a trashed space comes back with the space only.
        $service->archive($page);
        $this->lifecycle(runner: $runner)->trashSpace($space->getId());
        $operations = new WikiPageOperations($service, $pages, new DoctrineOrmWikiSpaceRepository($em), new DoctrineOrmWikiPageRevisionRepository($em));
        try {
            $operations->unarchivePage($page->getId());
            self::fail('Expected the trash refusal.');
        } catch (WikiPageInTrashException) {
        }
        $em->refresh($page);
        self::assertTrue($page->isArchived());
    }

    public function testATrashedSpaceIsOnlyRestoredOrPurged(): void
    {
        // Audit ZHB-I-2.
        $lifecycle = $this->lifecycle();
        $lifecycle->trashSpace($this->eng->getId());
        $id = $this->eng->getId();
        foreach ([
            static fn (): WikiSpaceSnapshot => $lifecycle->renameSpace($id, 'New name'),
            static fn (): WikiSpaceSnapshot => $lifecycle->setSpaceIcon($id, 'tabler:book'),
            static fn (): WikiSpaceSnapshot => $lifecycle->archiveSpace($id),
            static fn (): WikiSpaceSnapshot => $lifecycle->unarchiveSpace($id),
        ] as $call) {
            try {
                $call();
                self::fail('Expected the trashed state.');
            } catch (WikiSpaceStateException $state) {
                self::assertSame(WikiSpaceStateException::TRASHED, $state->reason);
            }
        }
    }

    public function testTheTrashRightsAskTheArchivedRuleInsideOtherDecorators(): void
    {
        // Audit ZHB-I-1: the application decorates the checker around the bundle's archived rule.
        $rule  = $this->checker();
        $outer = new class($rule) implements WikiSpaceAccessCheckerInterface {
            public function __construct(private readonly WikiSpaceAccessCheckerInterface $inner)
            {
            }

            public function isGranted(UserInterface $user, WikiAction $action, WikiSpace $space, ?WikiPage $page = null): bool
            {
                return $this->inner->isGranted($user, $action, $space, $page);
            }
        };
        self::assertInstanceOf(WikiArchivedSpaceAccessChecker::class, $rule);
        $lifecycle = new WikiSpaceLifecycle($this->runner, new DoctrineOrmWikiSpaceRepository($this->em), new WikiSpacePurger($this->runner, ['trash' => true]), new WikiSlugger(), $outer, $this->dispatcher, trashEnabled: true, archivedRule: $rule);
        $batch     = $lifecycle->trashSpace($this->eng->getId(), $this->ana);

        self::assertFalse($lifecycle->restoreSpace($batch->batchId, $this->ana)->isTrashed());
    }

    public function testThePurgeOfASpaceBatchGoesThroughTheSpacePurger(): void
    {
        $this->page($this->eng, 'a', 'A');
        $this->page($this->keep, 'k', 'K');
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId(), $this->ana);
        $trash     = $this->trash($lifecycle);

        self::assertSame(1, $trash->purge($this->fresh($this->eng), $batch->batchId, new TestUser('u-ana', 'ana')));

        self::assertNull($this->em->find(WikiSpace::class, $this->eng->getId()));
        self::assertSame(1, $this->rows(WikiPage::class), 'The other space keeps its page.');
        self::assertContains(WikiEvents::TRASH_PURGED . ':space:1', $this->events);
        // Without the lifecycle the service cannot purge a space.
        $this->expectException(LogicException::class);
        $lifecycle->trashSpace($this->keep->getId());
        $this->trash()->purge($this->fresh($this->keep), (string) $this->fresh($this->keep)->getTrashBatchId());
    }

    public function testThePurgeOfATrashedSpaceThroughTheLifecycleNeedsPurge(): void
    {
        $lifecycle = $this->lifecycle();
        $lifecycle->trashSpace($this->eng->getId(), $this->ana);
        try {
            $lifecycle->purgeSpace($this->eng->getId(), WikiUserRefs::fromUser(new TestUser('u-dan', 'dan')));
            self::fail('Expected access denied: Manage without Purge.');
        } catch (WikiSpaceAccessDeniedException) {
        }

        self::assertTrue($lifecycle->purgeSpace($this->eng->getId(), $this->ana)->finished);
    }

    public function testTheRetentionIsAskedPerSpaceOnEveryRun(): void
    {
        $this->retention = ['eng' => 5, 'keep' => 50, 'other' => 5];
        $trash           = $this->trash($this->lifecycle());
        $engBatch        = $trash->delete($this->page($this->eng, 'e', 'E'));
        $keepBatch       = $trash->delete($this->page($this->keep, 'k', 'K'));
        $this->page($this->other, 'o', 'O');
        $insideBatch = $trash->delete($this->page($this->keep, 'inside', 'Inside'));
        $this->lifecycle()->trashSpace($this->other->getId());
        $this->age(10);

        self::assertSame(5, $trash->retentionDaysOf($this->fresh($this->eng)));
        self::assertSame(['batches' => 2, 'pages' => 2], $trash->purgeExpired(new DateTimeImmutable(), true), 'eng (5 days) and the other space (5 days)');
        self::assertSame(['batches' => 2, 'pages' => 2], $trash->purgeExpired(new DateTimeImmutable()));

        self::assertSame([], $trash->batch($this->fresh($this->eng), $engBatch));
        self::assertCount(1, $trash->batch($this->fresh($this->keep), $keepBatch), 'keep: 50 days');
        self::assertCount(1, $trash->batch($this->fresh($this->keep), $insideBatch));
        self::assertNull($this->em->find(WikiSpace::class, $this->other->getId()));

        // A resolver answer out of range is clamped; asked again on the next run (no memo).
        $this->retention['keep'] = 0;
        self::assertSame(1, $trash->retentionDaysOf($this->fresh($this->keep)));
        self::assertSame(['batches' => 2, 'pages' => 2], $trash->purgeExpired(new DateTimeImmutable()));
        $this->retention['keep'] = 99999;
        self::assertSame(3650, $trash->retentionDaysOf($this->fresh($this->keep)));
    }

    public function testAPageBatchOfATrashedSpaceWaitsForTheSpace(): void
    {
        $this->retention = ['eng' => 5];
        $trash           = $this->trash($this->lifecycle());
        $batch           = $trash->delete($this->page($this->eng, 'e', 'E'));
        $this->lifecycle()->trashSpace($this->eng->getId());
        $this->age(3);

        self::assertSame(['batches' => 0, 'pages' => 0], $trash->purgeExpired(new DateTimeImmutable()));
        self::assertCount(1, $trash->batch($this->fresh($this->eng), $batch));
    }

    public function testEntriesOfListsSeveralSpacesNewestFirst(): void
    {
        $this->retention = ['eng' => 7, 'keep' => 9];
        $lifecycle       = $this->lifecycle();
        $trash           = $this->trash($lifecycle);
        $root            = $this->page($this->eng, 'root', 'Root');
        $this->page($this->eng, 'child', 'Child', $root);
        $first = $trash->delete($root, new TestUser('u-ana', 'ana'));
        $this->em->createQueryBuilder()->update(WikiTrashEntry::class, 't')->set('t.deletedAt', ':at')
            ->setParameter('at', new DateTimeImmutable('-2 hours'))->getQuery()->execute();
        $second = $trash->delete($this->page($this->eng, 'solo', 'Solo'));
        $this->page($this->keep, 'k', 'K');
        $space = $lifecycle->trashSpace($this->keep->getId(), $this->ana);
        $this->em->createQueryBuilder()->update(WikiSpace::class, 's')->set('s.trashedAt', ':at')->where('s.id = :id')
            ->setParameter('at', new DateTimeImmutable('-1 hour'))->setParameter('id', $this->keep->getId())->getQuery()->execute();

        $entries = $trash->entriesOf([$this->eng->getId(), $this->keep->getId(), $this->other->getId()]);

        self::assertSame([$second, $space->batchId, $first], array_map(static fn (WikiTrashBatch $b): string => $b->batchId, $entries));
        [$solo, $kept, $tree] = $entries;
        self::assertSame([WikiTrashKind::Page, 'Solo', 1, null, 'eng'], [$solo->kind, $solo->title, $solo->pageCount, $solo->trashedBy, $solo->spaceSlug]);
        self::assertSame([WikiTrashKind::Space, 'Keep', 1, 'u-ana', null], [$kept->kind, $kept->title, $kept->pageCount, $kept->trashedBy, $kept->rootPageId]);
        self::assertSame([WikiTrashKind::Page, 'Root', 2, 'u-ana', $root->getId()], [$tree->kind, $tree->title, $tree->pageCount, $tree->trashedBy, $tree->rootPageId]);
        self::assertSame($tree->trashedAt->modify('+7 days')->format('c'), $tree->purgeOn->format('c'));
        self::assertSame($kept->trashedAt->modify('+9 days')->format('c'), $kept->purgeOn->format('c'));
        self::assertSame([$space->batchId], array_map(static fn (WikiTrashBatch $b): string => $b->batchId, $trash->entriesOf([$this->eng->getId(), $this->keep->getId()], 1, 1)));
        self::assertSame([], $trash->entriesOf([]));
        self::assertSame([], $trash->entriesOf([$this->other->getId()]));
        self::assertCount(3, $trash->entriesOf([$this->eng->getId(), $this->keep->getId()], -5, 500));
    }

    public function testWithoutTheTrashTheSpaceTrashIsRefused(): void
    {
        $lifecycle = $this->lifecycle(trashEnabled: false);
        self::assertNull($lifecycle->trashedSpace('00000000-0000-4000-8000-000000000000'));
        try {
            $lifecycle->trashSpace($this->eng->getId());
            self::fail('Expected the trash requirement.');
        } catch (LogicException $exception) {
            self::assertSame('The space trash needs nowo_wiki.trash.enabled.', $exception->getMessage());
        }
        $this->expectException(LogicException::class);
        $lifecycle->restoreSpace('00000000-0000-4000-8000-000000000000');
    }

    public function testAPurgingSpaceIsNeitherTrashedNorRestored(): void
    {
        $lifecycle = $this->lifecycle();
        $batch     = $lifecycle->trashSpace($this->eng->getId());
        $this->em->createQueryBuilder()->update(WikiSpace::class, 's')->set('s.purgeStartedAt', ':at')
            ->setParameter('at', new DateTimeImmutable())->getQuery()->execute();
        try {
            $lifecycle->restoreSpace($batch->batchId);
            self::fail('Expected the purging state.');
        } catch (WikiSpaceStateException $state) {
            self::assertSame(WikiSpaceStateException::PURGING, $state->reason);
        }
        $this->expectException(WikiSpaceStateException::class);
        $lifecycle->trashSpace($this->keep->getId());
    }

    public function testErasureForgetsTheActorAndTheExportMarksTrashedData(): void
    {
        $repository = new DoctrineOrmWikiTrashRepository($this->em);
        $trash      = $this->trash();
        $live       = $this->page($this->keep, 'live', 'Live');
        $gone       = $this->page($this->keep, 'gone', 'Gone');
        $inSpace    = $this->page($this->eng, 'in-space', 'In space');
        $batch      = $trash->delete($gone, new TestUser('u-ana', 'ana'));
        $space      = $this->lifecycle()->trashSpace($this->eng->getId(), $this->ana);

        $rows = $repository->trashedBy('u-ana');
        self::assertSame([['page', $batch, $gone->getId()], ['space', $space->batchId, null]], array_map(static fn (array $row): array => [$row['kind'], $row['batch_id'], $row['page_id']], $rows));
        self::assertSame([], $repository->trashedBy('U-ANA'), 'Byte for byte.');
        self::assertSame([$gone->getId() => true, $inSpace->getId() => true], $repository->trashedAmong([$live->getId(), $gone->getId(), $inSpace->getId()]));

        self::assertSame([], $repository->rootsOf([], 5));
        self::assertSame([], $repository->trashedSpacesOf([], 5));
        self::assertSame([], $repository->batchSizes([]));
        // The export lists what the person trashed and marks their comments on trashed pages.
        $comments = LoadReadinessFactory::make(WikiCommentService::class, [
            'comments'   => new DoctrineOrmWikiCommentRepository($this->em),
            'guard'      => new WikiSpaceGuard(new FixedSpaceLocator($this->keep), CallbackSpaceAccessChecker::allowing(...WikiAction::cases())),
            'authors'    => new WikiAuthorLabel('REDACTED-TEST', true),
            'renderer'   => new WikiMarkdownRenderer(),
            'sanitizer'  => new WikiHtmlSanitizer(),
            'dispatcher' => new EventDispatcher(),
            'trash'      => $repository,
        ]);
        $author = $this->em->find(TestUserEntity::class, 'u-ana') ?? new TestUserEntity('u-ana');
        $this->em->persist($author);
        foreach ([$live, $gone] as $commented) {
            $thread = new WikiCommentThread($this->fresh($commented), $author);
            $this->em->persist($thread);
            $this->em->persist(new WikiComment($thread, $author, 'On ' . $commented->getSlug()));
        }
        $this->em->flush();
        $export = $comments->exportAuthorData($author);
        $marks  = [];
        foreach ($export['comments'] as $comment) {
            $marks[$comment['page_id']] = $comment['in_trash'] ?? null;
        }
        self::assertEquals([$live->getId() => false, $gone->getId() => true], $marks);
        self::assertSame(['page', 'space'], array_map(static fn (array $row): string => $row['kind'], $export['trash'] ?? []));

        $listener = new WikiTrashErasureListener($repository);
        $listener->onAuthorErased(new WikiCommentAuthorErasedEvent(new TestUser('', 'nobody'), 0, true));
        self::assertCount(2, $repository->trashedBy('u-ana'));
        $listener->onAuthorErased(new WikiCommentAuthorErasedEvent(new TestUser('u-ana', 'ana'), 0, true));

        self::assertSame([], $repository->trashedBy('u-ana'));
        self::assertNull($this->fresh($this->eng)->getTrashedBy());
        self::assertSame(0, $repository->eraseTrashedBy('u-ana'));
        self::assertTrue($this->fresh($this->eng)->isTrashed(), 'The rows stay in the trash.');
    }

    public function testSearchAndContentTextLeaveATrashedSpaceOut(): void
    {
        $this->page($this->eng, 'roadmap', 'Roadmap', null, 'The quarterly roadmap text');
        $search = new WikiSearchService($this->em);
        self::assertCount(1, $search->searchTitles([$this->eng], 'Roadmap', 10));
        self::assertCount(1, $search->searchPlainText([$this->eng], 'quarterly', 10));

        $this->lifecycle()->trashSpace($this->eng->getId());
        $space = $this->fresh($this->eng);

        self::assertSame([], $search->searchTitles([$space], 'Roadmap', 10));
        self::assertSame([], $search->searchPlainText([$space], 'quarterly', 10));
        self::assertSame([], $search->searchAcrossSpaces([$space, $this->keep], 'Roadmap'));
        self::assertSame([], $search->search($space, 'Roadmap'));
    }

    public function testBacklinksAndTheReferenceIndexLeaveATrashedSpaceOut(): void
    {
        $target = $this->page($this->keep, 'target', 'Target');
        $source = $this->page($this->eng, 'source', 'Source', null, '[[wiki:' . $target->getId() . ']]');
        $this->em->persist(new WikiPageReference($source, $target->getId()));
        $this->em->flush();
        $backlinks = new WikiBacklinks($this->runner);
        $query     = $this->pageQuery();
        self::assertSame(['source'], array_map(static fn (WikiPage $p): string => $p->getSlug(), $backlinks->sources($this->scope(), $target)));
        self::assertCount(1, $query->backlinks($target->getId()));

        $this->lifecycle()->trashSpace($this->eng->getId());

        self::assertNotContains($this->eng->getId(), $this->scope()->spaceIds());
        self::assertSame([], $backlinks->sources($this->scope(), $this->fresh($target)));
        self::assertSame([], $query->backlinks($target->getId()));
        self::assertSame([], $query->backlinks($target->getId(), null, [$this->eng->getId()]));
    }

    public function testFavouritesAndRecentsLeaveATrashedSpaceOut(): void
    {
        $page = $this->page($this->eng, 'fav', 'Fav');
        $this->em->persist(new WikiPageFavourite($page, 'u-ana'));
        $this->em->persist(new WikiPageVisit($page, 'u-ana', new DateTimeImmutable()));
        $this->em->flush();
        $store  = new WikiQuickAccessStore($this->runner);
        $since  = new DateTimeImmutable('-1 day');
        $spaces = [$this->eng->getId(), $this->keep->getId()];
        self::assertCount(1, $store->favourites('u-ana', $spaces, 10));
        self::assertCount(1, $store->visits('u-ana', $spaces, 10, $since));

        $this->lifecycle()->trashSpace($this->eng->getId());

        self::assertSame([], $store->favourites('u-ana', $spaces, 10));
        self::assertSame([], $store->visits('u-ana', $spaces, 10, $since));
    }

    public function testPageLinksAndMentionsOfATrashedSpaceDoNotResolve(): void
    {
        $linked = $this->page($this->eng, 'linked', 'Linked');
        $user   = new TestUser('u-ana', 'ana');
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturn(true);
        $resolver = new WikiMilkdownPageResolver(new DoctrineOrmWikiPageRepository($this->em), $this->checker(), $roles, $tokens);
        self::assertSame([$linked->getId()], array_keys($resolver->resolvePages([$linked->getId()])));

        $this->lifecycle()->trashSpace($this->eng->getId());
        $this->em->clear();

        self::assertSame([], $resolver->resolvePages([$linked->getId()]), 'Content not visible: never a title of a trashed space.');
    }

    public function testTheAiContextLeavesATrashedSpaceOut(): void
    {
        $this->page($this->eng, 'roadmap', 'Roadmap', null, 'Roadmap body');
        $this->page($this->keep, 'roadmap-copy', 'Roadmap copy', null, 'Roadmap body');
        $spaces = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $spaces->method('listSpacesForUser')->willReturnCallback(fn (): array => [$this->fresh($this->eng), $this->fresh($this->keep)]);
        $retriever = new WikiContextRetriever(new WikiSearchService($this->em), $spaces, $this->checker());
        $user      = new TestUser('u-ana', 'ana');
        self::assertCount(2, $retriever->retrieve($user, 'Roadmap', null, 5, 2000)['sources']);

        $this->lifecycle()->trashSpace($this->eng->getId());

        self::assertSame(['roadmap-copy'], array_map(static fn (array $source): string => $source['page']->getSlug(), $retriever->retrieve($user, 'Roadmap', null, 5, 2000)['sources']));
        self::assertSame([], $retriever->retrieve($user, 'Roadmap', $this->fresh($this->eng), 5, 2000)['sources']);
    }

    public function testPublishedArticlesOfATrashedSpaceAreGone(): void
    {
        $em    = WikiTestDatabase::create(publishedSpaces: true);
        $space = new WikiSpace('kb', 'Knowledge base', WikiSpaceOwnerScope::Team, 'team-kb');
        $page  = new WikiPage($space, 'faq', 'FAQ');
        $space->changePublished(true);
        $page->changePublished(true);
        $revision = new WikiPageRevision($page, 1, '<p>FAQ</p>', null, 'FAQ');
        $page->setCurrentRevision($revision);
        foreach ([$space, $page, $revision] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $published = new WikiPublishedPages($em);
        $scope     = new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'team-kb');
        self::assertCount(1, $published->spaces($scope));
        self::assertInstanceOf(WikiPage::class, $published->page($space, 'faq'));

        $runner = new WikiTransactionRunner($em, backoffBaseMilliseconds: 0);
        $batch  = $this->lifecycle(runner: $runner)->trashSpace($space->getId());
        $em->clear();

        self::assertSame([], $published->spaces($scope));
        self::assertNull($published->space($scope, 'kb'));
        // Audit ZHB-I-2: no publication change while the space is in the trash.
        $publication = new WikiPublicationOperations($runner, new DoctrineOrmWikiSpaceRepository($em), new DoctrineOrmWikiPageRepository($em), $this->checker(), $this->dispatcher);
        foreach ([
            static fn (): WikiSpaceSnapshot => $publication->publishSpace($space->getId()),
            static fn (): WikiSpaceSnapshot => $publication->unpublishSpace($space->getId()),
            static fn (): WikiPagePublication => $publication->publishPage($page->getId()),
            static fn (): WikiPagePublication => $publication->unpublishPage($page->getId()),
        ] as $call) {
            try {
                $call();
                self::fail('Expected the trashed state.');
            } catch (WikiSpaceStateException $state) {
                self::assertSame(WikiSpaceStateException::TRASHED, $state->reason);
            }
        }
        $restored = $this->lifecycle(runner: $runner)->restoreSpace($batch->batchId);
        self::assertFalse($restored->isPublished(), 'The trash takes the publication back, as the archive does.');
    }

    public function testTheHostReadPortsLeaveATrashedSpaceOut(): void
    {
        $page   = $this->page($this->eng, 'doc', 'Doc');
        $spaces = new WikiSpaceQuery($this->runner, true);
        $pages  = $this->pageQuery();
        self::assertSame(2, $spaces->countSpaces(new WikiSpaceCriteria(ownerScopeIds: ['team-1'])));

        $this->lifecycle()->trashSpace($this->eng->getId());

        $criteria = new WikiSpaceCriteria(ownerScopeIds: ['team-1']);
        self::assertSame(1, $spaces->countSpaces($criteria));
        self::assertSame(['keep'], array_map(static fn (WikiSpaceSnapshot $s): string => $s->slug, $spaces->findSpaces($criteria)));
        self::assertSame([], $spaces->findSpacesByIds([$this->eng->getId()]));
        self::assertSame([], $pages->findPagesByIds([$page->getId()]));
        self::assertSame([], $pages->findPages(new WikiPageCriteria(spaceIds: [$this->eng->getId()])));
        self::assertSame(0, $pages->pageStats([$this->eng->getId()])[$this->eng->getId()]->pages);
        self::assertSame([], $pages->pageContents([$page->getId()]));
        // Without the trash the columns do not exist and nothing is filtered (2.3 behaviour).
        self::assertCount(1, (new WikiSpaceQuery($this->runner))->findSpacesByIds([$this->keep->getId()]));
    }

    private function lifecycle(bool $trashEnabled = true, ?WikiTransactionRunner $runner = null): WikiSpaceLifecycle
    {
        $runner ??= $this->runner;

        return new WikiSpaceLifecycle(
            $runner,
            new DoctrineOrmWikiSpaceRepository($runner->manager()),
            new WikiSpacePurger($runner, ['comments' => true, 'trash' => true, 'history_timeline' => true, 'collaboration' => true, 'favourites' => true, 'recents' => true, 'backlinks' => true, 'api_idempotency' => true]),
            new WikiSlugger(),
            $this->checker(),
            $this->dispatcher,
            trashEnabled: $trashEnabled,
            retention: $this->retentionResolver(),
        );
    }

    private function trash(?WikiSpaceLifecycle $lifecycle = null): WikiTrashService
    {
        $pages = new DoctrineOrmWikiPageRepository($this->em);

        return new WikiTrashService($pages, new DoctrineOrmWikiTrashRepository($this->em), $pages, $this->dispatcher, runner: $this->runner, retention: $this->retentionResolver(), lifecycle: $lifecycle);
    }

    private function retentionResolver(): WikiTrashRetentionInterface
    {
        if ($this->retention === []) {
            return new WikiConfiguredTrashRetention(30);
        }

        // Read on every call, so a test may change the days between runs.
        return new class(function (string $slug): int {
            if ($this->onRetention instanceof Closure) {
                ($this->onRetention)();
            }

            return $this->retention[$slug] ?? 30;
        }) implements WikiTrashRetentionInterface {

            /** @param Closure(string): int $days */
            public function __construct(private readonly Closure $days)
            {
            }

            public function retentionDays(WikiSpaceSnapshot $space): int
            {
                return ($this->days)($space->slug);
            }
        };
    }

    private function checker(): WikiSpaceAccessCheckerInterface
    {
        $grants = $this->grants;

        return new WikiArchivedSpaceAccessChecker(new class($grants) implements WikiSpaceAccessCheckerInterface {
            /** @param array<string, array<string, list<WikiAction>>> $grants */
            public function __construct(private readonly array $grants)
            {
            }

            public function isGranted(UserInterface $user, WikiAction $action, WikiSpace $space, ?WikiPage $page = null): bool
            {
                return in_array($action, $this->grants[$user->getUserIdentifier()][$space->getSlug()] ?? [], true);
            }
        });
    }

    private function pageQuery(): WikiPageQuery
    {
        return new WikiPageQuery($this->runner, new WikiPageAccess($this->runner, $this->checker()), new WikiSearchService($this->em), new WikiMarkdownReferenceExtractor(), true, trashEnabled: true);
    }

    /** The backlink scope of a view of Keep by Ana (team-1). */
    private function scope(): WikiViewerScope
    {
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturn(true);
        $spaces = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $spaces->method('listSpacesForUser')->willReturnCallback(fn (): array => [$this->fresh($this->eng), $this->fresh($this->keep)]);
        $tenants = new class implements WikiLinkTenantResolverInterface {
            public function tenantOf(WikiSpaceSnapshot $space): string
            {
                return $space->ownerScopeId;
            }
        };

        return (new WikiReadableSpaces($roles, $spaces, $this->checker(), $tenants))->forView(new TestUser('u-ana', 'ana'), $this->fresh($this->keep));
    }

    private function page(WikiSpace $space, string $slug, string $title, ?WikiPage $parent = null, ?string $markdown = null): WikiPage
    {
        $page     = new WikiPage($this->fresh($space), $slug, $title, $parent);
        $revision = new WikiPageRevision($page, 1, '<p>' . ($markdown ?? $title) . '</p>', $this->author, $markdown ?? $title);
        $page->setCurrentRevision($revision);
        $this->em->persist($page);
        $this->em->persist($revision);
        $this->em->flush();

        return $page;
    }

    /** Moves every deletion and every trashed space `$days` days back. */
    private function age(int $days): void
    {
        $at = new DateTimeImmutable('-' . $days . ' days');
        $this->em->createQueryBuilder()->update(WikiTrashEntry::class, 't')->set('t.deletedAt', ':at')->setParameter('at', $at)->getQuery()->execute();
        $this->em->createQueryBuilder()->update(WikiSpace::class, 's')->set('s.trashedAt', ':at')->where('s.trashedAt IS NOT NULL')->setParameter('at', $at)->getQuery()->execute();
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(object $entity): object
    {
        $found = $this->em->find($entity::class, $entity->getId());
        self::assertNotNull($found);
        $this->em->refresh($found);

        return $found;
    }

    /** @param class-string $class */
    private function rows(string $class): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(x) FROM ' . $class . ' x')->getSingleScalarResult();
    }
}
