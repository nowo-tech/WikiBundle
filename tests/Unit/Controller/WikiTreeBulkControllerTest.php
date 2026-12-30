<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Controller;

use Closure;
use Doctrine\ORM\EntityManager;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Controller\WikiTreeBulkController;
use Nowo\WikiBundle\Controller\WikiTreeController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiTreeBulkActionEvent;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentExporter;
use Nowo\WikiBundle\Interchange\WikiFrontMatterParser;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRevisionRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiTrashRepository;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageTreeWriterInterface;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiPageServiceInterface;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Tree\WikiTreeBulk;
use Nowo\WikiBundle\Tree\WikiTreeBulkAction;
use Nowo\WikiBundle\Tree\WikiTreeBulkRefusedException;
use Nowo\WikiBundle\Util\WikiSlugger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Throwable;
use ZipArchive;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function glob;
use function json_decode;
use function json_encode;
use function str_repeat;
use function sys_get_temp_dir;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * 2.12.0 (tree.multi_select): the bulk actions of the tree — CSRF, origin and body checks, the server-side re-check of
 * every id (missing / hidden pages never named), the all-or-nothing refusal naming the forbidden page, one event per
 * page after the commit (none after a rollback), the export's per-page read rights and the 409 of a conflict.
 */
final class WikiTreeBulkControllerTest extends TestCase
{
    private EntityManager $em;

    private WikiSpace $space;

    private WikiPageService $service;

    private TestUserEntity $user;

    private WikiPage $ops;

    private WikiPage $run;

    private WikiPage $secret;

    private WikiPage $guide;

    private WikiPage $hidden;

    private WikiPage $plan;

    private ?Container $container = null;

