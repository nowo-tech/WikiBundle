<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\Uuid;

use function array_chunk;
use function array_keys;
use function count;
use function is_numeric;
use function min;

/**
 * 2.18 (#601): the kit's {@see WikiFavouriteStoreInterface}, over the `<table_prefix>_page_favourites` table
 * ({@see WikiPageFavourite}), the default of `nowo_wiki.favourites.store`.
 *
 * The limit holds under concurrency without a locking read (house rule for MySQL / MariaDB, and safe on PostgreSQL):
 * every favourite written since 2.18 takes a numbered `slot` of its person, unique per `(user_id, slot)`. add() reads
 * the person's rows (a plain read), picks the lowest free slot in `1..$limit` and inserts the row in a unit of its own.
 * Two requests racing for the last free slot pick the same one: the unique key lets exactly one in, the other hits
 * {@see UniqueConstraintViolationException}, reads again and answers {@see FavouriteAddResult::AlreadyFavourite} (the
 * same page), {@see FavouriteAddResult::LimitReached} (the slot was the last) or tries the next free slot, at most
 * {@see self::MAX_ATTEMPTS} inserts in all; after that the call is a lock conflict ({@see TransientStorageFailure}).
 * Insert-then-count was rejected: under REPEATABLE READ two inserts each count their own row only and both stay
 * (`max + 1`). Rows written before 2.18 keep a NULL slot until the UPGRADING backfill: they count toward the limit
 * and never block a slot (NULLs are distinct in a unique key on every supported platform).
 *
 * Exact ids (audit VC-2, REQ-SEC-006): the rows the SQL returns for a person are compared again with `===`; only the
 * exact ones count and are written or deleted (by primary key), while the slots of every returned row are avoided (the
 * range grows by the look-alike rows), so a look-alike person under a folding collation never makes the insert collide
 * on a slot nor uses up the person's slots. A look-alike row of the same page holds `(user_id, page_id)` for this
 * person too: add() answers {@see FavouriteAddResult::AlreadyFavourite} (2.17: Unchanged), never a conflict (audit
 * ZVV-L2). Writes go through DBAL in the wiki's
 * runner ({@see WikiTransactionRunner::runOnConnection()}): nothing is flushed. Stateless (worker mode).
 */
