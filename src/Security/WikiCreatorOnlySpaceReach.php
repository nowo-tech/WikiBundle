<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_filter;
use function array_values;

/**
 * 2.7 (WK-CREATOR-ONLY): decorates the spaces a user reaches (the host's reach, or the bundle's default resolver) so a
 * creator-only space is never among another person's spaces: the space lists, switcher, link picker, quick access,
 * search, AI context and the 1.x membership rule built on it never name or count it, whatever the host's reach
 * answered. Stateless.
 */
final readonly class WikiCreatorOnlySpaceReach implements WikiSpaceAccessResolverInterface
{
    public function __construct(private WikiSpaceAccessResolverInterface $inner)
    {
    }

    public function listSpacesForUser(UserInterface $user): array
    {
        $userId = WikiUserRefs::fromUser($user)->id;

        return array_values(array_filter(
            $this->inner->listSpacesForUser($user),
            static fn (WikiSpace $space): bool => !$space->isHiddenFrom($userId),
        ));
    }

    public function canAccessSpace(UserInterface $user, WikiSpace $space): bool
    {
        return !$space->isHiddenFrom(WikiUserRefs::fromUser($user)->id) && $this->inner->canAccessSpace($user, $space);
    }
}
