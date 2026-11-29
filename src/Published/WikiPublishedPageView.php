<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;

/**
 * 2.3: one public page, ready to show to anyone. The body is rendered for the public: sanitized, links to pages that
 * are not public read as plain text (no URL, slug or title of the target), mentions are never resolved to a person,
 * attachments and host file references are left out. No author, editor, revision, comment or history data.
 */
final readonly class WikiPublishedPageView
{
    /**
     * @param WikiPublishedSpace $space the published space
     * @param WikiPublishedPageSummary $page the page
     * @param string $html the public body (sanitized HTML)
     * @param list<WikiPublishedPageSummary> $breadcrumbs the public ancestors, root first (a non-public ancestor ends the trail)
     * @param string $etag a strong validator of what the reader gets (changes with the body, title, publication or space)
     */
    public function __construct(
        public WikiPublishedSpace $space,
        public WikiPublishedPageSummary $page,
        public string $html,
        public array $breadcrumbs,
        public string $etag,
    ) {
    }

    /** Last change of the page. */
    public function updatedAt(): DateTimeImmutable
    {
        return $this->page->updatedAt;
    }
}
