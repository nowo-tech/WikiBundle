<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): the wiki page an external id was imported as: resolve(). The host uses it to rewrite links
 * between source pages into wiki links.
 */
final readonly class WikiImportPageRef
{
    /**
     * @param string $externalId The page's id in the source
     * @param string $pageId The wiki page
     * @param string $slug The page's slug in its space
     * @param string|null $url The page's URL (path), when the router can generate it
     * @param array<string, scalar|null> $meta The meta map of the last upsert
     */
    public function __construct(
        public string $externalId,
        public string $pageId,
        public string $slug,
        public ?string $url = null,
        public array $meta = [],
    ) {
    }
}
