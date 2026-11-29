<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;

/**
 * 2.3: one public page of a published space, as listed in its index or a breadcrumb. No id of an author, editor or
 * revision, and nothing of a page that is not public (its parent slug is null when the parent is not public).
 */
final readonly class WikiPublishedPageSummary
{
    /**
     * @param string $slug page slug (unique in its space)
     * @param string $title page title
     * @param string|null $icon UX icon name; null for none
     * @param string|null $parentSlug slug of the parent page when that page is public too; null otherwise
     * @param int $position sort position among its siblings
     * @param DateTimeImmutable $updatedAt last change of the page
     */
    public function __construct(
        public string $slug,
        public string $title,
        public ?string $icon,
        public ?string $parentSlug,
        public int $position,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
