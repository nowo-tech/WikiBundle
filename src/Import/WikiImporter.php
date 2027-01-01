<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Attachment\WikiAttachmentRejectedException;
use Nowo\WikiBundle\Attachment\WikiAttachmentService;
use Nowo\WikiBundle\Backlink\WikiPageReferenceIndex;
use Nowo\WikiBundle\Doctrine\WikiFlusher;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiImportRef;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiImportFinishedEvent;
use Nowo\WikiBundle\Import\Model\WikiImportAuthor;
use Nowo\WikiBundle\Import\Model\WikiImportFile;
use Nowo\WikiBundle\Import\Model\WikiImportFileResult;
use Nowo\WikiBundle\Import\Model\WikiImportIssue;
use Nowo\WikiBundle\Import\Model\WikiImportPage;
use Nowo\WikiBundle\Import\Model\WikiImportPageRef;
use Nowo\WikiBundle\Import\Model\WikiImportPageResult;
use Nowo\WikiBundle\Import\Model\WikiImportReport;
use Nowo\WikiBundle\Import\Model\WikiImportSession;
use Nowo\WikiBundle\Import\Model\WikiImportStart;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Provenance\WikiWriteProvenance;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_diff;
use function array_map;
use function array_values;
use function count;
use function hash;
use function in_array;
use function is_file;
use function max;
use function mb_check_encoding;
use function mb_substr;
use function preg_match;
use function preg_quote;
use function rtrim;
use function str_contains;
use function strlen;
use function substr;

/**
 * 2.15 (Beacon spec 325): {@see WikiImportInterface} over the wiki's own services. Stateless (REQ-RUNTIME-002): every
 * call reads what it needs; one instance serves every request of a FrankenPHP worker with `kernel.reset: false`.
 *
 * Each upsert is one unit of the wiki's transaction runner: the space row locked (its archived state read under the
 * lock), the mapping read without a lock, then the page, its revision and the mapping written together. Two upserts of
 * one new external id at once: the second hits the mapping's unique key, its whole unit rolls back and the call is run
 * once more (it then finds the mapping and updates); a second failure answers `conflict`. No locking read precedes an
 * insert of the same unit except the space row's own lock (REQ-RUNTIME-003).
 *
 * @internal Use {@see WikiImportInterface}
 */
