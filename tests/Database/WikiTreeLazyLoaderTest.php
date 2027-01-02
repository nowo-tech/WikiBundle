<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Tree\WikiLazyBranch;
use Nowo\WikiBundle\Tree\WikiLazyTree;
use Nowo\WikiBundle\Tree\WikiTreeLazyLoader;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strtoupper;
use function trim;

/**
 * 2.19 (WK-LAZY-TREE, design §2): the open part of the tree on SQLite, MySQL, MariaDB and PostgreSQL — the rendered
 * rows, the disclosures from a readable probe child, the fail-closed cuts, the previous / next window, `tree/children`
 * with its "more" row, every refusal as null — and the constant query budget: the same statements for a small and a
 * large space (REQ-PERF-001).
 */
final class WikiTreeLazyLoaderTest extends TestCase
{
    private EntityManager $em;

    private RecordingLogger $sql;

    private WikiSpace $space;

    /** @var array<string, WikiPage> by title */
    private array $pages = [];

    /** @var list<string> titles the person may not read */
    private array $hidden = [];

    /** The space as the read loaded it. */
    private WikiSpace $loaded;

    /** The current page as the read loaded it. */
    private ?WikiPage $current = null;

    protected function setUp(): void
    {
        $this->sql   = new RecordingLogger();
        $this->em    = WikiTestDatabase::create($this->sql);
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($this->space);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testTheHomeRendersTheRootsWithTheirDisclosures(): void
    {
        $this->small();
        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), []));

        self::assertSame(['r1' => [], 'r2' => [], 'r3' => []], $this->titles($tree->tree));
        self::assertSame(['r1', 'r2'], $this->arrows($tree->parents));
        self::assertFalse($tree->truncated);
        self::assertNull($tree->prev);
        self::assertSame(2, $this->selects(), 'the skeleton and one hydration');
    }

    public function testTheBudgetIsTheSameForALargeSpace(): void
    {
        $this->large();
        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), []));

        self::assertCount(20, $tree->tree);
        self::assertCount(20, $tree->parents);
        self::assertSame(2, $this->selects(), 'the skeleton and one hydration, with 2,220 pages');

        $current = $this->pages['g3.4.5']->getId();
        $tree    = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [], $this->current(), true), $current);
        self::assertSame(2, $this->selects(), 'a page view with the window: still two statements');
        $open = $this->titles($tree->tree);
        self::assertCount(10, $open['r3']);
        self::assertCount(10, $open['r3']['c3.4']);
        self::assertSame([], $open['r3']['c3.4']['g3.4.5']);
        self::assertSame('g3.4.4', $tree->prev?->getTitle());
        self::assertSame('g3.4.6', $tree->next?->getTitle());
    }

    /**
     * Design §10 (ZVX L2): fixtures S (200 pages) and L (2,000) with the same open set and probe, L's extra 1,800 pages
     * only under collapsed rows. The statements of the space home, of the depth-3 page view and of `tree/children` of an
     * open row are the same in S and L, within a fixed budget, and no page is loaded lazily after the hydration.
     */
    public function testTheQueryBudgetIsTheSameForSmallAndLargeSpaces(): void
    {
        $counts = [];
        foreach (['S' => false, 'L' => true] as $name => $large) {
            $this->setUp();
            $this->budgetFixture($large);
            self::assertSame($large ? 2000 : 200, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_pages'));
            $open    = [$this->pages['r2']->getId(), $this->pages['r3']->getId(), $this->pages['r4']->getId()];
            $current = $this->pages['g1.1.1']->getId();

            $home = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), $open));
            self::assertCount(10, $home->tree);
            $counts[$name]['home'] = $this->selects();
            $this->assertNoLazyLoad();

            $view = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), $open, $this->current(), true), $current);
            self::assertSame('g1.1.2', $view->next?->getTitle());
            $counts[$name]['page'] = $this->selects();
            $this->assertNoLazyLoad();

            $branch = $this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['r2']->getId()));
            self::assertCount(10, (array) $branch?->children);
            $counts[$name]['children'] = $this->selects();
            $this->assertNoLazyLoad();
            $this->tearDown();
        }
        $this->setUp();

        self::assertSame($counts['S'], $counts['L']);
        // tree/children reads the parent and its ancestors before the children (audit ZWC-2): one more statement.
        self::assertSame(['home' => 2, 'page' => 2, 'children' => 3], $counts['S'], 'the skeleton and one hydration chunk (two for children)');
    }

    public function testTheFoldStateOpensBranchesAndUnknownIdsAreIgnored(): void
    {
        $this->small();
        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [$this->pages['r1']->getId(), 'no-such-id', 42, strtoupper($this->pages['r2']->getId())]));

        self::assertSame(['r1' => ['c1a' => [], 'c1b' => []], 'r2' => [], 'r3' => []], $this->titles($tree->tree));
        self::assertSame(['c1a', 'c1b', 'r1', 'r2'], $this->arrows($tree->parents));
    }

    public function testNothingIsDerivedFromAnUnreadableRow(): void
    {
        $this->small();
        // r2's only child is hidden: no disclosure; r1 hidden: its sub-tree is gone even when open.
        $this->hidden = ['c2a', 'r1'];
        $tree         = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [$this->pages['r1']->getId(), $this->pages['r2']->getId()]));

        self::assertSame(['r2' => [], 'r3' => []], $this->titles($tree->tree));
        self::assertSame([], $this->arrows($tree->parents));
    }

    public function testACutProbeGivesNoDisclosureAndIsLogged(): void
    {
        $this->small();
        $logger = new RecordingLogger();
        $tree   = $this->read(fn (): WikiLazyTree => $this->loader(probeMax: 2, logger: $logger)->skeleton($this->user(), $this->space(), []));

        self::assertSame(['r1'], $this->arrows($tree->parents), 'r2 is past the probe');
        self::assertCount(1, $logger->records);
        self::assertSame(['bundle' => 'nowo_wiki', 'space_id' => $this->space->getId(), 'probe_max' => 2], $logger->records[0]['context']);
    }

    public function testTheRenderCapShowsTheNoticeOnlyForReadableRows(): void
    {
        $this->small();
        $open = [$this->pages['r1']->getId()];
        $tree = $this->read(fn (): WikiLazyTree => $this->loader(maxTreePages: 4)->skeleton($this->user(), $this->space(), $open));
        self::assertSame(['r1' => ['c1a' => []], 'r2' => [], 'r3' => []], $this->titles($tree->tree));
        self::assertTrue($tree->truncated, 'c1b is readable and left out');

        $this->hidden = ['c1b'];
        self::assertFalse($this->read(fn (): WikiLazyTree => $this->loader(maxTreePages: 4)->skeleton($this->user(), $this->space(), $open))->truncated, 'a cut of hidden rows shows nothing');
        self::assertFalse($this->read(fn (): WikiLazyTree => $this->loader(maxTreePages: 4)->skeleton($this->user(), $this->space(), []))->truncated, 'no open row lost a child');

        // The current path is rendered first, whatever the cap.
        $this->hidden = [];
        $current      = $this->pages['g1b']->getId();
        $tree         = $this->read(fn (): WikiLazyTree => $this->loader(maxTreePages: 3)->skeleton($this->user(), $this->space(), [], $this->current()), $current);
        self::assertSame(['r1' => ['c1b' => ['g1b' => []]]], $this->titles($tree->tree));
        self::assertTrue($tree->truncated);
    }

    public function testTheSkeletonCapIsTheNotice(): void
    {
        $this->small();
        $tree = $this->read(fn (): WikiLazyTree => $this->loader(maxPages: 3)->skeleton($this->user(), $this->space(), []));

        self::assertTrue($tree->truncated);
    }

    public function testTheWindowSkipsHiddenRowsAndStopsAfterItsSize(): void
    {
        $this->large();
        $this->hidden = ['g3.4.4', 'g3.4.6'];
        $current      = $this->pages['g3.4.5']->getId();
        $tree         = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [], $this->current(), true), $current);

        self::assertSame('g3.4.3', $tree->prev?->getTitle());
        self::assertSame('g3.4.7', $tree->next?->getTitle());

        $first = $this->pages['r1']->getId();
        $tree  = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [], $this->current(), true), $first);
        self::assertNull($tree->prev);
        self::assertSame('c1.1', $tree->next?->getTitle());

        $this->hidden = ['r1'];
        $only         = $this->pages['r20']->getId();
        $tree         = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [], $this->current(), true), $only);
        self::assertSame('g19.10.10', $tree->prev?->getTitle());
        self::assertSame('c20.1', $tree->next?->getTitle());
    }

    public function testAParentCycleIsNeitherRenderedNorServed(): void
    {
        $this->small();
        $a = $this->pages['r3'];
        $b = $this->add('loop', $a);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET parent_id = ? WHERE id = ?', [$b->getId(), $a->getId()]);
        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [], $this->current(), true), $a->getId());

        self::assertSame(['r1' => [], 'r2' => []], $this->titles($tree->tree));
        self::assertNull($tree->prev);
        self::assertNull($tree->next);
        self::assertNull($this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $a->getId())));
    }

    public function testChildrenOfARow(): void
    {
        $this->small();
        $branch = $this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['c1b']->getId()));

        self::assertInstanceOf(WikiLazyBranch::class, $branch);
        self::assertSame('c1b', $branch->parent->getTitle());
        self::assertSame(['g1b'], array_map(static fn (WikiPage $p): string => $p->getTitle(), $branch->children));
        self::assertSame([], $branch->parents);
        self::assertFalse($branch->more);
        self::assertSame(3, $branch->level);
        self::assertSame(3, $this->selects(), 'the skeleton, the parent with its ancestors, the children');

        $root = $this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['r1']->getId()));
        self::assertSame(['c1a', 'c1b'], array_map(static fn (WikiPage $p): string => $p->getTitle(), (array) $root?->children));
        self::assertSame([$this->pages['c1a']->getId(), $this->pages['c1b']->getId()], array_keys((array) $root?->parents));
        self::assertSame(2, $root?->level);

        $this->hidden = ['g1a'];
        $root         = $this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['r1']->getId()));
        self::assertSame([$this->pages['c1b']->getId()], array_keys((array) $root?->parents), 'no disclosure from a hidden grandchild');

        $this->hidden = [];
        $logger       = new RecordingLogger();
        $cut          = $this->read(fn (): ?WikiLazyBranch => $this->loader(probeMax: 1, logger: $logger)->children($this->user(), $this->space(), $this->pages['r1']->getId()));
        self::assertSame([$this->pages['c1a']->getId()], array_keys((array) $cut?->parents), 'c1b is past the probe');
        self::assertCount(1, $logger->records);
    }

    public function testEveryRefusalIsNull(): void
    {
        $this->small();
        $other = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 'team-2');
        $this->em->persist($other);
        $elsewhere = new WikiPage($other, 'there', 'There');
        $this->em->persist($elsewhere);
        $archived = $this->add('archived');
        $archived->archive();
        $this->em->flush();

        foreach (['missing' => 'no-such-id', 'other space' => $elsewhere->getId(), 'archived' => $archived->getId(), 'case' => strtoupper($this->pages['r1']->getId())] as $case => $id) {
            self::assertNull($this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $id)), $case);
        }
        $this->hidden = ['r1'];
        self::assertNull($this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['c1b']->getId())), 'a hidden ancestor');
        // Audit ZWC-2: a refused parent reads the skeleton and the parent with its ancestors only, never its children.
        self::assertSame(2, $this->selects());
        self::assertNull($this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $this->pages['r1']->getId())), 'a hidden parent');
        self::assertSame(2, $this->selects());
        self::assertFalse($this->em->getUnitOfWork()->tryGetById($this->pages['c1a']->getId(), WikiPage::class), 'no child was read');
    }

    public function testHiddenRootsDoNotTakePlacesOfTheCap(): void
    {
        // Audit ZWC-1: 650 roots, the first 100 hidden; the cap (500) holds 500 readable roots and the notice shows for
        // the 50 readable roots left out; with 600 roots (500 readable) nothing is left out and no notice shows.
        for ($i = 1; $i <= 650; ++$i) {
            $this->add(sprintf('r%03d', $i), null, $i);
            if ($i <= 100) {
                $this->hidden[] = sprintf('r%03d', $i);
            }
        }
        $this->em->flush();

        $tree   = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), []));
        $titles = array_keys($this->titles($tree->tree));
        self::assertCount(500, $titles);
        self::assertSame(['r101', 'r600'], [$titles[0], $titles[499]]);
        self::assertTrue($tree->truncated, 'readable roots were left out');

        $this->em->getConnection()->executeStatement("UPDATE wiki_pages SET archived_at = CURRENT_TIMESTAMP WHERE title > 'r600'");
        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), []));
        self::assertCount(500, $this->titles($tree->tree));
        self::assertFalse($tree->truncated, 'every readable root is there');

        // Past the over-read (the cap + lazy_probe_max candidates), rows are not known: no notice, one debug line.
        $logger = new RecordingLogger();
        $tree   = $this->read(fn (): WikiLazyTree => $this->loader(maxTreePages: 10, probeMax: 50, logger: $logger)->skeleton($this->user(), $this->space(), []));
        self::assertSame([], $this->titles($tree->tree), 'the 60 candidates are hidden');
        self::assertFalse($tree->truncated);
        self::assertCount(1, $logger->records);
        self::assertSame(['bundle' => 'nowo_wiki', 'space_id' => $this->space->getId(), 'max_tree_pages' => 10], $logger->records[0]['context']);
    }

    public function testTheChildrenCapEndsWithTheMoreRow(): void
    {
        $big = $this->add('big');
        for ($i = 1; $i <= 600; ++$i) {
            $this->add(sprintf('k%03d', $i), $big, $i);
        }
        $this->em->flush();

        $branch = $this->read(fn (WikiTreeLazyLoader $loader): ?WikiLazyBranch => $loader->children($this->user(), $this->space(), $big->getId()));
        self::assertTrue($branch?->more);
        self::assertCount(WikiTreeLazyLoader::MAX_CHILDREN - 1, (array) $branch?->children);
        self::assertSame('k499', $branch?->children[498]->getTitle());
        self::assertLessThanOrEqual(4, $this->selects(), 'the skeleton, the parent, two hydration chunks');

        $small = $this->read(fn (): ?WikiLazyBranch => $this->loader(maxTreePages: 10)->children($this->user(), $this->space(), $big->getId()));
        self::assertTrue($small?->more);
        self::assertCount(9, (array) $small?->children);

        // Hidden rows past the cap: no "more".
        $this->hidden = [];
        for ($i = 11; $i <= 600; ++$i) {
            $this->hidden[] = sprintf('k%03d', $i);
        }
        $this->hidden[] = 'k010';
        $exact          = $this->read(fn (): ?WikiLazyBranch => $this->loader(maxTreePages: 10)->children($this->user(), $this->space(), $big->getId()));
        self::assertFalse($exact?->more);
        self::assertCount(9, (array) $exact?->children);

        // The sidebar of an open parent with 600 children and the default cap: the notice.
        $this->hidden = [];
        $tree         = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), [$big->getId()]));
        self::assertTrue($tree->truncated);
        self::assertCount(499, $this->titles($tree->tree)['big']);
    }

    public function testTheArchivedParentOfARootIsHydratedWithIt(): void
    {
        $gone = $this->add('gone');
        $this->add('orphan', $gone);
        $this->em->flush();
        $gone->archive();
        $this->em->flush();
        $this->hidden = ['gone'];

        $tree = $this->read(fn (WikiTreeLazyLoader $loader): WikiLazyTree => $loader->skeleton($this->user(), $this->space(), []));

        self::assertSame([], $this->titles($tree->tree), 'the row below a hidden archived parent is hidden');
        self::assertSame(3, $this->selects(), 'the skeleton, the row, its archived parent');
    }

    private function small(): void
    {
        $r1 = $this->add('r1', null, 1);
        $r2 = $this->add('r2', null, 2);
        $this->add('r3', null, 3);
        $c1a = $this->add('c1a', $r1, 1);
        $c1b = $this->add('c1b', $r1, 2);
        $this->add('c2a', $r2, 1);
        $this->add('g1a', $c1a, 1);
        $this->add('g1b', $c1b, 1);
        $this->em->flush();
    }

    /** 20 roots × 10 children × 10 grandchildren: 2,220 pages. */
    private function large(): void
    {
        for ($r = 1; $r <= 20; ++$r) {
            $root = $this->add('r' . $r, null, $r);
            for ($c = 1; $c <= 10; ++$c) {
                $child = $this->add(sprintf('c%d.%d', $r, $c), $root, $c);
                for ($g = 1; $g <= 10; ++$g) {
                    $this->add(sprintf('g%d.%d.%d', $r, $c, $g), $child, $g);
                }
            }
            $this->em->flush();
        }
    }

    /**
     * 10 roots × 10 children; 90 grandchildren under r1's first nine children (the current page g1.1.1 is at depth 3):
     * 200 pages. L adds 1,800 pages under r10's children, which are never rendered nor probed (r10 is collapsed).
     */
    private function budgetFixture(bool $large): void
    {
        $this->pages = [];
        for ($r = 1; $r <= 10; ++$r) {
            $root = $this->add('r' . $r, null, $r);
            for ($c = 1; $c <= 10; ++$c) {
                $child = $this->add(sprintf('c%d.%d', $r, $c), $root, $c);
                if ($r === 1 && $c <= 9) {
                    for ($g = 1; $g <= 10; ++$g) {
                        $this->add(sprintf('g%d.%d.%d', $r, $c, $g), $child, $g);
                    }
                }
                if ($large && $r === 10) {
                    for ($g = 1; $g <= 10; ++$g) {
                        $grandchild = $this->add(sprintf('g%d.%d.%d', $r, $c, $g), $child, $g);
                        for ($d = 1; $d <= 17; ++$d) {
                            $this->add(sprintf('d%d.%d.%d.%d', $r, $c, $g, $d), $grandchild, $d);
                        }
                    }
                }
            }
            $this->em->flush();
        }
    }

    /** No `SELECT … FROM wiki_pages … WHERE … id = ?` after the hydration (a lazy parent load). */
    private function assertNoLazyLoad(): void
    {
        foreach ($this->sql->sql() as $sql) {
            self::assertDoesNotMatchRegularExpression('/FROM wiki_pages .*WHERE t\d+\.id = \?/i', $sql);
        }
    }

    private function add(string $title, ?WikiPage $parent = null, int $position = 0): WikiPage
    {
        $page = new WikiPage($this->space, trim(str_replace('.', '-', $title)), $title, $parent);
        $page->setPosition($position);
        $this->em->persist($page);
        $this->pages[$title] = $page;

        return $page;
    }

    /**
     * Runs a read with an empty identity map (the space and the current page loaded first) and counts its statements
     * from zero.
     *
     * @template T
     *
     * @param Closure(WikiTreeLazyLoader): T $read
     *
     * @return T
     */
    private function read(Closure $read, ?string $current = null): mixed
    {
        $this->em->flush();
        $this->em->clear();
        $space = $this->em->find(WikiSpace::class, $this->space->getId());
        self::assertInstanceOf(WikiSpace::class, $space);
        $this->loaded       = $space;
        $this->current      = $current !== null ? $this->em->find(WikiPage::class, $current) : null;
        $this->sql->records = [];

        return $read($this->loader());
    }

    private function loader(int $maxTreePages = 500, int $maxPages = 10000, int $probeMax = 1000, ?RecordingLogger $logger = null): WikiTreeLazyLoader
    {
        $hidden  = &$this->hidden;
        $checker = new CallbackSpaceAccessChecker(static fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => !$page instanceof WikiPage || !in_array($page->getTitle(), $hidden, true));

        return new WikiTreeLazyLoader(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0), $checker, $maxTreePages, $maxPages, $probeMax, $logger ?? new RecordingLogger());
    }

    private function space(): WikiSpace
    {
        return $this->loaded;
    }

    private function current(): WikiPage
    {
        self::assertInstanceOf(WikiPage::class, $this->current);

        return $this->current;
    }

    private function user(): TestUser
    {
        return new TestUser('u-1');
    }

    /**
     * @param list<array{page: WikiPage, children: list<mixed>}> $nodes
     *
     * @return array<string, mixed>
     */
    private function titles(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            /** @var list<array{page: WikiPage, children: list<mixed>}> $children */
            $children                       = $node['children'];
            $out[$node['page']->getTitle()] = $this->titles($children);
        }

        return $out;
    }

    /**
     * @param array<string, true> $parents
     *
     * @return list<string>
     */
    private function arrows(array $parents): array
    {
        $titles = [];
        foreach ($this->pages as $title => $page) {
            if (isset($parents[$page->getId()])) {
                $titles[] = $title;
            }
        }
        sort($titles);

        return $titles;
    }

    /** The SELECT statements sent since the last read() started. */
    private function selects(): int
    {
        return count(array_values(array_filter($this->sql->sql(), static fn (string $sql): bool => str_starts_with(strtoupper(trim($sql)), 'SELECT'))));
    }
}
