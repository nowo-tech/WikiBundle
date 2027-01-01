<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use DateTimeImmutable;
use Nowo\WikiBundle\Import\WikiImportRefsInterface;

/**
 * 2.18 (#599): one page mapping of the import port, as {@see WikiImportRefsInterface::pageRefs()} reads it.
 */
final readonly class WikiImportRefRecord
{
    /**
     * @param string $refId the mapping's id (part of the keyset cursor)
     * @param string $spaceId the space
     * @param string $source the source system
     * @param string $externalId the page's id in the source
     * @param string $pageId the wiki page
     * @param string $title the wiki page's title now
     * @param string|null $importRevisionId the revision the import wrote last; null for a mapping written before 2.18
     * @param string|null $currentRevisionId the page's current revision
     * @param bool|null $editedSinceImport whether the page was edited in the wiki since the import (its current revision
     *                                     is another one, the import's possibly pruned); null for a mapping written
     *                                     before 2.18 (unknown)
     * @param bool $archived the page is archived (a page in the trash is archived too)
     * @param bool $trashed the page is in the trash
     * @param DateTimeImmutable|null $sourceUpdatedAt when the source last changed the page, as the last upsert said
     * @param DateTimeImmutable $updatedAt when an import last touched the mapping
     * @param array<string, scalar|null> $meta the meta map of the last upsert
     */
    public function __construct(
        public string $refId,
        public string $spaceId,
        public string $source,
        public string $externalId,
        public string $pageId,
        public string $title,
        public ?string $importRevisionId,
        public ?string $currentRevisionId,
        public ?bool $editedSinceImport,
        public bool $archived,
        public bool $trashed,
        public ?DateTimeImmutable $sourceUpdatedAt,
        public DateTimeImmutable $updatedAt,
        public array $meta = [],
    ) {
    }
}
