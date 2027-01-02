<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Security\WikiPageVisibility;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\Uuid;

use function array_chunk;
use function array_fill_keys;
use function array_keys;
use function array_values;
use function count;

/**
 * 1.45: the rows of favourites ({@see WikiPageFavourite}) and recent visits ({@see WikiPageVisit}).
 *
 * Writes go through DBAL inside the wiki's runner ({@see WikiTransactionRunner::runOnConnection()}): nothing is flushed,
 * so an open host entity manager is never flushed, cleared or reset by them, and a failed unit leaves nothing of its own
 * open. A unique violation of `(user_id, page_id)` is the expected "only one row" race of two requests of the same
 * person: it is answered with the domain result (already a favourite, visit already recorded), never as a conflict.
 * Lock conflicts surface as the runner's {@see TransientStorageFailure}.
 *
 * Exact ids (audit VC-2, REQ-SEC-006): every row a write or read acts on is selected by the person's id, compared again
 * with `===` in PHP, and then written or deleted **by its primary key**. A case-folding or PAD SPACE collation (the
 * `utf8mb4_bin` fallback of old MySQL, where `alice` and `alice ` are equal) therefore never lets one person's write
 * touch another person's row. Reads are ORM queries narrowed in SQL to the person, the given spaces and live pages.
 * Stateless: nothing is kept between calls (worker mode).
 */
