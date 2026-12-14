<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

use function array_unique;
use function array_values;

/**
 * 2.7: {@see WikiSpaceCreatorOnlyPolicyInterface} on the space rows, read fresh on every call (stateless, worker mode).
 */
final readonly class WikiSpaceCreatorOnlyPolicy implements WikiSpaceCreatorOnlyPolicyInterface
{
    public function __construct(private WikiSpaceRepositoryInterface $spaces)
    {
    }

    public function isVisibleTo(?WikiUserRef $viewer, string $spaceId): bool
    {
        $space = $this->spaces->findById($spaceId);

        return $space instanceof WikiSpace && $space->getId() === $spaceId && !$space->isHiddenFrom($viewer?->id);
    }

    public function visibleSpaceIds(?WikiUserRef $viewer, array $spaceIds): array
    {
        $spaceIds = array_values(array_unique($spaceIds));
        if ($spaceIds === []) {
            return [];
        }
        $found   = $this->spaces->findByIds($spaceIds);
        $visible = [];
        foreach ($spaceIds as $id) {
            $space = $found[$id] ?? null;
            if ($space instanceof WikiSpace && $space->getId() === $id && !$space->isHiddenFrom($viewer?->id)) {
                $visible[] = $id;
            }
        }

        return $visible;
    }
}
