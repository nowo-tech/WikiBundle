<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * A trash change (1.14, T065): {@see WikiEvents::PAGE_TRASHED}, {@see WikiEvents::TRASH_RESTORED} or
 * {@see WikiEvents::TRASH_PURGED} (after a purge the pages no longer exist: ids and the root title only).
 *
 * 2.4: `$kind` says what the batch holds — `page` (a page and its sub-pages, as up to 2.3) or `space` (a whole space:
 * `$rootTitle` is the space's name). Same event names for both, so audit, quota and files listeners need no new
 * subscription; a listener that only handles pages checks `$kind`.
 *
 * `$pageIds` of a space batch (audit ZHB-L-3): on trash and restore, the pages that go and come back with the space —
 * archived ones included, pages already in the page trash with their own batch left out (they stay there, announced by
 * their own batch); on purge, every page the purge deleted, those of the page batches inside included.
 */
final readonly class WikiTrashEvent
{
    /**
     * @param WikiSpace $space the space
     * @param string $batchId the deletion (the page the user deleted and its sub-pages)
     * @param string $rootTitle title of the page the user deleted
     * @param list<string> $pageIds every page of the deletion
     * @param object|null $actor user who acted (null: the retention command)
     * @param WikiTrashKind $kind 2.4: a page batch or a space
     */
    public function __construct(
        public WikiSpace $space,
        public string $batchId,
        public string $rootTitle,
        public array $pageIds,
        public ?object $actor = null,
        public WikiTrashKind $kind = WikiTrashKind::Page,
    ) {
    }

    /**
     * The actor's id (`getId()` as a string; null without an actor or an id), so listeners need not know the user
     * class (1.27).
     */
    public function actorId(): ?string
    {
        return WikiUserId::of($this->actor);
    }

    /**
     * 1.36: the space's id.
     */
    public function spaceId(): string
    {
        return $this->space->getId();
    }

    /**
     * 1.36: the space as a framework-free snapshot.
     */
    public function spaceSnapshot(): WikiSpaceSnapshot
    {
        return WikiSnapshots::space($this->space);
    }

    /**
     * 1.36: the actor as a framework-free reference; null without an actor.
     */
    public function actorRef(): ?WikiUserRef
    {
        return WikiUserRefs::fromUserOrNull($this->actor);
    }
}