final readonly class WikiQuickAccessStore
{
    /** Stale visits deleted per recorded visit (beyond `keep`, and older than the retention). */
    public const PRUNE_BATCH = 50;

    /** Rows deleted per statement (erasure, purge). */
    public const DELETE_CHUNK = 500;

    /** 2.18: page ids read per chunk by {@see self::readablePageCandidates()}. */
    public const PAGE_CHUNK = 500;

    /**
     * 2.18 (audit ZVV-L5): ancestor levels {@see self::readablePageCandidates()} loads at most, the largest
     * `tree.max_depth` (a deeper tree, from older data, is walked on by the read rule itself).
     */
    public const MAX_ANCESTOR_LEVELS = 50;

    /**
     * @param WikiTransactionRunner $runner the wiki's runner
     */
    public function __construct(private WikiTransactionRunner $runner)
    {
    }

    /** 2.18: the kit's favourite store on the same runner (`favourites.store: null`). */
    public function favouriteStore(): DoctrineWikiFavouriteStore
    {
        return new DoctrineWikiFavouriteStore($this->runner);
    }

    /**
     * 2.18 (#601): the live pages of the given ids in the given spaces, with every ancestor loaded, for the read rule of
     * {@see WikiQuickAccess::readablePages()}: at most {@see self::PAGE_CHUNK} ids. No recursive CTE (MySQL 5.7 is still
     * supported); every query with {@see Query::HINT_REFRESH} (a worker's identity map never answers with a page moved,
     * archived or renamed since it was loaded):
     *
     * 1. the pages and their spaces, the page and the space not archived (a space in the trash is left out here too);
     * 2. audit ZVV-L5: the ancestors not loaded yet, level by level by parent id: one query per level (IN chunks of
     *    {@see self::PAGE_CHUNK}), at most {@see self::MAX_ANCESTOR_LEVELS} levels, skipped when every parent is loaded.
     *    Only those rows are read, never the whole tree of a space.
     *
     * So the walk up to the root ({@see WikiPageVisibility}) never loads a parent on its own (within the cap; beyond it
     * a parent is loaded by the walk, so the checks are the same). Ids are matched exactly.
     *
     * @param list<string> $pageIds
     * @param list<string> $spaceIds the spaces the viewer may read
     *
     * @return array<string, WikiPage> by page id, only the ids asked for
     */
    public function readablePageCandidates(array $pageIds, array $spaceIds): array
    {
        if ($pageIds === [] || $spaceIds === []) {
            return [];
        }
        /** @var list<WikiPage> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('p', 's')
            ->from(WikiPage::class, 'p')
            ->join('p.space', 's')
            ->where('p.id IN (:ids)')
            ->andWhere('s.id IN (:spaces)')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('s.archivedAt IS NULL')
            ->setParameter('ids', $pageIds)
            ->setParameter('spaces', $spaceIds)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        $asked = array_fill_keys($pageIds, true);
        $pages = [];
        foreach ($rows as $page) {
            // Exact ids (REQ-SEC-006): a row a folding collation matched for a look-alike id is not a page asked for. A
            // space in the trash is archived too, so the query already left it out.
            if (isset($asked[$page->getId()])) {
                $pages[$page->getId()] = $page;
            }
        }
        $this->loadAncestors($pages);

        return $pages;
    }

    /**
     * Query 2 of {@see self::readablePageCandidates()}: the parents not loaded yet, one level per query.
     *
     * @param array<string, WikiPage> $pages
     */
    private function loadAncestors(array $pages): void
    {
        $loaded = $pages;
        $level  = $this->unloadedParents($pages, $loaded);
        for ($depth = 0; $level !== [] && $depth < self::MAX_ANCESTOR_LEVELS; ++$depth) {
            $parents = [];
            foreach (array_chunk(array_keys($level), self::PAGE_CHUNK) as $chunk) {
                /** @var list<WikiPage> $rows */
                $rows = $this->manager()->createQueryBuilder()
                    ->select('p')
                    ->from(WikiPage::class, 'p')
                    ->where('p.id IN (:ids)')
                    ->setParameter('ids', $chunk)
                    ->getQuery()
                    ->setHint(Query::HINT_REFRESH, true)
                    ->getResult();
                foreach ($rows as $page) {
                    if (isset($level[$page->getId()])) {
                        $parents[$page->getId()] = $page;
                    }
                }
            }
            // Bounded: a page met before (a parent cycle in the data) is never asked again; the read rule hides it.
            $level = $this->unloadedParents($parents, $loaded);
        }
    }

    /**
     * The ids of the parents of `$pages` not in `$loaded`; adds `$pages` to `$loaded`.
     *
     * @param array<string, WikiPage> $pages
     * @param array<string, WikiPage> $loaded
     *
     * @return array<string, true>
     */
    private function unloadedParents(array $pages, array &$loaded): array
    {
        $loaded += $pages;
        $ids = [];
        foreach ($pages as $page) {
            $parent = $page->getParent();
            if ($parent instanceof WikiPage && !isset($loaded[$parent->getId()])) {
                $ids[$parent->getId()] = true;
            }
        }

        return $ids;
    }

    /**
     * Stars a page for the person (the caller checked the person's limit). The row gets no slot (as before 2.18).
     *
     * @deprecated since 2.18: use {@see WikiFavouriteStoreInterface::add()} (the limit is then kept under concurrency)
     */
    public function addFavourite(WikiPage $page, string $userId, ?DateTimeImmutable $now = null): WikiFavouriteResult
    {
        $table = $this->table(WikiPageFavourite::class);
        try {
            // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
            return $this->runner->runOnConnection(function () use ($page, $userId, $now, $table): WikiFavouriteResult {
                $connection = $this->connection();
                if ($this->rowIds($connection, $table, $userId, $page->getId()) !== []) {
                    return WikiFavouriteResult::Unchanged;
                }
                $connection->insert($table, [
                    'id'         => Uuid::generate()->toString(),
                    'page_id'    => $page->getId(),
                    'user_id'    => $userId,
                    'created_at' => $now ?? new DateTimeImmutable(),
                ], ['created_at' => Types::DATETIME_IMMUTABLE]);

                return WikiFavouriteResult::Added;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request of the same person starred it first: the outcome asked for holds.
            return WikiFavouriteResult::Unchanged;
        }
    }

    /**
     * Removes a page from the person's favourites.
     *
     * @deprecated since 2.18: use {@see WikiFavouriteStoreInterface::remove()}
     */
    public function removeFavourite(WikiPage $page, string $userId): WikiFavouriteResult
    {
        $table = $this->table(WikiPageFavourite::class);

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($page, $userId, $table): WikiFavouriteResult {
            $connection = $this->connection();

            return $this->deleteIds($connection, $table, $this->rowIds($connection, $table, $userId, $page->getId())) > 0
                ? WikiFavouriteResult::Removed
                : WikiFavouriteResult::Unchanged;
        });
    }

    /**
     * Removes one of the person's favourites by its id, whatever its page (gone, archived, no longer readable): audit
     * VC-1. Another person's row and an unknown id are left alone, and the caller answers the same either way.
     *
     * @deprecated since 2.18: use {@see WikiFavouriteStoreInterface::remove()} (by page id)
     *
     * @return bool whether a row was deleted
     */
    public function removeFavouriteById(string $favouriteId, string $userId): bool
    {
        $table = $this->table(WikiPageFavourite::class);

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($favouriteId, $userId, $table): bool {
            $connection = $this->connection();
            /** @var list<array{id: string, user_id: string}> $rows */
            $rows = $connection->createQueryBuilder()
                ->select('id', 'user_id')
                ->from($table)
                ->where('id = :id')
                ->setParameter('id', $favouriteId)
                ->executeQuery()
                ->fetchAllAssociative();
            $ids = [];
            foreach ($rows as $row) {
                if ($row['id'] === $favouriteId && $row['user_id'] === $userId) {
                    $ids[] = $row['id'];
                }
            }

            return $this->deleteIds($connection, $table, $ids) > 0;
        });
    }

    /**
     * Whether the page is one of the person's favourites (the kit's table).
     *
     * @deprecated since 2.18: use {@see WikiFavouriteStoreInterface::pageIdsOf()}
     */
    public function isFavourite(WikiPage $page, string $userId): bool
    {
        return $this->rowIds($this->connection(), $this->table(WikiPageFavourite::class), $userId, $page->getId()) !== [];
    }

    /**
     * The person's favourites in the given spaces, live pages only, the newest first, at most `$limit` rows read.
     *
     * @deprecated since 2.18: use {@see WikiFavouriteStoreInterface::pageIdsOf()} and {@see WikiQuickAccess::readablePages()}
     *
     * @param list<string> $spaceIds the ids of the spaces the person may read
     *
     * @return list<WikiPageFavourite>
     */
    public function favourites(string $userId, array $spaceIds, int $limit): array
    {
        /** @var list<WikiPageFavourite> $rows */
        $rows = $this->rows(WikiPageFavourite::class, 'createdAt', $userId, $spaceIds, $limit, null);

        return $rows;
    }

    /**
     * Records that the person opened the page now, then deletes their visits beyond `$keep` and those older than
     * `$retentionDays` (at most {@see self::PRUNE_BATCH} per call). A unique violation (two tabs opening the same page
     * at once) only updates the time of the row the other request wrote.
     */
    public function recordVisit(WikiPage $page, string $userId, int $keep, int $retentionDays, ?DateTimeImmutable $now = null): void
    {
        $table = $this->table(WikiPageVisit::class);
        $now ??= new DateTimeImmutable();
        try {
            // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
            $this->runner->runOnConnection(function () use ($page, $userId, $keep, $retentionDays, $now, $table): void {
                $connection = $this->connection();
                if ($this->touch($connection, $table, $userId, $page->getId(), $now) === 0) {
                    $connection->insert($table, [
                        'id'         => Uuid::generate()->toString(),
                        'page_id'    => $page->getId(),
                        'user_id'    => $userId,
                        'visited_at' => $now,
                    ], ['visited_at' => Types::DATETIME_IMMUTABLE]);
                }
                $this->prune($connection, $table, $userId, $keep, $now->modify('-' . $retentionDays . ' days'));
            });
        } catch (UniqueConstraintViolationException) {
            // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
            $this->runner->runOnConnection(fn (): int => $this->touch($this->connection(), $table, $userId, $page->getId(), $now));
        }
    }

    /**
     * The person's recently opened pages in the given spaces, live pages only, opened after `$since`, the last first,
     * at most `$limit` rows read.
     *
     * @param list<string> $spaceIds the ids of the spaces the person may read
     *
     * @return list<WikiPageVisit>
     */
    public function visits(string $userId, array $spaceIds, int $limit, DateTimeImmutable $since): array
    {
        /** @var list<WikiPageVisit> $rows */
        $rows = $this->rows(WikiPageVisit::class, 'visitedAt', $userId, $spaceIds, $limit, $since);

        return $rows;
    }

    /**
     * Deletes the visits of everyone older than `$before`, at most `$batch` rows (bounded; call again for more).
     *
     * @return int rows deleted
     */
    public function purgeVisitsBefore(DateTimeImmutable $before, int $batch): int
    {
        if (!$this->tableExists(WikiPageVisit::class)) {
            return 0;
        }
        $table = $this->table(WikiPageVisit::class);

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($table, $before, $batch): int {
            $connection = $this->connection();
            /** @var list<string> $ids */
            $ids = $connection->createQueryBuilder()
                ->select('id')
                ->from($table)
                ->where('visited_at < :before')
                ->orderBy('visited_at', 'ASC')
                ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
                ->setMaxResults($batch)
                ->executeQuery()
                ->fetchFirstColumn();

            // Audit VC2-2: the time is checked again, so a visit refreshed meanwhile survives.
            return $this->deleteIds($connection, $table, $ids, $before);
        });
    }

    /**
     * Erases every favourite and visit of a person (their right to erasure), from each of the two tables that exists,
     * whether or not its feature is on now (audit VC-3). 2.18 (audit ZVV-M1): with a host favourite store
     * (`favourites.store`) too: the kit's favourites table, while it exists, still holds the rows written before the
     * switch, so they are erased with the rest (the host's store erases its own).
     *
     * @return int rows deleted
     */
    public function eraseUser(string $userId): int
    {
        $tables = [];
        foreach ([WikiPageFavourite::class, WikiPageVisit::class] as $class) {
            if ($this->tableExists($class)) {
                $tables[] = $this->table($class);
            }
        }
        if ($tables === []) {
            return 0;
        }

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($tables, $userId): int {
            $connection = $this->connection();
            $deleted    = 0;
            foreach ($tables as $table) {
                $deleted += $this->deleteIds($connection, $table, $this->rowIds($connection, $table, $userId));
            }

            return $deleted;
        });
    }

    /**
     * Every favourite and visit of a person, for a privacy export (page ids and times only), from each of the two tables
     * that exists. 2.18 (audit ZVV-M1): with a host favourite store (`favourites.store`) too: `favourites` then lists the
     * rows left in the kit's table (the host's store exports its own).
     *
     * @return array{favourites: list<array<string, string>>, visits: list<array<string, string>>}
     */
    public function exportUser(string $userId): array
    {
        $export = ['favourites' => [], 'visits' => []];
        foreach ([WikiPageFavourite::class => ['favourites', 'created_at'], WikiPageVisit::class => ['visits', 'visited_at']] as $class => [$key, $time]) {
            if (!$this->tableExists($class)) {
                continue;
            }
            /** @var list<array{user_id: string, page_id: string, at: string}> $rows */
            $rows = $this->connection()->createQueryBuilder()
                ->select('user_id', 'page_id', $time . ' AS at')
                ->from($this->table($class))
                ->where('user_id = :user')
                ->orderBy($time, 'ASC')
                ->setParameter('user', $userId)
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                if ($row['user_id'] === $userId) {
                    $export[$key][] = ['page_id' => $row['page_id'], $time => (string) $row['at']];
                }
            }
        }

        return $export;
    }

    /** Whether a transaction is open on the wiki's connection (a caller's unit). */
    public function inTransaction(): bool
    {
        return $this->connection()->isTransactionActive();
    }

    /**
     * @param class-string<WikiPageFavourite|WikiPageVisit> $class
     * @param list<string> $spaceIds
     *
     * @return list<WikiPageFavourite|WikiPageVisit>
     */
    private function rows(string $class, string $order, string $userId, array $spaceIds, int $limit, ?DateTimeImmutable $since): array
    {
        if ($spaceIds === [] || $limit < 1 || $userId === '') {
            return [];
        }

        $query = $this->manager()->createQueryBuilder()
            ->select('x', 'p')
            ->from($class, 'x')
            ->join('x.page', 'p')
            ->join('p.space', 'xs')
            ->where('x.userId = :user')
            ->andWhere('IDENTITY(p.space) IN (:spaces)')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('xs.archivedAt IS NULL') // 1.50: favourites and recents leave archived spaces out
            ->orderBy('x.' . $order, 'DESC')
            ->addOrderBy('x.id', 'DESC')
            ->setParameter('user', $userId)
            ->setParameter('spaces', $spaceIds)
            ->setMaxResults($limit);
        if ($since instanceof DateTimeImmutable) {
            $query->andWhere('x.' . $order . ' >= :since')->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        }
        /** @var list<WikiPageFavourite|WikiPageVisit> $rows */
        $rows = $query->getQuery()->getResult();

        $exact = [];
        foreach ($rows as $row) {
            if ($row->getUserId() === $userId) {
                $exact[] = $row;
            }
        }

        return $exact;
    }

    /** Sets the time of the person's own visit row (by primary key); the rows written. */
    private function touch(Connection $connection, string $table, string $userId, string $pageId, DateTimeImmutable $now): int
    {
        $written = 0;
        foreach ($this->rowIds($connection, $table, $userId, $pageId) as $id) {
            $written += (int) $connection->update($table, ['visited_at' => $now], ['id' => $id], ['visited_at' => Types::DATETIME_IMMUTABLE]);
        }

        // A row found counts as recorded even when its time did not change (MySQL reports changed rows only).
        return $written > 0 ? $written : count($this->rowIds($connection, $table, $userId, $pageId));
    }

    private function prune(Connection $connection, string $table, string $userId, int $keep, DateTimeImmutable $before): void
    {
        /** @var list<array{id: string, user_id: string, visited_at: string}> $rows */
        $rows = $connection->createQueryBuilder()
            ->select('id', 'user_id', 'visited_at')
            ->from($table)
            ->where('user_id = :user')
            ->orderBy('visited_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setParameter('user', $userId)
            ->executeQuery()
            ->fetchAllAssociative();
        $kept    = 0;
        $capped  = [];
        $expired = [];
        foreach ($rows as $row) {
            if ($row['user_id'] !== $userId) {
                continue;
            }
            if (new DateTimeImmutable((string) $row['visited_at']) < $before) {
                $expired[] = $row['id'];
            } elseif ($kept >= $keep) {
                $capped[] = $row['id'];
            } else {
                ++$kept;

                continue;
            }
            if (count($capped) + count($expired) >= self::PRUNE_BATCH) {
                break;
            }
        }
        $this->deleteIds($connection, $table, $capped);
        // Audit VC2-2: an expired visit is deleted only while it is still older than the retention.
        $this->deleteIds($connection, $table, $expired, $before);
    }

    /**
     * The ids of the person's rows (of one page, or all), compared exactly.
     *
     * @return list<string>
     */
    private function rowIds(Connection $connection, string $table, string $userId, ?string $pageId = null): array
    {
        $query = $connection->createQueryBuilder()
            ->select('id', 'user_id', 'page_id')
            ->from($table)
            ->where('user_id = :user')
            ->setParameter('user', $userId);
        if ($pageId !== null) {
            $query->andWhere('page_id = :page')->setParameter('page', $pageId);
        }
        /** @var list<array{id: string, user_id: string, page_id: string}> $rows */
        $rows = $query->executeQuery()->fetchAllAssociative();
        $ids  = [];
        foreach ($rows as $row) {
            if ($row['user_id'] === $userId && ($pageId === null || $row['page_id'] === $pageId)) {
                $ids[$row['id']] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Deletes rows by primary key, in chunks; with `$visitedBefore`, only those still visited before it.
     *
     * @param list<string> $ids
     */
    private function deleteIds(Connection $connection, string $table, array $ids, ?DateTimeImmutable $visitedBefore = null): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values($ids), self::DELETE_CHUNK) as $chunk) {
            $deleted += (int) ($visitedBefore instanceof DateTimeImmutable
                ? $connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?) AND visited_at < ?', [$chunk, $visitedBefore], [ArrayParameterType::STRING, Types::DATETIME_IMMUTABLE])
                : $connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$chunk], [ArrayParameterType::STRING]));
        }

        return $deleted;
    }

    /**
     * @param class-string $class
     */
    private function tableExists(string $class): bool
    {
        return $this->connection()->createSchemaManager()->tablesExist([$this->table($class)]);
    }

    /**
     * @param class-string $class
     */
    private function table(string $class): string
    {
        return $this->manager()->getClassMetadata($class)->getTableName();
    }

    private function manager(): EntityManagerInterface
    {
        return $this->runner->manager();
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }
}
