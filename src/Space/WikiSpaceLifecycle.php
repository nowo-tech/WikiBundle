<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Query;
use InvalidArgumentException;
use LogicException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\TransientFailureClassifier;
use Nowo\TransactionDoctrine\TransientFailureKind;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Nowo\WikiBundle\Attachment\WikiAttachmentStorageInterface;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiAttachmentEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiPageFilesPurgedEvent;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Event\WikiSpacePurgedEvent;
use Nowo\WikiBundle\Event\WikiTrashEvent;
use Nowo\WikiBundle\Event\WikiTrashRestoreCheckEvent;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Security\WikiArchivedSpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiInvalidIconException;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiTrashBatch;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\Trash\WikiTrashRestoreRefusedException;
use Nowo\WikiBundle\Trash\WikiTrashRetentionInterface;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\Util\WikiSpaceSlugRule;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function count;
use function max;
use function mb_strlen;
use function min;
use function preg_match;
use function trim;

/**
 * 1.50: {@see WikiSpaceLifecycleInterface} on the wiki's transaction runner. Stateless: one instance serves every request
 * of a long-running worker (kernel reset off).
 */
final readonly class WikiSpaceLifecycle implements WikiSpaceLifecycleInterface
{
    /** A space id as the bundle generates it (a lowercase UUID). */
    private const SPACE_ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /** Longest space name (the column). */
    private const MAX_NAME_LENGTH = 255;

    /**
     * @param WikiTransactionRunner $runner the wiki's runner
     * @param WikiSpaceRepositoryInterface $spaces space lookups
     * @param WikiSpacePurger $purger one purge batch per call
     * @param WikiSlugger $slugger slug rules
     * @param WikiSpaceAccessCheckerInterface $checker `View` and `Manage` on the space
     * @param EventDispatcherInterface $dispatcher access check and lifecycle events
     * @param WikiEventDeferral|null $deferral holds the events of a call inside a wiki scope until it committed
     * @param WikiAttachmentStorageInterface|null $storage removes the purged attachments' files after each commit
     * @param LoggerInterface $logger the lifecycle's log (ids only, never names)
     * @param int $batchSize pages per purge batch
     * @param WikiSpaceSlugRule|null $slugRule 1.55: the space slug rule (tenant-path slugs); null: the bundle's rule only
     * @param list<string> $iconPrefixes 1.56: icon prefixes of the space settings (`space_icon`, emoji included when on)
     * @param bool $trashEnabled 2.4: `trash.enabled` (the space trash and its columns exist only then)
     * @param WikiTrashRetentionInterface|null $retention 2.4: the retention resolver (the purge date of a space batch)
     * @param WikiArchivedSpaceAccessChecker|null $archivedRule 2.4 (audit ZHB-I-1): the bundle's archived-space rule
     *                                                          itself, whatever decorates the checker around it, for the
     *                                                          state-free rights of the space trash
     * @param WikiCreatorOnlyViewer $creatorOnlyViewer 2.7 (audit ZJO-1): the actor's id for the creator-only rule, its
     *                                                 class checked
     */
    public function __construct(
        private WikiTransactionRunner $runner,
        private WikiSpaceRepositoryInterface $spaces,
        private WikiSpacePurger $purger,
        private WikiSlugger $slugger,
        private WikiSpaceAccessCheckerInterface $checker,
        private EventDispatcherInterface $dispatcher,
        private ?WikiEventDeferral $deferral = null,
        private ?WikiAttachmentStorageInterface $storage = null,
        private LoggerInterface $logger = new NullLogger(),
        private int $batchSize = self::DEFAULT_BATCH_SIZE,
        private ?WikiSpaceSlugRule $slugRule = null,
        private array $iconPrefixes = WikiSpaceIcon::DEFAULT_PREFIXES,
        private bool $trashEnabled = false,
        private ?WikiTrashRetentionInterface $retention = null,
        private ?WikiArchivedSpaceAccessChecker $archivedRule = null,
        private WikiCreatorOnlyViewer $creatorOnlyViewer = new WikiCreatorOnlyViewer(),
    ) {
    }

    public function trashSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiTrashBatch
    {
        $this->requireTrash();
        $this->authorize($spaceId, $actor, WikiSpaceLifecycleAction::Trash);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$space, $pageIds, $trashed] = $this->runner->run(function () use ($spaceId, $actor, $expectedVersion): array {
            $space = $this->lockedSpace($spaceId);
            if ($space->isTrashed()) {
                return [$space, [], false]; // already in the trash: a repeated call (a retry after a lost answer) writes nothing
            }
            if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING);
            }
            $this->assertVersion($space, $expectedVersion);
            $pageIds = $this->pageIds($space);
            $space->moveToTrash(Uuid::generate()->toString(), $actor?->id, count($pageIds));
            $space->bumpVersion();

            return [$space, $pageIds, true];
        });
        $batch = $this->batchOf($space);
        if ($trashed) {
            $this->logger->info('Wiki space moved to the trash.', ['bundle' => 'nowo_wiki', 'action' => 'space_trash', 'space_id' => $spaceId, 'pages' => $batch->pageCount]);
            $this->dispatch(new WikiTrashEvent($space, $batch->batchId, $batch->title, $pageIds, $this->actorObject($actor), WikiTrashKind::Space), WikiEvents::PAGE_TRASHED);
        }

        return $batch;
    }

    public function restoreSpace(string $batchId, ?WikiUserRef $actor = null): WikiSpaceSnapshot
    {
        $this->requireTrash();
        $found = $this->trashedSpace($batchId);
        if (!$found instanceof WikiSpace) {
            throw new WikiSpaceNotFoundException();
        }
        $spaceId = $found->getId();
        $this->authorize($spaceId, $actor, WikiSpaceLifecycleAction::Restore);
        $check = new WikiTrashRestoreCheckEvent(WikiTrashKind::Space, WikiSnapshots::space($found), $batchId, $found->getName(), $found->getTrashPageCount(), $this->actorObject($actor));
        $this->dispatcher->dispatch($check, WikiEvents::TRASH_RESTORE_CHECK);
        if ($check->refusal() !== null) {
            throw new WikiTrashRestoreRefusedException($check->refusal());
        }

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$space, $pageIds] = $this->runner->run(function () use ($spaceId, $batchId): array {
            $space = $this->lockedSpace($spaceId);
            if ($space->getTrashBatchId() !== $batchId) {
                throw new WikiSpaceNotFoundException(); // restored or purged meanwhile
            }
            if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING);
            }
            // Pages trashed on their own before keep their own batch (archived, in the page trash): untouched here.
            $space->restoreFromTrash();
            $space->bumpVersion();

            return [$space, $this->pageIds($space)];
        });
        $this->logger->info('Wiki space restored from the trash.', ['bundle' => 'nowo_wiki', 'action' => 'space_trash_restore', 'space_id' => $spaceId, 'pages' => count($pageIds)]);
        $this->dispatch(new WikiTrashEvent($space, $batchId, $space->getName(), $pageIds, $this->actorObject($actor), WikiTrashKind::Space), WikiEvents::TRASH_RESTORED);

        return WikiSnapshots::space($space);
    }

    /**
     * 2.4 (audit ZHB-H-1): purges a space from the trash — only while it is still in the trash under `$batchId`, which
     * the first unit checks under the space lock (or when a purge of it already started: it resumes). Otherwise nothing
     * is written and the result says `found: false`, `finished: false` (restored, trashed again under another batch, or
     * gone; with an actor a space that is gone or hidden answers {@see WikiSpaceNotFoundException}). With an actor:
     * `View`, `Manage` and `Purge` (asked whatever the state, as {@see self::purgeSpace()} of a trashed space). Call it
     * outside any transaction.
     *
     * @internal the trash service's entry ({@see WikiTrashService::purge()}, `purgeExpired()`); not part of the
     *           SemVer contract
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpacePurgeInTransactionException
     * @throws TransientStorageFailure on a lock conflict
     */
    public function purgeTrashed(string $spaceId, string $batchId, ?WikiUserRef $actor = null): WikiSpacePurgeResult
    {
        try {
            return $this->purge($spaceId, $actor, true, null, null, null, $batchId);
        } catch (WikiSpaceNotFoundException $gone) {
            // A trusted call (the retention) meets a space another call purged: nothing to do. A person is told.
            if ($actor instanceof WikiUserRef) {
                throw $gone;
            }

            return new WikiSpacePurgeResult($spaceId, false, 0, 0, found: false);
        }
    }

    /**
     * 2.4: the trashed space of a batch, read fresh; null when no space is in the trash under that batch (restored or
     * purged meanwhile, a page batch, or no such batch).
     */
    public function trashedSpace(string $batchId): ?WikiSpace
    {
        if (!$this->trashEnabled || preg_match(self::SPACE_ID, $batchId) !== 1) {
            return null;
        }
        /** @var list<WikiSpace> $spaces */
        $spaces = $this->runner->manager()->createQueryBuilder()
            ->select('s')
            ->from(WikiSpace::class, 's')
            ->where('s.trashBatchId = :batch')
            ->setParameter('batch', $batchId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        foreach ($spaces as $space) {
            // House rule LQ: only the exact batch id counts.
            if ($space->getTrashBatchId() === $batchId && $space->isTrashed()) {
                return $space;
            }
        }

        return null;
    }

    /**
     * 2.4: the trash batch of a trashed space, with its purge date from the retention resolver (asked now, no memo).
     */
    public function batchOf(WikiSpace $space): WikiTrashBatch
    {
        $trashedAt = $space->getTrashedAt() ?? new DateTimeImmutable();

        return new WikiTrashBatch(
            WikiTrashKind::Space,
            (string) $space->getTrashBatchId(),
            $space->getId(),
            $space->getSlug(),
            $space->getName(),
            $space->getTrashPageCount(),
            $space->getTrashedBy(),
            $trashedAt,
            $trashedAt->modify('+' . self::retentionOf($this->retention, $space) . ' days'),
        );
    }

    /**
     * 2.4: the retention of a space in days, from the resolver (default 30), clamped to 1 – 3650.
     */
    public static function retentionOf(?WikiTrashRetentionInterface $retention, WikiSpace $space, int $default = 30): int
    {
        $days = $retention instanceof WikiTrashRetentionInterface ? $retention->retentionDays(WikiSnapshots::space($space)) : $default;

        return max(1, min(3650, $days));
    }

    /**
     * Audit ZHB-I-2: while a space is in the trash, nothing but a restore or a purge.
     *
     * @throws WikiSpaceStateException
     */
    private function refuseTrashed(WikiSpace $space, WikiSpaceLifecycleAction $action): void
    {
        if ($space->isTrashed()) {
            throw new WikiSpaceStateException(WikiSpaceStateException::TRASHED, $action);
        }
    }

    /** @throws LogicException without `trash.enabled` */
    private function requireTrash(): void
    {
        if (!$this->trashEnabled) {
            throw new LogicException('The space trash needs nowo_wiki.trash.enabled.');
        }
    }

    /**
     * Ids of the pages of the space that go and come back with it: archived ones included, those already in the page
     * trash with their own batch left out (audit ZHB-L-3).
     *
     * @return list<string>
     */
    private function pageIds(WikiSpace $space): array
    {
        /** @var list<string> $ids */
        $ids = $this->runner->manager()->createQueryBuilder()
            ->select('p.id')
            ->from(WikiPage::class, 'p')
            ->where('p.space = :space')
            ->andWhere('NOT EXISTS (SELECT t.id FROM ' . WikiTrashEntry::class . ' t WHERE t.page = p)')
            ->setParameter('space', $space->getId())
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return $ids;
    }

    private function actorObject(?WikiUserRef $actor): ?object
    {
        return $actor instanceof WikiUserRef ? WikiUserRefs::object($actor) : null;
    }

    public function renameSpace(string $spaceId, ?string $name, ?string $slug = null, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        if ($name === null && $slug === null) {
            throw new InvalidArgumentException('Nothing to rename: give a name or a slug.');
        }
        if ($name !== null) {
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
                throw new InvalidArgumentException('Invalid space name: 1 to 255 characters.');
            }
        }
        if ($slug !== null && !($this->slugRule ?? new WikiSpaceSlugRule($this->slugger))->isValid($slug)) {
            throw new WikiInvalidSlugException('Invalid space slug.');
        }
        $this->authorize($spaceId, $actor, WikiSpaceLifecycleAction::Rename);

        try {
            // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
            [$before, $after] = $this->runner->run(function () use ($spaceId, $name, $slug, $expectedVersion): array {
                $space = $this->lockedSpace($spaceId);
                $this->refuseTrashed($space, WikiSpaceLifecycleAction::Rename);
                if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                    throw new WikiSpaceStateException(WikiSpaceStateException::PURGING);
                }
                if ($space->isArchived()) {
                    // Aligned with the REST API, which refuses a wiki update while it is archived (WIKI_002).
                    throw new WikiSpaceStateException(WikiSpaceStateException::ARCHIVED);
                }
                $this->assertVersion($space, $expectedVersion);
                $before  = WikiSnapshots::space($space);
                $changed = false;
                if ($name !== null && $name !== $space->getName()) {
                    // @igor-ignore - The space row of this call (a Doctrine entity), not service state.
                    $space->setName($name);
                    $changed = true;
                }
                if ($slug !== null && $slug !== $space->getSlug()) {
                    $taken = $this->spaces->findBySlug($space->getOwnerScopeType(), $space->getOwnerScopeId(), $slug);
                    if ($taken instanceof WikiSpace && $taken->getId() !== $space->getId()) {
                        throw new WikiSlugTakenException('Space slug already exists for this owner.');
                    }
                    // The slug first, by statement: a slug another request took meanwhile fails here on the unique key,
                    // never in a flush (a failed flush would close a shared entity manager).
                    $this->runner->manager()->createQuery('UPDATE ' . WikiSpace::class . ' s SET s.slug = :slug WHERE s.id = :id')
                        ->setParameter('slug', $slug)
                        ->setParameter('id', $space->getId())
                        ->execute();
                    $space->changeSlug($slug);
                    $changed = true;
                }
                if (!$changed) {
                    return [$before, null];
                }
                $space->bumpVersion();

                return [$before, WikiSnapshots::space($space)];
            });
        } catch (UniqueConstraintViolationException $exception) { // @phpstan-ignore catch.neverThrown (thrown by the slug statement inside the unit)
            // Another rename or create took the slug between the check and the commit (nothing written).
            throw new WikiSlugTakenException('Space slug already exists for this owner.', 0, $exception);
        }

        return $this->announce(WikiSpaceLifecycleAction::Rename, WikiEvents::SPACE_RENAMED, $before, $after, $actor);
    }

    public function setSpaceIcon(string $spaceId, ?string $icon, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        $icon = $icon === '' ? null : $icon;
        if ($icon !== null && !WikiSpaceIcon::isValid($icon, $this->iconPrefixes)) {
            throw new WikiInvalidIconException('Invalid space icon.');
        }
        $this->authorize($spaceId, $actor, WikiSpaceLifecycleAction::Icon);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$before, $after] = $this->runner->run(function () use ($spaceId, $icon, $expectedVersion): array {
            $space = $this->lockedSpace($spaceId);
            $this->refuseTrashed($space, WikiSpaceLifecycleAction::Icon);
            if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING);
            }
            if ($space->isArchived()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::ARCHIVED, WikiSpaceLifecycleAction::Icon);
            }
            $this->assertVersion($space, $expectedVersion);
            $before = WikiSnapshots::space($space);
            if ($space->getIcon() === $icon) {
                return [$before, null];
            }
            // @igor-ignore - The space row of this call (a Doctrine entity), not service state.
            $space->setIcon($icon, $this->iconPrefixes);
            $space->bumpVersion();

            return [$before, WikiSnapshots::space($space)];
        });

        return $this->announce(WikiSpaceLifecycleAction::Icon, WikiEvents::SPACE_ICON_CHANGED, $before, $after, $actor);
    }

    public function archiveSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->changeArchived($spaceId, true, $actor, $expectedVersion);
    }

    public function unarchiveSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->changeArchived($spaceId, false, $actor, $expectedVersion);
    }

    public function purgeSpace(string $spaceId, ?WikiUserRef $actor = null, bool $force = false, ?int $maxBatches = null): WikiSpacePurgeResult
    {
        return $this->purge($spaceId, $actor, $force, $maxBatches, null, null);
    }

    public function eraseSpace(string $spaceId, ?int $maxBatches = null, ?WikiSpaceOwnerScope $expectedOwnerType = null, ?string $expectedOwnerId = null): WikiSpacePurgeResult
    {
        // Audit ZAP-1: only a canonical id can be answered "already gone"; a look-alike (upper case, padded, truncated)
        // could match the row on a case-insensitive collation and never be erased.
        if (preg_match(self::SPACE_ID, $spaceId) !== 1) {
            throw new InvalidArgumentException('Invalid space id: expected a lowercase UUID.');
        }
        if ((!$expectedOwnerType instanceof WikiSpaceOwnerScope) !== ($expectedOwnerId === null)) {
            throw new InvalidArgumentException('Give the expected owner type and id together.');
        }
        try {
            return $this->purge($spaceId, null, true, $maxBatches, $expectedOwnerType, $expectedOwnerId);
        } catch (WikiSpaceNotFoundException) {
            // Already gone (an earlier erasure finished, or another call deleted the row meanwhile): nothing left to do.
            return new WikiSpacePurgeResult($spaceId, true, 0, 0, found: false);
        }
    }

    /**
     * The purge; with an expected owner (audit ZAP-2) the owner is compared byte for byte under the space lock of the
     * first unit, before anything is written.
     *
     * @throws WikiSpaceOwnerMismatchException when the space has another owner (nothing written)
     * @throws WikiSpaceNotFoundException when the space does not exist (an already finished purge included)
     */
    private function purge(string $spaceId, ?WikiUserRef $actor, bool $force, ?int $maxBatches, ?WikiSpaceOwnerScope $ownerType, ?string $ownerId, ?string $trashBatchId = null): WikiSpacePurgeResult
    {
        // Audit XO-1: inside a transaction each batch would be a savepoint, yet its files go and its events fire at once.
        if ($this->runner->manager()->getConnection()->isTransactionActive()) {
            throw new WikiSpacePurgeInTransactionException();
        }
        $this->authorize($spaceId, $actor, WikiSpaceLifecycleAction::Purge);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$space, $started] = $this->runner->run(function () use ($spaceId, $force, $ownerType, $ownerId, $trashBatchId): array {
            $space = $this->lockedSpace($spaceId);
            if ($ownerType instanceof WikiSpaceOwnerScope && ($space->getOwnerScopeType() !== $ownerType || $space->getOwnerScopeId() !== $ownerId)) {
                throw new WikiSpaceOwnerMismatchException();
            }
            if ($space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                return [WikiSnapshots::space($space), false];
            }
            // 2.4 (audit ZHB-H-1): a purge from the trash goes on only while the space is still in the trash under the
            // batch the caller saw, decided under the lock: a restore (or a restore and a new trash) that won the race
            // keeps the space.
            if ($trashBatchId !== null && (!$space->isTrashed() || $space->getTrashBatchId() !== $trashBatchId)) {
                return [null, false];
            }
            if (!$space->isArchived() && !$force) {
                throw new WikiSpaceStateException(WikiSpaceStateException::NOT_ARCHIVED);
            }
            $space->startPurge();
            $space->bumpVersion();

            return [WikiSnapshots::space($space), true];
        });
        if (!$space instanceof WikiSpaceSnapshot) {
            return new WikiSpacePurgeResult($spaceId, false, 0, 0, found: false);
        }
        if ($started) {
            $this->logger->info('Wiki space purge started.', ['bundle' => 'nowo_wiki', 'action' => 'space_purge', 'space_id' => $spaceId]);
        }

        $pages     = 0;
        $batches   = 0;
        $failed    = 0;
        $truncated = 0;
        while ($maxBatches === null || $batches < max(0, $maxBatches)) {
            try {
                $batch = $this->purger->batch($spaceId, max(1, $this->batchSize));
            } catch (TransientStorageFailure $failure) {
                if (!$started && $batches === 0) {
                    throw $failure; // nothing of this call committed: retry-safe
                }

                // Part of the purge is committed: read again, then call again to resume (never a blind replay).
                throw new ConcurrencyConflict(1, (new TransientFailureClassifier())->classify($failure) ?? TransientFailureKind::Retryable, null, $failure, true);
            }
            ++$batches;
            $pages += count($batch->pageIds);
            $failed += $this->afterBatch($batch, $actor);
            $truncated += $batch->truncated ? 1 : 0;
            if ($batch->finished && !$batch->spaceDeleted) {
                // Audit XO-2: another call deleted the space row meanwhile; it announces the purge, not this one.
                return new WikiSpacePurgeResult($spaceId, true, $pages, $batches, true, $failed, $truncated);
            }
            if ($batch->finished) {
                $this->logger->info('Wiki space purged.', ['bundle' => 'nowo_wiki', 'action' => 'space_purge', 'space_id' => $spaceId, 'pages' => $pages]);
                $this->dispatch(new WikiSpacePurgedEvent($space, $pages, $actor, new DateTimeImmutable()), WikiEvents::SPACE_PURGED);

                return new WikiSpacePurgeResult($spaceId, true, $pages, $batches, true, $failed, $truncated);
            }
        }

        return new WikiSpacePurgeResult($spaceId, false, $pages, $batches, true, $failed, $truncated);
    }

    private function changeArchived(string $spaceId, bool $archived, ?WikiUserRef $actor, ?int $expectedVersion): WikiSpaceSnapshot
    {
        $action = $archived ? WikiSpaceLifecycleAction::Archive : WikiSpaceLifecycleAction::Unarchive;
        $this->authorize($spaceId, $actor, $action);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$before, $after] = $this->runner->run(function () use ($spaceId, $archived, $expectedVersion): array {
            $space = $this->lockedSpace($spaceId);
            if (!$archived && $space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING);
            }
            // 2.4: a trashed space comes back through restoreSpace() only (its trash state would stay behind); audit
            // ZHB-I-2: nothing but a restore or a purge while it is in the trash.
            $this->refuseTrashed($space, $archived ? WikiSpaceLifecycleAction::Archive : WikiSpaceLifecycleAction::Unarchive);
            $before = WikiSnapshots::space($space);
            if ($space->isArchived() === $archived) {
                return [$before, null]; // already so: a repeated call (a retry after a lost answer) writes nothing
            }
            $this->assertVersion($space, $expectedVersion);
            $space->changeArchived($archived);
            $space->bumpVersion();

            return [$before, WikiSnapshots::space($space)];
        });

        return $this->announce($action, $archived ? WikiEvents::SPACE_ARCHIVED : WikiEvents::SPACE_UNARCHIVED, $before, $after, $actor);
    }

    /**
     * The person's right to the action: the space must exist and open for them (else the answer of a missing space),
     * then `Manage` through the checker, overridable by a {@see WikiEvents::SPACE_ACCESS_CHECK} listener. 2.7: a
     * creator-only space opens for its creator only (a trusted call may only purge it).
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException
     */
    private function authorize(string $spaceId, ?WikiUserRef $actor, WikiSpaceLifecycleAction $action): void
    {
        $space = $this->spaces->findById($spaceId);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            throw new WikiSpaceNotFoundException();
        }
        if (!$actor instanceof WikiUserRef) {
            // 2.7: a trusted call (no person) changes nothing of a creator-only space but its deletion (the host's
            // erasure, the trash retention): renaming, archiving, trashing or restoring it is its creator's alone.
            if ($space->isCreatorOnly() && $action !== WikiSpaceLifecycleAction::Purge) {
                throw new WikiSpaceNotFoundException();
            }

            return;
        }
        // 2.7: a creator-only space is not there for anyone but its creator, whatever the checker or a listener says
        // (the space trash asks the archived rule directly, around any decorator of the checker).
        if ($space->isHiddenFrom($this->creatorOnlyViewer->idOf($actor))) {
            throw new WikiSpaceNotFoundException();
        }
        $user = WikiUserRefs::securityUser($actor);
        // 2.4: the space trash (and anything asked of a trashed space, which the checker refuses to everyone) asks the
        // application's own checker, whatever the archived or trashed state: View, then Manage and Delete (Purge too
        // for the purge of a trashed space) — whoever may delete may restore.
        $stateFree = $space->isTrashed() || $action === WikiSpaceLifecycleAction::Trash || $action === WikiSpaceLifecycleAction::Restore;
        if (!$this->granted($user, WikiAction::View, $space, $stateFree)) {
            throw new WikiSpaceNotFoundException();
        }
        $default = $this->granted($user, WikiAction::Manage, $space, $stateFree);
        if ($stateFree) {
            $default = $default && $this->granted($user, $action === WikiSpaceLifecycleAction::Purge ? WikiAction::Purge : WikiAction::Delete, $space, true);
        }
        $event = new WikiSpaceAccessCheckEvent($action, WikiSnapshots::space($space), $actor, $default);
        $this->dispatcher->dispatch($event, WikiEvents::SPACE_ACCESS_CHECK);
        if (!$event->isGranted()) {
            throw new WikiSpaceAccessDeniedException($action);
        }
    }

    /**
     * The checker's answer; `$stateFree` asks the application's checker under the archived / trashed rule (2.4).
     */
    private function granted(UserInterface $user, WikiAction $action, WikiSpace $space, bool $stateFree): bool
    {
        // Audit ZHB-I-1: the archived rule wired by the container (it may sit inside other decorators of the application's
        // checker), else the checker when it is that rule; another checker is asked as it is. A decorator of the
        // application around the rule is then not asked for the trash rights: narrow them with a
        // `nowo_wiki.space.access_check` listener instead.
        $rule = $this->archivedRule ?? ($this->checker instanceof WikiArchivedSpaceAccessChecker ? $this->checker : null);

        return $stateFree && $rule instanceof WikiArchivedSpaceAccessChecker
            ? $rule->isGrantedWhateverTheState($user, $action, $space)
            : $this->checker->isGranted($user, $action, $space);
    }

    /**
     * Inside a unit: the space row locked and read again under the lock (the latest committed state).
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

    /** @throws WikiSpaceVersionConflictException */
    private function assertVersion(WikiSpace $space, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $space->getVersion() !== $expectedVersion) {
            throw new WikiSpaceVersionConflictException($expectedVersion, $space->getVersion());
        }
    }

    /** After a committed change: the log line and the event; the snapshot the caller gets. */
    private function announce(WikiSpaceLifecycleAction $action, string $name, WikiSpaceSnapshot $before, ?WikiSpaceSnapshot $after, ?WikiUserRef $actor): WikiSpaceSnapshot
    {
        if (!$after instanceof WikiSpaceSnapshot) {
            return $before;
        }
        $this->logger->info('Wiki space changed.', ['bundle' => 'nowo_wiki', 'action' => 'space_' . $action->value, 'space_id' => $after->id, 'version' => $after->version]);
        $this->dispatch(new WikiSpaceLifecycleEvent($action, $after, $before, $actor, new DateTimeImmutable()), $name);

        return $after;
    }

    /**
     * After a committed batch: the attachment files go (a failure is logged and leaves an orphan file for the attachment
     * maintenance), then the attachment and page-file events.
     *
     * @return int attachment files whose delete failed
     */
    private function afterBatch(WikiSpacePurgeBatch $batch, ?WikiUserRef $actor): int
    {
        $user   = $actor instanceof WikiUserRef ? WikiUserRefs::object($actor) : null;
        $failed = 0;
        foreach ($batch->attachments as $attachment) {
            try {
                $this->storage?->delete($attachment->getStorageKey());
            } catch (Throwable $exception) {
                ++$failed;
                $this->logger->warning('Wiki space purge: an attachment file could not be deleted.', ['bundle' => 'nowo_wiki', 'action' => 'space_purge', 'exception_class' => $exception::class]);
            }
            $this->dispatch(new WikiAttachmentEvent($attachment, $user), WikiEvents::ATTACHMENT_DELETED);
        }
        if ($batch->files !== [] && $batch->space instanceof WikiSpace) {
            // `page_files.purge_event`: the host deletes the files it stores for these pages (untrusted URLs, see the event).
            $this->dispatch(new WikiPageFilesPurgedEvent($batch->space, 'space-purge:' . Uuid::generate()->toString(), $batch->pageIds, $batch->files, $user, $batch->truncated), WikiEvents::PAGE_FILES_PURGED);
        }

        return $failed;
    }

    private function dispatch(object $event, string $name): void
    {
        if ($this->deferral instanceof WikiEventDeferral) {
            $this->deferral->dispatch($this->dispatcher, $event, $name);

            return;
        }
        $this->dispatcher->dispatch($event, $name);
    }
}
