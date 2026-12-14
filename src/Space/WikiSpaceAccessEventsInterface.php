<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use InvalidArgumentException;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.7 (WK-CREATOR-ONLY): the host reports the access changes only it knows of — the grants of its restricted spaces —
 * so every access-affecting change of a space reaches the same {@see WikiEvents::SPACE_ACCESS_CHANGED} listeners
 * ({@see WikiSpaceAccessChangedEvent}) as the ones the bundle dispatches itself (public service, SemVer).
 * Framework-free: ids and plain values in.
 */
interface WikiSpaceAccessEventsInterface
{
    /**
     * Dispatches a grant change of the space (after your own change committed: the event is dispatched at once, or at
     * the end of an open wiki scope) and logs it (ids only).
     *
     * @param WikiSpaceAccessChange $change {@see WikiSpaceAccessChange::GrantAdded}, `GrantRemoved` or `GrantChanged`
     * @param string $spaceId the space id, exactly as stored
     * @param WikiUserRef|null $actor who changed it; null for a trusted call without a person
     * @param array<string, scalar|null> $before the grant before the change (empty for an added grant), such as
     *                                           `['subject' => 'user:42', 'level' => 'read']`
     * @param array<string, scalar|null> $after the grant after the change (empty for a removed grant)
     *
     * @throws InvalidArgumentException when the change is not a grant change, a value is not a scalar or null, or the
     *                                  values are over the limits (at most 32 per side, names of 1 to 64 bytes, strings
     *                                  of at most 1024 bytes; audit ZJO-4)
     * @throws WikiSpaceNotFoundException when the space does not exist
     */
    public function recordGrantChange(WikiSpaceAccessChange $change, string $spaceId, ?WikiUserRef $actor, array $before, array $after): void;
}
