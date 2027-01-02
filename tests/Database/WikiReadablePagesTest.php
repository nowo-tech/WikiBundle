<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\LinkPicker\WikiTenantPathsLinkTenantResolver;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccessStore;
use Nowo\WikiBundle\QuickAccess\WikiReadablePageLink;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function range;
use function str_starts_with;

/**
 * 2.18 (#601): {@see WikiQuickAccess::readablePages()} on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL, MariaDB
 * and PostgreSQL: the page view's read rule (role gate; a listed, viewable, live space; View on the page and every
 * ancestor; a live page), each exclusion dropped silently, the input order, duplicates, the null icon, the query plan
 * (one query for roots, then one per ancestor level whatever the number of pages, never a whole space's tree: audit
 * ZVV-L5) and a long-lived worker: the same services called twice with access and rows changed in between.
 */
final class WikiReadablePagesTest extends TestCase
{
    private EntityManager $em;

    private RecordingLogger $sql;

    private WikiSpace $eng;

    private WikiSpace $ops;

    /** @var list<string> page slugs the checker hides */
    private array $hidden = [];

    /** @var list<string> space slugs the checker refuses */
    private array $deniedSpaces = [];

    /** @var list<WikiSpace> spaces the resolver lists */
    private array $listed = [];

    private bool $canList = true;

    /** @var int the space checker's calls */
    private int $checks = 0;

    protected function setUp(): void
    {
        $this->sql = new RecordingLogger();
        $this->em  = WikiTestDatabase::create($this->sql);
        $this->eng = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        // Another tenant: readablePages() is not bounded to one.
        $this->ops = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 'team-9');
        $this->em->persist($this->eng);
        $this->em->persist($this->ops);
        $this->em->flush();
        $this->listed = [$this->eng, $this->ops];
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testTheReadRuleTheOrderDuplicatesAndTheIcon(): void
    {
        $a = $this->page($this->eng, 'a');
        $a->setIcon('tabler:star');
        $b                  = $this->page($this->eng, 'b');
        $c                  = $this->page($this->eng, 'c', $a);
        $hidden             = $this->page($this->eng, 'hidden');
        $underHidden        = $this->page($this->eng, 'under-hidden', $this->page($this->eng, 'mid', $hidden));
        $archived           = $this->page($this->eng, 'archived');
        $trashed            = $this->page($this->eng, 'trashed');
        $foreign            = $this->page($this->ops, 'foreign');
        $unlisted           = $this->page($this->space('unlisted', listed: false), 'in-unlisted');
        $denied             = $this->page($this->space('denied'), 'in-denied');
        $archivedIn         = $this->page($this->space('archived-space', archived: true), 'in-archived');
        $trashedIn          = $this->page($this->space('trashed-space', trashed: true), 'in-trashed');
        $this->deniedSpaces = ['denied'];
        $this->hidden       = ['hidden'];
        $archived->archive();
        // A page in the trash is archived too.
        $trashed->archive();
        $this->em->persist(new WikiTrashEntry($trashed, Uuid::generate()->toString(), true, false, new DateTimeImmutable()));
        $this->em->flush();

        $ids   = [$b->getId(), '00000000-0000-4000-8000-000000000000', $a->getId(), $hidden->getId(), $c->getId(), $b->getId(), $underHidden->getId(), $archived->getId(), $trashed->getId(), $unlisted->getId(), $denied->getId(), $archivedIn->getId(), $trashedIn->getId(), $foreign->getId(), '', 'not-an-id'];
        $links = $this->quick()->readablePages(new TestUser('u-1'), $ids);

        self::assertSame(['b', 'a', 'c', 'foreign'], $this->slugs($links));
        self::assertEquals(new WikiReadablePageLink($a->getId(), 'a', '/wiki/eng/a', $this->eng->getId(), 'Engineering', 'tabler:star'), $links[1]);
        self::assertNull($links[0]->icon);
        self::assertSame('Operations', $links[3]->spaceTitle);
        self::assertSame($this->ops->getId(), $links[3]->spaceId);

        // The role gate, anything but a user, no ids, no readable spaces: nothing.
        $this->canList = false;
        self::assertSame([], $this->quick()->readablePages(new TestUser('u-1'), $ids));
        $this->canList = true;
        self::assertSame([], $this->quick()->readablePages(new stdClass(), $ids));
        self::assertSame([], $this->quick()->readablePages(new TestUser('u-1'), []));
        self::assertSame([], $this->quick(spaces: false)->readablePages(new TestUser('u-1'), $ids));
        self::assertSame([], $this->quick(urls: false)->readablePages(new TestUser('u-1'), $ids));
        $this->listed = [];
        self::assertSame([], $this->quick()->readablePages(new TestUser('u-1'), $ids));
    }

