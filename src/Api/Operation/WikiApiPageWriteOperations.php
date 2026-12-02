<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Operation;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Api\Security\WikiApiGuard;
use Nowo\WikiBundle\Api\Serializer\WikiApiPeople;
use Nowo\WikiBundle\Api\Serializer\WikiApiSerializer;
use Nowo\WikiBundle\Api\Value\WikiApiTrashEntry;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiCapability;
use Nowo\WikiBundle\Api\WikiApiInput;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\Collaboration\WikiCollabService;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Markdown\WikiMarkdownLimitsInterface;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Port\Internal\WikiApiDirectoryInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Security\WikiPageVisibility;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiInvalidIconException;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageCreateResult;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageMoveResult;
use Nowo\WikiBundle\Service\WikiPageMoveScope;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiRevisionCollisionException;
use Nowo\WikiBundle\Service\WikiRevisionConflictException;
use Nowo\WikiBundle\Service\WikiRevisionMismatchException;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Transaction\WikiStorageFailureSubscriber;
use Nowo\WikiBundle\Trash\WikiPageInTrashException;
use Nowo\WikiBundle\Trash\WikiTrashBatch;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\Trash\WikiTrashRestoreRefusedException;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

use function array_filter;
use function array_push;
use function array_shift;
use function count;
use function preg_match;
use function trim;

use const PHP_INT_MAX;

/**
 * 1.24 (spec 218 FR-021 – FR-030): page writes. Each checks reach, plan, the archived wiki, the level and the person
 * (in that order) before anything is written, asks the host's audit and plan limits, writes through the bundle's
 * services (so their events fire as in the UI, with the token's user as actor), and raises one
 * {@see WikiApiWriteEvent} after the commit.
 *
 * Every write runs in a {@see WikiEventDeferral} scope: the page events fire once it committed, and a host listener that
 * fails then is logged, never turned into a refusal of a write that stands (audit IF-L3), so the audit event and the
 * idempotent answer always follow a committed write.
 *
 * Every method answers `[page body, wiki, page]`; the controller keeps the body.
 */
