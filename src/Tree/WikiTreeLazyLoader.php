<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Doctrine\ORM\Query;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Security\WikiPageVisibility;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_chunk;
use function array_diff_key;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_reverse;
use function array_search;
use function array_slice;
use function count;
use function is_string;
use function max;
use function min;

/**
 * 2.19 (WK-LAZY-TREE, `tree.lazy`): the open part of a space's page tree with a constant query budget, whatever the
 * number of pages (docs/HIGH-LOAD.md, REQ-PERF-001).
 *
 * - Q1, the skeleton: `id, parent_id` of the space's active pages in tree order (`position, title, id`), scalars only,
 *   at most `tree.lazy_max_pages` + 1 rows (beyond: the "more pages" notice; those rows are treated as absent).
 * - In PHP: the open set (the fold state's ids that exist, plus the current page's ancestors, forced open); the rendered
 *   rows (roots and the children of rendered open rows, at most `pagination.max_tree_pages`; audit ZVX L1: the current
 *   path and its siblings first, then the other open branches in tree order); the probe (children of rendered rows, at
 *   most `tree.lazy_probe_max`); with page_nav a depth-first window of {@see self::WINDOW} rows on each side of the
 *   current page, plus every ancestor of each window row.
 * - Q2, the hydration: those pages by id, in chunks of {@see self::CHUNK}, with every parent of a hydrated row in the
 *   same call (no lazy parent load).
 * - Readability: {@see WikiPageVisibility::isReadable()} with one decisions map for the call. An unreadable rendered row
 *   drops its sub-tree; a row gets a disclosure only when one of its probe children is readable (the probe stops at the
 *   first readable one); a parent whose probe was cut first gets none (fail-closed, Q-L2: its page lists its
 *   children). Nothing is derived from an unreadable row: no arrow, count, title or attribute.
 *
 * Stateless (FrankenPHP worker mode): the skeleton, the sets and the decisions map are local to one call.
 */