    /**
     * @return iterable<string, array{0: int, 1: int}> ids, depth (0: roots)
     */
    public static function plans(): iterable
    {
        yield '5 roots' => [5, 0];
        yield '500 roots' => [500, 0];
        foreach (range(1, 10) as $depth) {
            yield '5 ids at depth ' . $depth => [5, $depth];
        }
        yield '500 ids at depth 1' => [500, 1];
        yield '500 ids at depth 10' => [500, 10];
    }

    /** One query for roots, then one per ancestor level, whatever the number of pages (one chunk); never the space's tree. */
    #[DataProvider('plans')]
    public function testTheQueryPlan(int $count, int $depth): void
    {
        $parent = null;
        for ($level = 1; $level <= $depth; ++$level) {
            $parent = $this->page($this->eng, 'level-' . $level, $parent, flush: false);
        }
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->page($this->eng, 'leaf-' . $i, $parent, flush: false)->getId();
        }
        // Pages of the same space outside the branch: never read.
        for ($i = 0; $i < 20; ++$i) {
            $this->page($this->eng, 'elsewhere-' . $i, $this->page($this->eng, 'elsewhere-parent-' . $i, flush: false), flush: false);
        }
        $this->em->flush();
        $this->em->clear();
        $this->eng    = $this->em->find(WikiSpace::class, $this->eng->getId()) ?? $this->eng;
        $this->ops    = $this->em->find(WikiSpace::class, $this->ops->getId()) ?? $this->ops;
        $this->listed = [$this->eng, $this->ops];
        $quick        = $this->quick();
        $start        = count($this->sql->sql());
        $this->checks = 0;

        $links = $quick->readablePages(new TestUser('u-1'), $ids);

