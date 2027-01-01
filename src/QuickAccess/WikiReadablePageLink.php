<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

/**
 * 2.18 (#601): a page the viewer may read now, as {@see WikiQuickAccess::readablePages()} and
 * {@see WikiQuickAccess::favouriteLinks()} return it. Named apart from the `Entity\WikiPageLink` (a page linked to a
 * host object). Built for one call and dropped with it.
 */
final readonly class WikiReadablePageLink
{
    /**
     * @param string $id the page id
     * @param string $title the page title
     * @param string $url the page's `page_view` URL (path; tenant paths through the router, as every wiki link)
     * @param string $spaceId the id of the page's space
     * @param string $spaceTitle the name of the page's space
     * @param string|null $icon the page icon as stored (`<prefix>:<name>`), or null for none
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $url,
        public string $spaceId,
        public string $spaceTitle,
        public ?string $icon = null,
    ) {
    }
}
