<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiTreeBulkActionEvent;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentExporter;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageMoveScope;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageServiceInterface;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Trash\WikiTrashSubTreeRefusedException;
use Nowo\WikiBundle\Trash\WikiTrashTakeRule;
use Nowo\WikiBundle\ValueObject\Uuid;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_shift;
use function array_values;
use function bin2hex;
use function count;
use function in_array;
use function is_dir;
use function is_file;
use function max;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;

/**
 * 2.12.0 (`tree.multi_select`): the bulk actions of the page tree (move, archive, delete to the trash, export) on a
 * selection of pages of one wiki, all or nothing.
 *
 * 1. {@see self::select()}: every id the browser sent is checked again here — an existing, active page of this wiki that
 *    the person may read with every ancestor ({@see WikiSpaceGuard::isPageReadable()}). One that is not refuses the
 *    whole action as `not_found` without naming it (a hidden page is never revealed).
 * 2. {@see self::check()}: the rights of the action on every page, with the rules of the same single action in the tree
 *    menu (the role gate and the per-page {@see WikiAction}). One page the person may not act on refuses the whole
 *    action as `forbidden` and names that page (a page they may read).
 * 3. {@see self::run()}: every write in one transaction of the wiki's runner ({@see WikiTransactionRunner}: the
 *    private entity manager, never the host's), inside one {@see WikiEventDeferral} scope: a refusal or a lock
 *    conflict half way rolls everything back and drops the events; after the commit one
 *    {@see WikiEvents::PAGE_BULK_ACTION} per page is dispatched (and the pages' own events: moved, archived, trashed).
 *
 * Stateless (FrankenPHP worker mode): every decision is made per call, nothing is kept between calls.
 */
