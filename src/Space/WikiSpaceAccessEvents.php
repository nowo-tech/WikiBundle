<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function is_scalar;

/**
 * 2.7 (WK-CREATOR-ONLY): builds, logs and dispatches {@see WikiSpaceAccessChangedEvent}: the host's grant changes
 * ({@see WikiSpaceAccessEventsInterface}), and the bundle's own changes (creator-only mode, owner recovery, import and
 * export here; rename, archive, trash, restore, delete and publication through {@see WikiSpaceAccessChangeSubscriber}).
 * Each change is logged on the `nowo_wiki` channel with ids only (never a name); an owner recovery as a warning.
 * Stateless (worker mode).
 */
final readonly class WikiSpaceAccessEvents implements WikiSpaceAccessEventsInterface
{
    public function __construct(
        private WikiSpaceRepositoryInterface $spaces,
        private EventDispatcherInterface $dispatcher,
        private ?WikiEventDeferral $deferral = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function recordGrantChange(WikiSpaceAccessChange $change, string $spaceId, ?WikiUserRef $actor, array $before, array $after): void
    {
        if (!$change->isGrantChange()) {
            throw new InvalidArgumentException('Only a grant change is reported by the host.');
        }
        $this->assertValues($before);
        $this->assertValues($after);
        $space = $this->spaces->findById($spaceId);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            throw new WikiSpaceNotFoundException();
        }
        $this->record($change, WikiSnapshots::space($space), $actor, $before, $after);
    }

    /**
     * The import of an archive into the space (after it committed).
     *
     * @param object|null $actor the person (a security user or a reference); null for a trusted call
     *
     * @internal the bundle's import paths
     */
    public function recordImport(WikiSpace $space, ?object $actor, string $format, int $created, int $updated, int $skipped): void
    {
        $this->record(WikiSpaceAccessChange::Imported, WikiSnapshots::space($space), $this->ref($actor), [], ['format' => $format, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped]);
    }

    /**
     * The export of the space.
     *
     * @param object|null $actor the person (a security user or a reference); null for a trusted call
     *
     * @internal the bundle's export paths
     */
    public function recordExport(WikiSpace $space, ?object $actor, string $format, int $pages): void
    {
        $this->record(WikiSpaceAccessChange::Exported, WikiSnapshots::space($space), $this->ref($actor), [], ['format' => $format, 'pages' => $pages]);
    }

    /**
     * Logs and dispatches one change (at once, or at the end of an open wiki scope).
     *
     * @param array<string, scalar|null> $before
     * @param array<string, scalar|null> $after
     *
     * @internal
     */
    public function record(WikiSpaceAccessChange $change, WikiSpaceSnapshot $space, ?WikiUserRef $actor, array $before, array $after): void
    {
        $context = ['bundle' => 'nowo_wiki', 'action' => 'space_access_changed', 'change' => $change->value, 'space_id' => $space->id, 'actor_id' => $actor?->id];
        if ($change === WikiSpaceAccessChange::OwnerRecovered) {
            $this->logger->warning('Wiki space owner recovered by the operator.', $context);
        } else {
            $this->logger->info('Wiki space access changed.', $context);
        }
        $event = new WikiSpaceAccessChangedEvent($change, $space->id, $actor, $before, $after, $space, new DateTimeImmutable());
        if ($this->deferral instanceof WikiEventDeferral) {
            $this->deferral->dispatch($this->dispatcher, $event, WikiEvents::SPACE_ACCESS_CHANGED);

            return;
        }
        $this->dispatcher->dispatch($event, WikiEvents::SPACE_ACCESS_CHANGED);
    }

    private function ref(?object $actor): ?WikiUserRef
    {
        return $actor instanceof WikiUserRef ? $actor : WikiUserRefs::fromUserOrNull($actor);
    }

    /**
     * @param array<mixed> $values
     *
     * @throws InvalidArgumentException when a value is not a scalar or null
     */
    private function assertValues(array $values): void
    {
        foreach ($values as $value) {
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException('Grant values are scalars or null.');
            }
        }
    }
}
