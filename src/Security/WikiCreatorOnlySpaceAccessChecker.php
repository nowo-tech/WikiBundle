<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * 2.7 (WK-CREATOR-ONLY): decorates the space checker (outside the archived-space rule) with the creator-only rule: on a
 * creator-only space every action is refused to everyone but its creator — space managers, organisation, project and
 * instance administrators, API tokens and MCP / console callers acting as someone else alike — before the inner
 * checker is asked. `View` refused makes the space answer as a missing one (`deny_status`) and leaves it out of every
 * list, tree, search, link, backlink, favourite, recent, AI source, export and API answer built on the checker. The
 * creator is still asked of the inner checker (the host's rules): a creator the host no longer lets in stays out, and
 * nobody else takes over (no automatic hand-over).
 *
 * Stateless (worker mode): the decision is read from the space row every time.
 */
final readonly class WikiCreatorOnlySpaceAccessChecker implements WikiSpaceAccessCheckerInterface
{
    public function __construct(private WikiSpaceAccessCheckerInterface $inner, private WikiCreatorOnlyViewer $creatorOnlyViewer = new WikiCreatorOnlyViewer())
    {
    }

    public function isGranted(UserInterface $user, WikiAction $action, WikiSpace $space, ?WikiPage $page = null): bool
    {
        if ($space->isHiddenFrom($this->creatorOnlyViewer->idOf($user))) {
            return false;
        }

        return $this->inner->isGranted($user, $action, $space, $page);
    }
}
