<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use DateTimeImmutable;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.7 (WK-CREATOR-ONLY): {@see WikiEvents::SPACE_ACCESS_CHANGED} — a change that affects who may reach a space, after
 * it committed. Dispatched for every space (the bundle does not know which ones the host restricts); a host turns the
 * ones of its restricted spaces into an audit entry and a notification to the creator and the people with a grant.
 *
 * Before / after hold plain values only (strings, integers, booleans, null), never an entity:
 *
 * | Change | Before / after keys |
 * | ------ | ------------------- |
 * | `grant_*` | as the host reported them (`WikiSpaceAccessEventsInterface::recordGrantChange()`) |
 * | `creator_only_enabled`, `creator_only_disabled` | `creator_only`, `creator_id` |
 * | `owner_recovered` | `creator_id`, `creator_only` (after: also `reason`) |
 * | `renamed` | `name`, `slug` |
 * | `archived`, `unarchived` | `archived` |
 * | `trashed`, `restored` | `trashed` (after of `trashed`: also `trash_batch_id`, `pages`) |
 * | `deleted` | before: `exists`, `name`, `slug`; after: `exists`, `pages` |
 * | `published`, `unpublished` | `published` |
 * | `imported` | before: none; after: `format`, `created`, `updated`, `skipped`, `failed` (2.17.0) |
 * | `exported` | before: none; after: `format`, `pages` |
 *
 * The space snapshot is the space after the change (for `deleted`, as it was before its row went; null when the
 * space was gone before the event could be built). Its name is the creator-only space's name: hand it on only to the
 * people {@see WikiSpaceCreatorOnlyPolicyInterface::isSnapshotVisibleTo()} allows.
 */
final readonly class WikiSpaceAccessChangedEvent
{
    /**
     * @param WikiSpaceAccessChange $change what changed
     * @param string $spaceId the space id
     * @param WikiUserRef|null $actor who did it; null for a trusted call without a person (a command, the retention)
     * @param array<string, scalar|null> $before the values before the change
     * @param array<string, scalar|null> $after the values after the change
     * @param WikiSpaceSnapshot|null $space the space after the change (see the class)
     * @param DateTimeImmutable $at when it happened
     */
    public function __construct(
        public WikiSpaceAccessChange $change,
        public string $spaceId,
        public ?WikiUserRef $actor,
        public array $before,
        public array $after,
        public ?WikiSpaceSnapshot $space,
        public DateTimeImmutable $at,
    ) {
    }

    /**
     * The actor's id; null without an actor or an id.
     */
    public function actorId(): ?string
    {
        return $this->actor?->id;
    }

    /**
     * Whether the space is creator-only after the change.
     */
    public function isCreatorOnly(): bool
    {
        return $this->space?->creatorOnly === true;
    }
}
