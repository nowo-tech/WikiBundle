<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\User\WikiRefUser;
use Nowo\WikiBundle\User\WikiUserClassPolicy;
use Nowo\WikiBundle\ValueObject\WikiNewSpace;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.7 (audit ZJO-1): the one id a viewer is compared with a space's `creator_id` by. The creator is recorded as an id
 * of `nowo_wiki.user_class` ({@see WikiNewSpace::$creatorId}), so a viewer counts only
 * when {@see WikiUserClassPolicy::isAccepted()} accepts its class (`user_class` or a listed
 * `accepted_user_classes` entry — the same person by id, as for comments and history); an administrator class, an API
 * client class or any other class with the same numeric id is nobody (null), and so is a viewer without an id. A
 * {@see WikiUserRef} is judged by the object it stands for ({@see WikiUserRefs::object()}: its user, or a
 * {@see WikiRefUser} of its class); a {@see WikiStoredUserRef} is a `user_class` id.
 *
 * Without a class policy (a hand-built service) every viewer is nobody: deny by default. Stateless (worker mode).
 */
final readonly class WikiCreatorOnlyViewer
{
    public function __construct(private ?WikiUserClassPolicy $classes = null)
    {
    }

    /**
     * @param object|null $viewer a security user, a {@see WikiUserRef}, a {@see WikiStoredUserRef}, or null
     *
     * @return string|null the id to compare with `creator_id` byte for byte, or null (nobody's creator)
     */
    public function idOf(?object $viewer): ?string
    {
        if ($viewer instanceof WikiUserRef) {
            $viewer = WikiUserRefs::object($viewer);
        }
        if ($viewer instanceof WikiStoredUserRef) {
            return $viewer->id;
        }
        if ($viewer === null || !$this->classes instanceof WikiUserClassPolicy || !$this->classes->isAccepted($viewer)) {
            return null;
        }

        return WikiUserRefs::fromUser($viewer)->id;
    }
}