final readonly class WikiApiPageWriteOperations
{
    /** 1.35: largest `position` of a create (past the last child is the last place anyway). */
    public const MAX_POSITION = 100000;

    /** 2.4: pages read at most for the sub-tree check of a trash at Edit (the space's pages, archived included). */
    private const MAX_SUBTREE_PAGES = 100000;

    public function __construct(
        private WikiApiGuard $guard,
        private WikiApiDirectoryInterface $directory,
        private WikiApiAudit $audit,
        private WikiPageService $service,
        private WikiPageRepositoryInterface $pages,
        private WikiSpaceAccessCheckerInterface $checker,
        private WikiMarkdownRendererInterface $renderer,
        private WikiApiPageReadOperations $reads,
        private WikiApiPeople $people,
        private WikiEventDeferral $deferral,
        private ?WikiCollabService $collab = null,
        private ?WikiPageMover $mover = null,
        private ?RequestStack $requestStack = null,
        private ?WikiPageIconService $icons = null,
        private ?LoggerInterface $logger = null,
        private ?WikiTrashService $trash = null,
    ) {
    }

    /**
     * `POST /wikis/{wiki}/pages`: `title`, `content_markdown`, optional `parent`, `slug`, (1.38) `icon` and (1.35) `position`: the
     * 1-based place among the parent's children the token's user may read, as the "Move" form (1 = first, past the last
     * = last; siblings renumbered when needed). With the tree (`tree.enabled`), a create with `parent` or `position`
     * goes through {@see WikiPageMover::createAt()}: the space lock and `tree.max_depth` apply, and a parent without
     * `position` puts the page last (audit PT-M1). Without either the page is created as before 1.35 (position 0).
     * `position` needs `tree.enabled` (else `INPUT_002`). The answer's `position` is then the 1-based place among the
     * siblings the token's user may read, never the sort key, which counts hidden siblings (audit PT-L1).
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage}
     */
    public function create(WikiApiPrincipal $principal, string $slug, WikiApiInput $input): array
    {
        $wiki = $this->guard->wiki($principal, $slug);
        $this->guard->requireWritable($wiki);
        if (!WikiApiCapability::allows($principal->level, WikiAction::Create)) {
            throw WikiApiRefusal::levelRefused();
        }
        $this->guard->openSpace($wiki);
        $title    = $this->title($input, true) ?? throw WikiApiRefusal::invalid('title');
        $markdown = $this->markdown($input, false) ?? '';
        $parentId = $input->string('parent', false, 36);
        $pageSlug = $input->string('slug', false, 120);
        $position = $input->int('position', 1, self::MAX_POSITION);
        // 1.38: checked with the other fields, before anything is written (the first write may provision the wiki).
        $icon  = $this->icon($input);
        $mover = $this->mover;
        if ($position !== null && !$mover instanceof WikiPageMover) {
            throw WikiApiRefusal::invalid('position');
        }
        $this->audit->requireAudit();

        // The first write of a wiki nobody opened creates it, with the rights of a first visit (FR-009). 2.0: both spaces
        // are the private manager's own: the directory gate reads the space of the wiki's id (and of the provision's id)
        // through it, never an entity the directory handed over (audit ZBL-v-2).
        $space = $wiki->space ?? $this->directory->provision($principal, $wiki);
        $wiki  = $wiki->withSpace($space);
        $this->guard->require($principal, WikiAction::Create, $space);
        $parent = null;
        if ($parentId !== null) {
            $parent = $this->guard->page($principal, $wiki, $parentId);
            $this->guard->require($principal, WikiAction::Edit, $space, $parent);
        }
        $this->audit->requireQuota(WikiQuotaCheckEvent::PAGE_CREATE, WikiUserRefs::securityUser($principal->userRef()), $space);

        $create = fn (): WikiPage => $this->service->create($space, $title, $markdown, WikiUserRefs::securityUser($principal->userRef()), $parent, $pageSlug, WikiPageRevision::FORMAT_MARKDOWN);
        try {
            $placed = $this->deferral->run(fn (): WikiPage|WikiPageCreateResult => ($position !== null || $parent instanceof WikiPage) && $mover instanceof WikiPageMover
                // 1.35: the place counts the siblings the token's user may read, as a move; a parent alone: last.
                ? $mover->createAt($space, $parent, $position !== null ? $position - 1 : PHP_INT_MAX, $create, new WikiPageMoveScope($this->readableIds($principal, $space), null))
                : $create());
        } catch (WikiInvalidSlugException) {
            // 1.40.2 (audit SH-L1): the bundle's refusals only. Doctrine's ORMInvalidArgumentException is an
            // InvalidArgumentException too: it is a server error (logged, SERVER_001), never a taken slug.
            throw WikiApiRefusal::invalid('slug');
        } catch (WikiSlugTakenException) {
            throw new WikiApiRefusal(409, 'WIKI_003', 'This slug is taken');
        } catch (UniqueConstraintViolationException) {
            // Another create took the slug between the check and the insert (audit IF-I10): nothing was written.
            throw new WikiApiRefusal(409, 'WIKI_003', 'This slug is taken');
        } catch (WikiPageMoveException $exception) {
            // 1.35: the parent went away (or out of the space) meanwhile, or the new page would be too deep.
            throw $exception->reason === 'too_deep' ? new WikiApiRefusal(422, 'WIKI_MOVE_002', 'The page would be too deep') : WikiApiRefusal::notFound();
        }
        $page = $placed instanceof WikiPageCreateResult ? $placed->page : $placed;
        // 1.38: the icon in its own unit under the page lock, once the page and its events are committed (audit QY-L2:
        // its failure never turns the committed create into an error, nor drops the audit or the page's events).
        $iconApplied = $icon !== null && $this->applyIcon($page, $icon, $input);
        $this->audit->written($principal, 'page.create', $wiki->slug, $space->getId(), $page->getId(), [], [...['title', 'content_markdown'], ...($position !== null ? ['position'] : []), ...($iconApplied ? ['icon'] : [])]);
        $body = $this->reads->body($principal, $wiki, $page);
        if ($placed instanceof WikiPageCreateResult) {
            // Audit PT-L1: the visible place, not the sort key.
            $body['position'] = $placed->index + 1;
        }

        return [$body, $wiki, $page];
    }

    /**
     * `PUT …/pages/{page}`: `content_markdown`, the mandatory `base_revision`, optional `title`, `allow_empty` and (1.38)
     * `icon` (absent: kept; null or '': cleared).
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage}
     */
    public function update(WikiApiPrincipal $principal, string $slug, string $pageId, WikiApiInput $input): array
    {
        [$wiki, $page] = $this->target($principal, $slug, $pageId, WikiAction::Edit);
        $base          = $this->baseRevision($input);
        $title         = $this->title($input, false) ?? $page->getTitle();
        $markdown      = $this->markdown($input, true) ?? '';
        // 1.38: `icon` absent keeps the icon, null or '' clears it.
        $iconSent     = $input->has('icon');
        $icon         = $this->icon($input);
        $iconChanged  = $iconSent && $icon !== $page->getIcon();
        $current      = $page->getCurrentRevision();
        $titleChanged = $title !== $page->getTitle();
        if (trim($markdown) === '' && $input->bool('allow_empty') !== true && trim((string) ($current?->getContentMarkdown() ?? $current?->getContentText() ?? '')) !== '') {
            throw new WikiApiRefusal(422, 'WIKI_EMPTY_BODY', 'An empty body would replace this page; send allow_empty: true');
        }
        $this->audit->requireAudit();

        $revision = $this->underCollab($principal, $page, fn (): WikiPageRevision => $this->service->saveRevision($page, $title, $markdown, WikiUserRefs::securityUser($principal->userRef()), WikiPageRevision::FORMAT_MARKDOWN, $base));
        // 1.38: the icon in its own unit under the page lock, after the revision (a refused save wrote neither; audit
        // QY-L2: a failure of the icon unit leaves the committed revision answered and audited, the icon `not_applied`).
        $iconChanged = $iconChanged && $this->applyIcon($page, $icon, $input);
        if ($revision->getRevisionNumber() !== $base || $iconChanged) {
            $fields = $revision->getRevisionNumber() !== $base ? ($titleChanged ? ['title', 'content_markdown'] : ['content_markdown']) : [];
            $this->audit->written($principal, 'page.update', $wiki->slug, $page->getSpace()->getId(), $page->getId(), ['revision' => $revision->getId()], $iconChanged ? [...$fields, 'icon'] : $fields);
        }

        return [$this->reads->body($principal, $wiki, $page), $wiki, $page];
    }

    /**
     * `POST …/revisions/{number}/restore`: the mandatory `base_revision`.
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage}
     */
    public function restore(WikiApiPrincipal $principal, string $slug, string $pageId, string $number, WikiApiInput $input): array
    {
        [$wiki, $page] = $this->target($principal, $slug, $pageId, WikiAction::Restore);
        $from          = $this->guard->revision($page, $number);
        $base          = $this->baseRevision($input);
        $this->audit->requireAudit();

        $revision = $this->underCollab($principal, $page, fn (): WikiPageRevision => $this->service->restore($page, $from, WikiUserRefs::securityUser($principal->userRef()), $base));
        $this->audit->written($principal, 'page.restore', $wiki->slug, $page->getSpace()->getId(), $page->getId(), ['revision' => $revision->getId(), 'from' => $from->getId()], ['content_markdown']);

        return [$this->reads->body($principal, $wiki, $page), $wiki, $page];
    }

    /**
     * `POST …/pages/{page}/move`: `parent` (a page id, or null for the top level) and `index` (0-based).
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage}
     */
    public function move(WikiApiPrincipal $principal, string $slug, string $pageId, WikiApiInput $input): array
    {
        if (!$this->mover instanceof WikiPageMover) {
            throw WikiApiRefusal::notFound();
        }
        [$wiki, $page] = $this->target($principal, $slug, $pageId, WikiAction::Edit);
        $space         = $page->getSpace();
        $parentId      = $input->has('parent') ? $input->string('parent', false, 36) : $page->getParent()?->getId();
        $index         = $input->int('index') ?? PHP_INT_MAX;
        $from          = $page->getParent();
        $parent        = $parentId === null ? null : $this->guard->page($principal, $wiki, $parentId);
        // The rights of the tree (WikiTreeMoveTrait): Edit on the page, on its parent and on the new parent.
        foreach ([$from, $parent] as $node) {
            $this->guard->require($principal, WikiAction::Edit, $space, $node);
        }
        $this->audit->requireAudit();

        $readable = $this->readableIds($principal, $space);
        try {
            $mover  = $this->mover;
            $result = $this->deferral->run(static fn (): WikiPageMoveResult => $mover->move($page, $parent, $index, WikiUserRefs::securityUser($principal->userRef()), new WikiPageMoveScope($readable, $from?->getId())));
        } catch (WikiPageMoveException $exception) {
            throw match ($exception->reason) {
                'too_deep'                       => new WikiApiRefusal(422, 'WIKI_MOVE_002', 'The page would be too deep'),
                'page_missing', 'parent_missing' => WikiApiRefusal::notFound(),
                default                          => new WikiApiRefusal(409, 'WIKI_MOVE_001', 'The tree changed, or the move would make a cycle'),
            };
        }
        if ($result->moved) {
            $this->audit->written($principal, 'page.move', $wiki->slug, $space->getId(), $page->getId(), $parent instanceof WikiPage ? ['parent' => $parent->getId()] : [], ['parent', 'position']);
        }
        $body = $this->reads->body($principal, $wiki, $page);
        // 1.35 (audit PT-L1): the 1-based place among the siblings the token's user sees, not the sort key.
        $body['position'] = $result->index + 1;

        return [$body, $wiki, $page];
    }

    /**
     * `POST …/pages/{page}/archive` and `/unarchive`: one's own pages at Edit, anyone's at Full (contract F7).
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage}
     */
    public function archive(WikiApiPrincipal $principal, string $slug, string $pageId, bool $archive): array
    {
        [$wiki, $page] = $this->target($principal, $slug, $pageId, WikiAction::Archive, true);
        $this->guard->requireOwnPage($principal, $page);
        $this->audit->requireAudit();
        if ($archive === $page->isArchived()) {
            return [$this->reads->body($principal, $wiki, $page), $wiki, $page];
        }
        if (!$archive) {
            $this->audit->requireQuota(WikiQuotaCheckEvent::PAGE_UNARCHIVE, WikiUserRefs::securityUser($principal->userRef()), $page->getSpace(), $page);
        }
        try {
            $this->deferral->run(fn () => $archive ? $this->service->archive($page, WikiUserRefs::securityUser($principal->userRef())) : $this->service->unarchive($page, WikiUserRefs::securityUser($principal->userRef())));
        } catch (WikiPageInTrashException) {
            // 2.4 (audit ZHB-M-1): another request put it in the trash meanwhile; it comes back through the trash only.
            throw WikiApiRefusal::notFound();
        }
        $this->audit->written($principal, $archive ? 'page.archive' : 'page.unarchive', $wiki->slug, $page->getSpace()->getId(), $page->getId(), [], ['archived']);

        return [$this->reads->body($principal, $wiki, $page), $wiki, $page];
    }

    /**
     * 2.4 (Beacon spec 274 block C): `POST …/pages/{page}/trash` moves a live page and its sub-pages to the trash, as the
     * UI's Delete (`trash.enabled`; else 404): `Delete` on the page (role gate `canArchive()`), one's own pages at Edit,
     * anyone's at Full (contract F7); an archived wiki is refused. Audited as `page.trash`. Answers the batch.
     *
     * @throws WikiApiRefusal
     */
    public function trash(WikiApiPrincipal $principal, string $slug, string $pageId): WikiApiTrashEntry
    {
        $trash         = $this->requireTrash();
        [$wiki, $page] = $this->target($principal, $slug, $pageId, WikiAction::Delete);
        $this->guard->requireOwnPage($principal, $page);
        if (!WikiApiCapability::actsOnAnyone($principal->level)) {
            $this->requireOwnSubTree($principal, $trash, $page);
        }
        $this->audit->requireAudit();
        $space = $page->getSpace();
        try {
            $batchId = $this->deferral->run(static fn (): string => $trash->delete($page, WikiUserRefs::securityUser($principal->userRef())));
        } catch (WikiPageArchivedException) {
            // Another request put it in the trash between the read and the space lock.
            throw WikiApiRefusal::notFound();
        }
        $this->audit->written($principal, 'page.trash', $wiki->slug, $space->getId(), $page->getId(), ['batch' => $batchId], ['trashed']);

        return new WikiApiTrashEntry($wiki->slug, $this->pageBatch($trash, $space, $batchId, $page));
    }

    /**
     * 2.4: `POST …/trash/{batchId}/restore` brings a page batch of the wiki back: the same right as the trash (`Delete`,
     * re-checked now on the batch's page, with the reach and the plan: another tenant's batch is unknown), one's own
     * pages at Edit; the host's plan limits (`trash_restore`, with the pages it brings back) and a
     * `nowo_wiki.trash.restore_check` listener may refuse it (403 `PLAN_002`). Audited as `page.trash_restore`.
     *
     * @throws WikiApiRefusal
     */
    public function restoreTrashed(WikiApiPrincipal $principal, string $slug, string $batchId): WikiApiTrashEntry
    {
        $trash = $this->requireTrash();
        $wiki  = $this->guard->wiki($principal, $slug);
        $space = $this->guard->openSpace($wiki);
        $batch = $space instanceof WikiSpace && preg_match('/^' . WikiApiGuard::UUID . '$/D', $batchId) === 1 ? $trash->batch($space, $batchId) : [];
        $root  = $batch[0] ?? null;
        $user  = WikiUserRefs::securityUser($principal->userRef());
        if (!$space instanceof WikiSpace || $root === null || !$root->isRoot() || !WikiPageVisibility::isReadable($this->checker, $user, $space, $root->getPage())) {
            throw WikiApiRefusal::notFound();
        }
        $page = $root->getPage();
        $this->guard->requireWritable($wiki);
        $this->guard->require($principal, WikiAction::Delete, $space, $page);
        $this->guard->requireOwnPage($principal, $page);
        $this->audit->requireAudit();
        $this->audit->requireQuota(WikiQuotaCheckEvent::TRASH_RESTORE, $user, $space, $page, count($batch));
        $entry = new WikiApiTrashEntry($wiki->slug, $this->pageBatch($trash, $space, $batchId, $page));
        try {
            $restored = $this->deferral->run(static fn (): ?WikiPage => $trash->restore($space, $batchId, $user));
        } catch (WikiTrashRestoreRefusedException $refused) {
            throw new WikiApiRefusal(403, 'PLAN_002', $refused->getMessage());
        }
        if (!$restored instanceof WikiPage) {
            throw WikiApiRefusal::notFound(); // restored or purged meanwhile
        }
        $this->audit->written($principal, 'page.trash_restore', $wiki->slug, $space->getId(), $restored->getId(), ['batch' => $batchId], ['trashed']);

        return $entry;
    }

    /**
     * 2.4: `GET …/trash`: the page batches of the wiki's trash whose page the token's user may read, newest first (at
     * most {@see WikiTrashService::MAX_ENTRIES}); the same right as the trash (`Delete` on the wiki).
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: WikiApiWiki, 1: list<WikiApiTrashEntry>}
     */
    public function trashEntries(WikiApiPrincipal $principal, string $slug): array
    {
        $trash = $this->requireTrash();
        $wiki  = $this->guard->wiki($principal, $slug);
        $space = $this->guard->openSpace($wiki);
        if (!$space instanceof WikiSpace) {
            return [$wiki, []];
        }
        $this->guard->require($principal, WikiAction::Delete, $space);
        $user      = WikiUserRefs::securityUser($principal->userRef());
        $pages     = [];
        $decisions = [];
        foreach ($trash->roots($space) as $root) {
            if (WikiPageVisibility::isReadable($this->checker, $user, $space, $root->getPage(), $decisions)) {
                $pages[$root->getPage()->getId()] = true;
            }
        }
        $entries = [];
        foreach ($trash->entriesOf([$space->getId()], 0, WikiTrashService::MAX_ENTRIES) as $batch) {
            if (isset($pages[(string) $batch->rootPageId])) {
                $entries[] = new WikiApiTrashEntry($wiki->slug, $batch);
            }
        }

        return [$wiki, $entries];
    }

    /**
     * Audit ZHB-L-2: at Edit, a deletion takes only what the token's user may act on — every page of the sub-tree that
     * goes with it (archived ones included, pages already in the trash left out) must be theirs and readable to them,
     * else 403 `TOKEN_001` and nothing is written. Full acts on anyone's, within the checker.
     *
     * @throws WikiApiRefusal
     */
    private function requireOwnSubTree(WikiApiPrincipal $principal, WikiTrashService $trash, WikiPage $root): void
    {
        $space    = $root->getSpace();
        $trashed  = $trash->trashedIds($space);
        $children = [];
        foreach ([...$this->pages->findActiveBySpace($space), ...$this->pages->findArchivedBySpace($space, self::MAX_SUBTREE_PAGES)] as $candidate) {
            if (($parentId = $candidate->getParent()?->getId()) !== null && !isset($trashed[$candidate->getId()])) {
                $children[$parentId][] = $candidate;
            }
        }
        $user      = WikiUserRefs::securityUser($principal->userRef());
        $decisions = [];
        $queue     = $children[$root->getId()] ?? [];
        $seen      = [$root->getId() => true];
        while ($queue !== []) {
            $page                 = array_shift($queue);
            $seen[$page->getId()] = true;
            if (!WikiPageVisibility::isReadable($this->checker, $user, $space, $page, $decisions)) {
                throw WikiApiRefusal::levelRefused();
            }
            $this->guard->requireOwnPage($principal, $page);
            // Never a page twice (the tree has no cycles; guarded anyway).
            array_push($queue, ...array_filter($children[$page->getId()] ?? [], static fn (WikiPage $child): bool => !isset($seen[$child->getId()])));
        }
    }

    /** @throws WikiApiRefusal without `trash.enabled` (404) */
    private function requireTrash(): WikiTrashService
    {
        if (!$this->trash instanceof WikiTrashService) {
            throw WikiApiRefusal::notFound();
        }

        return $this->trash;
    }

    /** A page batch of the space as an entry (its pages counted, its purge date from the space's retention). */
    private function pageBatch(WikiTrashService $trash, WikiSpace $space, string $batchId, WikiPage $root): WikiTrashBatch
    {
        $entries   = $trash->batch($space, $batchId);
        $deletedAt = ($entries[0] ?? null)?->getDeletedAt() ?? new DateTimeImmutable();

        return new WikiTrashBatch(WikiTrashKind::Page, $batchId, $space->getId(), $space->getSlug(), $root->getTitle(), count($entries), ($entries[0] ?? null)?->getDeletedBy(), $deletedAt, $trash->purgeDate($space, $deletedAt), $root->getId());
    }

    /**
     * Ids of the active pages of the space the token's user may read (with every ancestor), for a
     * {@see WikiPageMoveScope}.
     *
     * @return array<string, true>
     */
    private function readableIds(WikiApiPrincipal $principal, WikiSpace $space): array
    {
        $readable  = [];
        $decisions = [];
        foreach ($this->pages->findActiveBySpace($space) as $candidate) {
            if (WikiPageVisibility::isReadable($this->checker, WikiUserRefs::securityUser($principal->userRef()), $space, $candidate, $decisions)) {
                $readable[$candidate->getId()] = true;
            }
        }

        return $readable;
    }

    /**
     * The page a write targets: reach, the archived wiki, level and person.
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: WikiApiWiki, 1: WikiPage}
     */
    private function target(WikiApiPrincipal $principal, string $slug, string $pageId, WikiAction $action, bool $archived = false): array
    {
        $wiki = $this->guard->wiki($principal, $slug);
        $page = $this->guard->page($principal, $wiki, $pageId, $archived);
        $this->guard->requireWritable($wiki);
        $this->guard->require($principal, $action, $page->getSpace(), $page);

        return [$wiki, $page];
    }

    /**
     * Runs a save of the page's body: outside the live co-editing session, it is refused over updates no revision has
     * (FR-025), and it resets the log; the base revision is compared under the page lock.
     *
     * @param callable(): WikiPageRevision $save
     *
     * @throws WikiApiRefusal
     */
    private function underCollab(WikiApiPrincipal $principal, WikiPage $page, callable $save): WikiPageRevision
    {
        $revision = null;
        $run      = static function () use ($save, &$revision): void {
            $revision = $save();
        };
        try {
            if ($this->collab instanceof WikiCollabService) {
                $request = $this->requestStack?->getCurrentRequest() ?? new Request();
                if (!$this->collab->saveOutsideSession($request, $page, $run)) {
                    throw new WikiApiRefusal(409, 'WIKI_LIVE_SESSION', 'Someone is editing this page live; their changes are not saved yet');
                }
            } else {
                $this->deferral->run($run);
            }
        } catch (WikiRevisionConflictException $conflict) {
            throw new WikiApiRefusal(409, 'WIKI_REVISION_CONFLICT', 'The page changed since base_revision', ['current_revision' => $conflict->currentRevision, 'updated_by' => $this->people->present($principal, $conflict->updatedBy, $page), 'updated_at' => WikiApiSerializer::ms($conflict->updatedAt)]);
        } catch (WikiRevisionCollisionException $collision) {
            if (WikiStorageFailureSubscriber::isLockConflict($collision)) {
                // 1.48 (REQ-RUNTIME-003 rule 6): a deadlock or lock wait is a lock conflict, answered by the storage-failure
                // subscriber with CONFLICT_001 / CONFLICT_002, X-Conflict-Code and the shared policy's status.
                throw $collision;
            }

            throw new WikiApiRefusal(409, 'WIKI_SAVE_COLLISION', 'Another save got there first; nothing was written', [], ['Retry-After' => '1']);
        } catch (WikiPageArchivedException|WikiRevisionMismatchException) {
            // 1.40.2 (audit SH-L1): not every InvalidArgumentException; an ORM error is a server error, not "archived".
            throw new WikiApiRefusal(409, 'WIKI_PAGE_ARCHIVED', 'This page is archived');
        }

        return $revision ?? throw new WikiApiRefusal(500, 'SERVER_001', 'Server error');
    }

    /** @throws WikiApiRefusal */
    private function baseRevision(WikiApiInput $input): int
    {
        try {
            $base = $input->int('base_revision');
        } catch (WikiApiRefusal) {
            $base = null;
        }

        return $base ?? throw new WikiApiRefusal(422, 'INPUT_004', 'base_revision is required');
    }

    /** @throws WikiApiRefusal */
    /**
     * 1.38: the optional `icon` (the space icon's format and prefixes; null or '' for none), checked before any write.
     * Without the icon service (a host that removed it) the field is listed as not supported.
     *
     * @throws WikiApiRefusal when the value is not an allowed icon (`INPUT_002`)
     */
    /**
     * 1.38 (audit QY-L2): writes the icon after the committed content write. A failure of that unit (a lock wait or a
     * deadlock on the page row, the page archived meanwhile) is reported as a `not_applied` warning, not as an error.
     *
     * @return bool whether the stored icon changed
     */
    private function applyIcon(WikiPage $page, ?string $icon, WikiApiInput $input): bool
    {
        try {
            return $this->icons?->setIcon($page, $icon) ?? false;
        } catch (WikiInvalidIconException|WikiPageArchivedException|WikiPageNotFoundException|TransientStorageFailure) {
            $input->notApplied('icon');

            return false;
        } catch (Throwable $exception) {
            // 1.40.2 (audit SH-L1): an unexpected error (an ORM error included) is no longer silent: it is logged as an
            // error. The content write committed, so it stays answered and audited (QY-L2): the icon is `not_applied`.
            $this->logger?->error('Wiki API: the icon could not be written after the committed write.', ['bundle' => 'nowo_wiki', 'exception_class' => $exception::class]);
            $input->notApplied('icon');

            return false;
        }
    }

    private function icon(WikiApiInput $input): ?string
    {
        if (!$this->icons instanceof WikiPageIconService) {
            $input->ignore('icon');

            return null;
        }
        $icon = $input->string('icon', false, 64);
        if (!$this->icons->isAllowed($icon)) {
            throw WikiApiRefusal::invalid('icon');
        }

        return $icon === '' ? null : $icon;
    }

    private function title(WikiApiInput $input, bool $required): ?string
    {
        $title = $input->string('title', $required, 255);
        if ($title !== null && trim($title) === '') {
            throw WikiApiRefusal::invalid('title');
        }

        return $title === null ? null : trim($title);
    }

    /** @throws WikiApiRefusal */
    private function markdown(WikiApiInput $input, bool $required): ?string
    {
        $markdown = $input->string('content_markdown', $required);
        if ($markdown !== null && $this->renderer instanceof WikiMarkdownLimitsInterface && $this->renderer->exceedsLimits($markdown)) {
            throw new WikiApiRefusal(413, 'WIKI_TOO_LARGE', 'The body is over the Markdown limits');
        }

        return $markdown;
    }
}
