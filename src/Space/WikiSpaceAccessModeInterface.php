<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use LogicException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.7 (WK-CREATOR-ONLY, `creator_only.enabled`): the creator-only mode of a space (public service, SemVer).
 * Framework-free: ids in, snapshots out.
 *
 * - **Who**: only the space's creator (the id recorded when it was created, `WikiNewSpace::$creatorId`), who must also
 *   open the space and hold `Manage` on it through the space checker (the host's rules). Nobody else — not a space
 *   manager, an organisation, project or instance administrator, nor a trusted call without a person — may turn it on
 *   or off: there is no null actor here, and a {@see WikiSpaceAccessCheckEvent} listener ({@see WikiEvents::SPACE_ACCESS_CHECK},
 *   actions {@see WikiSpaceLifecycleAction::CreatorOnlyOn} / `CreatorOnlyOff`) can only narrow it. A space the
 *   person may not see answers {@see WikiSpaceNotFoundException}; a visible space they may not change,
 *   {@see WikiSpaceAccessDeniedException}. A space without a known creator (created before 2.7, or without
 *   `creatorId`) can be creator-only only after the operator names one with `wiki:space:recover-owner`.
 * - **Effect**: on, the space is refused and hidden to everyone but its creator on every surface of the bundle, its
 *   knowledge-base publication is taken back and it cannot be published again until it is off.
 * - **Concurrency** (REQ-RUNTIME-003): one transaction under the space row lock; `$expectedVersion` (the snapshot's
 *   `version`) is compared under it ({@see WikiSpaceVersionConflictException}); a lock conflict surfaces as
 *   {@see TransientStorageFailure} (nothing written). A repeated call writes nothing.
 * - **Events**: {@see WikiEvents::SPACE_ACCESS_CHANGED} after commit (`creator_only_enabled` / `creator_only_disabled`).
 *
 * @throws LogicException from every change when `creator_only.enabled` is off
 */
interface WikiSpaceAccessModeInterface
{
    /**
     * Whether `creator_only.enabled` is on (the mode can be used at all).
     */
    public function isEnabled(): bool;

    /**
     * Whether the person may turn the mode of the space on or off (to offer the "Only me" choice): the option is on,
     * the space exists and is not in the trash, the person is its creator and the space checker grants `View` and
     * `Manage`. No event is dispatched.
     */
    public function canChange(string $spaceId, WikiUserRef $actor): bool;

    /**
     * Turns the creator-only mode on.
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpaceStateException|WikiSpaceVersionConflictException
     * @throws TransientStorageFailure on a lock conflict
     */
    public function enableCreatorOnly(string $spaceId, WikiUserRef $actor, ?int $expectedVersion = null): WikiSpaceSnapshot;

    /**
     * Turns the creator-only mode off.
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpaceStateException|WikiSpaceVersionConflictException
     * @throws TransientStorageFailure on a lock conflict
     */
    public function disableCreatorOnly(string $spaceId, WikiUserRef $actor, ?int $expectedVersion = null): WikiSpaceSnapshot;
}
