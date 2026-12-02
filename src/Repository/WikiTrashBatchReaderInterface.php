<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Repository;

use DateTimeImmutable;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;

/**
 * 2.4: the reads (and the person erasure) of the space trash, the per-space retention and the host's common trash page.
 * The bundle's Doctrine trash store implements it next to {@see WikiTrashRepositoryInterface}; a trash store of the host
 * that does not keeps the 2.3 behaviour (one retention for the instance, no space batches, an empty `entriesOf()`).
 *
 * Persistence adapter of the bundle's own entities, not a host port (REQ-ARCH-001).
 */
interface WikiTrashBatchReaderInterface
{
    /**
     * Root entries deleted before the date, oldest first (with their page and space), at most `$limit` after `$offset`.
     *
     * @return list<WikiTrashEntry>
     */
    public function expiredRoots(DateTimeImmutable $before, int $limit, int $offset = 0): array;

    /**
     * Spaces in the trash since before the date, oldest first, at most `$limit` after `$offset`.
     *
     * @return list<WikiSpace>
     */
    public function trashedSpacesBefore(DateTimeImmutable $before, int $limit, int $offset = 0): array;

    /**
     * Root entries of the spaces that are not themselves in the trash, newest first, at most `$limit`.
     *
     * @param list<string> $spaceIds
     *
     * @return list<WikiTrashEntry>
     */
    public function rootsOf(array $spaceIds, int $limit): array;

    /**
     * The spaces among the ids that are in the trash, newest first, at most `$limit`.
     *
     * @param list<string> $spaceIds
     *
     * @return list<WikiSpace>
     */
    public function trashedSpacesOf(array $spaceIds, int $limit): array;

    /**
     * Pages per batch.
     *
     * @param list<string> $batchIds
     *
     * @return array<string, int>
     */
    public function batchSizes(array $batchIds): array;

    /**
     * The page ids among the given ones that are in the trash, or whose space is (personal-data export).
     *
     * @param list<string> $pageIds
     *
     * @return array<string, true>
     */
    public function trashedAmong(array $pageIds): array;

    /**
     * What the person moved to the trash (personal-data export): page batches (roots) and spaces still in the trash.
     *
     * @return list<array{kind: string, batch_id: string, space_id: string, page_id: string|null, trashed_at: DateTimeImmutable}>
     */
    public function trashedBy(string $userId): array;

    /**
     * Personal-data erasure: forgets the person as the one who deleted a page batch or a space (rows stay).
     *
     * @return int rows changed
     */
    public function eraseTrashedBy(string $userId): int;
}
