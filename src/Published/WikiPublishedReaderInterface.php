<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3 (`published_spaces`): the anonymous read model. A page is public when it is marked published, its space is
 * published and not archived (nor being purged), the page is not archived (a trashed page is archived) and it has a
 * current revision (a page never saved is a draft). Anything else — another owner's space, an unknown slug, a
 * hidden page — reads as missing (null), never as forbidden. Read-only; stateless (worker mode).
 */
interface WikiPublishedReaderInterface
{
    /**
     * The owner's published spaces (name order); spaces without a public segment are left out.
     *
     * @return list<WikiPublishedSpace>
     */
    public function spaces(WikiPublishedScope $scope): array;

    /**
     * A published space of the owner and its public pages, or null. `$spaceSlug` is the public segment
     * ({@see WikiPublishedSpaceSegmentResolverInterface}; by default the space slug).
     */
    public function space(WikiPublishedScope $scope, string $spaceSlug): ?WikiPublishedSpaceIndex;

    /**
     * A public page of a published space of the owner, rendered for the public, or null.
     */
    public function page(WikiPublishedScope $scope, string $spaceSlug, string $pageSlug): ?WikiPublishedPageView;
}
