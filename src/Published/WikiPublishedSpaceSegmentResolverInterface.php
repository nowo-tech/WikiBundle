<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3: maps a space's internal slug to the `{spaceSlug}` segment of the public routes and back, inside one owner. The
 * default ({@see WikiPublishedSlugSpaceSegmentResolver}) keeps the slug; a host whose slugs carry internal ids (an
 * owner id prefix) replaces it with `published_spaces.space_segment_resolver`, so the internal slug never reaches a
 * public answer — links, breadcrumbs, the search hits, the `?space=` filter.
 *
 * A segment must match the route requirement (`[a-z0-9]+(?:-[a-z0-9]+)*`, {@see WikiPublishedRoutes::SLUG}) and be
 * unique per owner. The bundle checks the round trip: a segment resolves only when `segment(scope, spaceSlug(scope,
 * $segment))` gives it back, so once the resolver maps a space the internal slug no longer resolves publicly. An unknown
 * segment answers 404, like a hidden space.
 */
interface WikiPublishedSpaceSegmentResolverInterface
{
    /** The public segment of a space of the owner (null: the space has no public URL; its pages are not linked). */
    public function segment(WikiPublishedScope $scope, string $spaceSlug): ?string;

    /** The internal slug of a public segment of the owner, or null (404). */
    public function spaceSlug(WikiPublishedScope $scope, string $segment): ?string;
}
