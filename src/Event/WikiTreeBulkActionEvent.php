<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use DateTimeImmutable;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tree\WikiTreeBulkAction;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.12.0 ({@see WikiEvents::PAGE_BULK_ACTION}): one page of a bulk action of the page tree, after the whole action
 * committed (an export: once its archive was built), for the host's audit. Every page of one action carries the same
 * `$operationId` and `$total`. Ids and the title only, never the body; framework-free values (REQ-ARCH-001).
 *
 * The page's own events still fire as before (moved, archived, trashed), also after the commit.
 */
final readonly class WikiTreeBulkActionEvent
{
    /**
     * @param string $operationId one id per bulk action (shared by its pages)
     * @param WikiTreeBulkAction $action what was done
     * @param string $spaceId the wiki
     * @param string $pageId the page
     * @param string $title the page's title when the action ran
     * @param int $position 1-based place of the page in the action
     * @param int $total pages of the action
     * @param object|null $actor the person
     * @param DateTimeImmutable $occurredAt when the action ran
     * @param string|null $toParentId a move: the new parent (null: the top level); null otherwise
     */
    public function __construct(
        public string $operationId,
        public WikiTreeBulkAction $action,
        public string $spaceId,
        public string $pageId,
        public string $title,
        public int $position,
        public int $total,
        public ?object $actor,
        public DateTimeImmutable $occurredAt,
        public ?string $toParentId = null,
    ) {
    }

    /** The actor's id (`getId()` as a string; null without an actor or an id). */
    public function actorId(): ?string
    {
        return WikiUserId::of($this->actor);
    }

    /** The actor as a framework-free reference; null without an actor. */
    public function actorRef(): ?WikiUserRef
    {
        return WikiUserRefs::fromUserOrNull($this->actor);
    }
}
