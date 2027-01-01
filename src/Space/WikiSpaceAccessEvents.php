<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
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

use function count;
use function is_scalar;
use function is_string;
use function mb_substr;
use function sprintf;
use function strlen;

/**
 * 2.7 (WK-CREATOR-ONLY): builds, logs and dispatches {@see WikiSpaceAccessChangedEvent}: the host's grant changes
 * ({@see WikiSpaceAccessEventsInterface}), the imports ({@see WikiSpaceImportEventsInterface}) and the bundle's own changes (creator-only mode, owner recovery, import and
 * export here; rename, archive, trash, restore, delete and publication through {@see WikiSpaceAccessChangeSubscriber}).
 * Each change is logged on the `nowo_wiki` channel with ids only (never a name); an owner recovery as a warning.
 * Stateless (worker mode).
 */
final readonly class WikiSpaceAccessEvents implements WikiSpaceAccessEventsInterface, WikiSpaceImportEventsInterface
{
    /** Audit ZJO-4: the most values per side of a host grant change. */
    public const MAX_GRANT_VALUES = 32;

    /** Audit ZJO-4: the longest value name (bytes). */
    public const MAX_GRANT_KEY_LENGTH = 64;

    /** Audit ZJO-4: the longest string value (bytes). */
    public const MAX_GRANT_VALUE_LENGTH = 1024;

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

    public function recordImportReport(WikiSpace $space, ?object $actor, WikiInterchangeFormat $format, WikiImportReport $report): void
    {
        $this->record(WikiSpaceAccessChange::Imported, WikiSnapshots::space($space), $this->ref($actor), [], [
            'format'  => $format->value,
            'created' => $report->created,
            'updated' => $report->updated,
            'skipped' => $report->skipped,
            'failed'  => $report->failed,
        ]);
    }

    /**
     * The import of an archive into the space (after it committed).
     *
     * @param object|null $actor the person (a security user or a reference); null for a trusted call
     *
     * @deprecated since 2.17.0, use {@see WikiSpaceImportEventsInterface::recordImportReport()}
     *
     * @internal the bundle's import paths
     */
    public function recordImport(WikiSpace $space, ?object $actor, string $format, int $created, int $updated, int $skipped, int $failed = 0): void
    {
        $this->record(WikiSpaceAccessChange::Imported, WikiSnapshots::space($space), $this->ref($actor), [], ['format' => $format, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'failed' => $failed]);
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
            // Audit ZJO-4: the recovery is auditable from the log alone (ids and the operator's reason, no names).
            $reason = $after['reason'] ?? null;
            $this->logger->warning('Wiki space owner recovered by the operator.', $context + [
                'creator_id_before' => $before['creator_id'] ?? null,
                'creator_id_after'  => $after['creator_id'] ?? null,
                'reason'            => is_string($reason) ? mb_substr($reason, 0, WikiSpaceAccessMode::MAX_REASON_LENGTH, 'UTF-8') : null,
            ]);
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
     * Audit ZJO-4: the host's values are bounded (they reach every listener and the audit trail).
     *
     * @param array<mixed> $values
     *
     * @throws InvalidArgumentException when a value is not a scalar or null, or the values are over the limits
     */
    private function assertValues(array $values): void
    {
        if (count($values) > self::MAX_GRANT_VALUES) {
            throw new InvalidArgumentException(sprintf('At most %d grant values per side.', self::MAX_GRANT_VALUES));
        }
        foreach ($values as $key => $value) {
            if (!is_string($key) || $key === '' || strlen($key) > self::MAX_GRANT_KEY_LENGTH) {
                throw new InvalidArgumentException(sprintf('Grant value names are strings of 1 to %d bytes.', self::MAX_GRANT_KEY_LENGTH));
            }
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException('Grant values are scalars or null.');
            }
            if (is_string($value) && strlen($value) > self::MAX_GRANT_VALUE_LENGTH) {
                throw new InvalidArgumentException(sprintf('A grant value is at most %d bytes.', self::MAX_GRANT_VALUE_LENGTH));
            }
        }
    }
}
