<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

use function is_string;

/**
 * 2.7 (WK-CREATOR-ONLY): `is_granted('NOWO_WIKI_SPACE_VISIBLE', $space)` — whether the creator-only rule lets the
 * signed-in user see the space (a {@see WikiSpaceSnapshot}, or a space id). It answers that rule only (granted for a
 * space that is not creator-only): combine it with the host's own access rules. Denied without a signed-in user that
 * has an id, and for an unknown space id. Stateless.
 *
 * @extends Voter<string, string|WikiSpaceSnapshot>
 */
final class WikiCreatorOnlyVoter extends Voter
{
    /** The attribute this voter decides. */
    public const VISIBLE = 'NOWO_WIKI_SPACE_VISIBLE';

    public function __construct(private readonly WikiSpaceCreatorOnlyPolicyInterface $policy)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::VISIBLE && ($subject instanceof WikiSpaceSnapshot || is_string($subject));
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user   = $token->getUser();
        $viewer = $user instanceof UserInterface ? WikiUserRefs::fromUser($user) : null;

        if ($subject instanceof WikiSpaceSnapshot) {
            return $this->policy->isSnapshotVisibleTo($viewer, $subject);
        }

        return is_string($subject) && $this->policy->isVisibleTo($viewer, $subject);
    }
}
