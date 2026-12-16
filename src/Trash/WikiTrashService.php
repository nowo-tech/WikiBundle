<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Closure;
use DateTimeImmutable;
use LogicException;
use Nowo\WikiBundle\Attachment\WikiAttachmentStorageInterface;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Event\WikiAttachmentEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiPageFilesPurgedEvent;
use Nowo\WikiBundle\Event\WikiTrashEvent;
use Nowo\WikiBundle\Event\WikiTrashRestoreCheckEvent;
use Nowo\WikiBundle\PageFile\WikiPageFile;
use Nowo\WikiBundle\PageFile\WikiPageFileExtractor;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiAttachmentRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRevisionRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageTreeWriterInterface;
use Nowo\WikiBundle\Repository\WikiTrashBatchReaderInterface;
use Nowo\WikiBundle\Repository\WikiTrashRepositoryInterface;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceLifecycle;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleInterface;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function max;
use function min;
use function strcmp;
use function usort;

/**
 * The trash of a space (1.14, T065, `trash.enabled`).
 *
 * - **Delete** moves a page and **its whole sub-tree** to the trash in one batch: every page of it is archived, so
 *   every read path (tree, search, links, mentions, backlinks, export, AI) treats it as gone; pages archived before
 *   stay archived after a restore. The page the user deleted is the batch root.
 * - **Restore** brings the batch back together; a root whose parent is gone meanwhile goes to the top level.
 * - **Purge** deletes the batch for good: pages, revisions, host-object links, attachment rows (their files after the
 *   commit). Pages
 *   left under a purged page move to the top level. The retention (`trash.retention_days`) purges older batches
 *   through `wiki:trash:purge`.
 *
 * Deletions, restores and purges run under the space lock of the page tree, like moves (audit DO-M1).
 *
 * 2.4 (Beacon spec 274): a whole space can be in the trash too ({@see WikiSpaceLifecycleInterface::trashSpace()}); its
 * batch is purged here — by {@see self::purge()} with the space's batch id, or by {@see self::purgeExpired()} — through
 * the space purger, batch by batch, outside any transaction. The retention is asked per space of the
 * `trash.retention_resolver` ({@see WikiTrashRetentionInterface}, default `trash.retention_days`), on every run (no memo
 * across requests). {@see self::entriesOf()} lists the batches of several spaces for a host's common trash page. Every
 * restore asks {@see WikiEvents::TRASH_RESTORE_CHECK} first (a listener may refuse it: plan limits).
 */
