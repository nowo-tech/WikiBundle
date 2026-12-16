<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Closure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * 2.12.0 (audit ZLF-I-1): the `$mayTake` rule of a deletion made in the UI ({@see WikiTrashService::delete()}), as the
 * REST API's: every page the deletion takes — the page and its whole sub-tree, archived pages included — must be
 * readable by the person with every ancestor and deletable by them ({@see WikiAction::Delete}). One page that is not
 * refuses the whole deletion ({@see WikiTrashSubTreeRefusedException}, nothing written): sub-pages the person cannot
 * see or delete no longer go to the trash with their parent. The trash asks it under the space lock, on the very pages
 * it moves. Stateless: a new rule per call (its read cache lives as long as the call).
 */
final class WikiTrashTakeRule
{
    /**
     * @return Closure(WikiPage): bool
     */
    public static function of(WikiSpaceGuard $guard, UserInterface $user, WikiSpace $space): Closure
    {
        $decisions = [];

        return static function (WikiPage $page) use ($guard, $user, $space, &$decisions): bool {
            return $guard->isPageReadable($user, $space, $page, $decisions) && $guard->isGranted($user, WikiAction::Delete, $space, $page);
        };
    }
}