final readonly class DoctrineWikiFavouriteStore implements WikiFavouriteStoreInterface
{
    /** Inserts tried at most by one add() (the first one included). */
    public const MAX_ATTEMPTS = 3;

    /** The largest slot a SMALLINT column holds. */
    public const MAX_SLOT = 32767;

    /** Queries pageIdsOf() runs at most to fill its limit past look-alike rows (audit ZVV-L3). */
    public const READ_ROUNDS = 4;

    /** Rows deleted per statement. */
    private const DELETE_CHUNK = 500;

    public function __construct(private WikiTransactionRunner $runner)
    {
    }

    public function add(string $userId, string $pageId, int $limit): FavouriteAddResult
    {
        $limit      = min($limit, self::MAX_SLOT);
        $connection = $this->connection();
        $table      = $this->table();
        for ($attempt = 1;; ++$attempt) {
            // A plain read (no lock): the person's rows, exactly compared.
            $rows    = $this->rows($connection, $table, $userId);
            $taken   = [];
            $own     = 0;
            $foreign = 0;
            foreach ($rows as $row) {
                if (is_numeric($row['slot'])) {
                    $taken[(int) $row['slot']] = true;
                }
                if ($row['user_id'] !== $userId) {
                    // Audit ZVV-L2: a look-alike person's row of the same page (folding collation) holds the unique key
                    // `(user_id, page_id)` for this person too, so no insert can pass: the 2.17 answer (Unchanged).
                    if ($row['page_id'] === $pageId) {
                        return FavouriteAddResult::AlreadyFavourite;
                    }
                    // A look-alike person's row (folding collation): its slot is avoided, beyond this person's range.
                    $foreign += is_numeric($row['slot']) ? 1 : 0;

                    continue;
                }
                if ($row['page_id'] === $pageId) {
                    return FavouriteAddResult::AlreadyFavourite;
                }
                ++$own;
            }
            // The search range grows by the look-alike rows' slots, so they never block this person (bounded by SMALLINT).
            $slot = $this->freeSlot($taken);
            if ($own >= $limit || $slot > min(self::MAX_SLOT, $limit + $foreign)) {
                return FavouriteAddResult::LimitReached;
            }
            if ($attempt > self::MAX_ATTEMPTS) {
                throw new TransientStorageFailure(1);
            }

            try {
                // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
                $this->runner->runOnConnection(static fn (): int => (int) $connection->insert($table, [
                    'id'         => Uuid::generate()->toString(),
                    'page_id'    => $pageId,
                    'user_id'    => $userId,
                    'slot'       => $slot,
                    'created_at' => new DateTimeImmutable(),
                ], ['slot' => Types::SMALLINT, 'created_at' => Types::DATETIME_IMMUTABLE]));

                return FavouriteAddResult::Added;
            } catch (UniqueConstraintViolationException) {
                // A concurrent request took the slot or added the same page (this person's row, or a look-alike's under
                // a folding collation): read again, which answers AlreadyFavourite for either.
            }
        }
    }

    public function remove(string $userId, string $pageId): bool
    {
        $table = $this->table();

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($userId, $pageId, $table): bool {
            $connection = $this->connection();
            $ids        = [];
            foreach ($this->rows($connection, $table, $userId, $pageId) as $row) {
                if ($row['user_id'] === $userId && $row['page_id'] === $pageId) {
                    $ids[$row['id']] = true;
                }
            }

            return $this->deleteIds($connection, $table, array_keys($ids)) > 0;
        });
    }

    /**
     * 2.17 backward compatibility (one minor): removes one of the person's favourites by its row id, whatever its page.
     * Another person's row and an unknown id are left alone.
     *
     * @deprecated since 2.18, removed in 2.19: remove by page id ({@see self::remove()})
     *
     * @return bool whether a row was deleted
     */
    public function removeByRowId(string $userId, string $rowId): bool
    {
        $table = $this->table();

        // @igor-ignore - the closure is one unit of work, run and released by the runner within this call; nothing is kept on the service.
        return $this->runner->runOnConnection(function () use ($userId, $rowId, $table): bool {
            $connection = $this->connection();
            /** @var list<array{id: string, user_id: string}> $rows */
            $rows = $connection->createQueryBuilder()
                ->select('id', 'user_id')
                ->from($table)
                ->where('id = :id')
                ->setParameter('id', $rowId)
                ->executeQuery()
                ->fetchAllAssociative();
            $ids = [];
            foreach ($rows as $row) {
                if ($row['id'] === $rowId && $row['user_id'] === $userId) {
                    $ids[] = $row['id'];
                }
            }

            return $this->deleteIds($connection, $table, $ids) > 0;
        });
    }

    /**
     * Audit ZVV-L3: the SQL may return look-alike rows (folding collation) that the exact comparison drops, so the read
     * over-fetches (twice `$limit`, doubled each round) and reads on until `$limit` ids are found or the rows run out,
     * at most {@see self::READ_ROUNDS} queries.
     */
    public function pageIdsOf(string $userId, int $limit): array
    {
        if ($limit < 1 || $userId === '') {
            return [];
        }
        $connection = $this->connection();
        $table      = $this->table();
        $ids        = [];
        $offset     = 0;
        for ($round = 0, $batch = $limit * 2; $round < self::READ_ROUNDS; ++$round, $offset += $batch, $batch *= 2) {
            /** @var list<array{user_id: string, page_id: string}> $rows */
            $rows = $connection->createQueryBuilder()
                ->select('user_id', 'page_id')
                ->from($table)
                ->where('user_id = :user')
                ->orderBy('created_at', 'DESC')
                ->addOrderBy('id', 'DESC')
                ->setParameter('user', $userId)
                ->setFirstResult($offset)
                ->setMaxResults($batch)
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                if ($row['user_id'] === $userId) {
                    $ids[] = $row['page_id'];
                    if (count($ids) === $limit) {
                        return $ids;
                    }
                }
            }
            if (count($rows) < $batch) {
                break;
            }
        }

        return $ids;
    }

    public function countOf(string $userId): int
    {
        $count = 0;
        foreach ($this->rows($this->connection(), $this->table(), $userId) as $row) {
            if ($row['user_id'] === $userId) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * The lowest slot no returned row holds.
     *
     * @param array<int, true> $taken
     */
    private function freeSlot(array $taken): int
    {
        $slot = 1;
        while (isset($taken[$slot])) {
            ++$slot;
        }

        return $slot;
    }

    /**
     * The rows the SQL returns for a person (of one page, or all); the caller compares them exactly.
     *
     * @return list<array{id: string, user_id: string, page_id: string, slot: int|string|null}>
     */
    private function rows(Connection $connection, string $table, string $userId, ?string $pageId = null): array
    {
        $query = $connection->createQueryBuilder()
            ->select('id', 'user_id', 'page_id', 'slot')
            ->from($table)
            ->where('user_id = :user')
            ->setParameter('user', $userId);
        if ($pageId !== null) {
            $query->andWhere('page_id = :page')->setParameter('page', $pageId);
        }
        /** @var list<array{id: string, user_id: string, page_id: string, slot: int|string|null}> $rows */
        $rows = $query->executeQuery()->fetchAllAssociative();

        return $rows;
    }

    /**
     * Deletes rows by primary key, in chunks.
     *
     * @param list<string> $ids
     */
    private function deleteIds(Connection $connection, string $table, array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $deleted += (int) $connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$chunk], [ArrayParameterType::STRING]);
        }

        return $deleted;
    }

    private function table(): string
    {
        return $this->runner->manager()->getClassMetadata(WikiPageFavourite::class)->getTableName();
    }

    private function connection(): Connection
    {
        return $this->runner->manager()->getConnection();
    }
}