final readonly class WikiTrashService
{
    /** Expired deletions read per round of the retention. */
    private const EXPIRED_PAGE = 100;

    /** Files reported at most by one purge (1.20, `page_files.max_purge_files`). */
    public const DEFAULT_MAX_PURGE_FILES = 5000;

    /** Revisions read per round when the purged pages' files are listed (1.20). */
    private const REVISION_PAGE = 200;

    /** Pages read at most for one deletion (the space's pages, archived included). */
    private const MAX_PAGES = 100000;

    /** 2.4: batches {@see self::entriesOf()} answers at most per call, and the furthest offset it reads to. */
    public const MAX_ENTRIES = 200;

    /** 2.4: the furthest offset {@see self::entriesOf()} reads to. */
    public const MAX_ENTRIES_OFFSET = 10000;

    public function __construct(
        private WikiPageRepositoryInterface $pages,
        private WikiTrashRepositoryInterface $trash,
        private WikiPageTreeWriterInterface $writer,
        private EventDispatcherInterface $dispatcher,
        private ?WikiAttachmentStorageInterface $storage = null,
        private ?WikiAttachmentRepositoryInterface $attachmentRepository = null,
        private int $retentionDays = 30,
        private LoggerInterface $logger = new NullLogger(),
        private ?WikiPageFileExtractor $pageFiles = null,
        private ?WikiPageRevisionRepositoryInterface $revisions = null,
        private int $maxPurgeFiles = self::DEFAULT_MAX_PURGE_FILES,
        private ?WikiTransactionRunner $runner = null,
        private ?WikiTrashRetentionInterface $retention = null,
        private ?WikiSpaceLifecycle $lifecycle = null,
        private WikiCreatorOnlyViewer $creatorOnlyViewer = new WikiCreatorOnlyViewer(),
        private ?WikiEventDeferral $deferral = null,
    ) {
    }

    /**
     * Runs a tree change as one unit of work of the transaction runner (1.37: the space transaction is then a savepoint
     * of it, a failure leaves no level open and forgets the wiki rows it touched), or as it is without one.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function unit(callable $work): mixed
    {
        return $this->runner instanceof WikiTransactionRunner ? $this->runner->run($work) : $work();
    }

    /** Days a deletion stays in the trash before `wiki:trash:purge` removes it (`trash.retention_days`, the default). */
    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    /**
     * 2.4: days the deletions of this space stay in the trash — the retention resolver's answer, asked now (no memo),
     * clamped to 1 – 3650; `trash.retention_days` without a resolver.
     */
    public function retentionDaysOf(WikiSpace $space): int
    {
        return WikiSpaceLifecycle::retentionOf($this->retention, $space, $this->retentionDays);
    }

    /**
     * 2.4: when the retention purges a deletion of the space made at `$deletedAt`.
     */
    public function purgeDate(WikiSpace $space, DateTimeImmutable $deletedAt): DateTimeImmutable
    {
        return $deletedAt->modify('+' . $this->retentionDaysOf($space) . ' days');
    }

    /**
     * Moves the page and its sub-pages to the trash.
     *
     * 2.4 (audit ZHC-L-2): `$mayTake`, when given, is asked for every page of the deletion (the page and its sub-tree,
     * archived ones included, pages already in the trash left out) under the space lock, before anything is written:
     * one refusal refuses the whole deletion ({@see WikiTrashSubTreeRefusedException}, nothing written), and so does a
     * space too large to read whole ({@see self::MAX_PAGES} archived pages), so no page escapes the check. The REST API
     * passes its Edit-level rule (one's own pages, readable).
     *
     * @param (Closure(WikiPage): bool)|null $mayTake whether the caller may move this page to the trash
     *
     * @throws WikiPageArchivedException when the page is already in the trash (1.41: another request deleted it between
     *                                   the caller's read and the space lock; up to 1.40 a second deletion was recorded)
     * @throws WikiTrashSubTreeRefusedException when `$mayTake` refused a page of the deletion (nothing written)
     *
     * @return string the batch id
     */
    public function delete(WikiPage $page, ?object $actor = null, ?Closure $mayTake = null): string
    {
        [$batch] = $this->deleteMany([$page], $actor, $mayTake);

        return $batch;
    }

    /**
     * 2.12.0 (audit ZLF-L-1): moves several pages and their sub-pages to the trash under ONE space lock with one read of
     * the tree, one batch per page (as {@see self::delete()} each), all or nothing: every page of every deletion is read
     * and checked first, then everything is written. The pages belong to one space; a page below another one of the
     * list is taken with it (give the top-most pages only).
     *
     * @param list<WikiPage> $pages pages of one space (none: nothing done)
     * @param (Closure(WikiPage): bool)|null $mayTake as {@see self::delete()}
     *
     * @throws WikiPageArchivedException when a page is already in the trash
     * @throws WikiTrashSubTreeRefusedException when `$mayTake` refused a page of a deletion (`$root`: the deleted page
     *                                          it belongs to; nothing written)
     *
     * @return list<string> the batch ids, in the order of the pages
     */
    public function deleteMany(array $pages, ?object $actor = null, ?Closure $mayTake = null): array
    {
        if ($pages === []) {
            return [];
        }
        // 2.0 (W1-2): a wiki row your manager loaded is loaded again by id in the wiki's private manager.
        $pages     = array_map(fn (WikiPage $page): WikiPage => $this->runner?->attach($page) ?? $page, $pages);
        $space     = $pages[0]->getSpace();
        $deletedBy = WikiUserId::of($actor);
        $batches   = array_map(static fn (): string => Uuid::generate()->toString(), $pages);
        $deletions = $this->unit(function () use ($space, $pages, $batches, $deletedBy, $mayTake): array {
            $this->writer->beginSpaceTransaction($space);
            try {
                $deletions = $this->plannedDeletions($space, $pages, $mayTake);
                $now       = new DateTimeImmutable();
                $all       = [];
                foreach ($deletions as $at => $nodes) {
                    $entries = [];
                    foreach ($nodes as $node) {
                        $entries[] = new WikiTrashEntry($node, $batches[$at], $node === $pages[$at], $node->isArchived(), $now, $deletedBy);
                    }
                    $deletions[$at] = $entries;
                    $all            = [...$all, ...$entries];
                }
                foreach ($all as $entry) {
                    if (!$entry->getPage()->isArchived()) {
                        $entry->getPage()->archive();
                    }
                }
                $this->trash->saveBatch($all);
                $this->writer->commitSpaceTransaction();
            } catch (Throwable $exception) {
                $this->writer->rollbackSpaceTransaction();

                throw $exception;
            }

            return $deletions;
        });

        foreach ($pages as $at => $page) {
            $ids = array_map(static fn (WikiTrashEntry $e): string => $e->getPage()->getId(), $deletions[$at]);
            $this->logger->info('Wiki page moved to the trash.', ['bundle' => 'nowo_wiki', 'action' => 'trash', 'space' => $space->getSlug(), 'page' => $page->getSlug(), 'pages' => count($ids)]);
            // 2.12.0: through the deferral when wired, so inside a caller's scope (the tree's bulk actions) it waits for
            // the commit of that scope (outside one it is dispatched at once, as before).
            $event = new WikiTrashEvent($space, $batches[$at], $page->getTitle(), $ids, $actor);
            if ($this->deferral instanceof WikiEventDeferral) {
                $this->deferral->dispatch($this->dispatcher, $event, WikiEvents::PAGE_TRASHED);
            } else {
                $this->dispatcher->dispatch($event, WikiEvents::PAGE_TRASHED);
            }
        }

        return $batches;
    }

    /**
     * The pages of each deletion (the page and its sub-tree, archived ones included, pages already in the trash left
     * out), read under the space lock and checked against `$mayTake` before anything is written.
     *
     * @param non-empty-list<WikiPage> $pages
     * @param (Closure(WikiPage): bool)|null $mayTake
     *
     * @throws WikiPageArchivedException|WikiTrashSubTreeRefusedException
     *
     * @return list<array<string, WikiPage>>
     */
    private function plannedDeletions(WikiSpace $space, array $pages, ?Closure $mayTake): array
    {
        $trashed = $this->trash->trashedPageIds($space);
        foreach ($pages as $page) {
            if (isset($trashed[$page->getId()])) {
                throw new WikiPageArchivedException('The page is already in the trash.');
            }
        }
        $archived = $this->pages->findArchivedBySpace($space, self::MAX_PAGES);
        if ($mayTake instanceof Closure && count($archived) >= self::MAX_PAGES) {
            throw new WikiTrashSubTreeRefusedException('The space is too large to check every page of the deletion.');
        }
        $children = [];
        foreach ([...$this->pages->findActiveBySpace($space), ...$archived] as $candidate) {
            if (($parentId = $candidate->getParent()?->getId()) !== null && !isset($trashed[$candidate->getId()])) {
                $children[$parentId][] = $candidate;
            }
        }
        // The pages of the deletions first (nothing changed yet), then the check; a page is taken once.
        $taken     = [];
        $deletions = [];
        foreach ($pages as $page) {
            $nodes = [];
            $queue = [$page];
            while ($queue !== []) {
                $node = array_shift($queue);
                if (isset($nodes[$node->getId()]) || isset($taken[$node->getId()])) {
                    continue;
                }
                $nodes[$node->getId()] = $node;
                $taken[$node->getId()] = true;
                foreach ($children[$node->getId()] ?? [] as $child) {
                    $queue[] = $child;
                }
            }
            foreach ($nodes as $node) {
                if ($mayTake instanceof Closure && !$mayTake($node)) {
                    throw new WikiTrashSubTreeRefusedException('A page of the deletion may not be moved to the trash by this caller.', $page);
                }
            }
            $deletions[] = $nodes;
        }

        return $deletions;
    }

    /**
     * Restores a deletion of the space, under the space lock (audit DO-M1 / DO-I5): the batch is read again after the
     * lock, so a purge or another restore that ran meanwhile wins cleanly.
     *
     * 2.4: a {@see WikiEvents::TRASH_RESTORE_CHECK} listener may refuse it first; a page batch of a space that is itself
     * in the trash is not restored (restore the space first: answers null).
     *
     * @throws WikiTrashRestoreRefusedException when a restore-check listener refused it (nothing written)
     *
     * @return WikiPage|null the page the user had deleted, or null when the batch is not in the space's trash
     */
    public function restore(WikiSpace $space, string $batchId, ?object $actor = null): ?WikiPage
    {
        // 2.0 (W1-2): a wiki row your manager loaded is loaded again by id in the wiki's private manager.
        $space = $this->runner?->attach($space) ?? $space;
        if ($space->isTrashed()) {
            return null;
        }
        $found = $this->trash->findBatch($space, $batchId);
        if ($found === []) {
            return null;
        }
        $check = new WikiTrashRestoreCheckEvent(WikiTrashKind::Page, WikiSnapshots::space($space), $batchId, $found[0]->getPage()->getTitle(), count($found), $actor);
        $this->dispatcher->dispatch($check, WikiEvents::TRASH_RESTORE_CHECK);
        if ($check->refusal() !== null) {
            throw new WikiTrashRestoreRefusedException($check->refusal());
        }
        $entries = $this->unit(function () use ($space, $batchId): array {
            $this->writer->beginSpaceTransaction($space);
            try {
                $entries = $this->trash->findBatch($space, $batchId);
                if ($entries === []) {
                    $this->writer->commitSpaceTransaction();

                    return [];
                }
                $root = $entries[0]->getPage();
                foreach ($entries as $entry) {
                    if (!$entry->wasArchived()) {
                        $entry->getPage()->unarchive();
                    }
                }
                // A parent archived or trashed meanwhile would hide the restored branch: it goes to the top level (D-W31).
                if ($root->getParent()?->isArchived() === true) {
                    $root->moveTo(null, $root->getPosition());
                }
                // @igor-ignore - Repository write (Doctrine DELETE + flush); the store keeps no state of its own.
                $this->trash->removeBatch($batchId);
                $this->writer->commitSpaceTransaction();
            } catch (Throwable $exception) {
                $this->writer->rollbackSpaceTransaction();

                throw $exception;
            }

            return $entries;
        });
        if ($entries === []) {
            return null;
        }
        $root = $entries[0]->getPage();

        $ids = array_map(static fn (WikiTrashEntry $e): string => $e->getPage()->getId(), $entries);
        $this->logger->info('Wiki trash restored.', ['bundle' => 'nowo_wiki', 'action' => 'trash_restore', 'space' => $space->getSlug(), 'page' => $root->getSlug(), 'pages' => count($ids)]);
        $this->dispatcher->dispatch(new WikiTrashEvent($space, $batchId, $root->getTitle(), $ids, $actor), WikiEvents::TRASH_RESTORED);

        return $root;
    }

    /**
     * Deletes a deletion of the space for good, under the space lock (audit DO-M1): the batch is read again after the
     * lock and only its pages that are still archived are deleted, so a restore that won the race keeps its pages.
     * The attachment rows go in the same transaction; their files are unlinked after the commit (DO-L1; a failed
     * unlink is logged and leaves an orphan file for the attachment maintenance).
     *
     * 2.4: with the batch id of the space itself (the space is in the trash), the whole space goes through the space
     * purger, batch by batch (call it outside any transaction), and {@see WikiEvents::TRASH_PURGED} says `space`. The
     * caller checks the person's right to purge (`Purge`) for a page batch; for a space batch the lifecycle checks it as
     * well (audit ZHC-I-2: `View`, `Manage` and `Purge` with an actor, through {@see WikiSpaceLifecycle::purgeTrashed()},
     * never a host decorator of {@see WikiSpaceLifecycleInterface}). Never offered through the API.
     *
     * @throws WikiSpaceAccessDeniedException for a space batch, when the actor may not purge it
     * @throws WikiSpaceNotFoundException for a space batch, when the actor may not see the space or it is gone
     *
     * @return int number of pages deleted (0: the batch is not, or no longer, in the space's trash)
     */
    public function purge(WikiSpace $space, string $batchId, ?object $actor = null): int
    {
        // 2.0 (W1-2): a wiki row your manager loaded is loaded again by id in the wiki's private manager.
        $space = $this->runner?->attach($space) ?? $space;
        if ($space->isTrashed() && $space->getTrashBatchId() === $batchId) {
            return $this->purgeSpace($space, $batchId, $actor);
        }
        $done = $this->unit(function () use ($space, $batchId): ?array {
            $removed = [];
            $this->writer->beginSpaceTransaction($space);
            try {
                $entries = $this->trash->findBatch($space, $batchId);
                $pages   = array_values(array_filter(array_map(static fn (WikiTrashEntry $e): WikiPage => $e->getPage(), $entries), static fn (WikiPage $p): bool => $p->isArchived()));
                if ($pages === []) {
                    // Nothing left to purge (restored meanwhile, or entries without archived pages): drop stale entries.
                    if ($entries !== []) {
                        // @igor-ignore - Repository write (Doctrine DELETE + flush); the store keeps no state of its own.
                        $this->trash->removeBatch($batchId);
                    }
                    $this->writer->commitSpaceTransaction();

                    return null;
                }
                $title = $entries[0]->getPage()->getTitle();
                if ($this->attachmentRepository instanceof WikiAttachmentRepositoryInterface) {
                    foreach ($pages as $page) {
                        foreach ($this->attachmentRepository->findByPage($page) as $attachment) {
                            // @igor-ignore - Repository write inside the space transaction; no service state.
                            $this->attachmentRepository->remove($attachment);
                            $removed[] = $attachment;
                        }
                    }
                }
                $ids                 = array_map(static fn (WikiPage $p): string => $p->getId(), $pages);
                [$files, $truncated] = $this->referencedFiles($pages);
                $this->trash->deletePages($pages);
                $this->writer->commitSpaceTransaction();
            } catch (Throwable $exception) {
                $this->writer->rollbackSpaceTransaction();

                throw $exception;
            }

            return [$removed, $ids, $files, $truncated, $title];
        });
        if ($done === null) {
            return 0;
        }
        [$removed, $ids, $files, $truncated, $title] = $done;

        foreach ($removed as $attachment) {
            try {
                $this->storage?->delete($attachment->getStorageKey());
            } catch (Throwable $exception) {
                $this->logger->warning('Wiki trash: an attachment file could not be deleted.', ['bundle' => 'nowo_wiki', 'action' => 'trash_purge', 'exception_class' => $exception::class]);
            }
            $this->dispatcher->dispatch(new WikiAttachmentEvent($attachment, $actor), WikiEvents::ATTACHMENT_DELETED);
        }
        $this->logger->info('Wiki trash purged.', ['bundle' => 'nowo_wiki', 'action' => 'trash_purge', 'space' => $space->getSlug(), 'pages' => count($ids)]);
        try {
            $this->dispatcher->dispatch(new WikiTrashEvent($space, $batchId, $title, $ids, $actor), WikiEvents::TRASH_PURGED);
        } finally {
            // 1.20 (`page_files.purge_event`): the host deletes the files it stores for these pages — also when a
            // TRASH_PURGED listener throws (the pages are gone either way; audit GR-I8).
            if ($files !== []) {
                $this->dispatcher->dispatch(new WikiPageFilesPurgedEvent($space, $batchId, $ids, $files, $actor, $truncated), WikiEvents::PAGE_FILES_PURGED);
            }
        }

        return count($ids);
    }

    /**
     * The files every revision of the pages refers to (1.20), read before the rows go; empty without
     * `page_files.purge_event`. At most `page_files.max_purge_files` distinct files (audit GR-I8): reading stops there
     * and the event says the list is truncated.
     *
     * @param list<WikiPage> $pages pages being purged
     *
     * @return array{list<WikiPageFile>, bool} files, and whether the cap cut the list
     */
    private function referencedFiles(array $pages): array
    {
        if (!$this->pageFiles instanceof WikiPageFileExtractor || !$this->revisions instanceof WikiPageRevisionRepositoryInterface) {
            return [[], false];
        }
        $files = [];
        foreach ($pages as $page) {
            $offset = 0;
            do {
                $revisions = $this->revisions->findByPage($page, self::REVISION_PAGE, $offset);
                $offset += self::REVISION_PAGE;
                foreach ($revisions as $revision) {
                    foreach ($this->pageFiles->files($revision->getContentMarkdown()) as $file) {
                        if (isset($files[$file->url])) {
                            continue;
                        }
                        if (count($files) >= $this->maxPurgeFiles) {
                            $this->logger->warning('Wiki trash: the purged pages refer to more files than page_files.max_purge_files; the files event is truncated.', ['bundle' => 'nowo_wiki', 'action' => 'trash_purge', 'max' => $this->maxPurgeFiles]);

                            return [array_values($files), true];
                        }
                        $files[$file->url] = $file;
                    }
                }
            } while (count($revisions) === self::REVISION_PAGE);
        }

        return [array_values($files), false];
    }

    /**
     * Purges the deletions older than the retention; a dry run counts every expired deletion (DO-I3).
     *
     * 2.4: the retention is the resolver's per space (asked once per space on each run, never kept across runs), and
     * spaces in the trash past their retention are purged whole (through the space purger, outside any transaction).
     * Page batches of a space in the trash wait for the space.
     *
     * @return array{batches: int, pages: int} what was (or, with `$dryRun`, would be) purged
     */
    public function purgeExpired(DateTimeImmutable $now, bool $dryRun = false): array
    {
        if (!$this->trash instanceof WikiTrashBatchReaderInterface) {
            return $this->purgeExpiredUniformly($now, $dryRun);
        }
        $reader  = $this->trash;
        $days    = [];
        $batches = 0;
        $pages   = 0;
        // The shortest retention is one day: older candidates are checked against their space's own retention.
        $before = $now->modify('-1 day');
        $offset = 0;
        do {
            $roots   = $reader->expiredRoots($before, self::EXPIRED_PAGE, $offset);
            $skipped = 0;
            foreach ($roots as $root) {
                $space = $root->getPage()->getSpace();
                if ($space->isTrashed() || $root->getDeletedAt() >= $now->modify('-' . ($days[$space->getId()] ??= $this->retentionDaysOf($space)) . ' days')) {
                    ++$skipped;

                    continue;
                }
                ++$batches;
                $pages += $dryRun ? count($this->trash->findBatch($space, $root->getBatchId())) : $this->purge($space, $root->getBatchId());
            }
            // Purged batches leave the list; the next read starts after the ones kept (all of them in a dry run).
            $offset += $dryRun ? count($roots) : $skipped;
        } while (count($roots) === self::EXPIRED_PAGE);

        $offset = 0;
        do {
            $spaces  = $reader->trashedSpacesBefore($before, self::EXPIRED_PAGE, $offset);
            $skipped = 0;
            foreach ($spaces as $space) {
                if (($space->getTrashedAt() ?? $now) >= $now->modify('-' . ($days[$space->getId()] ??= $this->retentionDaysOf($space)) . ' days')) {
                    ++$skipped;

                    continue;
                }
                ++$batches;
                $pages += $dryRun ? $space->getTrashPageCount() : $this->purgeSpace($space, (string) $space->getTrashBatchId(), null);
            }
            $offset += $dryRun ? count($spaces) : $skipped;
        } while (count($spaces) === self::EXPIRED_PAGE);

        return ['batches' => $batches, 'pages' => $pages];
    }

    /**
     * The 1.14 retention (one number for the instance), for a trash store without {@see WikiTrashBatchReaderInterface}.
     *
     * @return array{batches: int, pages: int}
     */
    private function purgeExpiredUniformly(DateTimeImmutable $now, bool $dryRun): array
    {
        $before  = $now->modify('-' . $this->retentionDays . ' days');
        $batches = 0;
        $pages   = 0;
        $offset  = 0;
        do {
            $expired = $this->trash->findExpiredBatches($before, self::EXPIRED_PAGE, $dryRun ? $offset : 0);
            $offset += self::EXPIRED_PAGE;
            foreach ($expired as $item) {
                ++$batches;
                $pages += $dryRun ? count($this->trash->findBatch($item['space'], $item['batch'])) : $this->purge($item['space'], $item['batch']);
            }
        } while (count($expired) === self::EXPIRED_PAGE || (!$dryRun && $expired !== []));

        return ['batches' => $batches, 'pages' => $pages];
    }

    /**
     * 2.4: purges a trashed space whole through the space purger (every batch, outside any transaction), then
     * {@see WikiEvents::TRASH_PURGED} with kind `space` (the purger's own events — attachments, page files, space purged —
     * fire as for any space purge). Audit ZHB-H-1: the lifecycle checks under the space lock that the space is still in
     * the trash under `$batchId` (a restore that won the race keeps it: 0, no event); the person, when there is one, needs
     * `Purge`.
     *
     * @return int pages deleted
     */
    private function purgeSpace(WikiSpace $space, string $batchId, ?object $actor): int
    {
        if (!$this->lifecycle instanceof WikiSpaceLifecycle) {
            throw new LogicException('Purging a space from the trash needs the space lifecycle.');
        }
        $title = $space->getName();
        $ids   = array_map(static fn (WikiPage $page): string => $page->getId(), [...$this->pages->findActiveBySpace($space), ...$this->pages->findArchivedBySpace($space, self::MAX_PAGES)]);
        // Without a batch budget the purge runs until the space is gone, or throws (a later run resumes it).
        $result = $this->lifecycle->purgeTrashed($space->getId(), $batchId, WikiUserRefs::fromUserOrNull($actor));
        if (!$result->found) {
            return 0;
        }
        $this->logger->info('Wiki space purged from the trash.', ['bundle' => 'nowo_wiki', 'action' => 'trash_purge', 'space_id' => $space->getId(), 'pages' => $result->pages]);
        $this->dispatcher->dispatch(new WikiTrashEvent($space, $batchId, $title, $ids, $actor, WikiTrashKind::Space), WikiEvents::TRASH_PURGED);

        return $result->pages;
    }

    /**
     * 2.4: the trash batches of several spaces in one list, newest first — page batches (of spaces that are not in the
     * trash themselves) and the spaces among them that are in the trash — with kind, title, pages, who and when deleted
     * it and when the retention purges it, for a host's common trash page. Access stays the host's: pass only the
     * spaces the viewer may manage (the bundle checks nothing here). At most {@see self::MAX_ENTRIES} per call, read up
     * to {@see self::MAX_ENTRIES_OFFSET}. Empty with a trash store that does not implement
     * {@see WikiTrashBatchReaderInterface}.
     *
     * 2.7 (WK-CREATOR-ONLY): the batches of a creator-only space are listed for its creator only — pass the viewer;
     * without one they are never listed. The rule is applied after the rows of the page are read (the batch reader
     * port has no creator filter), so a page that held hidden batches comes back **shorter than `$limit`**, possibly
     * empty, while later pages still have rows: page on with `$offset` until a call returns nothing for every offset
     * the host shows, or prefer passing only the spaces the viewer may see ({@see
     * \Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface::visibleSpaceIds()}), which avoids the gap.
     *
     * @param list<string> $spaceIds the spaces (ids exactly as stored)
     * @param WikiUserRef|null $viewer 2.7: the person the list is for (the creator-only rule)
     *
     * @return list<WikiTrashBatch>
     */
    public function entriesOf(array $spaceIds, int $offset = 0, int $limit = 50, ?WikiUserRef $viewer = null): array
    {
        if (!$this->trash instanceof WikiTrashBatchReaderInterface || $spaceIds === []) {
            return [];
        }
        $offset   = max(0, min($offset, self::MAX_ENTRIES_OFFSET));
        $limit    = max(1, min($limit, self::MAX_ENTRIES));
        $read     = $offset + $limit;
        $roots    = $this->trash->rootsOf($spaceIds, $read);
        $sizes    = $this->trash->batchSizes(array_values(array_map(static fn (WikiTrashEntry $root): string => $root->getBatchId(), $roots)));
        $days     = [];
        $rows     = [];
        $viewerId = $this->creatorOnlyViewer->idOf($viewer);
        foreach ($roots as $root) {
            $page  = $root->getPage();
            $space = $page->getSpace();
            if ($space->isHiddenFrom($viewerId)) {
                continue;
            }
            $rows[] = new WikiTrashBatch(
                WikiTrashKind::Page,
                $root->getBatchId(),
                $space->getId(),
                $space->getSlug(),
                $page->getTitle(),
                $sizes[$root->getBatchId()] ?? 1,
                $root->getDeletedBy(),
                $root->getDeletedAt(),
                $root->getDeletedAt()->modify('+' . ($days[$space->getId()] ??= $this->retentionDaysOf($space)) . ' days'),
                $page->getId(),
            );
        }
        foreach ($this->trash->trashedSpacesOf($spaceIds, $read) as $space) {
            if ($space->isHiddenFrom($viewerId)) {
                continue;
            }
            $trashedAt = $space->getTrashedAt() ?? $space->getUpdatedAt();
            $rows[]    = new WikiTrashBatch(
                WikiTrashKind::Space,
                (string) $space->getTrashBatchId(),
                $space->getId(),
                $space->getSlug(),
                $space->getName(),
                $space->getTrashPageCount(),
                $space->getTrashedBy(),
                $trashedAt,
                $trashedAt->modify('+' . ($days[$space->getId()] ??= $this->retentionDaysOf($space)) . ' days'),
            );
        }
        usort($rows, static fn (WikiTrashBatch $a, WikiTrashBatch $b): int => $b->trashedAt <=> $a->trashedAt ?: strcmp($a->batchId, $b->batchId));

        return array_slice($rows, $offset, $limit);
    }

    /**
     * Root entries of the space's trash, newest first.
     *
     * @return list<WikiTrashEntry>
     */
    public function roots(WikiSpace $space): array
    {
        return $this->trash->findRoots($space);
    }

    /**
     * Pages of a deletion of the space (root first).
     *
     * @return list<WikiTrashEntry>
     */
    public function batch(WikiSpace $space, string $batchId): array
    {
        return $this->trash->findBatch($space, $batchId);
    }

    /**
     * Ids of the trashed pages of the space (left out of the archived list and its unarchive action).
     *
     * @return array<string, true>
     */
    public function trashedIds(WikiSpace $space): array
    {
        return $this->trash->trashedPageIds($space);
    }
}
