<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use DateTimeImmutable;

/**
 * 2.4: one batch of the trash, as {@see WikiTrashService::entriesOf()} lists them for a host's common trash page and the
 * REST API answers them. Framework-free: ids, texts and dates only.
 */
final readonly class WikiTrashBatch
{
    /**
     * @param WikiTrashKind $kind a page (with its sub-pages) or a space
     * @param string $batchId the restore / purge handle
     * @param string $spaceId the space of the batch (the trashed space itself for a space batch)
     * @param string $spaceSlug its slug
     * @param string $title the root page's title, or the space's name
     * @param int $pageCount pages of the batch (for a space: its pages when it went to the trash)
     * @param string|null $trashedBy id of the person who deleted it; null for a trusted call, an older deletion or after
     *                               their erasure
     * @param DateTimeImmutable $trashedAt when it went to the trash
     * @param DateTimeImmutable $purgeOn when the retention purges it (`trashedAt` + the space's retention days)
     * @param string|null $rootPageId the page the user deleted (page batches); null for a space
     */
    public function __construct(
        public WikiTrashKind $kind,
        public string $batchId,
        public string $spaceId,
        public string $spaceSlug,
        public string $title,
        public int $pageCount,
        public ?string $trashedBy,
        public DateTimeImmutable $trashedAt,
        public DateTimeImmutable $purgeOn,
        public ?string $rootPageId = null,
    ) {
    }
}
