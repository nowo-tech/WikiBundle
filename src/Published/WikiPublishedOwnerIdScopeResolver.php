<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;

use function preg_match;

/**
 * 2.3: the default {@see WikiPublishedScopeResolverInterface}: the public URL segment is the owner id itself, of one
 * owner kind (`published_spaces.owner_scope_type`, team by default). Only ids that fit a URL segment
 * ({@see self::SEGMENT}) have one. Stateless.
 */
final readonly class WikiPublishedOwnerIdScopeResolver implements WikiPublishedScopeResolverInterface
{
    /** What a `{scope}` segment may hold (also the route requirement). */
    public const SEGMENT = '[A-Za-z0-9][A-Za-z0-9_.-]{0,63}';

    public function __construct(private WikiSpaceOwnerScope $ownerScopeType = WikiSpaceOwnerScope::Team)
    {
    }

    public function resolve(string $segment): ?WikiPublishedScope
    {
        return preg_match('/\A' . self::SEGMENT . '\z/', $segment) === 1 ? new WikiPublishedScope($this->ownerScopeType, $segment) : null;
    }

    public function segment(WikiPublishedScope $scope): ?string
    {
        if ($scope->ownerScopeType !== $this->ownerScopeType || preg_match('/\A' . self::SEGMENT . '\z/', $scope->ownerScopeId) !== 1) {
            return null;
        }

        return $scope->ownerScopeId;
    }
}