    /** @var list<array{0: string, 1: object}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->em    = SqliteWikiEntityManager::create();
        $this->space = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        $this->em->persist($this->space);
        $this->user = new TestUserEntity();
        $this->em->persist($this->user);
        $this->em->flush();
        $this->service = new WikiPageService(new DoctrineOrmWikiPageRepository($this->em), new DoctrineOrmWikiPageRevisionRepository($this->em), new WikiSlugger(), new WikiHtmlSanitizer(), new EventDispatcher());
        $this->ops     = $this->page('Operations');
        $this->run     = $this->page('Runbooks', $this->ops);
        $this->secret  = $this->page('Secret', $this->ops);
        $this->guide   = $this->page('Guide');
        $this->hidden  = $this->page('Hidden');
        $this->plan    = $this->page('Plan', $this->hidden);
    }

    // --- request checks ---------------------------------------------------------------------------------------------

    public function testOffIsNotFound(): void
    {
        $controller = new WikiTreeBulkController(new WikiSpaceGuard(new FixedSpaceLocator($this->space), CallbackSpaceAccessChecker::allowing()));
        WikiControllerContainerBuilder::bind($controller, $this->user);

        $this->expectException(NotFoundHttpException::class);
        $controller->bulk($this->post([]), 'eng', 'archive');
    }

    public function testAnActionWithoutItsServiceIsNotFound(): void
    {
        $controller = $this->controller(export: false);

        $this->expectException(NotFoundHttpException::class);
        $controller->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'export');
    }

    public function testAUserIsRequired(): void
    {
        $controller = $this->controller();
        WikiControllerContainerBuilder::bind($controller);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->bulk($this->post(['pages' => [$this->guide->getId()], '_token' => 'x']), 'eng', 'archive');
    }

    public function testAnUntrustedTokenIsNoUser(): void
    {
        $controller = $this->controller(trusted: false);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'archive');
    }

    /**
     * @return iterable<string, array{0: Closure(self): Request, 1: class-string<Throwable>}>
     */
    public static function badRequests(): iterable
    {
        yield 'forged token' => [static fn (self $t): Request => $t->post(['pages' => [$t->guide->getId()], '_token' => 'forged']), AccessDeniedHttpException::class];
        yield 'no token' => [static fn (self $t): Request => $t->raw(json_encode(['pages' => [$t->guide->getId()]], JSON_THROW_ON_ERROR)), AccessDeniedHttpException::class];
        yield 'foreign origin' => [static fn (self $t): Request => $t->post(['pages' => [$t->guide->getId()]], ['HTTP_ORIGIN' => 'https://evil.example']), AccessDeniedHttpException::class];
        yield 'cross-site fetch' => [static fn (self $t): Request => $t->post(['pages' => [$t->guide->getId()]], ['HTTP_ORIGIN' => null, 'HTTP_SEC_FETCH_SITE' => 'cross-site']), AccessDeniedHttpException::class];
        yield 'not JSON' => [static fn (self $t): Request => $t->raw('pages=1', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']), UnsupportedMediaTypeHttpException::class];
        yield 'too large' => [static fn (self $t): Request => $t->raw('{"x":"' . str_repeat('a', WikiTreeBulkController::MAX_BODY) . '"}'), BadRequestHttpException::class];
        yield 'invalid JSON' => [static fn (self $t): Request => $t->raw('{'), BadRequestHttpException::class];
        yield 'a list' => [static fn (self $t): Request => $t->raw('[1]'), BadRequestHttpException::class];
        yield 'no pages' => [static fn (self $t): Request => $t->post([]), BadRequestHttpException::class];
        yield 'empty pages' => [static fn (self $t): Request => $t->post(['pages' => []]), BadRequestHttpException::class];
        yield 'pages map' => [static fn (self $t): Request => $t->post(['pages' => ['a' => $t->guide->getId()]]), BadRequestHttpException::class];
        yield 'bad id' => [static fn (self $t): Request => $t->post(['pages' => ['../x']]), BadRequestHttpException::class];
        yield 'not a string' => [static fn (self $t): Request => $t->post(['pages' => [1]]), BadRequestHttpException::class];
        yield 'bad parent' => [static fn (self $t): Request => $t->post(['pages' => [$t->guide->getId()], 'parent' => ['x']]), BadRequestHttpException::class];
    }

    /**
     * @param Closure(self): Request $request
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('badRequests')]
    public function testEveryRequestIsChecked(Closure $request, string $exception): void
    {
        $controller = $this->controller();

        $this->expectException($exception);
        $controller->bulk($request($this), 'eng', 'move');
    }

    public function testMoreThanTheMaximumIsRefused(): void
    {
        $response = $this->controller(maxBatch: 2)->bulk($this->post(['pages' => [$this->guide->getId(), $this->ops->getId(), $this->run->getId()]]), 'eng', 'archive');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('too_many', $this->json($response)['error']);
        self::assertFalse($this->guide->isArchived());
    }

    // --- archive ----------------------------------------------------------------------------------------------------

    public function testArchiveTakesEveryPageAndAnnouncesEachAfterTheCommit(): void
    {
        $response = $this->controller()->bulk($this->post(['pages' => [$this->guide->getId(), $this->run->getId(), $this->guide->getId()]]), 'eng', 'archive');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $data = $this->json($response);
        self::assertSame(['archive', 2, [$this->guide->getId(), $this->run->getId()]], [$data['action'], $data['count'], $data['pages']]);
        self::assertSame('wiki.tree_bulk.done.archive', $data['message']);
        self::assertTrue($this->guide->isArchived());
        self::assertTrue($this->run->isArchived());
        $bulk = $this->bulkEvents();
        self::assertCount(2, $bulk);
        self::assertSame([[1, 2, $this->guide->getId(), 'Guide'], [2, 2, $this->run->getId(), 'Runbooks']], array_map(static fn (WikiTreeBulkActionEvent $e): array => [$e->position, $e->total, $e->pageId, $e->title], $bulk));
        self::assertSame($bulk[0]->operationId, $bulk[1]->operationId);
        self::assertSame(WikiTreeBulkAction::Archive, $bulk[0]->action);
        self::assertSame($this->space->getId(), $bulk[0]->spaceId);
        self::assertNull($bulk[0]->toParentId);
        self::assertSame($this->user, $bulk[0]->actor);
        self::assertSame(['wiki.tree_bulk.done.archive'], $this->flashes());
        // The pages' own events, also after the commit.
        self::assertCount(2, array_filter($this->events, static fn (array $e): bool => $e[0] === WikiEvents::PAGE_ARCHIVED));
    }

    public function testOneForbiddenPageRefusesTheWholeActionAndIsNamed(): void
    {
        $response = $this->controller(denyOn: [WikiAction::Archive, $this->run])->bulk($this->post(['pages' => [$this->guide->getId(), $this->run->getId()]]), 'eng', 'archive');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'forbidden', 'message' => 'wiki.tree_bulk.error.forbidden.archive', 'page' => $this->run->getId(), 'title' => 'Runbooks'], $this->json($response));
        self::assertFalse($this->guide->isArchived());
        self::assertSame([], $this->bulkEvents());
    }

    public function testWithoutTheRoleTheFirstPageIsNamed(): void
    {
        $response = $this->controller(roles: ['archive' => false])->bulk($this->post(['pages' => [$this->guide->getId(), $this->run->getId()]]), 'eng', 'delete');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame($this->guide->getId(), $this->json($response)['page']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unseen(): iterable
    {
        yield 'missing' => ['missing'];
        yield 'hidden' => ['hidden'];
        yield 'below a hidden page' => ['plan'];
        yield 'archived' => ['archived'];
        yield 'other wiki' => ['foreign'];
        yield 'uppercase twin' => ['upper'];
    }

    /**
     * A page the person may not see (or that is gone) refuses everything with the same 404, never naming it.
     */
    #[DataProvider('unseen')]
    public function testAnUnseenPageIsNotFoundAndNeverNamed(string $which): void
    {
        $id = match ($which) {
            'missing'  => '00000000-0000-4000-8000-000000000000',
            'hidden'   => $this->hidden->getId(),
            'plan'     => $this->plan->getId(),
            'archived' => $this->archivedPage()->getId(),
            'foreign'  => $this->foreign()->getId(),
            default    => strtoupper($this->guide->getId()),
        };

        $response = $this->controller()->bulk($this->post(['pages' => [$this->guide->getId(), $id]]), 'eng', 'archive');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'not_found', 'message' => 'wiki.tree_bulk.error.not_found'], $this->json($response));
        self::assertFalse($this->guide->isArchived());
    }