final readonly class WikiTreeBulk
{
    /** Default most pages of one action (`tree.max_batch`). */
    public const MAX_BATCH = 100;

    /** Index that places a moved page after the new parent's children (the mover clamps it). */
    private const LAST = 1_000_000;

    /**
     * @param int $maxTreePages `pagination.max_tree_pages`: most parents the move dialog lists
     */
    public function __construct(
        private WikiPageRepositoryInterface $pages,
        private WikiSpaceGuard $guard,
        private WikiAccessCheckerInterface $accessChecker,
        private WikiTransactionRunner $runner,
        private WikiEventDeferral $deferral,
        private EventDispatcherInterface $dispatcher,
        private ?WikiPageServiceInterface $pageService = null,
        private ?WikiTrashService $trash = null,
        private ?WikiPageMover $mover = null,
        private ?WikiDocumentExporter $exporter = null,
        private ?WikiArchiveHelper $archives = null,
        private ?WikiSpaceAccessEvents $accessEvents = null,
        private WikiPageTreeBuilder $treeBuilder = new WikiPageTreeBuilder(),
        private int $maxTreePages = 500,
    ) {
    }

    /**
     * Whether the action is available at all here (its service is wired).
     */
    public function supports(WikiTreeBulkAction $action): bool
    {
        return match ($action) {
            WikiTreeBulkAction::Move    => $this->mover instanceof WikiPageMover,
            WikiTreeBulkAction::Archive => $this->pageService instanceof WikiPageServiceInterface,
            WikiTreeBulkAction::Delete  => $this->trash instanceof WikiTrashService,
            WikiTreeBulkAction::Export  => $this->exporter instanceof WikiDocumentExporter && $this->archives instanceof WikiArchiveHelper,
        };
    }

    /**
     * The pages of the ids, in the order given (duplicates once).
     *
     * @param list<string> $ids
     *
     * @throws WikiTreeBulkRefusedException `not_found` for a page that is missing, archived, of another wiki or not
     *                                      readable by the person
     *
     * @return list<WikiPage>
     */
    public function select(UserInterface $user, WikiSpace $space, array $ids): array
    {
        $selected  = [];
        $decisions = [];
        foreach ($ids as $id) {
            if (isset($selected[$id])) {
                continue;
            }
            $selected[$id] = $this->readablePage($user, $space, $id, $decisions);
        }

        return array_values($selected);
    }

    /**
     * The new parent of a move (null: the top level).
     *
     * @throws WikiTreeBulkRefusedException `not_found` as {@see self::select()}
     */
    public function parent(UserInterface $user, WikiSpace $space, ?string $id): ?WikiPage
    {
        $decisions = [];

        return $id === null ? null : $this->readablePage($user, $space, $id, $decisions);
    }

    /**
     * Checks the person's rights of the action on every page (and, for a move, on the new parent).
     *
     * @param list<WikiPage> $pages the selection
     *
     * @throws WikiTreeBulkRefusedException `forbidden` naming the first page the person may not act on (null: the wiki,
     *                                      or a move to the top level), `invalid_parent` for a move under a selected page
     *                                      or below one
     */
    public function check(UserInterface $user, WikiSpace $space, WikiTreeBulkAction $action, array $pages, ?WikiPage $parent = null): void
    {
        if ($action === WikiTreeBulkAction::Export) {
            if (!$this->accessChecker->canExport($user) || !$this->guard->isGranted($user, WikiAction::Export, $space)) {
                throw new WikiTreeBulkRefusedException('forbidden');
            }

            return;
        }
        if ($action === WikiTreeBulkAction::Move) {
            $this->checkParent($user, $space, $pages, $parent);
        }
        $role = $action === WikiTreeBulkAction::Move ? $this->accessChecker->canEdit($user) : $this->accessChecker->canArchive($user);
        foreach ($pages as $page) {
            $allowed = $role && match ($action) {
                WikiTreeBulkAction::Move    => $this->guard->isGranted($user, WikiAction::Edit, $space, $page) && $this->guard->isGranted($user, WikiAction::Edit, $space, $page->getParent()),
                WikiTreeBulkAction::Archive => $this->guard->isGranted($user, WikiAction::Archive, $space, $page),
                default                     => $this->guard->isGranted($user, WikiAction::Delete, $space, $page),
            };
            if (!$allowed) {
                throw new WikiTreeBulkRefusedException('forbidden', $page);
            }
        }
        if ($action === WikiTreeBulkAction::Delete) {
            $this->checkSubtrees($user, $space, $pages);
        }
    }

    /**
     * Audit ZLF-I-1: a delete takes the whole sub-tree of each page, so every active sub-page must pass
     * {@see self::deleteRule()} (the trash asks it again under the lock, archived pages included).
     *
     * @param list<WikiPage> $pages the selection
     *
     * @throws WikiTreeBulkRefusedException `forbidden_subtree` naming the selected page whose sub-tree holds a page the
     *                                      person may not see or delete (that page is never named)
     */
    private function checkSubtrees(UserInterface $user, WikiSpace $space, array $pages): void
    {
        $children = [];
        foreach ($this->pages->findActiveBySpace($space) as $candidate) {
            $parentId = $candidate->getParent()?->getId();
            if ($parentId !== null) {
                $children[$parentId][] = $candidate;
            }
        }
        $rule = $this->deleteRule($user, $space);
        foreach ($pages as $page) {
            // A parent cycle ends the walk (each page is visited once).
            $seen  = [$page->getId() => true];
            $queue = [$page];
            while ($queue !== []) {
                $node = array_shift($queue);
                foreach ($children[$node->getId()] ?? [] as $child) {
                    if (!isset($seen[$child->getId()])) {
                        $seen[$child->getId()] = true;
                        if (!$rule($child)) {
                            throw new WikiTreeBulkRefusedException('forbidden_subtree', $page);
                        }
                        $queue[] = $child;
                    }
                }
            }
        }
    }

    /**
     * The rights of a move of the selection without its new parent (the "Move to…" dialog asks them before the person
     * chose one): the edit role, Edit on every page and on its current parent.
     *
     * @param list<WikiPage> $pages the selection
     *
     * @throws WikiTreeBulkRefusedException `forbidden` naming the first page the person may not move
     */
    public function checkMovable(UserInterface $user, WikiSpace $space, array $pages): void
    {
        $role = $this->accessChecker->canEdit($user);
        foreach ($pages as $page) {
            if (!$role || !$this->guard->isGranted($user, WikiAction::Edit, $space, $page) || !$this->guard->isGranted($user, WikiAction::Edit, $space, $page->getParent())) {
                throw new WikiTreeBulkRefusedException('forbidden', $page);
            }
        }
    }

    /**
     * The pages an action takes as its own: a selected page below another selected page goes with it (move, delete,
     * export), so only the top-most ones are kept, in the order given. An archive keeps every page (it archives one
     * page, not its sub-tree).
     *
     * @param list<WikiPage> $pages
     *
     * @return list<WikiPage>
     */
    public static function topmost(WikiTreeBulkAction $action, array $pages): array
    {
        if ($action === WikiTreeBulkAction::Archive) {
            return $pages;
        }
        $ids = [];
        foreach ($pages as $page) {
            $ids[$page->getId()] = true;
        }
        $kept = [];
        foreach ($pages as $page) {
            if (!self::hasAncestorIn($page, $ids)) {
                $kept[] = $page;
            }
        }

        return $kept;
    }

    /**
     * Pages a delete of the selection takes that the person may read (the selected pages and their readable sub-pages;
     * hidden sub-pages go too, uncounted, as the single Delete).
     *
     * @param list<WikiPage> $pages the top-most selected pages
     */
    public function deleteCount(UserInterface $user, WikiSpace $space, array $pages): int
    {
        return count($this->readableSubtrees($user, $space, $pages));
    }

    /**
     * The parents a move of the selection may go under (the "Move to…" dialog): readable, active pages the person may
     * edit, outside the selection and below it, in tree order, at most `pagination.max_tree_pages`; `root` when they
     * may edit the wiki itself.
     *
     * @param list<WikiPage> $pages the selection
     *
     * @return array{parents: list<array{id: string, label: string, depth: int}>, root: bool}
     */
    public function parents(UserInterface $user, WikiSpace $space, array $pages): array
    {
        $selected = [];
        foreach ($pages as $page) {
            $selected[$page->getId()] = true;
        }
        $decisions = [];
        $visible   = [];
        foreach ($this->pages->findActiveBySpace($space) as $candidate) {
            if ($this->guard->isPageReadable($user, $space, $candidate, $decisions)) {
                $visible[] = $candidate;
            }
        }
        $max     = max(1, $this->maxTreePages);
        $parents = [];
        $walk    = function (array $nodes, int $depth) use (&$walk, &$parents, $user, $space, $selected, $max): void {
            foreach ($nodes as $node) {
                /** @var array{page: WikiPage, children: list<array{page: WikiPage, children: list<mixed>}>} $node */
                if (isset($selected[$node['page']->getId()]) || count($parents) >= $max) {
                    // A selected page's sub-tree: a move there would be a cycle.
                    continue;
                }
                if ($this->guard->isGranted($user, WikiAction::Edit, $space, $node['page'])) {
                    $parents[] = ['id' => $node['page']->getId(), 'label' => $node['page']->getTitle(), 'depth' => $depth];
                }
                $walk($node['children'], $depth + 1);
            }
        };
        $walk($this->treeBuilder->build($visible), 0);

        return ['parents' => $parents, 'root' => $this->guard->isGranted($user, WikiAction::Edit, $space)];
    }

    /**
     * Runs a move, an archive or a delete on the pages, all or nothing, and announces each page after the commit.
     *
     * @param list<WikiPage> $pages the selection, checked ({@see self::check()})
     * @param WikiPage|null $parent a move's new parent (null: the top level)
     *
     * @throws WikiTreeBulkRefusedException `conflict` when another request changed a page meanwhile, `too_deep` /
     *                                      `cycle` for a move the tree refuses; nothing written
     * @throws RetryableException|TransientStorageFailure a lock conflict (REQ-RUNTIME-003); nothing written
     *
     * @return list<WikiPage> the pages the action took (the top-most ones for a move or a delete)
     */
    public function run(UserInterface $user, WikiSpace $space, WikiTreeBulkAction $action, array $pages, ?WikiPage $parent = null): array
    {
        $targets   = self::topmost($action, $pages);
        $operation = Uuid::generate()->toString();
        $scope     = $action === WikiTreeBulkAction::Move ? $this->visibleIds($user, $space) : [];
        $now       = new DateTimeImmutable();
        try {
            $this->deferral->run(fn (): mixed => $this->runner->run(fn (): bool => $this->writeAll($user, $space, $action, $targets, $parent, $operation, $scope, $now)));
        } catch (WikiPageMoveException $exception) {
            throw new WikiTreeBulkRefusedException(in_array($exception->reason, ['too_deep', 'cycle'], true) ? $exception->reason : 'conflict');
        } catch (WikiPageArchivedException|WikiPageNotFoundException) {
            throw new WikiTreeBulkRefusedException('conflict');
        } catch (WikiTrashSubTreeRefusedException $exception) {
            // A sub-page changed between the check and the space lock (moved in, hidden): the same refusal as the check.
            throw new WikiTreeBulkRefusedException('forbidden_subtree', $exception->root);
        }

        return $targets;
    }

    /**
     * The writes of {@see self::run()} inside its transaction; each page's event is held until the commit.
     *
     * @param list<WikiPage> $targets
     * @param array<string, true> $scope
     */
    private function writeAll(UserInterface $user, WikiSpace $space, WikiTreeBulkAction $action, array $targets, ?WikiPage $parent, string $operation, array $scope, DateTimeImmutable $now): bool
    {
        // Audit ZLF-L-1: a move or a delete takes the space lock and reads the tree once for the whole selection.
        match ($action) {
            // @igor-ignore - The mover is stateless: moveMany() writes the tree rows under the space lock, nothing is kept.
            WikiTreeBulkAction::Move => $this->mover?->moveMany($targets, $parent, self::LAST, $user, $this->moveScopes($targets, $scope)),
            // @igor-ignore - The trash is stateless: deleteMany() writes the deletions under the space lock, nothing is kept.
            WikiTreeBulkAction::Delete => $this->trash?->deleteMany($targets, $user, $this->deleteRule($user, $space)),
            default                    => $this->archiveAll($user, $targets),
        };
        $total = count($targets);
        foreach ($targets as $at => $page) {
            $this->deferral->dispatch($this->dispatcher, new WikiTreeBulkActionEvent($operation, $action, $space->getId(), $page->getId(), $page->getTitle(), $at + 1, $total, $user, $now, $action === WikiTreeBulkAction::Move ? $parent?->getId() : null), WikiEvents::PAGE_BULK_ACTION);
        }

        return true;
    }

    /**
     * Archives every page, each under its row lock. Audit ZLF-L-2: a page another request archived (or put in the
     * trash) between the check and the lock would be a silent no-op counted as done: it refuses the whole action as
     * `conflict` instead (rolled back, no event).
     *
     * @param list<WikiPage> $targets
     *
     * @throws WikiTreeBulkRefusedException `conflict`
     */
    private function archiveAll(UserInterface $user, array $targets): void
    {
        foreach ($targets as $page) {
            $current = $this->runner->attach($page);
            if (!$this->runner->lockEntity($current) || $current->isArchived()) {
                throw new WikiTreeBulkRefusedException('conflict');
            }
            // @igor-ignore - The page service is stateless: archive() writes the page row under its lock.
            $this->pageService?->archive($current, $user);
        }
    }

    /**
     * The scope of each move: what the person sees and the parent they were allowed to take the page out of.
     *
     * @param list<WikiPage> $targets
     * @param array<string, true> $scope
     *
     * @return array<string, WikiPageMoveScope>
     */
    private function moveScopes(array $targets, array $scope): array
    {
        $scopes = [];
        foreach ($targets as $page) {
            $scopes[$page->getId()] = new WikiPageMoveScope($scope, $page->getParent()?->getId());
        }

        return $scopes;
    }

    /**
     * Audit ZLF-I-1: the deletion rule of the person ({@see WikiTrashTakeRule}).
     *
     * @return Closure(WikiPage): bool
     */
    private function deleteRule(UserInterface $user, WikiSpace $space): Closure
    {
        return WikiTrashTakeRule::of($this->guard, $user, $space);
    }

    /**
     * Writes the export of the selection (the selected pages and their sub-pages the person may read) as a ZIP archive
     * and announces each exported page. The caller sends the file and deletes it.
     *
     * @param list<WikiPage> $pages the selection, checked
     *
     * @return array{path: string, pages: int} the archive and the number of exported pages
     */
    public function export(UserInterface $user, WikiSpace $space, array $pages, WikiInterchangeFormat $format): array
    {
        if (!$this->exporter instanceof WikiDocumentExporter || !$this->archives instanceof WikiArchiveHelper) {
            throw new WikiTreeBulkRefusedException('not_found');
        }
        $taken = $this->readableSubtrees($user, $space, self::topmost(WikiTreeBulkAction::Export, $pages));
        $dir   = sys_get_temp_dir() . '/wiki-bulk-export-' . bin2hex(random_bytes(8));
        $zip   = $dir . '.zip';
        // @codeCoverageIgnoreStart
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new WikiTreeBulkRefusedException('not_found');
        }
        // @codeCoverageIgnoreEnd
        // 2.17.0: as the archive below, when a fatal error skips the finally.
        // @igor-ignore - WikiArchiveHelper implements ResetInterface: its pending removals are cleared at every reset.
        $this->archives->removeAtShutdown($dir);
        try {
            $report = $this->exporter->export($space, $dir, $format, static fn (array $candidates): array => array_values(array_filter($candidates, static fn (WikiPage $candidate): bool => isset($taken[$candidate->getId()]))));
            $this->archives->createZipFromDirectory($dir, $zip);
            // Audit ZLF-I-6: the controller deletes the file after sending it; a download the client aborted (or a fatal
            // error) skips that, so the helper also removes it when the process ends and, in worker mode, at its reset
            // between requests.
            // @igor-ignore - WikiArchiveHelper implements ResetInterface: its pending removals are cleared at every reset.
            $this->archives->removeAtShutdown($zip);
        } catch (Throwable $exception) {
            // @codeCoverageIgnoreStart
            if (is_file($zip)) {
                unlink($zip);
            }
            // @codeCoverageIgnoreEnd

            throw $exception;
        } finally {
            $this->archives->removeDirectory($dir);
        }

        $operation = Uuid::generate()->toString();
        $now       = new DateTimeImmutable();
        $at        = 0;
        foreach ($taken as $page) {
            $this->dispatcher->dispatch(new WikiTreeBulkActionEvent($operation, WikiTreeBulkAction::Export, $space->getId(), $page->getId(), $page->getTitle(), ++$at, count($taken), $user, $now), WikiEvents::PAGE_BULK_ACTION);
        }
        // As the wiki export: who holds a copy of the wiki (2.7).
        $this->accessEvents?->recordExport($space, $user, $format->value, $report->pagesExported);

        return ['path' => $zip, 'pages' => $report->pagesExported];
    }

    /**
     * @param list<WikiPage> $pages the selection
     */
    private function checkParent(UserInterface $user, WikiSpace $space, array $pages, ?WikiPage $parent): void
    {
        $ids = [];
        foreach ($pages as $page) {
            $ids[$page->getId()] = true;
        }
        if ($parent instanceof WikiPage && (isset($ids[$parent->getId()]) || self::hasAncestorIn($parent, $ids))) {
            throw new WikiTreeBulkRefusedException('invalid_parent', $parent);
        }
        if (!$this->accessChecker->canEdit($user) || !$this->guard->isGranted($user, WikiAction::Edit, $space, $parent)) {
            throw new WikiTreeBulkRefusedException('forbidden_parent', $parent);
        }
    }

    /**
     * @param array<string, bool> $decisions
     *
     * @throws WikiTreeBulkRefusedException `not_found`
     */
    private function readablePage(UserInterface $user, WikiSpace $space, string $id, array &$decisions): WikiPage
    {
        $page = $this->pages->findById($id);
        if (!$page instanceof WikiPage || $page->getId() !== $id || $page->isArchived() || $page->getSpace()->getId() !== $space->getId()
            || !$this->guard->isPageReadable($user, $space, $page, $decisions)) {
            throw new WikiTreeBulkRefusedException('not_found');
        }

        return $page;
    }

    /**
     * Ids of the active pages of the wiki the person may read with every ancestor (a move's scope).
     *
     * @return array<string, true>
     */
    private function visibleIds(UserInterface $user, WikiSpace $space): array
    {
        $ids       = [];
        $decisions = [];
        foreach ($this->pages->findActiveBySpace($space) as $page) {
            if ($this->guard->isPageReadable($user, $space, $page, $decisions)) {
                $ids[$page->getId()] = true;
            }
        }

        return $ids;
    }

    /**
     * The active pages of the sub-trees of the pages (the pages included) the person may read, by id (a hidden page
     * hides its sub-tree; a parent cycle reads as hidden).
     *
     * @param list<WikiPage> $pages
     *
     * @return array<string, WikiPage>
     */
    private function readableSubtrees(UserInterface $user, WikiSpace $space, array $pages): array
    {
        $children = [];
        foreach ($this->pages->findActiveBySpace($space) as $candidate) {
            $parentId = $candidate->getParent()?->getId();
            if ($parentId !== null) {
                $children[$parentId][] = $candidate;
            }
        }
        $decisions = [];
        $taken     = [];
        $queue     = $pages;
        while ($queue !== []) {
            $node = array_shift($queue);
            if (isset($taken[$node->getId()]) || !$this->guard->isPageReadable($user, $space, $node, $decisions)) {
                continue;
            }
            $taken[$node->getId()] = $node;
            foreach ($children[$node->getId()] ?? [] as $child) {
                $queue[] = $child;
            }
        }

        return $taken;
    }

    /**
     * Whether a page above this one is in the set (a parent cycle ends the walk).
     *
     * @param array<string, true> $ids
     */
    private static function hasAncestorIn(WikiPage $page, array $ids): bool
    {
        $seen = [$page->getId() => true];
        for ($node = $page->getParent(); $node instanceof WikiPage && !isset($seen[$node->getId()]); $node = $node->getParent()) {
            if (isset($ids[$node->getId()])) {
                return true;
            }
            $seen[$node->getId()] = true;
        }

        return false;
    }
}
