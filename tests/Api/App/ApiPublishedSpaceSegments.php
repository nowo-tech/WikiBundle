<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Published\WikiPublishedSpaceSegmentResolverInterface;

use function str_starts_with;
use function substr;

/**
 * 2.3: the test host's public space segments — an internal slug `org-<id>-<name>` shows as `<name>`, `org-<id>` as
 * `wiki`; any other slug as itself.
 */
final class ApiPublishedSpaceSegments implements WikiPublishedSpaceSegmentResolverInterface
{
    public const INTERNAL = 'org-6f0e1234';

    /** A published space that has no public segment (hidden). */
    public const NO_SEGMENT = 'unlisted';

    public function segment(WikiPublishedScope $scope, string $spaceSlug): ?string
    {
        if ($spaceSlug === self::INTERNAL) {
            return 'wiki';
        }
        if ($spaceSlug === self::NO_SEGMENT) {
            return null;
        }

        return str_starts_with($spaceSlug, self::INTERNAL . '-') ? substr($spaceSlug, 13) : $spaceSlug;
    }

    public function spaceSlug(WikiPublishedScope $scope, string $segment): string
    {
        return match ($segment) {
            'wiki'     => self::INTERNAL,
            'handbook' => self::INTERNAL . '-handbook',
            default    => $segment,
        };
    }
}