    public function testAConflictHalfWayRollsEverythingBackWithoutEvents(): void
    {
        $calls = 0;
        $pages = $this->createMock(WikiPageServiceInterface::class);
        $pages->method('archive')->willReturnCallback(function (WikiPage $page, ?object $actor) use (&$calls): void {
            if (++$calls === 2) {
                throw new WikiPageArchivedException('Gone meanwhile.');
            }
            $this->service->archive($page, $actor);
        });

        $response = $this->controller(pageService: $pages)->bulk($this->post(['pages' => [$this->guide->getId(), $this->run->getId()]]), 'eng', 'archive');

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('CONFLICT_001', $response->headers->get('X-Conflict-Code'));
        self::assertSame(['error' => 'conflict', 'code' => 'CONFLICT_001'], array_intersect_key($this->json($response), ['error' => 1, 'code' => 1]));
        self::assertNull($this->archivedAt($this->guide));
        self::assertSame([], $this->bulkEvents());
        self::assertSame([], $this->flashes());
    }

    public function testALockConflictAnswersTheConflictPolicy(): void
    {
        $pages = $this->createStub(WikiPageServiceInterface::class);
        $pages->method('archive')->willThrowException(new TransientStorageFailure(2));

        $response = $this->controller(pageService: $pages)->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'archive');

