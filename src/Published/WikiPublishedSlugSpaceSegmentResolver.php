<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3: the default {@see WikiPublishedSpaceSegmentResolverInterface}: the public segment is the space's own slug.
 * Stateless.
 */
final readonly class WikiPublishedSlugSpaceSegmentResolver implements WikiPublishedSpaceSegmentResolverInterface
{
    public function segment(WikiPublishedScope $scope, string $spaceSlug): string
    {
        return $spaceSlug;
    }

    public function spaceSlug(WikiPublishedScope $scope, string $segment): string
    {
        return $segment;
    }
}