final readonly class WikiImporter implements WikiImportInterface
{
    /** Pending pages placed per unit of finish(). */
    private const FINISH_BATCH = 200;

    /** Characters of a slug base at most (the column is 120; room for a `-<n>` suffix). */
    private const SLUG_BASE = 100;

    /** Parents followed at most when a placement is checked for a cycle. */
    private const MAX_DEPTH = 1000;

    private LoggerInterface $logger;

    /**
     * @param bool $enabled `import_api.enabled`
     * @param WikiImportPolicyInterface $policy the host's decision (deny by default)
     * @param WikiTransactionRunner $runner the wiki's runner (one unit per write)
     * @param WikiPageService $pages writes pages and revisions (the same sanitising path as every save)
     * @param WikiPageRepositoryInterface $pageRepository slug lookups
     * @param WikiSlugger $slugger page slugs
     * @param WikiSpaceCreatorOnlyPolicyInterface $creatorOnly the creator-only rule (2.7)
     * @param EventDispatcherInterface $dispatcher dispatches {@see WikiEvents::IMPORT_FINISHED}
     * @param WikiImportUrls $urls page and attachment URLs of the results
     * @param string $editorType `editor.type`: Markdown editors store Markdown revisions, the others HTML converted from it
     * @param int $maxDocumentBytes `import_export.max_document_bytes`
     * @param WikiMarkdownConverter|null $converter Markdown to HTML for the HTML editor (null: Markdown revisions)
     * @param WikiAttachmentService|null $attachments the attachments (null with `attachments.enabled: false`)
     * @param WikiPageReferenceIndex|null $backlinks the backlink index (null with `backlinks.enabled: false`)
     * @param int $maxDepth `tree.max_depth`: deepest level of an imported page (roots are level 1)
     * @param LoggerInterface|null $logger logs session starts and finishes (ids and counts, never content)
     */
    public function __construct(
        private bool $enabled,
        private WikiImportPolicyInterface $policy,
        private WikiTransactionRunner $runner,
        private WikiPageService $pages,
        private WikiPageRepositoryInterface $pageRepository,
        private WikiSlugger $slugger,
        private WikiSpaceCreatorOnlyPolicyInterface $creatorOnly,
        private EventDispatcherInterface $dispatcher,
        private WikiImportUrls $urls,
        private string $editorType = 'markdown',
        private int $maxDocumentBytes = 8388608,
        private ?WikiMarkdownConverter $converter = null,
        private ?WikiAttachmentService $attachments = null,
        private ?WikiPageReferenceIndex $backlinks = null,
        private int $maxDepth = 10,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function begin(WikiImportStart $start): WikiImportSession
    {
        $space   = $this->authorize($start->spaceId, $start->source, $start->actor, true);
        $session = new WikiImportSession($start->sessionKey ?? Uuid::generate()->toString(), $space->getId(), $start->source, $start->actor, $start->label);
        $this->logger->info('Wiki import session started.', $this->logContext($session));

        return $session;
    }

    public function upsertPage(WikiImportSession $session, WikiImportPage $page): WikiImportPageResult
    {
        $this->authorize($session->spaceId, $session->source, $session->actor, true);
        if (strlen($page->markdown) > $this->maxDocumentBytes || !mb_check_encoding($page->markdown, 'UTF-8')) {
            throw new WikiImportException(WikiImportException::INVALID_BODY);
        }
        $now = new DateTimeImmutable();
        foreach ([$page->createdAt, $page->updatedAt] as $at) {
            if ($at instanceof DateTimeImmutable && !WikiImportRules::isPlausible($at, $now)) {
                throw new WikiImportException(WikiImportException::INVALID_TIMESTAMP);
            }
        }
        [$format, $content]    = $this->content($page->markdown);
        [$author, $provenance] = $this->authorOf($session, $page);

        return $this->retrying(fn (): WikiImportPageResult => $this->runner->run(fn (): WikiImportPageResult => $this->writePage($session, $page, $format, $content, $author, $provenance, $now)));
    }

    public function attachFile(WikiImportSession $session, WikiImportFile $file): WikiImportFileResult
    {
        $this->authorize($session->spaceId, $session->source, $session->actor, true);
        $attachments = $this->attachments ?? throw new WikiImportException(WikiImportException::ATTACHMENTS_DISABLED);
        // Audit ZQS-n2: a local regular file only (the path is trusted host input, never a stream URL).
        if (str_contains($file->path, '://') || !is_file($file->path)) {
            throw new WikiImportException(WikiImportException::INVALID_PATH);
        }

        return $this->retrying(function () use ($session, $file, $attachments): WikiImportFileResult {
            $space   = $this->space($session->spaceId);
            $pageRef = $this->findRef($space, $session->source, WikiImportRef::KIND_PAGE, $file->pageExternalId);
            $page    = $pageRef instanceof WikiImportRef ? $this->existingPage($pageRef) : null;
            if (!$page instanceof WikiPage) {
                throw new WikiImportException(WikiImportException::UNKNOWN_PAGE);
            }
            $fileRef = $this->findRef($space, $session->source, WikiImportRef::KIND_FILE, $file->externalId);
            $stored  = $fileRef?->getAttachmentId() !== null ? $this->runner->manager()->find(WikiAttachment::class, $fileRef->getAttachmentId()) : null;
            if ($fileRef instanceof WikiImportRef && $stored instanceof WikiAttachment && $stored->getId() === $fileRef->getAttachmentId()) {
                // @igor-ignore - WikiTransactionRunner::run() calls the closure once and keeps nothing.
                $this->runner->run(function () use ($fileRef, $session): void {
                    $fileRef->touch($session->sessionKey, WikiImportPageResult::UNCHANGED);
                    WikiFlusher::flush($this->runner->manager());
                });

                return new WikiImportFileResult($file->externalId, $stored->getPage()->getId(), $stored->getId(), WikiImportPageResult::UNCHANGED, $this->urls->attachmentUrl($space, $stored->getId()));
            }
            if ($page->isArchived()) {
                return new WikiImportFileResult($file->externalId, $page->getId(), null, WikiImportPageResult::SKIPPED);
            }

            try {
                // Audit ZQS-L4: the space and the page are checked again, and the mapping written, inside the unit that
                // stores the attachment row: a refusal there rolls the row back and deletes the stored file.
                $attachment = $attachments->upload(
                    $page,
                    $file->path,
                    $file->fileName,
                    $session->actor instanceof WikiUserRef ? WikiUserRefs::object($session->actor) : null,
                    false,
                    // @igor-ignore - WikiAttachmentService::upload() calls the closure once inside its unit and keeps nothing.
                    function (WikiAttachment $attachment) use ($space, $session, $file, $page, $fileRef): void {
                        if ($this->runner->lockSpaceArchived($space)) {
                            throw new WikiImportException(WikiImportException::SPACE_READ_ONLY);
                        }
                        if (!$this->runner->lockEntity($page)) {
                            throw new WikiImportException(WikiImportException::UNKNOWN_PAGE);
                        }
                        if ($page->isArchived()) {
                            throw new WikiImportSkipped();
                        }
                        $ref = $fileRef ?? new WikiImportRef($space, $session->source, WikiImportRef::KIND_FILE, $file->externalId, $page, $session->sessionKey, WikiImportPageResult::CREATED);
                        $ref->repoint($page);
                        $ref->attach($attachment->getId());
                        $ref->touch($session->sessionKey, WikiImportPageResult::CREATED);
                        $this->runner->manager()->persist($ref);
                    },
                );
            } catch (WikiAttachmentRejectedException $rejected) {
                throw new WikiImportException(WikiImportException::FILE_REJECTED, null, $rejected, $rejected->reason);
            } catch (WikiImportSkipped) {
                return new WikiImportFileResult($file->externalId, $page->getId(), null, WikiImportPageResult::SKIPPED);
            }

            return new WikiImportFileResult($file->externalId, $page->getId(), $attachment->getId(), WikiImportPageResult::CREATED, $this->urls->attachmentUrl($space, $attachment->getId()));
        });
    }

    public function finish(WikiImportSession $session): WikiImportReport
    {
        $this->authorize($session->spaceId, $session->source, $session->actor, true);
        $resolved = 0;
        /** @var array<string, WikiImportIssue> $issues */
        $issues = [];
        $after  = '';
        do {
            /** @var array{0: int, 1: list<WikiImportIssue>, 2: string|null} $round */
            $round = $this->retrying(fn (): array => $this->runner->run(fn (): array => $this->placePending($session, $after)));
            $resolved += $round[0];
            foreach ($round[1] as $issue) {
                $issues[$issue->externalId] = $issue;
            }
            $after = $round[2];
        } while ($after !== null);

        $this->reindexBacklinks($session);
        $report = new WikiImportReport($session->sessionKey, $session->spaceId, $session->source, $this->counts($session) + ['parents_resolved' => $resolved], array_values($issues));
        $this->dispatcher->dispatch(new WikiImportFinishedEvent($report, $session->actor), WikiEvents::IMPORT_FINISHED);
        $this->logger->info('Wiki import session finished.', $this->logContext($session) + $report->counts + ['issues' => count($issues)]);

        return $report;
    }

    public function resolve(WikiImportSession $session, string $externalId): ?WikiImportPageRef
    {
        $this->authorize($session->spaceId, $session->source, $session->actor, false);
        if (!WikiImportRules::isExternalId($externalId)) {
            throw new WikiImportException(WikiImportException::INVALID_EXTERNAL_ID);
        }
        $space = $this->space($session->spaceId);
        $ref   = $this->findRef($space, $session->source, WikiImportRef::KIND_PAGE, $externalId);
        // Audit ZQS-n3: only a live page (an archived or trashed page is not a link target).
        $page = $ref instanceof WikiImportRef ? $this->livePage($ref) : null;
        if (!$ref instanceof WikiImportRef || !$page instanceof WikiPage) {
            return null;
        }

        return new WikiImportPageRef($externalId, $page->getId(), $page->getSlug(), $this->urls->pageUrl($space, $page->getSlug()), $ref->getMeta());
    }

    /**
     * The unit of one upsert.
     */
    private function writePage(WikiImportSession $session, WikiImportPage $page, string $format, string $content, ?object $author, WikiWriteProvenance $provenance, DateTimeImmutable $now): WikiImportPageResult
    {
        $space = $this->space($session->spaceId);
        if ($this->runner->lockSpaceArchived($space)) {
            throw new WikiImportException(WikiImportException::SPACE_READ_ONLY);
        }
        $ref      = $this->findRef($space, $session->source, WikiImportRef::KIND_PAGE, $page->externalId);
        $existing = $ref instanceof WikiImportRef ? $this->existingPage($ref) : null;
        // The page row locked and read again: archived (or trashed) meanwhile is seen; gone meanwhile (audit ZQS-n1) is
        // imported again.
        if ($existing instanceof WikiPage && !$this->runner->lockEntity($existing)) {
            // @codeCoverageIgnoreStart
            // Deleted by another request between the read and the lock (no test can stop between the two statements).
            $existing = null;
            // @codeCoverageIgnoreEnd
        }
        $hash    = hash('sha256', $page->title . "\0" . $format . "\0" . $content);
        $ignored = array_values(array_diff($page->flags, WikiImportPage::FLAGS));

        if (!$ref instanceof WikiImportRef || !$existing instanceof WikiPage) {
            $parentPage = $this->placeableParent($space, $session->source, $page->parentExternalId, null);
            $wiki       = $this->pages->createImported($space, $this->uniqueSlug($space, $page->title), $page->title, $parentPage, $page->order, $content, $format, $author, $provenance, $page->createdAt, $page->updatedAt ?? $now);
            if ($page->has(WikiImportPage::FLAG_ARCHIVED)) {
                $wiki->archive();
                $wiki->importTimes(null, $page->updatedAt ?? $now);
                $this->pageRepository->save($wiki);
            }
            $ref ??= new WikiImportRef($space, $session->source, WikiImportRef::KIND_PAGE, $page->externalId, $wiki, $session->sessionKey, WikiImportPageResult::CREATED);
            $ref->repoint($wiki);
            // 2.18 (#599): the revision the import wrote, to tell later whether the page was edited in the wiki.
            $current = $wiki->getCurrentRevision();
            if ($current instanceof WikiPageRevision) {
                $ref->recordImportRevision($current->getId());
            }
            $pending = !$parentPage instanceof WikiPage && $page->parentExternalId !== null;

            return $this->record($ref, $session, $page, $wiki, WikiImportPageResult::CREATED, $pending, $ignored, [$hash]);
        }

        if ($existing->isArchived()) {
            return $this->record($ref, $session, $page, $existing, WikiImportPageResult::SKIPPED, $ref->getParentExternalId() !== null, $ignored, null);
        }

        // Audits ZQS-M1 and ZQS-v-M1: a newer source time writes (and starts a new list of seen imports); an older one
        // never writes; an equal one (or no time on either side) writes only when the title or body are none of the
        // imports seen since the source time last moved forward, so a rewrite pass is stored, a raw-then-rewrite run
        // repeated on an unchanged source writes nothing and an edit made in the wiki survives it.
        $known  = $ref->getSourceUpdatedAt();
        $timed  = $known instanceof DateTimeImmutable && $page->updatedAt instanceof DateTimeImmutable;
        $seen   = $ref->getImportHashes();
        $hashes = $seen;
        if ($timed && $page->updatedAt > $known) {
            $write  = true;
            $hashes = [$hash];
        } elseif ($timed && $page->updatedAt < $known) {
            $write = false;
        } else {
            $write = !in_array($hash, $seen, true);
            if ($write) {
                $hashes[] = $hash;
            }
        }
        $outcome = WikiImportPageResult::UNCHANGED;
        if ($write) {
            $revision = $this->pages->saveImported($existing, $page->title, $content, $format, $author, $provenance, $page->updatedAt);
            $outcome  = $revision instanceof WikiPageRevision ? WikiImportPageResult::UPDATED : WikiImportPageResult::UNCHANGED;
            if ($revision instanceof WikiPageRevision) {
                $ref->recordImportRevision($revision->getId());
            }
        }

        // Audit ZQS-L2: the page moves only when the SOURCE placement changed (or it still waits for its parent), so a
        // move made in the wiki survives a re-run of an unchanged source.
        $pending = $ref->getParentExternalId() !== null;
        if ($pending || $ref->getSourceParentExternalId() !== $page->parentExternalId || $ref->getPosition() !== $page->order) {
            $parentPage = $this->placeableParent($space, $session->source, $page->parentExternalId, $existing);
            $pending    = $page->parentExternalId !== null && !$parentPage instanceof WikiPage;
            if (!$pending && ($existing->getParent()?->getId() !== $parentPage?->getId() || $existing->getPosition() !== $page->order)) {
                $existing->moveTo($parentPage, $page->order);
                $this->pageRepository->save($existing);
            }
        }

        return $this->record($ref, $session, $page, $existing, $outcome, $pending, $ignored, $hashes);
    }

    /**
     * Writes the mapping of an upsert and builds its result.
     *
     * @param list<string> $ignored
     * @param list<string>|null $hashes the import hashes to keep (oldest first); null: the mapping is only touched (a skipped page)
     */
    private function record(WikiImportRef $ref, WikiImportSession $session, WikiImportPage $page, WikiPage $wiki, string $outcome, bool $pending, array $ignored, ?array $hashes): WikiImportPageResult
    {
        if ($hashes !== null) {
            $ref->placeUnder($pending ? $page->parentExternalId : null, $page->parentExternalId, $page->order);
            // The newest source time seen: an older (or no) time of a later upsert never lowers it.
            $known = $ref->getSourceUpdatedAt();
            $ref->describe($known instanceof DateTimeImmutable && (!$page->updatedAt instanceof DateTimeImmutable || $known > $page->updatedAt) ? $known : $page->updatedAt, $page->meta, $hashes);
        }
        $ref->touch($session->sessionKey, $outcome);
        $this->runner->manager()->persist($ref);
        WikiFlusher::flush($this->runner->manager());

        return new WikiImportPageResult($page->externalId, $wiki->getId(), $outcome, $pending, $this->urls->pageUrl($wiki->getSpace(), $wiki->getSlug()), $ignored);
    }

    /**
     * The live page of a parent's external id when `$page` (null: a new page) may go under it: not itself or one of its
     * sub-pages, and not deeper than `tree.max_depth` (audit ZQS-L2); null otherwise (the page then waits).
     */
    private function placeableParent(WikiSpace $space, string $source, ?string $parentExternalId, ?WikiPage $page): ?WikiPage
    {
        $parent = $this->parentOf($space, $source, $parentExternalId);
        if (!$parent instanceof WikiPage || $this->refusal($parent, $page) !== null) {
            return null;
        }

        return $parent;
    }

    /**
     * Why `$page` (null: a new page) may not go under `$parent`: `parent_cycle`, `too_deep`, or null when it may.
     */
    private function refusal(WikiPage $parent, ?WikiPage $page): ?string
    {
        if ($page instanceof WikiPage && $this->isWithin($parent, $page)) {
            return WikiImportIssue::PARENT_CYCLE;
        }

        return $this->levelOf($parent) + $this->heightOf($page) > $this->maxDepth ? WikiImportIssue::TOO_DEEP : null;
    }

    /**
     * The level of a page (roots are level 1), counted up to one more than the limit.
     */
    private function levelOf(WikiPage $page): int
    {
        $level = 0;
        for ($node = $page; $node instanceof WikiPage && $level <= $this->maxDepth; $node = $node->getParent()) {
            ++$level;
        }

        return $level;
    }

    /**
     * The levels of a page's live sub-tree, the page included (1 for a new page), counted up to one more than the
     * limit: one query per level.
     */
    private function heightOf(?WikiPage $page): int
    {
        if (!$page instanceof WikiPage) {
            return 1;
        }
        $height = 1;
        $ids    = [$page->getId()];
        while ($height <= $this->maxDepth) {
            /** @var list<array{id: string}> $rows */
            $rows = $this->manager()->createQueryBuilder()
                ->select('p.id AS id')
                ->from(WikiPage::class, 'p')
                ->where('IDENTITY(p.parent) IN (:ids) AND p.archivedAt IS NULL')
                ->setParameter('ids', $ids)
                ->getQuery()
                ->getArrayResult();
            if ($rows === []) {
                break;
            }
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
            ++$height;
        }

        return $height;
    }

    /**
     * One unit of finish(): the next pending pages (by mapping id) placed under their parent when it arrived.
     *
     * @return array{0: int, 1: list<WikiImportIssue>, 2: string|null} placed, issues, the last mapping id (null: done)
     */
    private function placePending(WikiImportSession $session, string $after): array
    {
        $space = $this->space($session->spaceId);
        if ($this->runner->lockSpaceArchived($space)) {
            throw new WikiImportException(WikiImportException::SPACE_READ_ONLY);
        }
        /** @var list<WikiImportRef> $refs */
        $refs = $this->manager()->createQueryBuilder()
            ->select('r')
            ->from(WikiImportRef::class, 'r')
            ->where('r.space = :space AND r.source = :source AND r.kind = :kind AND r.parentExternalId IS NOT NULL AND r.id > :after')
            ->setParameter('space', $space->getId())
            ->setParameter('source', $session->source)
            ->setParameter('kind', WikiImportRef::KIND_PAGE)
            ->setParameter('after', $after)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(self::FINISH_BATCH)
            ->getQuery()
            ->getResult();
        $placed = 0;
        $issues = [];
        $last   = null;
        foreach ($refs as $ref) {
            $last     = $ref->getId();
            $parentId = (string) $ref->getParentExternalId();
            $page     = $this->livePage($ref);
            if ($ref->getSource() !== $session->source || !$page instanceof WikiPage) {
                continue;
            }
            $parent = $this->parentOf($space, $session->source, $parentId);
            if (!$parent instanceof WikiPage) {
                $issues[] = new WikiImportIssue($ref->getExternalId(), WikiImportIssue::PARENT_MISSING);

                continue;
            }
            $refusal = $this->refusal($parent, $page);
            if ($refusal !== null) {
                $issues[] = new WikiImportIssue($ref->getExternalId(), $refusal);

                continue;
            }
            $this->runner->lockEntity($page);
            $page->moveTo($parent, $ref->getPosition());
            $this->pageRepository->save($page);
            $ref->placeUnder(null, $ref->getSourceParentExternalId(), $ref->getPosition());
            ++$placed;
        }
        WikiFlusher::flush($this->manager());

        return [$placed, $issues, count($refs) === self::FINISH_BATCH ? $last : null];
    }

    /**
     * The live page of a parent's external id, or null (not imported yet, deleted, archived or in the trash).
     */
    private function parentOf(WikiSpace $space, string $source, ?string $parentExternalId): ?WikiPage
    {
        if ($parentExternalId === null) {
            return null;
        }
        $ref = $this->findRef($space, $source, WikiImportRef::KIND_PAGE, $parentExternalId);

        return $ref instanceof WikiImportRef ? $this->livePage($ref) : null;
    }

    /**
     * Whether `$candidate` is `$page` or one of its sub-pages (placing `$page` under it would make a cycle).
     */
    private function isWithin(WikiPage $candidate, WikiPage $page): bool
    {
        $node = $candidate;
        for ($depth = 0; $node instanceof WikiPage && $depth < self::MAX_DEPTH; ++$depth) {
            if ($node->getId() === $page->getId()) {
                return true;
            }
            $node = $node->getParent();
        }

        return $node instanceof WikiPage;
    }

    /**
     * The mapping of an external id, read without a lock; exact match only (a folding collation could answer a
     * look-alike id).
     */
    private function findRef(WikiSpace $space, string $source, string $kind, string $externalId): ?WikiImportRef
    {
        /** @var list<WikiImportRef> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('r')
            ->from(WikiImportRef::class, 'r')
            ->where('r.space = :space AND r.source = :source AND r.kind = :kind AND r.externalId = :external')
            ->setParameter('space', $space->getId())
            ->setParameter('source', $source)
            ->setParameter('kind', $kind)
            ->setParameter('external', $externalId)
            ->getQuery()
            ->getResult();
        foreach ($rows as $row) {
            if ($row->getSource() === $source && $row->getExternalId() === $externalId && $row->getKind() === $kind) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The mapped page when its row still exists (SQLite does not cascade a deletion to the mapping), read by its id
     * (never through a proxy of a row that may be gone).
     */
    private function existingPage(WikiImportRef $ref): ?WikiPage
    {
        $pageId = $ref->getPage()->getId();
        /** @var list<array{id: string}> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('p.id AS id')
            ->from(WikiPage::class, 'p')
            ->where('p.id = :id')
            ->setParameter('id', $pageId)
            ->getQuery()
            ->getArrayResult();
        if ($rows === [] || (string) $rows[0]['id'] !== $pageId) {
            return null;
        }
        $page = $this->manager()->find(WikiPage::class, $pageId);

        return $page instanceof WikiPage ? $page : null;
    }

    /**
     * The mapped page when it exists and is live (not archived, not in the trash).
     */
    private function livePage(WikiImportRef $ref): ?WikiPage
    {
        $page = $this->existingPage($ref);

        return $page instanceof WikiPage && !$page->isArchived() ? $page : null;
    }

    /**
     * A free slug of the space from the title: the title's slug (or `page`) when free, else `-<n>` with one more than the
     * largest suffix taken; one query (audit ZQS-L8), the unique key of the slug catches a race (the upsert is then run again).
     */
    private function uniqueSlug(WikiSpace $space, string $title): string
    {
        try {
            $base = $this->slugger->slugify($title);
        } catch (WikiInvalidSlugException) {
            $base = 'page';
        }
        $base = rtrim(substr($base, 0, self::SLUG_BASE), '-');
        /** @var list<array{slug: string}> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('p.slug AS slug')
            ->from(WikiPage::class, 'p')
            ->where('p.space = :space AND (p.slug = :base OR p.slug LIKE :prefix)')
            ->setParameter('space', $space->getId())
            ->setParameter('base', $base)
            ->setParameter('prefix', $base . '-%')
            ->getQuery()
            ->getArrayResult();
        $taken  = false;
        $suffix = 1;
        foreach ($rows as $row) {
            $slug = (string) $row['slug'];
            if ($slug === $base) {
                $taken = true;
            } elseif (preg_match('/^' . preg_quote($base, '/') . '-([1-9]\d{0,8})$/', $slug, $match) === 1) {
                $suffix = max($suffix, (int) $match[1]);
            }
        }

        return $taken ? $base . '-' . ($suffix + 1) : $base;
    }

    /**
     * The revision format and content: Markdown editors store the Markdown, the HTML editor its conversion (both then
     * normalised, rendered and sanitised by the page service, as every save).
     *
     * @return array{0: string, 1: string}
     */
    private function content(string $markdown): array
    {
        if ($this->converter instanceof WikiMarkdownConverter && $this->editorType !== 'markdown' && $this->editorType !== 'milkdown') {
            return [WikiPageRevision::FORMAT_HTML, $this->converter->markdownToHtml($markdown)];
        }

        return [WikiPageRevision::FORMAT_MARKDOWN, $markdown];
    }

    /**
     * The revision author and the provenance (channel `cli`): a mapped user is the author; a guest leaves no author and
     * is named in the actor label ("Ana Pérez (clickup)"); without either, the session's actor.
     *
     * @return array{0: object|null, 1: WikiWriteProvenance}
     */
    private function authorOf(WikiImportSession $session, WikiImportPage $page): array
    {
        $author = $page->author;
        if ($author instanceof WikiImportAuthor && $author->isGuest()) {
            // Audit ZQS-L5: the name shortened so " (source)" always fits in the 120 characters of the label.
            $name = rtrim(mb_substr((string) $author->guestDisplayName, 0, WikiWriteProvenance::MAX_LABEL - strlen($session->source) - 3));

            return [null, new WikiWriteProvenance(WikiWriteProvenance::CHANNEL_CLI, $name . ' (' . $session->source . ')')];
        }
        $user = $author->user ?? $session->actor;

        return [$user instanceof WikiUserRef ? WikiUserRefs::object($user) : null, new WikiWriteProvenance(WikiWriteProvenance::CHANNEL_CLI, $session->label ?? $session->source)];
    }

    /**
     * The backlink index of the pages the session created or updated (each in a unit of its own).
     */
    private function reindexBacklinks(WikiImportSession $session): void
    {
        if (!$this->backlinks instanceof WikiPageReferenceIndex) {
            return;
        }
        /** @var list<array{pageId: string}> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('IDENTITY(r.page) AS pageId')
            ->from(WikiImportRef::class, 'r')
            ->where('r.space = :space AND r.source = :source AND r.kind = :kind AND r.sessionKey = :session AND r.outcome IN (:outcomes)')
            ->setParameter('space', $session->spaceId)
            ->setParameter('source', $session->source)
            ->setParameter('kind', WikiImportRef::KIND_PAGE)
            ->setParameter('session', $session->sessionKey)
            ->setParameter('outcomes', [WikiImportPageResult::CREATED, WikiImportPageResult::UPDATED])
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $this->backlinks->reindex((string) $row['pageId']);
        }
    }

    /**
     * The session's counts from the mappings it touched last.
     *
     * @return array<string, int>
     */
    private function counts(WikiImportSession $session): array
    {
        $counts = [
            WikiImportPageResult::CREATED   => 0,
            WikiImportPageResult::UPDATED   => 0,
            WikiImportPageResult::UNCHANGED => 0,
            WikiImportPageResult::SKIPPED   => 0,
            'files_created'                 => 0,
            'files_unchanged'               => 0,
        ];
        /** @var list<array{kind: string, outcome: string, total: int|string}> $rows */
        $rows = $this->manager()->createQueryBuilder()
            ->select('r.kind AS kind', 'r.outcome AS outcome', 'COUNT(r.id) AS total')
            ->from(WikiImportRef::class, 'r')
            ->where('r.space = :space AND r.source = :source AND r.sessionKey = :session')
            ->setParameter('space', $session->spaceId)
            ->setParameter('source', $session->source)
            ->setParameter('session', $session->sessionKey)
            ->groupBy('r.kind', 'r.outcome')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $key          = $row['kind'] === WikiImportRef::KIND_FILE ? 'files_' . $row['outcome'] : $row['outcome'];
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Refuses the call unless the port is on, the space exists and the policy (and the creator-only rule) let the actor
     * import into it; with `$writable`, the space must not be archived, in the trash or being purged.
     */
    private function authorize(string $spaceId, string $source, ?WikiUserRef $actor, bool $writable): WikiSpace
    {
        if (!$this->enabled) {
            throw new WikiImportException(WikiImportException::IMPORT_DISABLED);
        }
        $space    = $this->space($spaceId);
        $snapshot = WikiSnapshots::space($space);
        if (!$this->creatorOnly->isSnapshotVisibleTo($actor, $snapshot) || !$this->policy->mayImport($actor, $snapshot, $source)) {
            throw new WikiImportException(WikiImportException::IMPORT_FORBIDDEN);
        }
        if ($writable && ($space->isArchived() || $space->isTrashed())) {
            throw new WikiImportException(WikiImportException::SPACE_READ_ONLY);
        }

        return $space;
    }

    private function space(string $spaceId): WikiSpace
    {
        $space = $spaceId !== '' && strlen($spaceId) <= 36 ? $this->manager()->find(WikiSpace::class, $spaceId) : null;
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            throw new WikiImportException(WikiImportException::SPACE_NOT_FOUND);
        }

        return $space;
    }

    /**
     * Runs a call, once more after a duplicate key or a transient failure (nothing of the failed attempt stays);
     * `conflict` when the second attempt fails the same way. Audit ZQS-L6: inside a transaction the host holds, the
     * failure is answered at once (`conflict`, as {@see WikiTransactionRunner::runRetrying()} retries only outermost
     * units): the host's own transaction may be doomed, and its runner decides.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function retrying(callable $call): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            $outermost = !$this->manager()->getConnection()->isTransactionActive();
            try {
                return $call();
            } catch (UniqueConstraintViolationException|TransientStorageFailure $failure) {
                if ($attempt >= 2 || !$outermost) {
                    throw new WikiImportException(WikiImportException::CONFLICT, $failure instanceof TransientStorageFailure ? ($failure->retryAfterSeconds() ?? 1) : 1, $failure);
                }
            }
        }
    }

    private function manager(): EntityManagerInterface
    {
        return $this->runner->manager();
    }

    /**
     * @return array<string, string>
     */
    private function logContext(WikiImportSession $session): array
    {
        return ['bundle' => 'nowo_wiki', 'action' => 'import_api', 'session' => $session->sessionKey, 'space' => $session->spaceId, 'source' => $session->source];
    }
}