        self::assertSame(409, $response->getStatusCode());
        self::assertNotNull($response->headers->get('X-Conflict-Code'));
    }

    public function testAnArchiveByAnotherRequestMeanwhileIsAConflictForTheWholeSelection(): void
    {
        // Audit ZLF-L-2: another request archives Runbooks after the check, while this one archives Guide (this request
        // still holds Runbooks as active): the archive of Runbooks would be a silent no-op.
        $connection = $this->em->getConnection();
        $runId      = $this->run->getId();
        $pages      = $this->createMock(WikiPageServiceInterface::class);
        $pages->expects(self::once())->method('archive')->willReturnCallback(static function () use ($connection, $runId): void {
            $connection->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2026-12-16 10:00:00', $runId]);
        });

        $response = $this->controller(pageService: $pages)->bulk($this->post(['pages' => [$this->guide->getId(), $this->run->getId()]]), 'eng', 'archive');

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('CONFLICT_001', $response->headers->get('X-Conflict-Code'));
        self::assertSame(['conflict', 'CONFLICT_001'], [$this->json($response)['error'], $this->json($response)['code']]);
        self::assertSame([], $this->events);
    }

    public function testTheBulkRouteIsRateLimitedPerUser(): void
    {
        $limiter    = new RateLimiterFactory(['id' => 'bulk', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
        $controller = $this->controller(limiter: $limiter);

        self::assertSame(200, $controller->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'parents')->getStatusCode());
        $limited = $controller->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'archive');
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame(['error' => 'rate_limited', 'message' => 'wiki.tree_bulk.error.rate_limited'], $this->json($limited));
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        self::assertSame('no-store, private', $limited->headers->get('Cache-Control'));
        self::assertFalse($this->guide->isArchived());
    }

    public function testTheBodyIsReadUpToTheLimitOnly(): void
    {
        $body    = '{"pages":["' . $this->guide->getId() . '"],"_token":"' . str_repeat(' ', WikiTreeBulkController::MAX_BODY) . '"}';
        $request = $this->raw($body);

        $this->expectException(BadRequestHttpException::class);
        $this->controller()->bulk($request, 'eng', 'archive');
    }

    // --- delete -----------------------------------------------------------------------------------------------------

    public function testDeleteCountsThenMovesTheTopMostPagesToTheTrash(): void
    {
        $child      = $this->page('Child', $this->guide);
        $controller = $this->controller();
        $ids        = [$this->run->getId(), $this->guide->getId(), $child->getId()];

        $preview = $controller->bulk($this->post(['pages' => $ids, 'preview' => true]), 'eng', 'delete');
        // Runbooks + Guide + Child; Child is under Guide (taken once).
        self::assertSame(['delete', 3, [$this->run->getId(), $this->guide->getId()]], [$this->json($preview)['action'], $this->json($preview)['count'], $this->json($preview)['pages']]);
        self::assertSame('wiki.tree_bulk.delete_confirm', $this->json($preview)['message']);
        self::assertSame([], $this->bulkEvents());

        $response = $controller->bulk($this->post(['pages' => $ids]), 'eng', 'delete');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $this->json($response)['count']);
        self::assertCount(2, $this->bulkEvents());
        self::assertCount(2, array_filter($this->events, static fn (array $event): bool => $event[0] === WikiEvents::PAGE_TRASHED));
        // One trash batch per top-most page, written under one space lock.
        $entries = $this->em->getRepository(WikiTrashEntry::class)->findAll();
        self::assertCount(3, $entries);
        self::assertCount(2, array_unique(array_map(static fn (WikiTrashEntry $entry): string => $entry->getBatchId(), $entries)));
        self::assertTrue($child->isArchived());
    }

    public function testDeleteRefusesASubTreeWithPagesThePersonMayNotSeeOrDelete(): void
    {
        // Audit ZLF-I-1: Secret (under Operations) is hidden; up to 2.11 it went to the trash with its parent, uncounted.
        foreach ([true, false] as $preview) {
            $response = $this->controller()->bulk($this->post(['pages' => [$this->guide->getId(), $this->ops->getId()], 'preview' => $preview]), 'eng', 'delete');
            self::assertSame(403, $response->getStatusCode());
            self::assertSame(['error' => 'forbidden_subtree', 'message' => 'wiki.tree_bulk.error.forbidden_subtree', 'page' => $this->ops->getId(), 'title' => 'Operations'], $this->json($response));
        }

        // A sub-page that is archived is read by the trash under the space lock only: the same refusal from there.
        $old = $this->page('Old', $this->guide);
        $this->service->archive($old);
        $locked = $this->controller(denyOn: [WikiAction::Delete, $old])->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'delete');
        self::assertSame(403, $locked->getStatusCode());
        self::assertSame(['forbidden_subtree', $this->guide->getId()], [$this->json($locked)['error'], $this->json($locked)['page']]);
        self::assertFalse($this->guide->isArchived());
        self::assertSame([], $this->em->getRepository(WikiTrashEntry::class)->findAll());
        self::assertSame([], $this->bulkEvents());
    }

    // --- move -------------------------------------------------------------------------------------------------------

    public function testMoveUnderAParentAndToTheTopLevel(): void
    {
        $controller = $this->controller();

        $response = $controller->bulk($this->post(['pages' => [$this->run->getId(), $this->ops->getId()], 'parent' => $this->guide->getId()]), 'eng', 'move');
        self::assertSame(200, $response->getStatusCode());
        // Runbooks moves with Operations.
        self::assertSame([$this->ops->getId()], $this->json($response)['pages']);
        self::assertSame($this->guide, $this->ops->getParent());
        self::assertSame($this->ops, $this->run->getParent());
        $events = $this->bulkEvents();
        self::assertCount(1, $events);
        self::assertSame($this->guide->getId(), $events[0]->toParentId);

        $root = $controller->bulk($this->post(['pages' => [$this->ops->getId()], 'parent' => null]), 'eng', 'move');
        self::assertSame(200, $root->getStatusCode());
        self::assertNull($this->ops->getParent());

        // Under a page two levels down (its ancestors are walked, none is selected).
        $deep = $controller->bulk($this->post(['pages' => [$this->guide->getId()], 'parent' => $this->run->getId()]), 'eng', 'move');
        self::assertSame(200, $deep->getStatusCode());
        self::assertSame($this->run, $this->guide->getParent());
    }

    /**
     * Audit ZLF-v-L-1: the second page of a batch lands after the first one, not between the existing siblings (an
     * earlier move of the batch changed positions after the tree was read).
     */
    public function testABatchMovedTogetherKeepsTheExistingSiblingsFirst(): void
    {
        $first  = $this->page('C1', $this->guide);
        $second = $this->page('C2', $this->guide);
        $p1     = $this->page('P1');
        $p2     = $this->page('P2');
        $drill  = $this->page('Drills', $this->ops);
        // The moved pages come before the parent's children in the tree read (position, then id).
        foreach ([[$p1, 50], [$p2, 60], [$first, 100], [$second, 200], [$this->run, 10], [$drill, 20], [$this->ops, 100], [$this->guide, 200], [$this->hidden, 300]] as [$page, $position]) {
            $page->setPosition($position);
        }
        $this->em->flush();
        $controller = $this->controller();

        $under = $controller->bulk($this->post(['pages' => [$p1->getId(), $p2->getId()], 'parent' => $this->guide->getId()]), 'eng', 'move');
        self::assertSame(200, $under->getStatusCode());
        self::assertSame(['C1', 'C2', 'P1', 'P2'], $this->childTitles($this->guide));

        $root = $controller->bulk($this->post(['pages' => [$this->run->getId(), $drill->getId()], 'parent' => null]), 'eng', 'move');
        self::assertSame(200, $root->getStatusCode());
        // At the end of the siblings the user can see (Hidden is not readable and keeps its place last).
        self::assertSame(['Operations', 'Guide', 'Runbooks', 'Drills', 'Hidden'], $this->childTitles(null));
    }

    public function testMoveUnderASelectedPageOrBelowOneIsInvalid(): void
    {
        $response = $this->controller()->bulk($this->post(['pages' => [$this->ops->getId()], 'parent' => $this->run->getId()]), 'eng', 'move');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('invalid_parent', $this->json($response)['error']);
        self::assertSame($this->ops, $this->run->getParent());
    }

    public function testMoveUnderAForbiddenParentOrToAForbiddenTopLevel(): void
    {
        $parent = $this->controller(denyOn: [WikiAction::Edit, $this->guide])->bulk($this->post(['pages' => [$this->run->getId()], 'parent' => $this->guide->getId()]), 'eng', 'move');
        self::assertSame(403, $parent->getStatusCode());
        self::assertSame([$this->guide->getId(), 'wiki.tree_bulk.error.forbidden_parent'], [$this->json($parent)['page'], $this->json($parent)['message']]);

        $root = $this->controller(denyOn: [WikiAction::Edit, null])->bulk($this->post(['pages' => [$this->run->getId()], 'parent' => null]), 'eng', 'move');
        self::assertSame(403, $root->getStatusCode());
        self::assertSame('wiki.tree_bulk.error.forbidden_root', $this->json($root)['message']);
        self::assertArrayNotHasKey('page', $this->json($root));

        $page = $this->controller(denyOn: [WikiAction::Edit, $this->run])->bulk($this->post(['pages' => [$this->run->getId()], 'parent' => $this->guide->getId()]), 'eng', 'move');
        self::assertSame('wiki.tree_bulk.error.forbidden.move', $this->json($page)['message']);
    }

    public function testTheMoversRefusals(): void
    {
        $deep = $this->controller(maxDepth: 1)->bulk($this->post(['pages' => [$this->guide->getId()], 'parent' => $this->ops->getId()]), 'eng', 'move');
        self::assertSame(422, $deep->getStatusCode());
        self::assertSame('too_deep', $this->json($deep)['error']);

        foreach (['cycle' => 422, 'stale' => 409] as $reason => $status) {
            $response = $this->controller(onLock: static fn (): never => throw new WikiPageMoveException($reason))->bulk($this->post(['pages' => [$this->guide->getId()], 'parent' => $this->ops->getId()]), 'eng', 'move');
            self::assertSame($status, $response->getStatusCode(), $reason);
        }
        self::assertSame([], $this->bulkEvents());
    }

    public function testParentsListsWhereTheSelectionMayGo(): void
    {
        $response = $this->controller(denyOn: [WikiAction::Edit, $this->guide])->bulk($this->post(['pages' => [$this->ops->getId()]]), 'eng', 'parents');

        self::assertSame(200, $response->getStatusCode());
        // Not Operations nor what is below it (a cycle), not Hidden / Plan (unreadable), not Guide (no Edit).
        self::assertSame(['parents' => [], 'root' => true], $this->json($response));

        $some = $this->controller(maxTreePages: 1)->bulk($this->post(['pages' => [$this->run->getId()]]), 'eng', 'parents');
        // The first page of the tree only (Guide comes before Operations).
        self::assertSame([['id' => $this->guide->getId(), 'label' => 'Guide', 'depth' => 0]], $this->json($some)['parents']);
    }

    public function testParentsNamesAPageThatMayNotMove(): void
    {
        $response = $this->controller(denyOn: [WikiAction::Edit, $this->ops])->bulk($this->post(['pages' => [$this->run->getId()]]), 'eng', 'parents');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame($this->run->getId(), $this->json($response)['page']);
    }

    // --- export -----------------------------------------------------------------------------------------------------

    public function testExportTakesTheReadableSubTreesOnly(): void
    {
        $response = $this->controller()->bulk($this->post(['pages' => [$this->run->getId(), $this->ops->getId()]]), 'eng', 'export');

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('2', $response->headers->get('X-Wiki-Exported-Pages'));
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertStringContainsString('eng-selection-', (string) $response->headers->get('Content-Disposition'));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($response->getFile()->getPathname()));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        $joined = implode("\n", $names);
        self::assertStringContainsString('operations.md', $joined);
        self::assertStringContainsString('runbooks.md', $joined);
        self::assertStringNotContainsString('secret', $joined);
        self::assertStringNotContainsString('guide', $joined);
        self::assertCount(2, $this->bulkEvents());
        @unlink($response->getFile()->getPathname());

        $notion = $this->controller()->bulk($this->post(['pages' => [$this->guide->getId()], 'format' => 'notion']), 'eng', 'export');
        self::assertInstanceOf(BinaryFileResponse::class, $notion);
        self::assertStringContainsString('-notion-', (string) $notion->headers->get('Content-Disposition'));
        @unlink($notion->getFile()->getPathname());
    }

    public function testExportNeedsTheExportRights(): void
    {
        $response = $this->controller(roles: ['export' => false])->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'export');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'forbidden', 'message' => 'wiki.tree_bulk.error.forbidden_space'], $this->json($response));
    }

    // --- the service on its own ------------------------------------------------------------------------------------

    public function testTheServicesTakeEmptyListsAsNothingToDo(): void
    {
        $repository = new DoctrineOrmWikiPageRepository($this->em);
        self::assertSame([], (new WikiTrashService($repository, new DoctrineOrmWikiTrashRepository($this->em), $repository, new EventDispatcher()))->deleteMany([]));
        self::assertSame([], (new WikiPageMover($repository, $repository))->moveMany([], null, 0));
    }

    public function testTheExportArchiveIsRemovedEvenIfTheDownloadNeverEnds(): void
    {
        $archives = new WikiArchiveHelper();
        $bulk     = new WikiTreeBulk(
            new DoctrineOrmWikiPageRepository($this->em),
            $this->guard(),
            $this->access(),
            new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            new WikiEventDeferral(),
            new EventDispatcher(),
            exporter: $this->exporter(),
            archives: $archives,
        );

        $result = $bulk->export($this->user, $this->space, [$this->guide], WikiInterchangeFormat::Notion);
        self::assertFileExists($result['path']);
        // Audit ZLF-I-6: an aborted download skips deleteFileAfterSend(); the helper's reset (worker) or shutdown removes it.
        $archives->reset();
        self::assertFileDoesNotExist($result['path']);
    }

    public function testTheServiceSelectsAPageOnce(): void
    {
        self::assertSame([$this->guide, $this->run], $this->bulk()->select($this->user, $this->space, [$this->guide->getId(), $this->run->getId(), $this->guide->getId()]));
    }

    public function testTheServiceWithoutItsCollaborators(): void
    {
        $bulk = $this->bulk(export: false, trash: false, mover: false, pageService: false);

        foreach (WikiTreeBulkAction::cases() as $action) {
            self::assertFalse($bulk->supports($action));
        }
        self::assertNull($bulk->parent($this->user, $this->space, null));
        $this->expectException(WikiTreeBulkRefusedException::class);
        $bulk->export($this->user, $this->space, [$this->guide], WikiInterchangeFormat::Notion);
    }

    public function testAFailedExportLeavesNoFilesBehind(): void
    {
        $failing = $this->createStub(WikiPageRepositoryInterface::class);
        $failing->method('findActiveBySpace')->willThrowException(new RuntimeException('Disk gone.'));
        $bulk = new WikiTreeBulk(
            new DoctrineOrmWikiPageRepository($this->em),
            $this->guard(),
            $this->access(),
            new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            new WikiEventDeferral(),
            new EventDispatcher(),
            exporter: new WikiDocumentExporter($failing, new WikiPageTreeBuilder(), new WikiMarkdownConverter(), new WikiFrontMatterParser()),
            archives: new WikiArchiveHelper(),
        );
        $before = glob(sys_get_temp_dir() . '/wiki-bulk-export-*') ?: [];

        try {
            $bulk->export($this->user, $this->space, [$this->guide], WikiInterchangeFormat::Notion);
            self::fail('The export should fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Disk gone.', $exception->getMessage());
        }
        self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-bulk-export-*') ?: []);
        self::assertSame([], $this->bulkEvents());
    }

    /** 2.17.0: a request killed while it writes the pages leaves nothing either: the directory is removed at its end. */
    public function testAKilledExportLeavesNoPagesBehind(): void
    {
        $archives = new WikiArchiveHelper();
        $pending  = [];
        $pages    = $this->createStub(WikiPageRepositoryInterface::class);
        $pages->method('findActiveBySpace')->willReturnCallback(static function () use ($archives, &$pending): array {
            $pending = array_keys((new ReflectionProperty($archives, 'pendingRemovals'))->getValue($archives));

            throw new RuntimeException('Killed.');
        });
        $bulk = new WikiTreeBulk(
            new DoctrineOrmWikiPageRepository($this->em),
            $this->guard(),
            $this->access(),
            new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            new WikiEventDeferral(),
            new EventDispatcher(),
            exporter: new WikiDocumentExporter($pages, new WikiPageTreeBuilder(), new WikiMarkdownConverter(), new WikiFrontMatterParser()),
            archives: $archives,
        );

        try {
            $bulk->export($this->user, $this->space, [$this->guide], WikiInterchangeFormat::Notion);
            self::fail('The export should fail.');
        } catch (RuntimeException) {
        }
        self::assertCount(1, $pending);
        self::assertMatchesRegularExpression('#/wiki-bulk-export-[0-9a-f]{16}$#', $pending[0]);
    }

    public function testTheExportNeedsTheArchiveHelper(): void
    {
        $bulk = new WikiTreeBulk(
            new DoctrineOrmWikiPageRepository($this->em),
            $this->guard(),
            $this->access(),
            new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            new WikiEventDeferral(),
            new EventDispatcher(),
            exporter: $this->exporter(),
        );

        $this->expectException(WikiTreeBulkRefusedException::class);
        $bulk->export($this->user, $this->space, [$this->guide], WikiInterchangeFormat::Notion);
    }

    public function testTopMostKeepsEveryPageOfAnArchive(): void
    {
        self::assertSame([$this->ops, $this->run], WikiTreeBulk::topmost(WikiTreeBulkAction::Archive, [$this->ops, $this->run]));
        self::assertSame([$this->ops], WikiTreeBulk::topmost(WikiTreeBulkAction::Move, [$this->ops, $this->run]));
    }

    public function testTheEventCarriesTheActorReference(): void
    {
        $this->controller()->bulk($this->post(['pages' => [$this->guide->getId()]]), 'eng', 'archive');

        $event = $this->bulkEvents()[0];
        self::assertNotNull($event->actorRef());
        self::assertSame($event->actorRef()->id, $event->actorId());
    }

    // --- helpers ----------------------------------------------------------------------------------------------------

    private function page(string $title, ?WikiPage $parent = null): WikiPage
    {
        return $this->service->create($this->space, $title, '<p>' . $title . '</p>', $this->user, $parent);
    }

    /**
     * @return list<string> the titles of the parent's active children (null: the top level), by position
     */
    private function childTitles(?WikiPage $parent): array
    {
        $children = array_values(array_filter(
            (new DoctrineOrmWikiPageRepository($this->em))->findActiveBySpace($this->space),
            static fn (WikiPage $page): bool => $page->getParent() === $parent,
        ));
        usort($children, static fn (WikiPage $a, WikiPage $b): int => $a->getPosition() <=> $b->getPosition());

        return array_map(static fn (WikiPage $page): string => $page->getTitle(), $children);
    }

    private function archivedPage(): WikiPage
    {
        $page = $this->page('Archived');
        $this->service->archive($page);

        return $page;
    }

    private function foreign(): WikiPage
    {
        $other = new WikiSpace('ops', 'Ops', WikiSpaceOwnerScope::Team, 't');
        $this->em->persist($other);
        $this->em->flush();

        return $this->service->create($other, 'Foreign', '<p>x</p>', $this->user);
    }

    private function archivedAt(WikiPage $page): mixed
    {
        $table = $this->em->getClassMetadata(WikiPage::class)->getTableName();

        return $this->em->getConnection()->fetchOne('SELECT archived_at FROM ' . $table . ' WHERE id = ?', [$page->getId()]);
    }

    /** @return list<WikiTreeBulkActionEvent> */
    private function bulkEvents(): array
    {
        $events = [];
        foreach ($this->events as [$name, $event]) {
            if ($name === WikiEvents::PAGE_BULK_ACTION && $event instanceof WikiTreeBulkActionEvent) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param array{0: WikiAction, 1: WikiPage|null}|null $denyOn
     */
    private function guard(?array $denyOn = null): WikiSpaceGuard
    {
        $hidden = [$this->secret->getId() => true, $this->hidden->getId() => true];

        return new WikiSpaceGuard(new FixedSpaceLocator($this->space), new CallbackSpaceAccessChecker(static fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => !($action === WikiAction::View && $page instanceof WikiPage && isset($hidden[$page->getId()]))
            && !($denyOn !== null && $action === $denyOn[0] && $page === $denyOn[1])));
    }

    /**
     * @param array{edit?: bool, archive?: bool, export?: bool} $roles
     */
    private function access(array $roles = []): WikiAccessCheckerInterface
    {
        $access = $this->createStub(WikiAccessCheckerInterface::class);
        $access->method('canEdit')->willReturn($roles['edit'] ?? true);
        $access->method('canArchive')->willReturn($roles['archive'] ?? true);
        $access->method('canExport')->willReturn($roles['export'] ?? true);

        return $access;
    }

    private function exporter(): WikiDocumentExporter
    {
        return new WikiDocumentExporter(new DoctrineOrmWikiPageRepository($this->em), new WikiPageTreeBuilder(), new WikiMarkdownConverter(), new WikiFrontMatterParser());
    }

    /**
     * @param array{edit?: bool, archive?: bool, export?: bool} $roles
     * @param array{0: WikiAction, 1: WikiPage|null}|null $denyOn
     */
    private function bulk(
        array $roles = [],
        ?array $denyOn = null,
        bool $export = true,
        bool $trash = true,
        bool $mover = true,
        WikiPageServiceInterface|bool $pageService = true,
        int $maxDepth = 10,
        ?Closure $onLock = null,
        int $maxTreePages = 500,
    ): WikiTreeBulk {
        $repository = new DoctrineOrmWikiPageRepository($this->em);
        $dispatcher = new EventDispatcher();
        foreach ([WikiEvents::PAGE_BULK_ACTION, WikiEvents::PAGE_ARCHIVED, WikiEvents::PAGE_MOVED, WikiEvents::PAGE_TRASHED] as $name) {
            $dispatcher->addListener($name, function (object $event) use ($name): void {
                $this->events[] = [$name, $event];
            });
        }
        $deferral = new WikiEventDeferral();
        $runner   = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $writer   = $onLock instanceof Closure ? new class($repository, $onLock) implements WikiPageTreeWriterInterface {
            public function __construct(private readonly WikiPageTreeWriterInterface $inner, private readonly Closure $onLock)
            {
            }

            public function beginSpaceTransaction(WikiSpace $space): void
            {
                $this->inner->beginSpaceTransaction($space);
                ($this->onLock)();
            }

            public function commitSpaceTransaction(): void
            {
                $this->inner->commitSpaceTransaction();
            }

            public function rollbackSpaceTransaction(): void
            {
                $this->inner->rollbackSpaceTransaction();
            }
        } : $repository;
        $service = $pageService instanceof WikiPageServiceInterface ? $pageService : new WikiPageService($repository, new DoctrineOrmWikiPageRevisionRepository($this->em), new WikiSlugger(), new WikiHtmlSanitizer(), $dispatcher, deferral: $deferral);

        return new WikiTreeBulk(
            $repository,
            $this->guard($denyOn),
            $this->access($roles),
            $runner,
            $deferral,
            $dispatcher,
            pageService: $pageService === false ? null : $service,
            trash: $trash ? new WikiTrashService($repository, new DoctrineOrmWikiTrashRepository($this->em), $repository, $dispatcher, deferral: $deferral) : null,
            mover: $mover ? new WikiPageMover($repository, $writer, $dispatcher, $maxDepth, $deferral) : null,
            exporter: $export ? $this->exporter() : null,
            archives: $export ? new WikiArchiveHelper() : null,
            maxTreePages: $maxTreePages,
        );
    }

    /**
     * @param array{edit?: bool, archive?: bool, export?: bool} $roles
     * @param array{0: WikiAction, 1: WikiPage|null}|null $denyOn
     */
    private function controller(
        array $roles = [],
        ?array $denyOn = null,
        bool $export = true,
        int $maxBatch = 100,
        bool $trusted = true,
        ?WikiPageServiceInterface $pageService = null,
        int $maxDepth = 10,
        ?Closure $onLock = null,
        int $maxTreePages = 500,
        ?RateLimiterFactory $limiter = null,
    ): WikiTreeBulkController {
        $controller = new WikiTreeBulkController(
            $this->guard($denyOn),
            $this->bulk($roles, $denyOn, $export, pageService: $pageService ?? true, maxDepth: $maxDepth, onLock: $onLock, maxTreePages: $maxTreePages),
            $maxBatch,
            $trusted ? null : new WikiTokenGuard(new RequestStack([new Request()])),
            rateLimiter: $limiter,
        );
        $this->container = WikiControllerContainerBuilder::bind($controller, $this->user);

        return $controller;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|null> $server
     */
    public function post(array $body, array $server = []): Request
    {
        $body['_token'] ??= WikiControllerContainerBuilder::csrfToken($this->container ?? WikiControllerContainerBuilder::bind($this->controller(), $this->user), WikiTreeController::csrfTokenId($this->space));

        return $this->raw(json_encode($body, JSON_THROW_ON_ERROR), $server);
    }

    /**
     * @param array<string, string|null> $server
     */
    public function raw(string $content, array $server = []): Request
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'];
        $request = Request::create('http://localhost/', 'POST', [], [], [], [], $content);
        foreach ($server as $key => $value) {
            if ($value === null) {
                $request->headers->remove(str_replace('_', '-', substr($key, 5)));
            } elseif ($key === 'CONTENT_TYPE') {
                $request->headers->set('Content-Type', $value);
            } else {
                $request->headers->set(str_replace('_', '-', substr($key, 5)), $value);
            }
        }

        return $request;
    }

    /** @return list<mixed> */
    private function flashes(): array
    {
        $stack   = $this->container?->get('request_stack');
        $session = $stack instanceof RequestStack ? $stack->getSession() : null;

        return $session instanceof FlashBagAwareSessionInterface ? array_values($session->getFlashBag()->get('success')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        /* @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
