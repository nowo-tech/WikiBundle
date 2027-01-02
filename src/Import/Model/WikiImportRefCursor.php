<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportRefsInterface;

/**
 * 2.18 (#599): the keyset position of {@see WikiImportRefsInterface::pageRefs()}: the next page starts after this
 * space id, page id and mapping id.
 */
final readonly class WikiImportRefCursor
{
    public function __construct(
        public string $spaceId,
        public string $pageId,
        public string $refId,
    ) {
    }

    /** The cursor that continues after the record (the last one of a page). */
    public static function after(WikiImportRefRecord $record): self
    {
        return new self($record->spaceId, $record->pageId, $record->refId);
    }
}
