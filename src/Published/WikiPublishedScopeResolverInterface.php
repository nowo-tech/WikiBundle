<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3: maps the `{scope}` segment of the public routes to an owner and back. The default
 * ({@see WikiPublishedOwnerIdScopeResolver}) reads the segment as the owner id of `published_spaces.owner_scope_type`;
 * a host that shows another value in its public URLs (an organization slug) replaces it with
 * `published_spaces.scope_resolver`. An unknown segment answers null (404).
 */
interface WikiPublishedScopeResolverInterface
{
    /** The owner of a public URL segment, or null when there is none. */
    public function resolve(string $segment): ?WikiPublishedScope;

    /** The public URL segment of an owner, or null when it has none (its pages get no public URL). */
    public function segment(WikiPublishedScope $scope): ?string;
}
