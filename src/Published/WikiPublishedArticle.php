<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;

/**
 * 2.3: one search hit over public pages, for a suggester (insert a link in a reply) or the public search. No author,
 * editor or revision data.
 */
final readonly class WikiPublishedArticle
{
    /**
     * @param string $pageId page id (UUID; stable across renames, for a host that stores the suggestion)
     * @param string $spaceSlug public segment of the published space (the host's mapping; by default its slug)
     * @param string $pageSlug page slug
     * @param string $title page title
     * @param string $excerpt plain-text excerpt around the match (no markup; never text of a page that is not public)
     * @param DateTimeImmutable $updatedAt last change of the page
     * @param array{scope: string, spaceSlug: string, pageSlug: string}|null $routeParameters parameters of the public page
     *                                                                                        route; null when the scope has no public URL segment
     * @param string|null $url absolute public URL of the page; null when the public routes are not loaded
     */
    public function __construct(
        public string $pageId,
        public string $spaceSlug,
        public string $pageSlug,
        public string $title,
        public string $excerpt,
        public DateTimeImmutable $updatedAt,
        public ?array $routeParameters,
        public ?string $url,
    ) {
    }
}