final readonly class WikiTreeLazyLoader
{
    /** Default of `tree.lazy_max_pages`. */
    public const DEFAULT_MAX_PAGES = 10000;

    /** Default of `tree.lazy_probe_max`. */
    public const DEFAULT_PROBE_MAX = 1000;

    /** Rows of one answer of `tree/children` at most (the last one may be the "more" row). */
    public const MAX_CHILDREN = 500;

    /** Pages per hydration statement. */
    public const CHUNK = 500;

    /** Neighbours of the current page on each side read for the previous / next links. */
    public const WINDOW = 20;

    /** Most open ids taken from the fold state. */
    public const MAX_OPEN = 500;

    public function __construct(
        private WikiTransactionRunner $runner,
        private WikiSpaceAccessCheckerInterface $checker,
        private int $maxTreePages = 500,
        private int $maxPages = self::DEFAULT_MAX_PAGES,
        private int $probeMax = self::DEFAULT_PROBE_MAX,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The sidebar tree of the space home (no current page) or of a page view.
     *
     * @param list<string> $expanded the fold state's open ids
     * @param bool $window whether to find the previous / next readable page of the current one (`web_ui.page_nav`)
     */
    public function skeleton(UserInterface $user, WikiSpace $space, array $expanded, ?WikiPage $current = null, bool $window = false): WikiLazyTree
    {
        $skeleton = $this->skeletonRows($space);
        $parentOf = $skeleton['parents'];
        $children = $skeleton['children'];
        $roots    = $skeleton['roots'];

        // The open set: the fold state's ids that exist (capped), and the current page's ancestors (forced open).
        $open = [];
        foreach (array_slice($expanded, 0, self::MAX_OPEN) as $id) {
            if (is_string($id) && array_key_exists($id, $parentOf)) {
                $open[$id] = true;
            }
        }
        $path = $current instanceof WikiPage && array_key_exists($current->getId(), $parentOf) ? self::ancestors($current->getId(), $parentOf) : [];
        foreach ($path as $id) {
            $open[$id] = true;
        }

        // The candidates: the rows to render in priority order, read past the cap by at most `lazy_probe_max` rows, so
        // unreadable rows do not use up the cap (audit ZWC-1); only readable rows are kept, at most `max_tree_pages`.
        $cap        = max(1, $this->maxTreePages);
        $candidates = $this->renderedRows($roots, $children, $open, $path, $current?->getId(), $cap + $this->probeMax);
        $probe      = [];
        $cut        = false;
        foreach ($candidates as $id => $unused) {
            foreach ($children[$id] ?? [] as $child) {
                if (isset($candidates[$child]) || isset($probe[$child])) {
                    continue;
                }
                if (count($probe) >= $this->probeMax) {
                    $cut = true;

                    break 2;
                }
                $probe[$child] = $id;
            }
        }
        $windowIds = $window && $current instanceof WikiPage && array_key_exists($current->getId(), $parentOf) ? $this->window($roots, $children, $current->getId()) : [];
        $want      = $candidates + $probe;
        foreach ($windowIds as $id) {
            $want[$id] = true;
            foreach (self::ancestors($id, $parentOf) as $ancestor) {
                $want[$ancestor] = true;
            }
        }
        $pages     = $this->hydrate(array_keys($want), $parentOf);
        $decisions = [];
        $readable  = function (string $id) use ($pages, $user, $space, &$decisions): bool {
            return isset($pages[$id]) && WikiPageVisibility::isReadable($this->checker, $user, $space, $pages[$id], $decisions);
        };

        [$rendered, $rowsCut, $arrows] = $this->selectReadable($candidates, $parentOf, $readable, $cap);
        if (!$rowsCut && count($candidates) >= $cap + $this->probeMax) {
            // The over-read ended before the cap of readable rows was reached: what lies past it is not known (no notice).
            $this->logger->debug('Wiki: the lazy tree candidates were cut before the cap of readable rows.', ['bundle' => 'nowo_wiki', 'space_id' => $space->getId(), 'max_tree_pages' => $cap]);
        }

        // The disclosures of rendered rows: a readable probe child (the first one found ends the search for that row).
        foreach ($probe as $child => $parent) {
            if (!isset($arrows[$parent]) && isset($rendered[$parent]) && $readable($parent) && $readable($child)) {
                $arrows[$parent] = true;
            }
        }
        if ($cut) {
            // REQ-OBS-001: counts only, never a title.
            $this->logger->debug('Wiki: the lazy tree probe was cut; parents past it get no disclosure.', ['bundle' => 'nowo_wiki', 'space_id' => $space->getId(), 'probe_max' => $this->probeMax]);
        }

        $build = static function (array $ids) use (&$build, $children, $rendered, $pages, $readable, $open, &$arrows): array {
            $nodes = [];
            foreach ($ids as $id) {
                if (!isset($rendered[$id]) || !$readable($id)) {
                    continue;
                }
                $below = isset($open[$id]) ? $build($children[$id] ?? []) : [];
                if ($below !== []) {
                    // A readable rendered child: the row is a parent (the server renders its children).
                    $arrows[$id] = true;
                }
                $nodes[] = ['page' => $pages[$id], 'children' => $below];
            }

            return $nodes;
        };
        $tree = $build($roots);

        [$prev, $next] = [null, null];
        if ($windowIds !== [] && $current instanceof WikiPage) {
            [$prev, $next] = $this->neighbours($windowIds, $current->getId(), $pages, $readable);
        }

        // The notice counts readable pages only: a readable row the cap left out shows it, a cut of hidden rows does not.
        $truncated = $skeleton['truncated'] || $rowsCut;

        return new WikiLazyTree($tree, $arrows, $truncated, $prev, $next);
    }

    /**
     * One branch for `tree/children`: the readable children of a readable active parent of the space (at most
     * `min(500, max_tree_pages)` rows with the "more" row), each with its disclosure; null for every refusal (the parent
     * missing, archived or trashed, of another space, in a parent cycle, or not readable with every ancestor).
     */
    public function children(UserInterface $user, WikiSpace $space, string $parentId): ?WikiLazyBranch
    {
        $skeleton = $this->skeletonRows($space);
        $parentOf = $skeleton['parents'];
        if (!array_key_exists($parentId, $parentOf) || self::inCycle($parentId, $parentOf)) {
            return null;
        }
        // The parent and its ancestors first: a refusal reads nothing more (audit ZWC-2).
        $ancestors = self::ancestors($parentId, $parentOf);
        $pages     = $this->hydrate([$parentId, ...$ancestors], $parentOf);
        $decisions = [];
        $readable  = function (string $id) use (&$pages, $user, $space, &$decisions): bool {
            return isset($pages[$id]) && WikiPageVisibility::isReadable($this->checker, $user, $space, $pages[$id], $decisions);
        };
        if (!$readable($parentId)) {
            return null;
        }
        // The children, read past the cap by at most `lazy_probe_max` rows so hidden children do not use it up.
        $cap        = max(1, min(self::MAX_CHILDREN, $this->maxTreePages));
        $candidates = array_slice($skeleton['children'][$parentId] ?? [], 0, $cap + $this->probeMax);
        $probe      = [];
        $cut        = false;
        foreach ($candidates as $child) {
            foreach ($skeleton['children'][$child] ?? [] as $grandchild) {
                if (count($probe) >= $this->probeMax) {
                    $cut = true;

                    break 2;
                }
                $probe[$grandchild] = $child;
            }
        }
        $want = [];
        foreach ($candidates as $child) {
            $want[$child] = true;
        }
        $pages += $this->hydrate(array_keys(array_diff_key($want + $probe, $pages)), $parentOf, $pages);
        $rows = [];
        foreach ($candidates as $child) {
            if ($readable($child)) {
                $rows[] = $pages[$child];
                if (count($rows) >= $cap) {
                    break;
                }
            }
        }
        $arrows = [];
        foreach ($probe as $grandchild => $child) {
            if (!isset($arrows[$child]) && isset($pages[$child]) && $readable($child) && $readable($grandchild)) {
                $arrows[$child] = true;
            }
        }
        if ($cut) {
            $this->logger->debug('Wiki: the lazy tree probe was cut; parents past it get no disclosure.', ['bundle' => 'nowo_wiki', 'space_id' => $space->getId(), 'probe_max' => $this->probeMax]);
        }
        // The cap: the last row becomes "more" only when a readable row is left out (fail-closed: a cut of hidden rows
        // shows nothing; the parent page lists every readable child).
        $more = count($rows) >= $cap;
        if ($more) {
            $rows = array_slice($rows, 0, $cap - 1);
        }

        return new WikiLazyBranch($pages[$parentId], $rows, $arrows, $more, count($ancestors) + 2);
    }

    /**
     * Q1: the space's active pages (id, parent id) in tree order, at most `lazy_max_pages`; roots are the rows whose
     * parent is not among them, as in the full tree.
     *
     * @return array{parents: array<string, string|null>, children: array<string, list<string>>, roots: list<string>, truncated: bool}
     */
    private function skeletonRows(WikiSpace $space): array
    {
        $manager  = $this->runner->manager();
        $metadata = $manager->getClassMetadata(WikiPage::class);
        /** @var list<array{id: mixed, parent_id: mixed, space_id: mixed}> $rows */
        $rows = $manager->getConnection()->createQueryBuilder()
            ->select('p.id AS id', 'p.' . $metadata->getSingleAssociationJoinColumnName('parent') . ' AS parent_id', 'p.' . $metadata->getSingleAssociationJoinColumnName('space') . ' AS space_id')
            ->from($metadata->getTableName(), 'p')
            ->where('p.' . $metadata->getSingleAssociationJoinColumnName('space') . ' = :space')
            ->andWhere('p.' . $metadata->getColumnName('archivedAt') . ' IS NULL')
            ->orderBy('p.' . $metadata->getColumnName('position'))
            ->addOrderBy('p.' . $metadata->getColumnName('title'))
            ->addOrderBy('p.id')
            ->setParameter('space', $space->getId())
            ->setMaxResults($this->maxPages + 1)
            ->executeQuery()
            ->fetchAllAssociative();
        $truncated = count($rows) > $this->maxPages;
        $parents   = [];
        foreach (array_slice($rows, 0, $this->maxPages) as $row) {
            // Exact ids (REQ-SEC-006): a folding collation never answers for another space.
            if ((string) $row['space_id'] === $space->getId()) {
                $parents[(string) $row['id']] = is_string($row['parent_id']) ? $row['parent_id'] : null;
            }
        }
        $children = [];
        $roots    = [];
        foreach ($parents as $id => $parent) {
            if ($parent !== null && $parent !== $id && array_key_exists($parent, $parents)) {
                $children[$parent][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        return ['parents' => $parents, 'children' => $children, 'roots' => $roots, 'truncated' => $truncated];
    }

    /**
     * The rows to render: the current path, then its siblings (the roots included), then the other open branches in
     * tree order, at most `$cap`; a row is taken only when its parent is.
     *
     * @param list<string> $roots
     * @param array<string, list<string>> $children
     * @param array<string, true> $open
     * @param list<string> $path the current page's ancestors, from the root
     *
     * @return array<string, true>
     */
    private function renderedRows(array $roots, array $children, array $open, array $path, ?string $current, int $cap): array
    {
        $taken = [];
        $take  = static function (string $id) use (&$taken, $cap): bool {
            if (count($taken) >= $cap) {
                return false;
            }
            $taken[$id] = true;

            return true;
        };
        // 1. The current path (its ancestors reach it from a root: they are in the skeleton).
        foreach ($current !== null ? [...$path, $current] : [] as $id) {
            $take($id);
        }
        // 2. The siblings of the path (the roots first), in tree order.
        foreach ($roots as $id) {
            $take($id);
        }
        foreach ($path as $ancestor) {
            foreach ($children[$ancestor] ?? [] as $id) {
                $take($id);
            }
        }
        // 3. The other open branches, depth first in tree order.
        $walk = static function (array $ids) use (&$walk, $children, $open, &$taken, $take): void {
            foreach ($ids as $id) {
                if (!isset($taken[$id])) {
                    continue;
                }
                if (isset($open[$id])) {
                    foreach ($children[$id] ?? [] as $child) {
                        $take($child);
                    }
                    $walk($children[$id] ?? []);
                }
            }
        };
        $walk($roots);

        return $taken;
    }

    /**
     * The rows kept from the candidates, in their priority order: a readable row whose parent is kept (or a root), at
     * most `$cap`. Whether a readable row was left out by the cap (the "more pages" notice; hidden rows never count),
     * and the kept rows that get a disclosure from it.
     *
     * @param array<string, true> $candidates in priority order, every parent before its children
     * @param array<string, string|null> $parentOf
     * @param callable(string): bool $readable
     *
     * @return array{0: array<string, true>, 1: bool, 2: array<string, true>}
     */
    private function selectReadable(array $candidates, array $parentOf, callable $readable, int $cap): array
    {
        $kept   = [];
        $cut    = false;
        $arrows = [];
        foreach ($candidates as $id => $unused) {
            $parent = $parentOf[$id] ?? null;
            $root   = $parent === null || $parent === $id || !array_key_exists($parent, $parentOf);
            if (!$root && !isset($kept[$parent])) {
                continue;
            }
            if (!$readable($id)) {
                continue;
            }
            if (count($kept) >= $cap) {
                $cut = true;
                if (!$root) {
                    // A kept row whose readable child was left out still unfolds (the branch is cut, not empty).
                    $arrows[(string) $parent] = true;
                }

                continue;
            }
            $kept[$id] = true;
        }

        return [$kept, $cut, $arrows];
    }

    /**
     * The depth-first reading order around the current page: up to {@see self::WINDOW} rows on each side.
     *
     * @param list<string> $roots
     * @param array<string, list<string>> $children
     *
     * @return list<string> the window, the current page included, in reading order
     */
    private function window(array $roots, array $children, string $current): array
    {
        // Each id is in exactly one list (the roots, or its parent's children): the walk meets it once, a parent cycle
        // not at all (its rows are no root and hang from no root).
        $order = [];
        $stack = array_reverse($roots);
        $at    = null;
        while ($stack !== []) {
            $id      = array_pop($stack);
            $order[] = $id;
            if ($id === $current) {
                $at = count($order) - 1;
            } elseif ($at !== null && count($order) - 1 - $at >= self::WINDOW) {
                break;
            }
            foreach (array_reverse($children[$id] ?? []) as $child) {
                $stack[] = $child;
            }
        }
        if ($at === null) {
            return [];
        }

        return array_slice($order, max(0, $at - self::WINDOW), min($at, self::WINDOW) + 1 + self::WINDOW);
    }

    /**
     * The nearest readable rows before and after the current page in the window.
     *
     * @param list<string> $window
     * @param array<string, WikiPage> $pages
     * @param callable(string): bool $readable
     *
     * @return array{0: WikiPage|null, 1: WikiPage|null}
     */
    private function neighbours(array $window, string $current, array $pages, callable $readable): array
    {
        $at   = (int) array_search($current, $window, true);
        $prev = null;
        for ($i = $at - 1; $i >= 0; --$i) {
            if ($readable($window[$i])) {
                $prev = $pages[$window[$i]];

                break;
            }
        }
        $next = null;
        for ($i = $at + 1, $n = count($window); $i < $n; ++$i) {
            if ($readable($window[$i])) {
                $next = $pages[$window[$i]];

                break;
            }
        }

        return [$prev, $next];
    }

    /**
     * Q2: the pages by id in chunks, then the parents of the hydrated rows that are not yet hydrated (an archived parent
     * of a root row, not in the skeleton), so the read rule never loads a parent lazily.
     *
     * @param list<string> $ids
     * @param array<string, string|null> $parentOf
     * @param array<string, WikiPage> $known pages already read in this call (their rows are not read again)
     *
     * @return array<string, WikiPage> by id
     */
    private function hydrate(array $ids, array $parentOf, array $known = []): array
    {
        $pages = [];
        $want  = $ids;
        while ($want !== []) {
            foreach (array_chunk($want, self::CHUNK) as $chunk) {
                /** @var list<WikiPage> $found */
                $found = $this->runner->manager()->createQueryBuilder()
                    ->select('p')
                    ->from(WikiPage::class, 'p')
                    ->where('p.id IN (:ids)')
                    ->setParameter('ids', $chunk)
                    ->getQuery()
                    ->setHint(Query::HINT_REFRESH, true)
                    ->getResult();
                foreach ($found as $page) {
                    $pages[$page->getId()] = $page;
                }
            }
            $missing = [];
            foreach ($want as $id) {
                $parent = isset($pages[$id]) ? ($parentOf[$id] ?? $pages[$id]->getParent()?->getId()) : null;
                if ($parent !== null && !isset($pages[$parent]) && !isset($known[$parent])) {
                    $missing[$parent] = true;
                }
            }
            $want = array_keys(array_diff_key($missing, $pages));
        }

        return $pages;
    }

    /**
     * The ancestors of a row from the root (a parent cycle stops the walk).
     *
     * @param array<string, string|null> $parentOf
     *
     * @return list<string>
     */
    private static function ancestors(string $id, array $parentOf): array
    {
        $chain = [];
        $seen  = [$id => true];
        for ($parent = $parentOf[$id] ?? null; $parent !== null && array_key_exists($parent, $parentOf) && !isset($seen[$parent]); $parent = $parentOf[$parent] ?? null) {
            $seen[$parent] = true;
            $chain[]       = $parent;
        }

        return array_reverse($chain);
    }

    /**
     * Whether the row is in a parent cycle (walking up meets a row twice).
     *
     * @param array<string, string|null> $parentOf
     */
    private static function inCycle(string $id, array $parentOf): bool
    {
        $seen = [];
        for ($node = $id; isset($parentOf[$node]); $node = $parentOf[$node]) {
            if (isset($seen[$node])) {
                return true;
            }
            $seen[$node] = true;
        }

        return false;
    }
}
