<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function mb_strlen;
use function preg_match;
use function sprintf;
use function trim;

/**
 * 2.7: {@see WikiSpaceAccessModeInterface} on the wiki's transaction runner, and the operator's owner recovery
 * ({@see self::recoverOwner()}, `wiki:space:recover-owner` only). Stateless: one instance serves every request of a
 * long-running worker (kernel reset off).
 */
final readonly class WikiSpaceAccessMode implements WikiSpaceAccessModeInterface
{
    /** Audit ZJO-4: the longest reason of an owner recovery (characters), kept whole in the event and the log. */
    public const MAX_REASON_LENGTH = 500;

    /** A space id as the bundle generates it (a lowercase UUID). */
    private const SPACE_ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * @param WikiTransactionRunner $runner the wiki's runner
     * @param WikiSpaceRepositoryInterface $spaces space lookups
     * @param WikiSpaceAccessCheckerInterface $checker the space checker (creator-only rule included): `View`, `Manage`
     * @param EventDispatcherInterface $dispatcher the access check event
     * @param WikiSpaceAccessEvents $events the access change events and log
     * @param bool $enabled `creator_only.enabled`
     * @param WikiCreatorOnlyViewer $creatorOnlyViewer audit ZJO-1: the actor's id for the creator comparison (its class checked)
     */
    public function __construct(
        private WikiTransactionRunner $runner,
        private WikiSpaceRepositoryInterface $spaces,
        private WikiSpaceAccessCheckerInterface $checker,
        private EventDispatcherInterface $dispatcher,
        private WikiSpaceAccessEvents $events,
        private bool $enabled = false,
        private WikiCreatorOnlyViewer $creatorOnlyViewer = new WikiCreatorOnlyViewer(),
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function canChange(string $spaceId, WikiUserRef $actor): bool
    {
        if (!$this->enabled) {
            return false;
        }
        $space = $this->spaces->findById($spaceId);

        return $space instanceof WikiSpace && $space->getId() === $spaceId && !$space->isTrashed() && $this->creatorGranted($space, $actor);
    }

    public function enableCreatorOnly(string $spaceId, WikiUserRef $actor, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->change($spaceId, true, $actor, $expectedVersion);
    }

    public function disableCreatorOnly(string $spaceId, WikiUserRef $actor, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->change($spaceId, false, $actor, $expectedVersion);
    }

    /**
     * The operator's recovery (`wiki:space:recover-owner`): names another person as the creator of the space, whatever
     * its mode, state or current creator (the trash and the archive included), logged as a warning and dispatched as
     * {@see WikiSpaceAccessChange::OwnerRecovered} with the reason. The only way back into a creator-only space whose
     * creator is gone; the mode is left as it is.
     *
     * @param string $spaceId the space id (a lowercase UUID, exactly)
     * @param string $creatorId the new creator's id (as `WikiUserRef::$id`)
     * @param string $reason why (kept in the event and the log of the command)
     *
     * @throws InvalidArgumentException when an id or the reason is not usable
     * @throws WikiSpaceNotFoundException when the space does not exist
     * @throws LogicException when `creator_only.enabled` is off
     *
     * @internal the console command's entry; not part of the SemVer contract
     */
    public function recoverOwner(string $spaceId, string $creatorId, string $reason): WikiSpaceSnapshot
    {
        $this->requireEnabled();
        if (preg_match(self::SPACE_ID, $spaceId) !== 1) {
            throw new InvalidArgumentException('Invalid space id: expected a lowercase UUID.');
        }
        if (!WikiStoredUserRef::isValid($creatorId)) {
            throw new InvalidArgumentException('Invalid user id: no leading or trailing whitespace, control or format characters, at most 128 characters.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException(sprintf('Give the reason of the recovery (at most %d characters).', self::MAX_REASON_LENGTH));
        }

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$before, $after] = $this->runner->run(function () use ($spaceId, $creatorId): array {
            $space  = $this->lockedSpace($spaceId);
            $before = ['creator_id' => $space->getCreatorId(), 'creator_only' => $space->isCreatorOnly()];
            $space->changeCreator($creatorId);
            $space->bumpVersion();

            return [$before, WikiSnapshots::space($space)];
        });
        $this->events->record(WikiSpaceAccessChange::OwnerRecovered, $after, null, $before, ['creator_id' => $after->creatorId, 'creator_only' => $after->creatorOnly, 'reason' => $reason]);

        return $after;
    }

    private function change(string $spaceId, bool $creatorOnly, WikiUserRef $actor, ?int $expectedVersion): WikiSpaceSnapshot
    {
        $this->requireEnabled();
        $action = $creatorOnly ? WikiSpaceLifecycleAction::CreatorOnlyOn : WikiSpaceLifecycleAction::CreatorOnlyOff;
        $this->authorize($spaceId, $actor, $action);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        $actorId          = $this->creatorOnlyViewer->idOf($actor);
        [$before, $after] = $this->runner->run(function () use ($spaceId, $creatorOnly, $actorId, $expectedVersion, $action): array {
            $space = $this->lockedSpace($spaceId);
            // Read again under the lock: an operator recovery may have named another creator meanwhile.
            if ($space->isHiddenFrom($actorId)) {
                throw new WikiSpaceNotFoundException();
            }
            if (!$space->isCreator($actorId)) {
                throw new WikiSpaceAccessDeniedException($action);
            }
            if ($space->isTrashed()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::TRASHED, $action);
            }
            if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING, $action);
            }
            $before = WikiSnapshots::space($space);
            if ($space->isCreatorOnly() === $creatorOnly) {
                return [$before, null]; // already so: a repeated call (a retry after a lost answer) writes nothing
            }
            if ($expectedVersion !== null && $space->getVersion() !== $expectedVersion) {
                throw new WikiSpaceVersionConflictException($expectedVersion, $space->getVersion());
            }
            $space->changeCreatorOnly($creatorOnly);
            $space->bumpVersion();

            return [$before, WikiSnapshots::space($space)];
        });
        if (!$after instanceof WikiSpaceSnapshot) {
            return $before;
        }
        $this->events->record(
            $creatorOnly ? WikiSpaceAccessChange::CreatorOnlyEnabled : WikiSpaceAccessChange::CreatorOnlyDisabled,
            $after,
            $actor,
            ['creator_only' => $before->creatorOnly, 'creator_id' => $before->creatorId],
            ['creator_only' => $after->creatorOnly, 'creator_id' => $after->creatorId],
        );
        // Audit ZJO-2: closing a published space takes its publication back; say so, as an unpublish does.
        if ($before->isPublished() && !$after->isPublished()) {
            $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Unpublish, $after, $before, $actor, new DateTimeImmutable()), WikiEvents::SPACE_UNPUBLISHED);
        }

        return $after;
    }

    /**
     * The creator, with `View` and `Manage` through the checker, then the access check event (which may only narrow:
     * the creator rule is asked first and is not the event's to grant).
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException
     */
    private function authorize(string $spaceId, WikiUserRef $actor, WikiSpaceLifecycleAction $action): void
    {
        $space   = $this->spaces->findById($spaceId);
        $actorId = $this->creatorOnlyViewer->idOf($actor);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId || $space->isHiddenFrom($actorId)) {
            throw new WikiSpaceNotFoundException();
        }
        $user = WikiUserRefs::securityUser($actor);
        if (!$this->checker->isGranted($user, WikiAction::View, $space)) {
            throw new WikiSpaceNotFoundException();
        }
        if (!$space->isCreator($actorId) || !$this->checker->isGranted($user, WikiAction::Manage, $space)) {
            throw new WikiSpaceAccessDeniedException($action);
        }
        $event = new WikiSpaceAccessCheckEvent($action, WikiSnapshots::space($space), $actor, true);
        $this->dispatcher->dispatch($event, WikiEvents::SPACE_ACCESS_CHECK);
        if (!$event->isGranted()) {
            throw new WikiSpaceAccessDeniedException($action);
        }
    }

    /** Whether the person is the creator and the checker grants `View` and `Manage` (no event). */
    private function creatorGranted(WikiSpace $space, WikiUserRef $actor): bool
    {
        $user = WikiUserRefs::securityUser($actor);

        return $space->isCreator($this->creatorOnlyViewer->idOf($actor))
            && $this->checker->isGranted($user, WikiAction::View, $space)
            && $this->checker->isGranted($user, WikiAction::Manage, $space);
    }

    /**
     * Inside a unit: the space row locked and read again under the lock.
     *
     * @throws WikiSpaceNotFoundException when it is gone
     */
    private function lockedSpace(string $spaceId): WikiSpace
    {
        $space = $this->spaces->findById($spaceId);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId || !$this->runner->lockEntity($space)) {
            throw new WikiSpaceNotFoundException();
        }

        return $space;
    }

    /** @throws LogicException when the option is off */
    private function requireEnabled(): void
    {
        if (!$this->enabled) {
            throw new LogicException('The creator-only mode needs nowo_wiki.creator_only.enabled.');
        }
    }
}
