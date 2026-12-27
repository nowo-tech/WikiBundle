<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): what upsertPage() did with one page.
 */
final readonly class WikiImportPageResult
{
    /** A new page. */
    public const CREATED = 'created';

    /** A new revision of the mapped page. */
    public const UPDATED = 'updated';

    /** Nothing to write (same content, or a source time not newer than the one imported). */
    public const UNCHANGED = 'unchanged';

    /** The mapped page is archived or in the trash in the wiki: left as it is. */
    public const SKIPPED = 'skipped';

    /**
     * @param string $externalId The page's id in the source
     * @param string $pageId The wiki page
     * @param string $outcome One of the constants
     * @param bool $parentPending Whether the parent is not imported yet (finish() places the page)
     * @param string|null $url The page's URL (path), when the router can generate it
     * @param list<string> $ignoredFlags The flags the port did not understand
     */
    public function __construct(
        public string $externalId,
        public string $pageId,
        public string $outcome,
        public bool $parentPending = false,
        public ?string $url = null,
        public array $ignoredFlags = [],
    ) {
    }
}