        self::assertCount($count, $links);
        $queries = array_values(array_filter(array_slice($this->sql->sql(), $start), static fn (string $sql): bool => str_starts_with($sql, 'SELECT')));
        self::assertCount(1 + $depth, $queries);
        foreach ($queries as $sql) {
            self::assertStringNotContainsString('space_id IN', $sql);
        }
        // The space checker: once per listed space, once per page and ancestor walked (decisions reused in the call).
        self::assertSame(2 + $count + $depth, $this->checks);
    }

    /** Ancestors asked for in the same call are not loaded twice; a space in the trash never reaches the rule. */
    public function testAncestorsAskedForAndASpaceInTheTrash(): void
    {
        $parent = $this->page($this->eng, 'parent');
        $child  = $this->page($this->eng, 'child', $parent);
        $this->em->clear();
        $this->eng    = $this->em->find(WikiSpace::class, $this->eng->getId()) ?? $this->eng;
        $this->listed = [$this->eng, $this->ops];
        $quick        = $this->quick();
        $start        = count($this->sql->sql());

        self::assertSame(['child', 'parent'], $this->slugs($quick->readablePages(new TestUser('u-1'), [$child->getId(), $parent->getId()])));
        $queries = array_values(array_filter(array_slice($this->sql->sql(), $start), static fn (string $sql): bool => str_starts_with($sql, 'SELECT')));
        self::assertCount(1, $queries);

        // The store's candidates leave out a page whose space went to the trash, even if the caller passes its id.
        $trashed = $this->space('trashed-space', listed: false, trashed: true);
        $inTrash = $this->page($trashed, 'in-trash');
        $store   = new WikiQuickAccessStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
        self::assertSame([], $store->readablePageCandidates([$inTrash->getId()], [$trashed->getId()]));
        self::assertSame([], $store->readablePageCandidates([], [$trashed->getId()]));
    }

    /**
     * Audit ZVV-L5: branches of different depths share the level queries; past MAX_ANCESTOR_LEVELS the read rule walks
     * on (one query per parent, the same checks), and a parent cycle in the data ends the levels (hidden).
     */
    public function testTheAncestorLevelsAreCappedAndCyclesEnd(): void
    {
        $levels = WikiQuickAccessStore::MAX_ANCESTOR_LEVELS + 2;
        $parent = null;
        for ($level = 1; $level <= $levels; ++$level) {
            $parent = $this->page($this->eng, 'deep-' . $level, $parent, flush: false);
        }
        $deep    = $this->page($this->eng, 'deep-leaf', $parent, flush: false);
        $shallow = $this->page($this->eng, 'shallow-leaf', $this->page($this->eng, 'shallow-parent', flush: false), flush: false);
        $cycleA  = $this->page($this->eng, 'cycle-a', flush: false);
        $cycleB  = $this->page($this->eng, 'cycle-b', $cycleA, flush: false);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET parent_id = ? WHERE id = ?', [$cycleB->getId(), $cycleA->getId()]);
        $this->em->clear();
        $this->eng    = $this->em->find(WikiSpace::class, $this->eng->getId()) ?? $this->eng;
        $this->listed = [$this->eng, $this->ops];
        $quick        = $this->quick();
        $start        = count($this->sql->sql());
        $this->checks = 0;

        $links = $quick->readablePages(new TestUser('u-1'), [$deep->getId(), $shallow->getId(), $cycleB->getId()]);

        self::assertSame(['deep-leaf', 'shallow-leaf'], $this->slugs($links));
        $queries = array_values(array_filter(array_slice($this->sql->sql(), $start), static fn (string $sql): bool => str_starts_with($sql, 'SELECT')));
        // The pages, MAX_ANCESTOR_LEVELS levels, then the two top levels loaded by the walk itself.
        self::assertCount(1 + WikiQuickAccessStore::MAX_ANCESTOR_LEVELS + 2, $queries);
        // Every page and ancestor checked once (the cycle: cycle-b, then cycle-a; cycle-b met again ends the walk).
        self::assertSame(2 + (1 + $levels) + 2 + 2, $this->checks);
    }

    /** A long-lived worker: the same services twice, with access and rows changed between the calls. */
    public function testTwiceOnOneWorkerWithAccessChangedBetween(): void
    {
        $parent = $this->page($this->eng, 'parent');
        $a      = $this->page($this->eng, 'a', $parent);
        $b      = $this->page($this->eng, 'b');
        $c      = $this->page($this->eng, 'c');
        $quick  = $this->quick();
        $viewer = new TestUser('u-1');
        $ids    = [$a->getId(), $b->getId(), $c->getId()];
        self::assertSame(['a', 'b', 'c'], $this->slugs($quick->readablePages($viewer, $ids)));

        // Between the two requests: the parent is hidden from the viewer, another request archives b and renames c
        // (straight in the database: the worker's identity map still holds the old rows), and the space list changes.
        $this->hidden = ['parent'];
        $connection   = $this->em->getConnection();
        $connection->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2026-12-31 10:00:00', $b->getId()]);
        $connection->executeStatement('UPDATE wiki_pages SET title = ? WHERE id = ?', ['Renamed', $c->getId()]);

        $links = $quick->readablePages($viewer, $ids);
        self::assertSame(['c'], $this->slugs($links));
        self::assertSame('Renamed', $links[0]->title);

        // Access back, the page moved to the top level by another request: readable again.
        $this->hidden = [];
        $connection->executeStatement('UPDATE wiki_pages SET archived_at = NULL WHERE id = ?', [$b->getId()]);
        self::assertSame(['a', 'b', 'c'], $this->slugs($quick->readablePages($viewer, $ids)));
        $this->hidden = ['parent'];
        $connection->executeStatement('UPDATE wiki_pages SET parent_id = NULL WHERE id = ?', [$a->getId()]);
        self::assertSame(['a', 'b', 'c'], $this->slugs($quick->readablePages($viewer, $ids)));
        $this->listed = [$this->ops];
        self::assertSame([], $quick->readablePages($viewer, $ids));
    }

    private function quick(bool $spaces = true, bool $urls = true): WikiQuickAccess
    {
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturnCallback(fn (): bool => $this->canList);
        $resolver = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturnCallback(fn (): array => $this->listed);
        $checker = new CallbackSpaceAccessChecker(function (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool {
            ++$this->checks;

            return $action === WikiAction::View
                && !in_array($space->getSlug(), $this->deniedSpaces, true)
                && (!$page instanceof WikiPage || !in_array($page->getSlug(), $this->hidden, true));
        });
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/wiki/' . $parameters['spaceSlug'] . '/' . $parameters['pageSlug']);

        return new WikiQuickAccess(
            new WikiQuickAccessStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0)),
            ['enabled' => true, 'max' => 100, 'shown' => 10],
            ['enabled' => false, 'keep' => 20, 'shown' => 10, 'retention_days' => 90],
            null,
            null,
            $spaces ? new WikiReadableSpaces($roles, $resolver, $checker, new WikiTenantPathsLinkTenantResolver()) : null,
            $urls ? new WikiImportUrls($router, ['page_view' => ['name' => 'nowo_wiki_page_view', 'path' => '/p']]) : null,
        );
    }

    private function space(string $slug, bool $listed = true, bool $archived = false, bool $trashed = false): WikiSpace
    {
        $space = new WikiSpace($slug, $slug, WikiSpaceOwnerScope::Team, 'team-1');
        if ($archived) {
            $space->changeArchived(true);
        }
        if ($trashed) {
            $space->moveToTrash(Uuid::generate()->toString(), null, 0);
        }
        $this->em->persist($space);
        $this->em->flush();
        if ($listed) {
            $this->listed[] = $space;
        }

        return $space;
    }

    private function page(WikiSpace $space, string $slug, ?WikiPage $parent = null, bool $flush = true): WikiPage
    {
        $page = new WikiPage($space, $slug, $slug, $parent);
        $this->em->persist($page);
        if ($flush) {
            $this->em->flush();
        }

        return $page;
    }

    /**
     * @param list<WikiReadablePageLink> $links
     *
     * @return list<string>
     */
    private function slugs(array $links): array
    {
        return array_map(fn (WikiReadablePageLink $link): string => (string) $this->em->find(WikiPage::class, $link->id)?->getSlug(), $links);
    }
}
