<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3: a published space and its public pages (in tree order: position, then slug), for the space's public index.
 */
final readonly class WikiPublishedSpaceIndex
{
    /**
     * @param WikiPublishedSpace $space the space
     * @param list<WikiPublishedPageSummary> $pages its public pages
     */
    public function __construct(
        public WikiPublishedSpace $space,
        public array $pages,
    ) {
    }
}
