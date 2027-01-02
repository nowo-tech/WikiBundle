<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use InvalidArgumentException;
use Nowo\BreadcrumbKitBundle\Service\BreadcrumbCurrentLabelInterface;
use Nowo\MilkdownEditorBundle\Diff\MarkdownDiff;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\WikiBundle\Backlink\WikiBacklinks;
use Nowo\WikiBundle\Collaboration\WikiCollabService;
use Nowo\WikiBundle\Comment\WikiCommentsPanel;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use Nowo\WikiBundle\Dto\WikiPageFormData;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Event\WikiEditorOptionsEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Form\WikiAiAskType;
use Nowo\WikiBundle\Form\WikiFavouriteType;
use Nowo\WikiBundle\Form\WikiIconPickerType;
use Nowo\WikiBundle\Form\WikiImportType;
use Nowo\WikiBundle\Form\WikiPageFormType;
use Nowo\WikiBundle\Form\WikiPageMoveType;
use Nowo\WikiBundle\Form\WikiPostActionType;
use Nowo\WikiBundle\Form\WikiSearchType;
use Nowo\WikiBundle\Form\WikiSpaceIconType;
use Nowo\WikiBundle\History\WikiHistoryTimeline;
use Nowo\WikiBundle\History\WikiRenderedRevisionDiff;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentExporter;
use Nowo\WikiBundle\Interchange\WikiDocumentImporter;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Link\WikiPageLinkService;
use Nowo\WikiBundle\LinkPicker\WikiLinkPickerEditorOptions;
use Nowo\WikiBundle\Markdown\WikiRevisionBodyRenderer;
use Nowo\WikiBundle\PageFile\WikiPageFileExtractor;
use Nowo\WikiBundle\Panel\WikiTreeRail;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiAiAssistantInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Port\Internal\WikiTreeStateStoreInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Preview\WikiPersonCards;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\QuickAccess\WikiReadablePageLink;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\QuickAccess\WikiViewerScope;
use Nowo\WikiBundle\Repository\WikiPageChildrenFinderInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRevisionRepositoryInterface;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Routing\WikiTenantPaths;
use Nowo\WikiBundle\Search\WikiSearchScopeListener;
use Nowo\WikiBundle\Security\LegacyWikiSpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\AccessibleWikiSpaceLocator;
use Nowo\WikiBundle\Service\WikiInvalidIconException;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageMoveException;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\Service\WikiPageMoveScope;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Service\WikiRevisionCollisionException;
use Nowo\WikiBundle\Service\WikiRevisionDiffService;
use Nowo\WikiBundle\Service\WikiSearchService;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Service\WikiUnknownFormatException;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Space\WikiSpaceImportEventsInterface;
use Nowo\WikiBundle\Template\WikiPreparedPage;
use Nowo\WikiBundle\Template\WikiTemplateNotFoundException;
use Nowo\WikiBundle\Template\WikiTemplates;
use Nowo\WikiBundle\Trash\WikiPageInTrashException;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Tree\WikiLazyTree;
use Nowo\WikiBundle\Tree\WikiLazyTreeUi;
use Nowo\WikiBundle\Tree\WikiTreeBulk;
use Nowo\WikiBundle\Tree\WikiTreeLazyLoader;
use Nowo\WikiBundle\Ui\WikiBreadcrumbParentLabel;
use Nowo\WikiBundle\Ui\WikiNewPageMenu;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPageNav;
use Nowo\WikiBundle\Ui\WikiPages;
use Nowo\WikiBundle\Ui\WikiTreeMenu;
use Nowo\WikiBundle\Util\WikiTitleDedupe;
use Nowo\WikiBundle\ValueObject\WikiInvalidPlacementException;
use Nowo\WikiBundle\ValueObject\WikiPagePlacement;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function ctype_digit;
use function implode;
use function in_array;
use function is_string;
use function max;
use function min;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const PHP_INT_MAX;

/**
 * Authenticated wiki management (spaces, pages, revisions, search).
 *
 * Soft-gated via {@see WikiAccessCheckerInterface}; set security.allow_unauthenticated
 * for trusted demos only (never in production).
 *
 * @phpstan-import-type Panel from WikiCommentsPanel
 */
final class WikiManageController extends AbstractController
{
    use WikiCsrfTrait;
    use WikiTreeMoveTrait;
    /** The `id` of the page form when it answers a save conflict: the replace button sits outside it. */
    private const CONFLICT_FORM_ID = 'wiki-page-form-conflict';

    /** Catalogue keys of the {@see WikiPageService} errors a page form can hit (1.12). */
    private const PAGE_ERROR_KEYS = [
        'Slug cannot be empty.'                   => 'wiki.page.error.invalid_slug',
        'Invalid page slug.'                      => 'wiki.page.error.invalid_slug',
        'Page slug already exists in this space.' => 'wiki.page.error.slug_exists',
    ];

    /** Defaults of the nowo_wiki.pagination config node (REQ-PERF-001). */
    /** 1.30 (audit MG-2-L5): most queries the sub-pages of one page view may cost. */
    public const CHILDREN_MAX_BATCHES = 3;

    public const DEFAULT_PAGINATION = [
        'spaces_per_page'    => 24,
        'revisions_per_page' => 25,
        'max_tree_pages'     => 500,
    ];

    /**
     * Wires the wiki services and the processed nowo_wiki configuration.
     *
     * @param array<string, array{path: string, name: string}> $routes route name/path per action
     * @param array<string, string> $templates Twig template per page
     * @param array{type?: string, tiptap_config: string, markdown_form_type?: string|null, milkdown?: array{copy_markdown?: bool}} $editor editor options
     * @param array{enabled: bool, max_upload_bytes: int} $importExport import/export options
     * @param array{spaces_per_page: int, revisions_per_page: int, max_tree_pages: int} $pagination list size limits
     * @param WikiSpaceGuard|null $spaceGuard space- and page-aware access (1.9; null = the 1.x behaviour)
     * @param WikiPageLinkService|null $linkService host-object links for "Used in" (1.9)
     * @param EventDispatcherInterface|null $eventDispatcher dispatches {@see WikiEvents::EDITOR_OPTIONS} (1.9)
     * @param array{enabled: bool} $attachments attachment options (1.9)
     * @param WikiPageFactory|null $pageFactory UiKit view models of the pages (1.10; null = built from the router)
     * @param TranslatorInterface|null $translator translates flash messages in the NowoWikiBundle domain when they are added (1.10)
     * @param WikiMarkdownConverter|null $markdownConverter turns an HTML revision into the Markdown of the editor (1.11)
     * @param WikiTenantPaths|null $tenantPaths tenant paths (1.12: with {@code tenant_only} the search keeps its space)
     * @param WikiRevisionBodyRenderer|null $bodyRenderer renders the page body for the viewer (1.13; null = stored HTML)
     * @param WikiCollabService|null $collab co-editing of the page form (1.13; null = collaboration disabled)
     * @param WikiPageMover|null $mover page moves of the tree (1.14; null = tree disabled)
     * @param WikiTreeStateStoreInterface|null $treeState fold state of the tree (1.14; null = tree disabled)
     * @param WikiTrashService|null $trash the trash (1.14; null = trash disabled)
     * @param WikiHistoryTimeline|null $timeline the history timeline (1.15; null = the 1.14 revision list)
     * @param WikiCommentsPanel|null $commentsPanel the comments panel (1.16; null = comments disabled)
     * @param WikiPageFileExtractor|null $pageFiles the files of the page view (1.20, `page_files.enabled`; null = off)
     * @param WikiQuotaGate|null $quota asks the host before a new page, an unarchive or an import (1.21, `nowo_wiki.quota.check`)
     * @param string $searchScope `search.scope` (1.21): `space` leaves the "all spaces" choice out of the index search form
     * @param WikiTreeRail|null $treeRail the page tree rail (1.29, `web_ui.tree_rail`; null = off)
     * @param object|null $breadcrumbCurrentLabel 1.30: BreadcrumbKit's BreadcrumbCurrentLabelInterface (>= 2.17) when installed, else null (optional integration)
     * @param array{title?: string, tabs?: string, path?: string, children?: string, breadcrumb_current_label?: bool, page_meta?: string, new_page_dialog?: bool, page_nav?: string} $layout 1.29 `web_ui` layout options (`title: dedupe` drops a body `<h1>` repeating the title; 1.30 `title: body` drops the header title instead; 1.31 `title: card` prints it in the card, `page_meta: card`)
     * @param WikiPageIconService|null $pageIcons 1.38: writes the page icon (null: the icon field is never shown)
     * @param bool $pageIconField 1.38 `page_icon.form_field`: the page form's optional icon field
     * @param array{page?: array{picker: string, emoji: bool, prefixes: list<string>, icon_prefixes: list<string>}, space?: array{picker: string, emoji: bool, prefixes: list<string>, icon_prefixes: list<string>}} $iconPicker 1.39: the icon fields (`*_icon.picker`, `*_icon.emoji`)
     * @param bool $treeContextMenu 1.39 `tree.context_menu`: the page tree's context menu
     * @param WikiQuickAccess|null $quickAccess 1.45: favourites and recents (`favourites.enabled` / `recents.enabled`; null = off)
     * @param WikiBacklinks|null $backlinks 1.45: the "Linked from" list (`backlinks.enabled`; null = off)
     * @param WikiReadableSpaces|null $readableSpaces 1.45: the per-view scope of those lists (null = all three off)
     * @param WikiRenderedRevisionDiff|null $renderedDiff 1.45: the rendered Compare (`history.rendered_diff`; null = the line diff)
     * @param int $treeMaxBatch 2.12.0 `tree.max_batch`: most pages of one bulk action of the tree (`tree.multi_select`)
     * @param WikiPersonCards|null $personCards 2.12.0 (preview.enabled): whether mentions get a person preview
     * @param WikiSpaceImportEventsInterface|null $importEvents 2.17.0: who the import is reported to (null = $accessEvents)
     */
    public function __construct(
        private readonly WikiAccessCheckerInterface $accessChecker,
        private readonly WikiSpaceAccessResolverInterface $spaceAccessResolver,
        private readonly WikiPageRepositoryInterface $pageRepository,
        private readonly WikiPageRevisionRepositoryInterface $revisionRepository,
        private readonly WikiPageService $pageService,
        private readonly WikiPageTreeBuilder $pageTreeBuilder,
        private readonly WikiRevisionDiffService $revisionDiffService,
        private readonly WikiSearchService $searchService,
        private readonly WikiAiAssistantInterface $aiAssistant,
        private readonly WikiDocumentImporter $documentImporter,
        private readonly WikiDocumentExporter $documentExporter,
        private readonly WikiArchiveHelper $archiveHelper,
        private readonly array $routes,
        private readonly array $templates,
        private readonly ?string $dashboardRoute,
        private readonly array $editor,
        private readonly array $importExport,
        private readonly bool $allowUnauthenticated = false,
        private readonly ?WikiTokenGuard $tokenGuard = null,
        private readonly array $pagination = self::DEFAULT_PAGINATION,
        ?WikiSpaceGuard $spaceGuard = null,
        private readonly ?WikiPageLinkService $linkService = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly array $attachments = ['enabled' => false],
        private readonly ?WikiPageFactory $pageFactory = null,
        private readonly ?TranslatorInterface $translator = null,
        ?WikiMarkdownConverter $markdownConverter = null,
        private readonly ?WikiTenantPaths $tenantPaths = null,
        private readonly ?WikiRevisionBodyRenderer $bodyRenderer = null,
        private readonly ?WikiCollabService $collab = null,
        private readonly ?WikiPageMover $mover = null,
        private readonly ?WikiTreeStateStoreInterface $treeState = null,
        private readonly ?WikiTrashService $trash = null,
        private readonly ?WikiHistoryTimeline $timeline = null,
        private readonly ?WikiCommentsPanel $commentsPanel = null,
        private readonly ?WikiPageFileExtractor $pageFiles = null,
        private readonly ?WikiQuotaGate $quota = null,
        private readonly string $searchScope = 'all',
        private readonly ?WikiTreeRail $treeRail = null,
        private readonly array $layout = [],
        private readonly ?object $breadcrumbCurrentLabel = null,
        private readonly ?WikiPageIconService $pageIcons = null,
        private readonly bool $pageIconField = false,
        private readonly array $iconPicker = [],
        private readonly bool $treeContextMenu = false,
        private readonly ?WikiLinkPickerEditorOptions $linkPickerOptions = null,
        private readonly ?WikiQuickAccess $quickAccess = null,
        private readonly ?WikiBacklinks $backlinks = null,
        private readonly ?WikiRenderedRevisionDiff $renderedDiff = null,
        private readonly ?WikiReadableSpaces $readableSpaces = null,
        private readonly ?RemoteDialogResponder $remoteDialogs = null,
        private readonly ?WikiSpaceAccessEvents $accessEvents = null,
        private readonly int $treeMaxBatch = WikiTreeBulk::MAX_BATCH,
        private readonly ?WikiPersonCards $personCards = null,
        // 2.14.0 (WK-IMPORT-HOST): `web_ui.import_export_dialog.actions_order`, primary_first (Import, Cancel) or cancel_first.
        private readonly string $importExportActionsOrder = 'primary_first',
        // 2.17.0: who the import is reported to; $accessEvents when null (a controller built by hand).
        private readonly ?WikiSpaceImportEventsInterface $importEvents = null,
        // 2.19 (tree.lazy): the open part of the tree and its UiKit 2.89 keys (null: the whole capped tree, as 2.18).
        private readonly ?WikiTreeLazyLoader $lazyTree = null,
        private readonly ?WikiLazyTreeUi $lazyTreeUi = null,
        // 2.19 (templates.enabled): the "Template" choice of New page and "Save as template" (null: off).
        private readonly ?WikiTemplates $pageTemplates = null,
    ) {
        $this->spaceGuard = $spaceGuard ?? new WikiSpaceGuard(
            new AccessibleWikiSpaceLocator($this->spaceAccessResolver),
            new LegacyWikiSpaceAccessChecker($this->accessChecker, $this->spaceAccessResolver),
        );
        $this->markdownConverter = $markdownConverter ?? new WikiMarkdownConverter();
    }

    private readonly WikiSpaceGuard $spaceGuard;

    private readonly WikiMarkdownConverter $markdownConverter;

    /**
     * Lists the spaces the user can access, paginated by {@code pagination.spaces_per_page} ({@code ?page=N}).
     *
     * @param Request|null $request current request (reads the {@code page} query parameter)
     *
     * @return Response rendered index page
     */
    #[Route(path: '/tools/wiki', name: 'nowo_wiki_index', options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'index'], methods: ['GET'])]
    public function index(?Request $request = null): Response
    {
        $this->denyUnlessFeature('list');
        $user      = $this->requireUser();
        $spaces    = $this->readableSpaces($user);
        $perPage   = max(1, $this->pagination['spaces_per_page']);
        $total     = count($spaces);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $current   = min($pageCount, max(1, $request?->query->getInt('page', 1) ?? 1));
        $canAskAi  = $this->accessChecker->canAskAi($user) && $this->aiAssistant->isAvailable() && isset($this->routes['ai_ask']);
        $pages     = $this->pages();

        return $this->renderPage('index', [
            'page' => $pages->index(
                array_slice($spaces, ($current - 1) * $perPage, $perPage),
                // 1.12: no pagination region (empty card / "1 of 1") when everything fits on one page.
                $total > $perPage ? Pagination::fromTotal($total, $current, $perPage, [$perPage], $perPage, $this->routes['index']['name']) : null,
                $this->createSearchForm($spaces, [], ['space' => 'wiki-index-search-space', 'q' => 'wiki-index-search-q'], true, $this->searchScope !== 'space'),
                $canAskAi,
            ),
            // 1.53 (lazy dialogs): no AI form in the page; the dialog loads the ai_ask page's fragment when opened.
            'ai_form'         => null,
            'ai_dialog'       => $canAskAi,
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'can_create'      => $this->accessChecker->canCreate($user),
            'can_ask_ai'      => $canAskAi,
        ]);
    }

    /**
     * Shows a space with its page tree (capped at {@code pagination.max_tree_pages}).
     *
     * @param string $spaceSlug space slug from the route
     *
     * @return Response rendered space page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}', name: 'nowo_wiki_space', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space'], methods: ['GET'])]
    public function space(string $spaceSlug, ?Request $request = null): Response
    {
        $this->denyUnlessFeature('list');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        // 1.53 (lazy dialogs): the "Change icon" / "Move to…" dialogs of the tree menu load their form from here.
        $treeDialog = $request?->query->getString('dialog') ?? '';
        if ($treeDialog !== '' && $request instanceof Request && $this->dialogs()->isDialog($request)) {
            return $this->treeMenuDialog($user, $space, $treeDialog);
        }
        [$tree, $treeTruncated, $lazy] = $this->buildTree($user, $space, null, true);
        $permissions                   = $this->spaceGuard->grants($user, $space);
        $archived                      = $permissions['archive'] && isset($this->routes['page_unarchive'])
            ? $this->visiblePages($user, $space, $this->pageRepository->findArchivedBySpace($space))
            : [];
        $can = [
            'create' => $this->accessChecker->canCreate($user) && $permissions['create'],
            'import' => $this->importExport['enabled'] && $this->accessChecker->canImport($user) && $permissions['import'],
            'export' => $this->importExport['enabled'] && $this->accessChecker->canExport($user) && $permissions['export'],
        ];
        if ($this->trash instanceof WikiTrashService) {
            // 1.14: trashed pages are in the trash, not in the archived list (their Unarchive would split a deletion).
            $trashed      = $this->trash->trashedIds($space);
            $archived     = array_values(array_filter($archived, static fn (WikiPage $item): bool => !isset($trashed[$item->getId()])));
            $can['trash'] = $this->accessChecker->canArchive($user) && $this->spaceGuard->isGranted($user, WikiAction::Delete, $space);
        }
        $pages     = $this->pages();
        $treeNodes = $pages->tree($space, $tree);
        $treeUi    = $this->treeUi($user, $space, $treeNodes, $lazy);
        $vars      = $treeUi === null ? [] : ['tree_ui' => $treeUi];
        // 1.35 (web_ui.new_page_dialog): New page opens the dialog; the tree gets its menu.
        $dialog = $can['create'] ? $this->newPageDialog($user, $space) : null;
        if ($dialog !== null) {
            $vars['new_page_dialog'] = $dialog;
            if ($treeUi !== null) {
                $vars['tree_ui'] = $this->withNewPageMenu($user, $space, $treeUi, $tree);
            }
        }
        // 1.39 (tree.context_menu): the tree menu replaces the 1.35 new-page menu.
        if ($treeUi !== null && $this->treeContextMenu) {
            $vars = $this->withTreeMenu($user, $space, $treeUi, $tree, $dialog !== null) + $vars;
        }
        // 1.29 (web_ui.tree_rail): the tree card folds to a rail.
        if ($this->treeRail instanceof WikiTreeRail) {
            $vars['tree_rail'] = $this->treeRail->rail($this->currentRequest(), $user, $space);
        }
        // 1.45: the viewer's favourites and recently viewed pages above the tree.
        $quick = $this->quickAccessVars($this->viewerScope($user, $space), null);
        if ($quick !== null) {
            $vars['quick_access'] = $quick;
        }

        // 1.35: the new-page dialog carries the user's form token: never kept by any cache (1.45: nor the viewer's lists).
        // 1.53.1: both answers of the two-mode URL vary on the dialog header (WK-L1).
        return $this->dialogs()->fragment($this->renderPage('space', $vars + [
            'page'             => $pages->space($space, $can),
            'space_icon'       => $space->getIcon(),
            'tree'             => $treeNodes,
            'tree_truncated'   => $treeTruncated,
            'max_tree_pages'   => $this->pagination['max_tree_pages'],
            'tree_search_href' => $this->treeSearchHref($space),
            'archived'         => $pages->archived($space, $archived, $this->postActionForms($archived, fn (WikiPage $item): array => [
                $item->getId(),
                $this->generateUrl($this->routes['page_unarchive']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $item->getSlug()]),
                'wiki_unarchive_' . $item->getId(),
            ])),
            'search_form' => $this->createSearchForm(null, ['space' => $space->getSlug()], ['q' => 'wiki-space-search'], false),
            // 1.53 (lazy dialogs): with web_ui.import_export: dialog the dialog loads its form from space_import (GET).
            'import_form'       => $can['import'] && !$this->importExportDialog() ? $this->createImportForm($space)->createView() : null,
            'import_export_src' => $this->importExportDialog() && ($can['import'] || $can['export']) ? $this->generateUrl($this->routes['space_import']['name'], ['spaceSlug' => $space->getSlug()]) : null,
            'export_links'      => $pages->exportLinks($space, $can),
            'routes'            => $this->routes,
            'dashboard_route'   => $this->dashboardRoute,
            'can_create'        => $can['create'],
            'can_import'        => $can['import'],
            'can_export'        => $can['export'],
            'permissions'       => $permissions,
        ], null, isset($vars['new_page_dialog']) || isset($vars['quick_access']) ? ['Cache-Control' => 'private, no-store'] : []));
    }

    /**
     * Shows the current revision of a page next to the (capped) space tree.
     *
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     *
     * @return Response rendered page view
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}', name: 'nowo_wiki_page_view', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_view'], methods: ['GET'])]
    public function viewPage(string $spaceSlug, string $pageSlug): Response
    {
        $this->denyUnlessFeature('list');
        $user        = $this->requireUser();
        $space       = $this->requireAccessibleSpace($user, $spaceSlug);
        $page        = $this->requirePage($user, $space, $pageSlug);
        $permissions = $this->spaceGuard->grants($user, $space, $page);
        $can         = [
            'edit'    => $this->accessChecker->canEdit($user) && $permissions['edit'],
            'history' => $this->accessChecker->canViewHistory($user) && $permissions['history'],
            'archive' => $this->accessChecker->canArchive($user) && $permissions['archive'] && isset($this->routes['page_archive']),
        ];
        $archiveForm = $can['archive'] ? $this->postActionForms([$page], fn (WikiPage $item): array => [
            0,
            $this->generateUrl($this->routes['page_archive']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $item->getSlug()]),
            'wiki_archive_' . $item->getId(),
        ])[0] : null;
        // 1.15: Save version for editors (history.timeline).
        if ($this->timeline instanceof WikiHistoryTimeline) {
            $can['version'] = $can['edit'] && isset($this->routes['page_version_save']) && $page->getCurrentRevision() instanceof WikiPageRevision;
        }
        // 1.14: Delete (to the trash) for users with WikiAction::Delete on the page.
        $deleteForm = $this->trash instanceof WikiTrashService && isset($this->routes['page_delete']) && $this->accessChecker->canArchive($user)
            && $this->spaceGuard->isGranted($user, WikiAction::Delete, $space, $page)
            ? $this->postActionForms([$page], fn (WikiPage $item): array => [
                0,
                $this->generateUrl($this->routes['page_delete']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $item->getSlug()]),
                WikiTrashController::deleteTokenId($item),
            ])[0]
            : null;
        // 1.45 (recents.enabled): the visit, before the lists are read (best effort, see WikiQuickAccess::recordVisit()),
        // never for a HEAD request or a browser prefetch (the person did not open the page).
        if (!$this->isPrefetch($this->currentRequest())) {
            $this->quickAccess?->recordVisit($user, $page);
        }
        // 1.45 (audit VC-9): one scope (the current tenant's readable spaces) for every per-viewer list of this view.
        $scope = $this->viewerScope($user, $space);
        // 1.45 (favourites.enabled): Add to / Remove from favourites in the page actions.
        $favourite = $this->favouriteAction($user, $space, $page);
        // 2.19 (templates.enabled): Save as template for the space's template managers.
        $saveAsTemplate = $this->pageTemplates instanceof WikiTemplates && isset($this->routes['page_save_as_template']) && $this->pageTemplates->canManage($user, $space)
            ? $this->postActionForms([$page], fn (WikiPage $item): array => [0, $this->generateUrl($this->routes['page_save_as_template']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $item->getSlug()]), WikiTemplateController::csrfTokenId($space)])[0]
            : null;
        $pages = $this->pages();
        // 1.15: the raw Markdown for the "Copy as Markdown" button, to editors only (it holds page ids and directive
        // attributes the per-viewer render hides; Milkdown audit DN-I2).
        $revision = $page->getCurrentRevision();
        $source   = ($this->editor['milkdown']['copy_markdown'] ?? false) === true && $can['edit'] && $revision instanceof WikiPageRevision
            ? $revision->getContentMarkdown()
            : null;
        // The sidebar tree, its rail and the in-wiki path (shared with the edit form's read layout, 1.33).
        // 1.35 (web_ui.new_page_dialog): "New page" in the page actions opens the dialog; the tree gets its menu.
        $dialog = $this->newPageDialog($user, $space);
        $vars   = $this->readLayoutVars($user, $space, $page, $dialog !== null, true, $scope);
        if ($dialog !== null) {
            $vars['new_page_dialog'] = $dialog;
            $can['new_page_dialog']  = true;
        }
        if (isset($vars['tree_ui'])) {
            // 1.14: the Move action (the form is the single-pointer alternative to dragging).
            $can['move'] = $can['edit'] && isset($this->routes['page_move']) && $this->canMoveIn($user, $space)
                && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space, $page->getParent());
        }

        if ($source !== null && $source !== '') {
            $vars['copy_markdown'] = $source;
        }
        // 1.29 (web_ui.page_header.title: dedupe): a first body <h1> repeating the title is not shown twice.
        $dedupe  = ($this->layout['title'] ?? 'both') === 'dedupe';
        $links   = [];
        $content = $this->revisionBody($revision, $links);
        // 2.12.0 (preview.enabled): the hover preview of page links and mentions in the body.
        if (isset($this->routes['page_preview'], $this->routes['person_preview'])) {
            // Audit ZLF-I-4: mentions are marked only when a host provider answers person cards.
            $people               = $this->personCards instanceof WikiPersonCards && $this->personCards->enabled();
            $vars['wiki_preview'] = [
                'page_url'   => $this->generateUrl($this->routes['page_preview']['name'], ['spaceSlug' => $space->getSlug(), 'pageId' => '__ID__']),
                'person_url' => $people ? $this->generateUrl($this->routes['person_preview']['name'], ['spaceSlug' => $space->getSlug(), 'handle' => '__HANDLE__']) : '',
                'people'     => $people,
                'links'      => $links,
            ];
        }
        // 1.30: the read-only editor hides its leading <h1> from the first paint (CSS on the view, set by the server),
        // not only once wiki.js has checked it.
        $titleDeduped = $dedupe && WikiTitleDedupe::startsWithTitle($content, $page->getTitle());
        if ($dedupe) {
            $content = WikiTitleDedupe::strip($content, $page->getTitle());
        }
        // 1.30 (title: body): the body keeps its <h1> and the header leaves out the title and the space subtitle. The
        // read-only editor draws the same Markdown, so it keeps the heading too.
        $titleMode = $this->layout['title'] ?? 'both';
        $inBody    = in_array($titleMode, ['body', 'card'], true) && WikiTitleDedupe::startsWithTitle($content, $page->getTitle());
        if ($inBody) {
            $vars['title_in_body'] = true;
        }
        // 1.31 (title: card): the header never shows the title; without a leading <h1> title the card prints it.
        if ($titleMode === 'card' && !$inBody) {
            $vars['title_in_body'] = true;
            $vars['title_in_card'] = true;
        }
        // 1.31 (web_ui.page_meta: card): the revision line in the content card (date in the reader's locale).
        if (($this->layout['page_meta'] ?? 'scaffold') === 'card' && $revision instanceof WikiPageRevision) {
            $vars['page_meta'] = ['revision' => $revision->getRevisionNumber(), 'updated_at' => $revision->getCreatedAt()];
        }
        // 1.30 (web_ui.children): the readable direct sub-pages, one query.
        $childrenMode = $this->layout['children'] ?? 'never';
        // 2.19 (tree.lazy, Q-L1): the page lists its children whatever web_ui.children says, so the no-JS link of a
        // row whose children are not rendered always leads to them.
        if ($childrenMode === 'never' && $this->lazyTree instanceof WikiTreeLazyLoader && isset($vars['tree_ui'])) {
            $childrenMode = 'always';
        }
        if ($childrenMode !== 'never') {
            $vars['page_children'] = ['mode' => $childrenMode] + $this->pageChildren($user, $space, $page);
        }
        // 1.30 (web_ui.breadcrumb_current_label): BreadcrumbKit >= 2.17 names its current crumb after the page (optional
        // integration: without BreadcrumbKit, or with an older one, the reference is null or another object).
        if (($this->layout['breadcrumb_current_label'] ?? false) === true && $this->breadcrumbCurrentLabel instanceof BreadcrumbCurrentLabelInterface) {
            // @igor-ignore - BreadcrumbKit keeps the label for the current main request only (route + params scope, reset at the request boundary); the controller keeps nothing.
            $this->breadcrumbCurrentLabel->setCurrentLabel($page->getTitle());
        }

        // 1.16: the comments toggle and panel (viewers with ViewComments only). The read-only Milkdown mount that holds
        // the thread component needs the page's Markdown, so only editors get it (they may read the source anyway,
        // DN-I2), unless comments.read_view_source opts every commenter in; the others get the threads rendered by
        // the server and never the source.
        $mount    = $can['edit'] || $this->commentsPanel?->readViewSource() === true;
        $editHref = $can['edit'] && isset($this->routes['page_edit']) ? $this->generateUrl($this->routes['page_edit']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug(), 'comments' => 1]) : null;
        $comments = $this->commentsPanel?->panel($this->currentRequest(), $user, $space, $page, $mount, $editHref);
        if ($comments !== null && $this->commentsPanel instanceof WikiCommentsPanel) {
            $vars['comments'] = $comments;
            if ($mount && $revision instanceof WikiPageRevision) {
                $options = $this->editorOptions($user, $space, $page);
                unset($options['collaboration'], $options['upload_url'], $options['upload_csrf_token']);
                $vars['comments_view'] = [
                    'markdown' => $this->editorBody($revision),
                    'options'  => $this->commentsPanel->editorOptions($options, $comments, $page),
                    // 1.29: wiki.js hides the read-only editor's first <h1> when it repeats this title.
                    'dedupe_title'  => $dedupe ? $page->getTitle() : null,
                    'title_deduped' => $titleDeduped,
                ];
            }
        }

        // 1.45 (backlinks.enabled): "Linked from", the readable pages whose current revision links this one.
        if ($this->backlinks instanceof WikiBacklinks && $scope instanceof WikiViewerScope) {
            $vars['backlinks'] = array_map(fn (WikiPage $source): array => [
                'title' => $source->getTitle(),
                'icon'  => $source->getIcon(),
                'space' => $source->getSpace()->getId() === $space->getId() ? null : $source->getSpace()->getName(),
                'href'  => $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $source->getSpace()->getSlug(), 'pageSlug' => $source->getSlug()]),
            ], $this->backlinks->sources($scope, $page));
        }

        return $this->renderPage('page_view', $vars + [
            'page'         => $pages->pageView($space, $page, $can, $archiveForm, $deleteForm, $favourite, $saveAsTemplate),
            'content_html' => $content,
            'rich_content' => $this->bodyRenderer?->hasRichContent() ?? false,
            'used_in'      => $pages->usedIn($this->linkService?->usedIn($page, $user) ?? []),
            // 1.20 (page_files.enabled): the files the current revision refers to (file cards and images).
            'page_files'      => $this->pageFiles?->files($revision?->getContentMarkdown()) ?? [],
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'can_edit'        => $can['edit'],
            'can_history'     => $can['history'],
            'can_archive'     => $can['archive'],
            'permissions'     => $permissions,
        ], null, isset($vars['copy_markdown']) || isset($vars['comments']) || isset($vars['new_page_dialog']) || isset($vars['quick_access']) || isset($vars['backlinks']) || $favourite !== null || $saveAsTemplate !== null
            // The page carries the Markdown source (audit DR-I1) or the per-viewer comments panel and its tokens, or
            // (1.35) the new-page dialog's form token, or (1.45) the viewer's own lists and favourite form: never kept by any cache.
            ? ['Cache-Control' => 'private, no-store']
            : []);
    }

    /**
     * The "Move" form of a page (1.14, `tree.enabled`): a new parent among the pages the user may edit (never the page
     * or one of its descendants) and a 1-based position (empty: last). A valid move redirects to the page with a
     * flash; a refused one ({@see WikiPageMoveException}) re-renders the form with the reason (422).
     *
     * @throws NotFoundHttpException without the tree, or for a page or parent that is missing or not readable
     * @throws AccessDeniedHttpException without the edit rights of {@see WikiTreeMoveTrait}
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/move', name: 'nowo_wiki_page_move', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_move'], methods: ['GET', 'POST'])]
    public function movePage(Request $request, string $spaceSlug, string $pageSlug): Response
    {
        if (!$this->mover instanceof WikiPageMover) {
            throw new NotFoundHttpException('Not found.');
        }

        $this->denyUnlessFeature('edit');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        // requirePage(): View on the page and every ancestor (1.13.2), as the tree (DI-L1).
        $page = $this->requirePage($user, $space, $pageSlug);
        // DI-I6: the parent is read once; every check and the scope's stale guard use the same one.
        $from = $page->getParent();
        $this->requireMovable($user, $space, $page, $from, $from);
        $this->nameParentCrumb($request, $page, 'page_move');

        $parents = $this->moveParents($user, $space, $page);
        $form    = $this->container->get('form.factory')->createNamed('', WikiPageMoveType::class, ['parent' => $page->getParent()?->getId(), 'position' => null], [
            'csrf_token_id'  => WikiPageMoveType::csrfTokenId($page->getId()),
            'parent_choices' => array_map(static fn (array $choice): string => $choice['label'], $parents),
        ]);
        $form->handleRequest($request);

        $error = null;
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{parent: string|null, position: int|null} $data */
            $data = $form->getData();
            // A valid choice is one of the offered parents (readable, editable, not in the moved sub-tree).
            $parent = $data['parent'] !== null ? $parents[$data['parent']]['page'] : null;
            $this->requireMovable($user, $space, $page, $from, $parent);

            try {
                $scope  = new WikiPageMoveScope($this->readableIds($user, $space, $this->pageRepository->findActiveBySpace($space)), $from?->getId());
                $result = $this->mover->move($page, $parent, $data['position'] !== null ? $data['position'] - 1 : PHP_INT_MAX, $user, $scope);
                $params = ['%title%' => $page->getTitle(), '%position%' => $result->index + 1, '%count%' => $result->count];
                $this->flash('success', $parent instanceof WikiPage
                    ? new TranslatableMessage('wiki.tree.moved_under', $params + ['%parent%' => $parent->getTitle()], WikiPages::DOMAIN)
                    : new TranslatableMessage('wiki.tree.moved_root', $params, WikiPages::DOMAIN));

                return $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);
            } catch (WikiPageMoveException $exception) {
                $error = $this->translator?->trans('wiki.tree.error.' . $exception->reason, [], WikiPages::DOMAIN) ?? 'wiki.tree.error.' . $exception->reason;
            }
        }

        $response = $this->renderPage('page_move', [
            'page'  => $this->pages()->pageMove($space, $page, $form->createView()),
            'error' => $error,
        ], $form);

        return $error !== null ? $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY) : $response;
    }

    /**
     * Shows the edit form of a page and saves a new revision on valid submission.
     *
     * Redirects to the page view after saving; re-renders the form otherwise.
     *
     * @param Request $request current request (form submission)
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     *
     * @return Response rendered edit form or redirect to the page view
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/edit', name: 'nowo_wiki_page_edit', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_edit'], methods: ['GET', 'POST'])]
    public function editPage(Request $request, string $spaceSlug, string $pageSlug): Response
    {
        $this->denyUnlessFeature('edit');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->requirePage($user, $space, $pageSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Edit, $space, $page);
        $this->nameParentCrumb($request, $page, 'page_edit');

        $data = new WikiPageFormData(
            $page->getTitle(),
            $this->editorBody($page->getCurrentRevision()),
            null,
            $page->getIcon(),
        );

        // 1.16: the comments panel; the editor mounts the thread component into it (live with co-editing).
        $comments = $this->commentsPanel?->panel($this->currentRequest(), $user, $space, $page);
        $options  = $this->pageEditorOptions($user, $space, $page, $comments, $this->collab instanceof WikiCollabService);

        // REQ-TWIG-005: the Form's own CSRF field (token id wiki_edit_<page id>) replaces the hand-rolled top-level _token.
        $form = $this->createForm(WikiPageFormType::class, $data, [
            'csrf_token_id'  => 'wiki_edit_' . $page->getId(),
            'editor_options' => $options,
        ] + $this->pageFormOptions());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var WikiPageFormData $payload */
            $payload = $form->getData();
            // 1.13: a save from the live collaborative session keeps the Yjs log (WikiCollabSaveListener).
            $inSession = $this->collab instanceof WikiCollabService && $request->request->get(WikiCollabService::SESSION_FIELD) === $this->collab->topic($page);
            if ($inSession) {
                $request->attributes->set(WikiCollabService::SESSION_SAVE_ATTRIBUTE, $page->getId());
                // Audit HO-L1 window 2: missing or malformed keeps counting everything stored so far as saved.
                $included = $request->request->all()[WikiCollabService::SESSION_SEQ_FIELD] ?? null;
                if (is_string($included) && strlen($included) < 19 && ctype_digit($included)) {
                    $request->attributes->set(WikiCollabService::SESSION_SEQ_ATTRIBUTE, (int) $included);
                }
            }

            // An empty title stays a message on the form: it is never saved.
            if ($payload->title !== '') {
                // 1.38: the icon (page_icon.form_field) in its own unit under the page lock, after the revision.
                $save = function () use ($page, $payload, $user): void {
                    $this->pageService->saveRevision($page, $payload->title, $payload->content, $user, $this->editorFormat());
                    $this->applyPageIcon($page, $payload);
                };
                // Audit HF-M1: outside the session this save would drop text others have only in the shared log.
                try {
                    if (!$this->saveUnlessItMustAsk($request, $page, $inSession, $save)) {
                        return $this->saveConflict($user, $space, $page, $comments, $payload, $this->sentEpoch($request));
                    }
                } catch (WikiRevisionCollisionException) {
                    // Audit HO-L4: lost a race with another save. Nothing was written; the text stays with the person.
                    $this->flash('error', 'wiki.page.error.save_collision');

                    return $this->pageFormAgain($user, $space, $page, $comments, $payload, null);
                }

                return $this->redirectToRoute($this->routes['page_view']['name'], [
                    'spaceSlug' => $space->getSlug(),
                    'pageSlug'  => $page->getSlug(),
                ]);
            }
            $this->flash('error', 'wiki.page.error.invalid_slug');
        }

        $canHistory = $this->accessChecker->canViewHistory($user) && $this->spaceGuard->isGranted($user, WikiAction::History, $space, $page);

        return $this->renderPage('page_edit', $this->editLayoutVars($user, $space, $page) + [
            'comments'        => $comments,
            'page'            => $this->pages()->pageForm($space, $page, $form->createView(), $this->collabResetForm($space, $page), ['history' => $canHistory]),
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'csrf_token_id'   => 'wiki_edit_' . $page->getId(),
            'editor_type'     => $this->editorType(),
        ], $form, $comments !== null ? ['Cache-Control' => 'private, no-store'] : []);
    }

    /**
     * Runs a page write, unless it is outside the live session over unsaved updates and not confirmed.
     *
     * @param callable(): mixed $save
     *
     * @return bool false: nothing was written
     */
    private function saveUnlessItMustAsk(Request $request, WikiPage $page, bool $inSession, callable $save): bool
    {
        if (!$this->collab instanceof WikiCollabService) {
            $save();

            return true;
        }

        // Under the lock like any other replacement, so that a session save with the old log's name cannot land after it.
        if ($request->request->has(WikiCollabService::REPLACE_FIELD)) {
            return $this->collab->saveOutsideSession($request, $page, $save, true);
        }

        // Audit HV-M1: text from a log that has been replaced asks, whatever the log holds now.
        $epoch = $this->sentEpoch($request);
        if ($epoch !== null) {
            if ($inSession) {
                return $this->collab->saveInEpoch($page, $epoch, $save);
            }
            if (!$this->collab->epochIsCurrent($page, $epoch)) {
                return false;
            }
        }

        if ($inSession) {
            $save();

            return true;
        }

        return $this->collab->saveOutsideSession($request, $page, $save);
    }

    /** The log a client's save came from, when it says and the value is well formed. */
    private function sentEpoch(Request $request): ?string
    {
        // The form of a save conflict carries it in its action, which no host template can leave out.
        $epoch = $request->request->all()[WikiCollabService::SESSION_EPOCH_FIELD] ?? $request->query->all()[WikiCollabService::SESSION_EPOCH_FIELD] ?? null;

        return is_string($epoch) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $epoch) === 1 ? $epoch : null;
    }

    /**
     * The page form again, nothing saved (audit HF-M1): the person's title and text, in an editor outside the shared
     * session, since binding it would replace their text with the log. They choose: Save again, open the live version
     * to merge by hand, or replace it for everyone. Any editor may: the same right as "Reset collaboration". The flash
     * tells why in any layout, also under a host template that prints no banner (audit HO-L2).
     *
     * @param Panel|null $comments the comments panel
     */
    private function saveConflict(UserInterface $user, WikiSpace $space, WikiPage $page, ?array $comments, WikiPageFormData $payload, ?string $epoch = null): Response
    {
        $this->flash('warning', 'wiki.collab.conflict_title');

        return $this->pageFormAgain($user, $space, $page, $comments, $payload, [
            'form_id'      => self::CONFLICT_FORM_ID,
            'replaced'     => $epoch !== null && $this->collab instanceof WikiCollabService && !$this->collab->epochIsCurrent($page, $epoch),
            'replace_name' => WikiCollabService::REPLACE_FIELD,
            'live_url'     => $this->generateUrl($this->routes['page_edit']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]),
        ], $epoch);
    }

    /**
     * The page form with what the person submitted, in an editor outside the shared session, nothing saved.
     *
     * @param Panel|null $comments the comments panel
     * @param array{form_id: string, replaced: bool, replace_name: string, live_url: string}|null $conflict the way out of a save conflict
     * @param string|null $epoch the log the text came from: a second Save from this form must ask again (audit HV-M1)
     */
    private function pageFormAgain(UserInterface $user, WikiSpace $space, WikiPage $page, ?array $comments, WikiPageFormData $payload, ?array $conflict, ?string $epoch = null): Response
    {
        $form = $this->createForm(WikiPageFormType::class, $payload, ($epoch === null ? [] : [
            'action' => $this->generateUrl($this->routes['page_edit']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug(), WikiCollabService::SESSION_EPOCH_FIELD => $epoch]),
        ]) + [
            'csrf_token_id'  => 'wiki_edit_' . $page->getId(),
            'editor_options' => $this->pageEditorOptions($user, $space, $page, $comments, false),
        ] + $this->pageFormOptions());
        $canHistory = $this->accessChecker->canViewHistory($user) && $this->spaceGuard->isGranted($user, WikiAction::History, $space, $page);

        return $this->renderPage('page_edit', $this->editLayoutVars($user, $space, $page) + [
            'comments'        => $comments,
            'page'            => $this->pages()->pageForm($space, $page, $form->createView(), null, ['history' => $canHistory], $conflict !== null ? ['id' => $conflict['form_id']] : []),
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'csrf_token_id'   => 'wiki_edit_' . $page->getId(),
            'editor_type'     => $this->editorType(),
            'collab_conflict' => $conflict,
        ], null, ['Cache-Control' => 'private, no-store'], Response::HTTP_CONFLICT);
    }

    /**
     * The options of the page editor, with the comments panel; without `collaboration` unless asked for.
     *
     * @param Panel|null $comments the comments panel
     *
     * @return array<string, mixed>
     */
    private function pageEditorOptions(UserInterface $user, WikiSpace $space, WikiPage $page, ?array $comments, bool $collaboration): array
    {
        $options = $this->editorOptions($user, $space, $page);
        if (!$collaboration) {
            unset($options['collaboration']);
        }

        return $comments !== null && $this->commentsPanel instanceof WikiCommentsPanel
            ? $this->commentsPanel->editorOptions($options, $comments, $page, $collaboration)
            : $options;
    }

    /**
     * Shows the create-page form and creates the page (with its first revision) on valid submission.
     *
     * Re-renders the form with an error flash when the page service rejects the input (e.g. duplicate slug).
     *
     * @param Request $request current request (form submission)
     * @param string $spaceSlug space slug from the route
     *
     * @return Response rendered create form or redirect to the new page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/new', name: 'nowo_wiki_page_new', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_new'], methods: ['GET', 'POST'])]
    public function newPage(Request $request, string $spaceSlug): Response
    {
        $this->denyUnlessFeature('create');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Create, $space);
        $data = new WikiPageFormData();

        // 1.35 (web_ui.new_page_dialog): the hidden `place` field of the dialog and the tree menu; 1.39: also the tree's
        // context menu without the dialog ("Add child / sibling page" opens this form with ?place=).
        $dialog = $this->newPageDialogEnabled() || ($this->treeContextMenu && $this->mover instanceof WikiPageMover);

        // REQ-TWIG-005: the Form's own CSRF field (token id wiki_new_<space id>) replaces the hand-rolled top-level _token.
        // 2.19 (templates.enabled): Blank + the templates the person may use here (none: no field).
        $templateChoices = $this->templateChoices($user, $space, $request);
        $form            = $this->createForm(WikiPageFormType::class, $data, [
            'csrf_token_id'  => 'wiki_new_' . $space->getId(),
            'editor_options' => $this->editorOptions($user, $space, null),
            'placement'      => $dialog,
        ] + ($templateChoices !== null ? ['template_choices' => $templateChoices] : []) + $this->pageFormOptions());
        $form->handleRequest($request);
        if ($dialog && !$form->isSubmitted()) {
            // 1.35: ?place=child:<id> | above:<id> | below:<id> pre-fills the place.
            $form->get('place')->setData($request->query->getString('place'));
        }
        // 1.53 (lazy dialogs): the new-page dialog loads this page (X-Nowo-Dialog: 1) and posts inside it: the answers
        // below are the form fragment (422 when refused, in place) and, once created, 204 + X-Nowo-Redirect.
        $renderNewPage = fn (): Response => $this->dialogs()->isDialog($request)
            ? $this->renderNewPageFragment($user, $space, $form)
            : $this->renderNewPage($space, $form);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var WikiPageFormData $payload */
            $payload = $form->getData();
            // 1.21: the host may refuse the new page (plan limits): 422 with the reason as a flash, nothing is written.
            $refusal = $this->quota?->refusal(WikiQuotaCheckEvent::PAGE_CREATE, $user, $space);
            if ($refusal !== null) {
                $this->addFlash('error', $refusal);

                return $renderNewPage()->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            try {
                $placement = $dialog ? WikiPagePlacement::fromValue($form->get('place')->getData()) : null;
            } catch (WikiInvalidPlacementException) {
                $placement = false;
            }
            // Without tree.enabled there is no ordering (nor depth limit) to place a page in.
            if ($placement === false || ($placement instanceof WikiPagePlacement && !$this->mover instanceof WikiPageMover)) {
                $this->flash('error', new TranslatableMessage('wiki.new_page.error.placement', [], WikiPages::DOMAIN));

                return $renderNewPage()->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            // Audit PT-L2: placing a page reorders its siblings, so it needs the role gate of the tree moves too.
            if ($placement instanceof WikiPagePlacement && !$this->allowUnauthenticated && !$this->accessChecker->canEdit($user)) {
                throw new AccessDeniedHttpException('Access denied.');
            }
            $pages = $placement instanceof WikiPagePlacement ? $this->placementPages($user, $space, $placement) : null;
            if ($pages === false) {
                $this->flash('error', new TranslatableMessage('wiki.tree.error.parent_missing', [], WikiPages::DOMAIN));

                return $renderNewPage()->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // 2.19 (templates.enabled): the chosen template, read and rendered now (the choice is checked again: a key that
            // is not offered any more reads as "not available", the same answer as a missing one).
            $prepared = null;
            $key      = $form->has('template') ? $form->get('template')->getData() : null;
            if (is_string($key) && $key !== '' && $this->pageTemplates instanceof WikiTemplates) {
                try {
                    $prepared = $this->pageTemplates->prepare($space->getId(), $key, WikiUserRefs::fromUser($user), [], $payload->title, $request->getLocale());
                } catch (WikiTemplateNotFoundException) {
                    $this->flash('error', new TranslatableMessage('wiki.template.error.not_available', [], WikiPages::DOMAIN));

                    return $renderNewPage()->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                // An icon chosen in the form wins over the template's.
                if (($payload->icon ?? '') !== '') {
                    $prepared = new WikiPreparedPage($prepared->space, $prepared->key, $prepared->title, $prepared->content, $prepared->format, null);
                }
            }

            try {
                $parent    = $pages[1] ?? null;
                $templates = $this->pageTemplates;
                $create    = $prepared instanceof WikiPreparedPage && $templates instanceof WikiTemplates
                    // The slug of a template's title is suffixed (-2, -3…) inside the create unit, never refused.
                    ? fn (): WikiPage => $this->pageService->create($space, $prepared->title, $prepared->content, $user, $parent, $templates->freeSlug($space, $prepared->title), $prepared->format)
                    : fn (): WikiPage => $this->pageService->create($space, $payload->title, $payload->content, $user, $parent, null, $this->editorFormat());
                // 1.35: a place: computed by the server (audit PT-L3) and written under the space lock with the depth
                // limit (audit PT-M1), as a move (WikiPageMover); "as child" is the last place among all children.
                $mover = $this->mover;
                $page  = match (true) {
                    !$placement instanceof WikiPagePlacement || $pages === null || !$mover instanceof WikiPageMover => $create(),
                    $placement->isChild()                                                                           => $mover->createAt($space, $parent, PHP_INT_MAX, $create)->page,
                    default                                                                                         => $mover->createNextTo($space, $pages[0], $placement->isAfter(), $create)->page,
                };
            } catch (WikiInvalidSlugException|WikiSlugTakenException|WikiUnknownFormatException $exception) {
                // 1.41: the page service's refusals only (audit SH-L1): an ORM error is not a slug problem.
                $this->flash('error', $this->pageErrorMessage($exception));

                return $renderNewPage();
            } catch (WikiPageMoveException $exception) {
                $this->flash('error', new TranslatableMessage('wiki.tree.error.' . $exception->reason, [], WikiPages::DOMAIN));

                return $renderNewPage()->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // 1.38: the icon of the new page (already checked by the form field, with the same rules).
            if (!$prepared instanceof WikiPreparedPage || ($payload->icon ?? '') !== '') {
                $this->applyPageIcon($page, $payload);
            }
            // 2.19: the template's icon and nowo_wiki.page.created_from_template.
            if ($prepared instanceof WikiPreparedPage) {
                $this->pageTemplates?->created($page, $prepared, WikiUserRefs::fromUser($user));
            }

            if ($this->dialogs()->isDialog($request)) {
                return $this->dialogs()->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()], Response::HTTP_FOUND, $request);
            }

            return $this->redirectToRoute($this->routes['page_view']['name'], [
                'spaceSlug' => $space->getSlug(),
                'pageSlug'  => $page->getSlug(),
            ]);
        }

        return $renderNewPage();
    }

    /**
     * 2.19 (`templates.enabled`): the `template` choices of the new-page form (title => key; a host template's
     * description is not shown), or null when the person may not use templates here (no field at all, so a reader never
     * learns whether templates exist).
     *
     * @return array<string, string>|null
     */
    private function templateChoices(UserInterface $user, WikiSpace $space, Request $request): ?array
    {
        if (!$this->pageTemplates instanceof WikiTemplates || !$this->pageTemplates->canUse($user, $space)) {
            return null;
        }
        $choices = [];
        foreach ($this->pageTemplates->templates($space->getId(), WikiUserRefs::fromUser($user), $request->getLocale()) as $template) {
            $label = $template->title;
            // Two templates may share a title: the label stays unique (ChoiceType keys by label).
            for ($n = 2; isset($choices[$label]); ++$n) {
                $label = $template->title . ' (' . $n . ')';
            }
            $choices[$label] = $template->key;
        }

        return $choices;
    }

    /**
     * 1.38: writes the icon of the page form (page_icon.form_field) through {@see WikiPageIconService} (its own unit of
     * work, the page row locked); nothing without the field. Audit QY-L2: it runs after the page or revision committed,
     * so a failure of the icon unit (a lock wait, the page archived meanwhile) is a warning flash, never an error page
     * for a save that happened. Audit QY-D-I1: except a transient failure inside an already open transaction (rethrown).
     */
    private function applyPageIcon(WikiPage $page, WikiPageFormData $payload): void
    {
        if (!$this->pageIconFieldEnabled()) {
            return;
        }
        // Audit QY-D-I1 (the QN-L4 rule): inside a transaction the controller did not open (the co-editing log's lock
        // around the save) a transient failure may have rolled the whole unit back, revision included: never swallowed.
        $nested = $this->pageIcons?->isInTransaction() ?? false;
        try {
            $this->pageIcons?->setIcon($page, $payload->icon);
        } catch (WikiInvalidIconException|WikiPageArchivedException|WikiPageNotFoundException) {
            $this->flash('warning', 'wiki.page.error.icon_not_saved');
        } catch (TransientStorageFailure $failure) {
            if ($nested) {
                throw $failure;
            }
            $this->flash('warning', 'wiki.page.error.icon_not_saved');
        }
    }

    /** 1.38: whether the page form shows the icon field. */
    /**
     * 1.39 (`page_icon.picker`): the form type of the page icon field.
     *
     * @return class-string<WikiIconPickerType|WikiSpaceIconType>
     */
    private function pageIconFieldType(): string
    {
        return ($this->iconPicker['page']['picker'] ?? 'text') === 'icon_selector' ? WikiIconPickerType::class : WikiSpaceIconType::class;
    }

    private function pageIconFieldEnabled(): bool
    {
        return $this->pageIconField && $this->pageIcons instanceof WikiPageIconService;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function renderNewPage(WikiSpace $space, FormInterface $form): Response
    {
        return $this->dialogs()->fragment($this->renderPage('page_edit', [
            'page'            => $this->pages()->pageForm($space, null, $form->createView()),
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'csrf_token_id'   => 'wiki_new_' . $space->getId(),
            'editor_type'     => $this->editorType(),
        ], $form));
    }

    /**
     * 1.53 (lazy dialogs): the new-page form as the fragment of the new-page dialog: the flashes of the request (a
     * refusal), the line that says where the page goes (only for a place on a page the user may read) and the form
     * with its Cancel / Create row (moved into the dialog footer). A submission answered with the form again was refused
     * (invalid, a slug taken, a stale place, the host's quota): always 422 in the dialog, re-rendered in place.
     *
     * @param FormInterface<mixed> $form
     */
    private function renderNewPageFragment(UserInterface $user, WikiSpace $space, FormInterface $form): Response
    {
        $context = null;
        try {
            $placement = $form->has('place') ? WikiPagePlacement::fromValue($form->get('place')->getData()) : null;
        } catch (WikiInvalidPlacementException) {
            $placement = null;
        }
        if ($placement instanceof WikiPagePlacement) {
            $relative = $this->pageRepository->findById($placement->pageId);
            if ($relative instanceof WikiPage && $relative->getSpace()->getId() === $space->getId() && !$relative->isArchived() && $this->spaceGuard->isPageReadable($user, $space, $relative)) {
                $context = new TranslatableMessage('wiki.new_page.context_' . $placement->kind, ['%title%' => $relative->getTitle()], WikiPages::DOMAIN);
            }
        }
        $response = $this->render('@NowoWikiBundle/manage/_new_page_form.html.twig', [
            'form'        => $form->createView(),
            'context'     => $context,
            'editor_type' => $this->editorType(),
            'bundle'      => WikiPages::BUNDLE,
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK, ['Cache-Control' => 'private, no-store']));

        return $this->dialogs()->fragment($response);
    }

    /**
     * 1.35: the page a place is relative to and the new page's parent (that page for a child, its parent otherwise;
     * null: the root). Same rule as the API create and the tree's moves: a page of the space the user may read (with
     * every ancestor), the parent active and editable. False when the page is missing, archived or hidden, or its
     * parent is archived (the dialog was opened before someone changed them; a hidden page answers alike).
     *
     * @throws AccessDeniedHttpException without {@see WikiAction::Edit} on the parent
     *
     * @return array{0: WikiPage, 1: WikiPage|null}|false
     */
    private function placementPages(UserInterface $user, WikiSpace $space, WikiPagePlacement $placement): array|false
    {
        $page = $this->pageRepository->findById($placement->pageId);
        if (!$page instanceof WikiPage || $page->getSpace()->getId() !== $space->getId() || $page->isArchived() || !$this->spaceGuard->isPageReadable($user, $space, $page)) {
            return false;
        }
        $parent = $placement->isChild() ? $page : $page->getParent();
        if ($parent?->isArchived() === true) {
            return false;
        }
        if ($parent instanceof WikiPage && !$this->spaceGuard->isGranted($user, WikiAction::Edit, $space, $parent)) {
            throw new AccessDeniedHttpException('Access denied.');
        }

        return [$page, $parent];
    }

    /** 1.35: `web_ui.new_page_dialog` (and the page_new route). */
    private function newPageDialogEnabled(): bool
    {
        return ($this->layout['new_page_dialog'] ?? false) === true && isset($this->routes['page_new']);
    }

    /**
     * 1.35 (`web_ui.new_page_dialog`): the new-page dialog of the page view and the space home, for users who may
     * create pages in the space: the new-page form (posted to page_new, CSRF token wiki_new_<space id>) and the editor
     * type (the Tiptap script). Null otherwise.
     *
     * 1.53 (lazy dialogs): no form any more: `url` is the new-page form's page, whose fragment the dialog loads when it
     * opens (`?place=` for the tree menu's choices); the page renders only the empty dialog.
     *
     * @return array{url: string, editor_type: string}|null
     */
    private function newPageDialog(UserInterface $user, WikiSpace $space): ?array
    {
        if (!$this->newPageDialogEnabled() || (!$this->allowUnauthenticated && !$this->accessChecker->canCreate($user)) || !$this->spaceGuard->isGranted($user, WikiAction::Create, $space)) {
            return null;
        }

        return ['url' => $this->generateUrl($this->routes['page_new']['name'], ['spaceSlug' => $space->getSlug()]), 'editor_type' => $this->editorType()];
    }

    /**
     * 1.35: the tree menu of the new-page dialog ("New page above / below / as child"), for users who may also edit in
     * the space (role gate `canEdit()` and {@see WikiAction::Edit} on the space, as the tree's moves): one check per
     * page, not one per row (audit PT-L4); the server checks the page itself on every create. A top-level row whose page
     * has a parent (an archived one) gets no "above / below". With `actions_template`, the «…» button
     * of each row.
     *
     * @param array{nodes: list<array<string, mixed>>, attr: array<string, bool|string>, movable: bool} $treeUi
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree
     *
     * @return array{nodes: list<array<string, mixed>>, attr: array<string, bool|string>, movable: bool, actions_template?: string}
     */
    private function withNewPageMenu(UserInterface $user, WikiSpace $space, array $treeUi, array $tree): array
    {
        if (!$this->mover instanceof WikiPageMover || (!$this->allowUnauthenticated && !$this->accessChecker->canEdit($user)) || !$this->spaceGuard->isGranted($user, WikiAction::Edit, $space)) {
            return $treeUi;
        }
        $orphans = [];
        foreach ($tree as $node) {
            if ($node['page']->getParent() instanceof WikiPage) {
                $orphans[$node['page']->getId()] = true;
            }
        }

        return ['nodes' => WikiNewPageMenu::annotate($treeUi['nodes'], $orphans), 'actions_template' => WikiNewPageMenu::ACTIONS_TEMPLATE] + $treeUi;
    }

    /**
     * 1.39 (`tree.context_menu`): the page tree's context menu. Each row is marked with what the menu may offer there:
     * Rename ({@see WikiTreeMenu::EDIT_ATTRIBUTE}) and Change icon ({@see WikiTreeMenu::ICON_ATTRIBUTE}, with
     * `page_icon.form_field`) for users with the edit role and Edit on the space; Add child / Add sibling (the 1.35 marks)
     * for users who may also create there. One check per page, not one per row (audit PT-L4): the endpoints check the
     * page itself on every write. A reader gets no mark, so no menu and the browser's own context menu. Returns
     * `tree_ui` (marked rows, the endpoints) and `tree_menu` (the icon form, whether the new-page dialog is there).
     * 1.41: Edit and Move up / down / to… (`{@see WikiTreeMenu::MOVE_ATTRIBUTE}`, a movable tree) with the edit rights,
     * Duplicate with the create rights, Archive (canArchive() and Archive on the space) and Delete (the trash:
     * canArchive() and Delete on the space) without needing the edit role; `tree_menu.items` says which entries the
     * menu renders and `tree_menu.move_form` holds the "Move to…" parent field.
     *
     * @param array{nodes: list<array<string, mixed>>, attr: array<string, bool|string>, movable: bool} $treeUi
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree
     *
     * @return array{tree_ui?: array<string, mixed>, tree_menu?: array<string, mixed>}
     */
    private function withTreeMenu(UserInterface $user, WikiSpace $space, array $treeUi, array $tree, bool $dialog): array
    {
        // The tree's endpoints ask a firewall-trusted user and the role gate of each action, as the manage pages do.
        $edit = $this->accessChecker->canEdit($user) && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space);
        // 1.41: Archive (and its undo) as the page view's Archive; Delete as its Delete (the trash).
        $archive = isset($this->routes['page_archive'], $this->routes['page_unarchive']) && $this->accessChecker->canArchive($user)
            && $this->spaceGuard->isGranted($user, WikiAction::Archive, $space);
        $delete = $this->trash instanceof WikiTrashService && $this->accessChecker->canArchive($user) && $this->spaceGuard->isGranted($user, WikiAction::Delete, $space);
        if (!$edit && !$archive && !$delete) {
            return [];
        }
        $icon   = $edit && $this->pageIconFieldEnabled();
        $move   = $edit && $treeUi['movable'];
        $create = $edit && $this->mover instanceof WikiPageMover && isset($this->routes['page_new'])
            && ($this->allowUnauthenticated || $this->accessChecker->canCreate($user)) && $this->spaceGuard->isGranted($user, WikiAction::Create, $space);
        $orphans = [];
        foreach ($tree as $node) {
            if ($node['page']->getParent() instanceof WikiPage) {
                $orphans[$node['page']->getId()] = true;
            }
        }
        $flags = [];
        foreach ([WikiTreeMenu::EDIT_ATTRIBUTE => $edit, WikiTreeMenu::MOVE_ATTRIBUTE => $move, WikiTreeMenu::ARCHIVE_ATTRIBUTE => $archive, WikiTreeMenu::DELETE_ATTRIBUTE => $delete] as $flag => $on) {
            if ($on) {
                $flags[] = $flag;
            }
        }
        $nodes = WikiTreeMenu::mark($treeUi['nodes'], $flags, $icon, $edit && isset($this->routes['page_edit']) ? $this->editHrefs($space, $tree) : []);
        if ($create) {
            $nodes = WikiNewPageMenu::annotate($nodes, $orphans);
        }
        $attr    = $treeUi['attr'];
        $actions = ['rename' => $edit, 'icon' => $icon, 'archive' => $archive, 'unarchive' => $archive, 'delete' => $delete, 'duplicate' => $create, 'parents' => $move];
        foreach ($actions as $action => $on) {
            if ($on) {
                $attr['data-wiki-tree-' . $action] = $this->generateUrl($this->routes['space_tree']['name'], ['spaceSlug' => $space->getSlug(), 'action' => $action]);
            }
        }
        // 2.12.0 (tree.multi_select): the bulk actions the person may take here (the server checks every page again).
        $bulk = isset($this->routes['space_tree_bulk']) ? [
            'move'    => $move,
            'archive' => $archive,
            'delete'  => $delete,
            'export'  => $this->importExport['enabled'] && $this->accessChecker->canExport($user) && $this->spaceGuard->isGranted($user, WikiAction::Export, $space),
        ] : [];
        $bulk = array_filter($bulk);
        if ($bulk !== []) {
            $attr['data-wiki-tree-multiselect'] = true;
            $attr['data-wiki-tree-bulk-max']    = (string) $this->treeMaxBatch;
            foreach ([...array_keys($bulk), ...($move ? ['parents'] : [])] as $action) {
                $attr['data-wiki-tree-bulk-' . $action] = $this->generateUrl($this->routes['space_tree_bulk']['name'], ['spaceSlug' => $space->getSlug(), 'action' => $action]);
            }
        }
        // 1.41: where the page goes after its own page was deleted.
        $attr['data-wiki-tree-space'] = $this->generateUrl($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
        if ($create && !$dialog) {
            // Without the dialog, "Add child / sibling page" opens the new-page form with ?place=.
            $attr['data-wiki-tree-new'] = $this->generateUrl($this->routes['page_new']['name'], ['spaceSlug' => $space->getSlug()]);
        }
        // 1.53 (lazy dialogs): the "Change icon" and "Move to…" forms are not built here: their dialogs load them from
        // the space page (`?dialog=tree-icon|tree-move`, X-Nowo-Dialog: 1, {@see self::treeMenuDialog()}) when opened.
        $dialogSrc = fn (string $dialog): string => $this->generateUrl($this->routes['space']['name'], ['spaceSlug' => $space->getSlug(), 'dialog' => $dialog]);
        $ui        = ['nodes' => $nodes, 'attr' => $attr, 'actions_template' => WikiTreeMenu::ACTIONS_TEMPLATE];
        if (array_key_exists('lazy_actions', $treeUi)) {
            // 2.19 (tree.lazy): the JSON rows cannot carry the menu marks (UiKit's item_attr allow-list), so the tree root
            // says which entries every row offers (the same space-wide marks as the server rows) and how the Edit address
            // follows from the row's link.
            $ui['lazy_actions']                      = WikiLazyTreeUi::LAZY_ACTIONS;
            $marks                                   = [...$flags, ...($icon ? [WikiTreeMenu::ICON_ATTRIBUTE] : []), ...($create ? [WikiNewPageMenu::CHILD_ATTRIBUTE, WikiNewPageMenu::SIBLING_ATTRIBUTE] : [])];
            $ui['attr']['data-wiki-tree-lazy-marks'] = implode(' ', $marks);
            $suffix                                  = $edit && isset($this->routes['page_edit']) ? $this->editSuffix($space) : null;
            if ($suffix !== null) {
                $ui['attr']['data-wiki-tree-lazy-edit-suffix'] = $suffix;
            }
        }

        return [
            'tree_ui'   => $ui + $treeUi,
            'tree_menu' => [
                'icon_form' => null,
                'move_form' => null,
                'icon_src'  => $icon ? $dialogSrc('tree-icon') : null,
                'move_src'  => $move ? $dialogSrc('tree-move') : null,
                'dialog'    => $dialog,
                // 2.12.0: the bulk actions of the multi-select (empty: no multi-select).
                'bulk'     => $bulk,
                'bulk_max' => $this->treeMaxBatch,
                'items'    => [
                    'edit'    => $edit && isset($this->routes['page_edit']),
                    'rename'  => $edit,
                    'icon'    => $icon,
                    'create'  => $create,
                    'move'    => $move,
                    'archive' => $archive,
                    'delete'  => $delete,
                ],
            ],
        ];
    }

    /**
     * 2.19 (`tree.lazy`): what the edit form's address adds to the page view's (`/edit` with the default routes), or
     * null when the configured paths do not nest that way (the JSON rows then offer no Edit entry).
     */
    private function editSuffix(WikiSpace $space): ?string
    {
        $params = ['spaceSlug' => $space->getSlug(), 'pageSlug' => 'wiki-lazy-probe'];
        $view   = $this->generateUrl($this->routes['page_view']['name'], $params);
        $edit   = $this->generateUrl($this->routes['page_edit']['name'], $params);

        return str_starts_with($edit, $view . '/') && !str_contains(substr($edit, strlen($view)), 'wiki-lazy-probe') ? substr($edit, strlen($view)) : null;
    }

    /**
     * 1.41: the edit form's address of every page of the tree (the menu's Edit).
     *
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree
     *
     * @return array<string, string>
     */
    private function editHrefs(WikiSpace $space, array $tree): array
    {
        $hrefs = [];
        $walk  = function (array $nodes) use (&$walk, &$hrefs, $space): void {
            foreach ($nodes as $node) {
                /* @var array{page: WikiPage, children: list<array{page: WikiPage, children: list<mixed>}>} $node */
                $hrefs[$node['page']->getId()] = $this->generateUrl($this->routes['page_edit']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $node['page']->getSlug()]);
                $walk($node['children']);
            }
        };
        $walk($tree);

        return $hrefs;
    }

    /**
     * Lists the revisions of a page, newest first, paginated by {@code pagination.revisions_per_page} ({@code ?page=N}).
     *
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     * @param Request|null $request current request (reads the {@code page} query parameter)
     *
     * @return Response rendered history page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/history', name: 'nowo_wiki_page_history', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_history'], methods: ['GET'])]
    public function pageHistory(string $spaceSlug, string $pageSlug, ?Request $request = null): Response
    {
        $this->denyUnlessFeature('history');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->requirePage($user, $space, $pageSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::History, $space, $page);
        $this->nameParentCrumb($request ?? $this->currentRequest(), $page, 'page_history');
        $perPage = max(1, $this->pagination['revisions_per_page']);
        $current = max(1, $request?->query->getInt('page', 1) ?? 1);
        // One extra row: tells whether an older page exists and gives the last row its "compare" target.
        $fetched   = $this->revisionRepository->findByPage($page, $perPage + 1, ($current - 1) * $perPage);
        $revisions = array_slice($fetched, 0, $perPage);
        // Revisions are append-only and numbered 1..N: the current number is the total (at least what was fetched).
        $total = max($page->getCurrentRevision()?->getRevisionNumber() ?? 0, ($current - 1) * $perPage + count($fetched));
        $route = $this->routes['page_history']['name'];
        $vars  = [];
        // 1.30 (web_ui.page_header.tabs: toolbar): Back to page / Edit / History as header buttons (same rights as the tabs).
        if (($this->layout['tabs'] ?? 'row') === 'toolbar') {
            $edit                 = $this->accessChecker->canEdit($user) && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space, $page);
            $vars['history_tabs'] = $this->pages()->pageTabs($space, $page, ['edit' => $edit, 'history' => true], 'history');
        }

        return $this->renderPage('page_history', $vars + [
            'page' => $this->pages()->history(
                $space,
                $page,
                $revisions,
                $fetched[$perPage] ?? null,
                $this->restoreForms($user, $space, $page, $revisions),
                // 1.12: no pagination region (empty card / "1 of 1") when every revision fits on one page.
                $total > $perPage ? Pagination::fromTotal($total, $current, $perPage, [$perPage], $perPage, $route, [], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]) : null,
                $this->timeline?->rows($page, $revisions, $user),
                $this->copyForms($user, $space, $page, $revisions),
            ),
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
        ]);
    }

    /**
     * Renders the diff between two revisions of a page selected by the {@code from} / {@code to} query numbers.
     *
     * @param Request $request current request (reads the {@code from} and {@code to} query parameters)
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     *
     * @throws NotFoundHttpException when either revision does not exist
     *
     * @return Response rendered diff page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/diff', name: 'nowo_wiki_page_diff', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_diff'], methods: ['GET'])]
    public function pageDiff(Request $request, string $spaceSlug, string $pageSlug): Response
    {
        $this->denyUnlessFeature('history');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->requirePage($user, $space, $pageSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::History, $space, $page);

        $fromNumber = $request->query->getInt('from');
        $toNumber   = $request->query->getInt('to');
        $from       = $this->revisionRepository->findByPageAndNumber($page, $fromNumber);
        $to         = $this->revisionRepository->findByPageAndNumber($page, $toNumber);

        if (!$from instanceof WikiPageRevision || !$to instanceof WikiPageRevision) {
            throw new NotFoundHttpException('Revisions not found.');
        }

        // 1.45 (history.rendered_diff): the editor's rendered diff of two Markdown revisions, rendered for this viewer
        // and sanitized; HTML revisions (null) keep the line diff.
        $rendered = $this->renderedDiff?->diff($from, $to);
        $diff     = $rendered instanceof MarkdownDiff ? [] : $this->revisionDiffService->diff($from, $to);
        $this->nameParentCrumb($request, $page, 'page_diff');

        return $this->renderPage('page_diff', [
            'page'            => $this->pages()->diff($space, $page, $from->getRevisionNumber(), $to->getRevisionNumber()),
            'diff'            => $diff,
            'rendered_diff'   => $rendered instanceof MarkdownDiff ? ['html' => $rendered->html, 'changes' => $rendered->changes, 'fallback' => $rendered->fallback] : null,
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
        ]);
    }

    /**
     * Archives a page after validating its CSRF token, then redirects to the space.
     *
     * @param Request $request current request (carries the CSRF token)
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     *
     * @throws AccessDeniedHttpException when the CSRF token is invalid
     *
     * @return RedirectResponse redirect to the space page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/archive', name: 'nowo_wiki_page_archive', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_archive'], methods: ['POST'])]
    public function archivePage(Request $request, string $spaceSlug, string $pageSlug): RedirectResponse
    {
        $this->denyUnlessFeature('archive');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->requirePage($user, $space, $pageSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Archive, $space, $page);

        if (!$this->isValidCsrf($request, 'wiki_archive_' . $page->getId())) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $this->pageService->archive($page, $user);

        return $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
    }

    /**
     * Brings an archived page back after validating its CSRF token, then redirects to the page (1.9).
     *
     * @param Request $request current request (carries the CSRF token)
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     *
     * @throws NotFoundHttpException when the page is missing or not archived
     * @throws AccessDeniedHttpException when the action is denied or the CSRF token is invalid
     *
     * @return RedirectResponse redirect to the page
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/unarchive', name: 'nowo_wiki_page_unarchive', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_unarchive'], methods: ['POST'])]
    public function unarchivePage(Request $request, string $spaceSlug, string $pageSlug): RedirectResponse
    {
        $this->denyUnlessFeature('archive');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->pageRepository->findBySlug($space, $pageSlug);
        // 1.14: a trashed page comes back with its deletion (the trash's Restore), never alone.
        if (!$page instanceof WikiPage || !$page->isArchived() || isset($this->trash?->trashedIds($space)[$page->getId()])) {
            throw new NotFoundHttpException('Page not found.');
        }

        $this->spaceGuard->requireReadablePage($user, $space, $page);
        $this->spaceGuard->requireGranted($user, WikiAction::Archive, $space, $page);
        if (!$this->isValidCsrf($request, 'wiki_unarchive_' . $page->getId())) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $refusal = $this->quota?->refusal(WikiQuotaCheckEvent::PAGE_UNARCHIVE, $user, $space, 1, 0, $page);
        if ($refusal !== null) {
            $this->addFlash('error', $refusal);

            return $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
        }

        try {
            $this->pageService->unarchive($page, $user);
        } catch (WikiPageInTrashException) {
            // 2.4 (audit ZHC-I-3): another request put it in the trash meanwhile; it comes back with its deletion only.
            throw new NotFoundHttpException('Page not found.');
        }

        return $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);
    }

    /**
     * Restores an old revision as a new revision (history stays append-only) after validating the CSRF token (1.9).
     *
     * @param Request $request current request (carries the CSRF token)
     * @param string $spaceSlug space slug from the route
     * @param string $pageSlug page slug from the route
     * @param int $revisionNumber number of the revision to restore
     *
     * @throws NotFoundHttpException when the page or the revision is missing
     * @throws AccessDeniedHttpException when the action is denied or the CSRF token is invalid
     *
     * @return Response redirect to the page, or 409 with a confirmation while the shared log holds unsaved updates
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/revisions/{revisionNumber}/restore', name: 'nowo_wiki_page_restore', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG, 'revisionNumber' => '\d+'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_restore'], methods: ['POST'])]
    public function restoreRevision(Request $request, string $spaceSlug, string $pageSlug, int $revisionNumber): Response
    {
        $this->denyUnlessFeature('edit');
        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $page  = $this->requirePage($user, $space, $pageSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Restore, $space, $page);

        // CSRF first: the revision lookup must not tell a forged request which revision numbers exist.
        if (!$this->isValidCsrf($request, 'wiki_restore_' . $page->getId())) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $revision = $this->revisionRepository->findByPageAndNumber($page, $revisionNumber);
        if (!$revision instanceof WikiPageRevision) {
            throw new NotFoundHttpException('Revision not found.');
        }

        // Audit HO-L3: a restore replaces the document, so it asks as a save outside the session does.
        try {
            if (!$this->saveUnlessItMustAsk($request, $page, false, fn (): WikiPageRevision => $this->pageService->restore($page, $revision, $user))) {
                return $this->restoreConflict($space, $page, $revisionNumber);
            }
        } catch (WikiRevisionCollisionException) {
            // Audit HO-L4: lost a race with another save. Nothing was written, and the person can press Restore again.
            $this->flash('error', 'wiki.page.error.restore_collision');

            return $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);
        }
        $this->flash('success', 'wiki.history.restored');

        return $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);
    }

    /**
     * Asks before a restore over unsaved updates (audit HO-L3): a page of its own, so no host template can hide the way
     * out. Its button posts the restore again with its token and {@see WikiCollabService::REPLACE_FIELD}.
     */
    private function restoreConflict(WikiSpace $space, WikiPage $page, int $revisionNumber): Response
    {
        $form = $this->container->get('form.factory')
            ->createNamed('', WikiPostActionType::class, null, [
                'action'        => $this->generateUrl($this->routes['page_restore']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug(), 'revisionNumber' => $revisionNumber]),
                'csrf_token_id' => 'wiki_restore_' . $page->getId(),
            ])
            ->add(WikiCollabService::REPLACE_FIELD, HiddenType::class, ['data' => '1'])
            ->createView();
        $history = isset($this->routes['page_history']) ? $this->generateUrl($this->routes['page_history']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]) : null;
        $pages   = $this->pages();

        return new Response(
            $this->renderView('@NowoWikiBundle/manage/page_restore_conflict.html.twig', $pages->context(['page' => $pages->restoreConflict($space, $page, $form, $history)])),
            Response::HTTP_CONFLICT,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * Searches pages within one space ({@code ?space=}) or across all accessible spaces ({@code ?q=} only).
     *
     * @param Request $request current request (reads the {@code q} and {@code space} query parameters)
     *
     * @return Response rendered search results page
     */
    #[Route(path: '/tools/wiki/search', name: 'nowo_wiki_search', options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'search'], methods: ['GET'])]
    public function search(Request $request): Response
    {
        $this->denyUnlessFeature('list');
        $user      = $this->requireUser();
        $query     = $request->query->getString('q');
        $spaceSlug = $request->query->getString('space');
        $results   = [];
        $space     = null;
        $spaces    = $this->readableSpaces($user);
        $global    = false;

        if ($spaceSlug !== '') {
            $space   = $this->requireAccessibleSpace($user, $spaceSlug);
            $results = $query !== '' ? $this->searchService->search($space, $query) : [];
        } elseif ($query !== '') {
            $results = $this->searchService->searchAcrossSpaces($spaces, $query);
            $global  = true;
        }

        // 1.12: with tenant_only every page lives under a tenant path, so there is no "all spaces" to pick: the space
        // stays a hidden field (the searched space). 1.21: the same with search.scope: space (WikiSearchScopeListener).
        $form = $this->createSearchForm(
            $this->tenantPaths?->isTenantOnly() === true || $request->attributes->has(WikiSearchScopeListener::ATTRIBUTE) ? null : $spaces,
            ['space' => $space?->getSlug(), 'q' => $query],
            ['space' => 'wiki-search-space', 'q' => 'wiki-search-q'],
        );

        return $this->renderPage('search', [
            'page'            => $this->pages()->search($form, $this->readableHits($user, $results), $query, $global),
            'query'           => $query,
            'global_search'   => $global,
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
        ]);
    }

    /**
     * Exports a space to Outline or Notion Markdown and streams it as a ZIP download (deleted after send).
     *
     * The archive always holds a README.md index of the pages the user may read (1.15.1: an empty space used to
     * yield no archive and a 500); the working directory, and the archive on failure, are removed on every path.
     *
     * @param Request $request current request (reads the {@code format} query parameter)
     * @param string $spaceSlug space slug from the route
     *
     * @throws NotFoundHttpException when import/export is disabled
     *
     * @return BinaryFileResponse ZIP attachment response
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/export', name: 'nowo_wiki_space_export', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_export'], methods: ['GET'])]
    public function exportSpace(Request $request, string $spaceSlug): BinaryFileResponse
    {
        $this->denyUnlessFeature('export');
        if (!$this->importExport['enabled']) {
            throw new NotFoundHttpException('Import/export is disabled.');
        }

        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Export, $space);
        $format = WikiInterchangeFormat::tryFrom($request->query->getString('format', WikiInterchangeFormat::Outline->value))
            ?? WikiInterchangeFormat::Outline;
        if ($format === WikiInterchangeFormat::Auto) {
            $format = WikiInterchangeFormat::Outline;
        }

        $workingDir = sys_get_temp_dir() . '/wiki-export-' . bin2hex(random_bytes(8));
        // @codeCoverageIgnoreStart
        if (!mkdir($workingDir, 0700, true) && !is_dir($workingDir)) {
            throw new RuntimeException('Unable to create export directory.');
        }
        // @codeCoverageIgnoreEnd

        $zipPath = sys_get_temp_dir() . '/wiki-export-' . $space->getSlug() . '-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $report = $this->documentExporter->export($space, $workingDir, $format, fn (array $pages): array => $this->visiblePages($user, $space, $pages));
            $this->archiveHelper->createZipFromDirectory($workingDir, $zipPath);
        } catch (Throwable $exception) {
            // @codeCoverageIgnoreStart
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            // @codeCoverageIgnoreEnd

            throw $exception;
        } finally {
            // @igor-ignore - HTTP handler delegates to services; no controller worker state.
            $this->archiveHelper->removeDirectory($workingDir);
        }

        // 2.7: the export is an access change of the space (who holds a copy of it).
        $this->accessEvents?->recordExport($space, $user, $format->value, $report->pagesExported);

        // Explicit Content-Type: BinaryFileResponse::prepare() would otherwise guess it via
        // symfony/mime, which is not a dependency of this bundle (500 when it is absent).
        $response = new BinaryFileResponse($zipPath, Response::HTTP_OK, ['Content-Type' => 'application/zip']);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $space->getSlug() . '-' . $format->value . '-export.zip',
        );
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * Imports an uploaded Outline/Notion ZIP export into a space and flashes the import report.
     *
     * Missing, oversized or non-ZIP uploads and importer validation errors are reported as error flashes.
     * 1.53 (lazy dialogs): a GET is the Import & export dialog's own page ({@see self::importExportPage()}).
     *
     * @param Request $request current request (import form submission with the uploaded archive)
     * @param string $spaceSlug space slug from the route
     *
     * @throws NotFoundHttpException when import/export is disabled
     * @throws AccessDeniedHttpException when the form or its CSRF token is invalid
     *
     * @return Response redirect to the space page (POST); the dialog's fragment or page (GET, 1.53)
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/import', name: 'nowo_wiki_space_import', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_import'], methods: ['GET', 'POST'])]
    public function importSpace(Request $request, string $spaceSlug): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->importExportPage($request, $spaceSlug);
        }
        $this->denyUnlessFeature('import');
        if (!$this->importExport['enabled']) {
            throw new NotFoundHttpException('Import/export is disabled.');
        }

        $user  = $this->requireUser();
        $space = $this->requireAccessibleSpace($user, $spaceSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Import, $space);

        $form = $this->createImportForm($space);
        if (!$this->isValidSubmittedForm($form, $request)) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $upload = $form->get('archive')->getData();
        if (!$upload instanceof UploadedFile) {
            return $this->rejectImport($request, $space, $form, 'wiki.import.missing_file');
        }

        if ($upload->getSize() > $this->importExport['max_upload_bytes']) {
            return $this->rejectImport($request, $space, $form, 'wiki.import.file_too_large');
        }

        $formatValue = $form->get('format')->getData();
        $format      = WikiInterchangeFormat::tryFrom(is_string($formatValue) ? $formatValue : '') ?? WikiInterchangeFormat::Auto;

        if (strtolower($upload->getClientOriginalExtension()) !== 'zip') {
            return $this->rejectImport($request, $space, $form, 'wiki.import.invalid_archive');
        }

        // 2.17.0: in a private directory, since copy() gives the file the mode of the umask.
        $uploadDir   = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(8));
        $zipTempPath = $uploadDir . '/archive.zip';
        // @igor-ignore - WikiArchiveHelper implements ResetInterface: its pending removals are cleared at every reset.
        if (!$this->archiveHelper->createPrivateDirectory($uploadDir) || !copy($upload->getPathname(), $zipTempPath)) {
            $this->archiveHelper->removeDirectory($uploadDir);

            return $this->rejectImport($request, $space, $form, 'wiki.import.invalid_archive');
        }

        try {
            // 1.21 (audit GV-M1): the host is asked for every Markdown document of the archive; a refusal writes nothing.
            // Read only when a listener exists: without one the archive is extracted once, as before.
            if ($this->quota?->isActive() === true) {
                $refusal = $this->quota->refusal(WikiQuotaCheckEvent::IMPORT, $user, $space, $this->documentImporter->countDocuments($zipTempPath, $format), (int) $upload->getSize());
                if ($refusal !== null) {
                    return $this->rejectImport($request, $space, $form, $refusal, true);
                }
            }

            // DJ-L1: pages the user may not read are never matched, updated or used as parents.
            $readable = $this->visiblePages($user, $space, $this->pageRepository->findActiveBySpace($space));
            $report   = $this->documentImporter->import(
                $space,
                $zipTempPath,
                $format,
                $user,
                $form->get('update_existing')->getData() === true,
                false,
                array_fill_keys(array_map(static fn (WikiPage $page): string => $page->getId(), $readable), true),
                // 2.11.0 (audit ZKU-I-1), JSON outline exports: and pages they may not edit are never updated or parents.
                array_fill_keys(array_map(
                    static fn (WikiPage $page): string => $page->getId(),
                    array_filter($readable, fn (WikiPage $page): bool => $this->spaceGuard->isGranted($user, WikiAction::Edit, $space, $page)),
                ), true),
            );
        } catch (WikiInterchangeException $exception) {
            // 1.41: a refused archive only (audit SH-L1): an ORM error is not reported as a bad archive.
            return $this->rejectImport($request, $space, $form, new TranslatableMessage('wiki.import.failed', ['%reason%' => $exception->getMessage()], WikiPages::DOMAIN));
        } finally {
            // @igor-ignore - Not shared worker service state.
            $this->archiveHelper->removeDirectory($uploadDir);
        }

        ($this->importEvents ?? $this->accessEvents)?->recordImportReport($space, $user, $format, $report);
        $this->flash('success', 'wiki.import.success');
        $this->flash('info', new TranslatableMessage('wiki.import.report', [
            '%created%' => $report->created,
            '%updated%' => $report->updated,
            '%skipped%' => $report->skipped,
            '%failed%'  => $report->failed,
        ], WikiPages::DOMAIN));
        // 2.11.0: the attachments of a JSON outline export.
        if ($report->attachmentsImported > 0 || $report->attachmentsSkipped > 0) {
            $this->flash('info', new TranslatableMessage('wiki.import.attachments_report', [
                '%imported%' => $report->attachmentsImported,
                '%skipped%'  => $report->attachmentsSkipped,
            ], WikiPages::DOMAIN));
        }

        foreach ($report->messages as $message) {
            $this->flash('warning', $message);
        }
        // 2.11.0 (audit ZKU-L-3): at most WikiImportReport::MAX_MESSAGES flashes; the rest is one line.
        if ($report->omittedMessages > 0) {
            $this->flash('warning', new TranslatableMessage('wiki.import.more_messages', ['%count%' => $report->omittedMessages], WikiPages::DOMAIN));
        }

        $done = $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);

        // Owner rule 2026-11-23: from the on-demand dialog the dialog closes and the page goes there (the report flashes follow).
        return $this->dialogs()->isDialog($request) ? $this->dialogs()->redirect($done->getTargetUrl(), request: $request) : $done;
    }

    /**
     * A refused import. From the on-demand dialog (`X-Nowo-Dialog: 1`) the reason is an error of the form, answered in place
     * (422, the dialog keeps the choice); any other request keeps the error flash and the redirect to the space.
     *
     * @param FormInterface<mixed> $form
     */
    private function rejectImport(Request $request, WikiSpace $space, FormInterface $form, string|TranslatableMessage $reason, bool $literal = false): Response
    {
        if (!$this->dialogs()->isDialog($request)) {
            // A host's quota refusal is a finished text, every other reason a catalogue message.
            $literal ? $this->addFlash('error', $reason) : $this->flash('error', $reason);

            return $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
        }

        if ($literal) {
            $text = is_string($reason) ? $reason : $reason->getMessage();
        } else {
            $message = is_string($reason) ? new TranslatableMessage($reason, [], WikiPages::DOMAIN) : $reason;
            $text    = $this->translator instanceof TranslatorInterface ? $message->trans($this->translator) : $message->getMessage();
        }
        $form->addError(new FormError($text));
        $user = $this->requireUser();
        $can  = ['create' => false, 'import' => true, 'export' => $this->accessChecker->canExport($user) && $this->spaceGuard->grants($user, $space)['export']];

        return $this->dialogs()->fragment($this->render($this->pages()->template('import_export_form'), [
            'import_form'   => $form->createView(),
            'export_links'  => $this->pages()->exportLinks($space, $can),
            'bundle'        => WikiPages::BUNDLE,
            'dialog'        => true,
            'actions_order' => $this->importExportActionsOrder,
        ], new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY, ['Cache-Control' => 'private, no-store'])));
    }

    /**
     * 1.53 (lazy dialogs): GET of the import route, the Import & export dialog's own page (`web_ui.import_export:
     * dialog`): its fragment for the dialog (X-Nowo-Dialog: 1), the full page otherwise (no JavaScript, a deep link).
     * The decision of the space page that shows the dialog: the space readable, import/export on, and the user may
     * import or export there (404 / 403 otherwise); the import form only for users who may import. The import itself
     * (POST) is unchanged: CSRF, the rights again, the flashes and the redirect to the space.
     */
    private function importExportPage(Request $request, string $spaceSlug): Response
    {
        $this->denyUnlessFeature('list');
        if (!$this->importExport['enabled'] || !$this->importExportDialog()) {
            throw new NotFoundHttpException('Not found.');
        }
        $user        = $this->requireUser();
        $space       = $this->requireAccessibleSpace($user, $spaceSlug);
        $permissions = $this->spaceGuard->grants($user, $space);
        $can         = [
            'create' => false,
            'import' => $this->accessChecker->canImport($user) && $permissions['import'],
            'export' => $this->accessChecker->canExport($user) && $permissions['export'],
        ];
        $pages = $this->pages();
        $links = $pages->exportLinks($space, $can);
        if (!$can['import'] && $links === []) {
            throw new AccessDeniedHttpException('Access denied.');
        }
        $vars = [
            'import_form'  => $can['import'] ? $this->createImportForm($space)->createView() : null,
            'export_links' => $links,
            'bundle'       => WikiPages::BUNDLE,
        ];
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($this->dialogs()->isDialog($request)) {
            return $this->dialogs()->fragment($this->render($pages->template('import_export_form'), $vars + ['dialog' => true, 'actions_order' => $this->importExportActionsOrder], new Response(null, Response::HTTP_OK, $headers)));
        }

        return $this->dialogs()->fragment($this->renderPage('import_export', $vars + [
            'page'            => $pages->importExport($space),
            'dialog'          => false,
            'actions_order'   => $this->importExportActionsOrder,
            'form_template'   => $pages->template('import_export_form'),
            'space_href'      => $this->generateUrl($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]),
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
        ], null, $headers));
    }

    /**
     * Shows the AI question form and, on a valid POST, asks the AI assistant and renders its answer and sources.
     *
     * Assistant failures are rendered as an error message instead of being rethrown.
     *
     * @param Request $request current request (reads {@code q} and {@code space} from the body or query)
     *
     * @throws AccessDeniedHttpException when a POST carries an invalid CSRF token
     * @throws NotFoundHttpException when the AI is disabled (no {@code ai_ask} route)
     *
     * @return Response rendered AI question page
     */
    #[Route(path: '/tools/wiki/ask', name: 'nowo_wiki_ai_ask', options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'ai_ask'], methods: ['GET', 'POST'])]
    public function askAi(Request $request): Response
    {
        // 1.19.1: the route is not registered while nowo_wiki.ai.enabled is false; a host that routes here anyway gets 404.
        if (!isset($this->routes['ai_ask'])) {
            throw new NotFoundHttpException('Wiki AI is disabled.');
        }
        $this->denyUnlessFeature('ai');
        $user      = $this->requireUser();
        $spaces    = $this->readableSpaces($user, WikiAction::AskAi);
        $question  = trim($request->request->getString('q', $request->query->getString('q')));
        $spaceSlug = $request->request->getString('space', $request->query->getString('space'));
        $space     = null;
        $answer    = null;
        $sources   = [];
        $error     = null;

        if ($spaceSlug !== '') {
            $space = $this->requireAccessibleSpace($user, $spaceSlug);
            $this->spaceGuard->requireGranted($user, WikiAction::AskAi, $space);
        }

        if (!$this->aiAssistant->isAvailable()) {
            $error = 'wiki.ai.unavailable';
        } elseif ($request->isMethod('POST')) {
            if (!$this->isValidSubmittedForm($this->createAiAskForm($spaces, [], []), $request)) {
                throw new AccessDeniedHttpException('Invalid CSRF token.');
            }

            if ($question === '') {
                $error = 'wiki.ai.empty_question';
            } else {
                try {
                    $result  = $this->aiAssistant->ask($user, $question, $space);
                    $answer  = $result->answer;
                    $sources = $result->sources;
                } catch (Throwable) {
                    $error = 'wiki.ai.error';
                }
            }
        }

        $pages = $this->pages();
        // 1.53 (lazy dialogs): the AI dialog of the index loads this page and posts inside it; the question, the error
        // and the answer re-render in the dialog (200 fragment).
        if ($this->dialogs()->isDialog($request)) {
            return $this->dialogs()->fragment($this->render('@NowoWikiBundle/manage/_ai_ask_form.html.twig', [
                'form' => $this->createAiAskForm(
                    $spaces,
                    ['space' => $space?->getSlug(), 'q' => $question],
                    ['space' => 'wiki-ai-modal-space', 'q' => 'wiki-ai-modal-question'],
                    ['autofocus' => true],
                )->createView(),
                'question' => $question,
                'answer'   => $answer,
                'sources'  => $pages->hits($this->readableHits($user, $sources)),
                'error'    => $error,
                'bundle'   => WikiPages::BUNDLE,
            ], new Response(null, Response::HTTP_OK, ['Cache-Control' => 'private, no-store'])));
        }

        return $this->dialogs()->fragment($this->renderPage('ai_ask', [
            'page' => $pages->aiAsk($this->createAiAskForm(
                $spaces,
                ['space' => $space?->getSlug(), 'q' => $question],
                ['space' => 'wiki-ai-space', 'q' => 'wiki-ai-question'],
            )->createView(), $answer !== null),
            'question'        => $question,
            'answer'          => $answer,
            'sources'         => $pages->hits($this->readableHits($user, $sources)),
            'error'           => $error,
            'routes'          => $this->routes,
            'dashboard_route' => $this->dashboardRoute,
            'csrf_token_id'   => WikiAiAskType::CSRF_TOKEN_ID,
        ]));
    }

    /**
     * GET search filter (flat {@code space} / {@code q}); {@code $spaces === null} renders the space as a hidden field.
     *
     * @param list<WikiSpace>|null $spaces
     * @param array<string, mixed> $data
     * @param array<string, string> $ids
     */
    private function createSearchForm(?array $spaces, array $data, array $ids, bool $queryRequired = true, bool $allSpaces = true): FormView
    {
        return $this->createForm(WikiSearchType::class, $data, [
            'action'         => $this->generateUrl($this->routes['search']['name']),
            'space_choices'  => $spaces === null ? null : $this->spaceChoices($spaces),
            'element_ids'    => $ids,
            'query_required' => $queryRequired,
            'all_spaces'     => $allSpaces,
        ])->createView();
    }

    /**
     * AI question form (flat {@code space} / {@code q} / {@code _token}).
     *
     * @param list<WikiSpace> $spaces
     * @param array<string, mixed> $data
     * @param array<string, string> $ids
     * @param array<string, mixed> $questionAttr
     *
     * @return FormInterface<mixed>
     */
    private function createAiAskForm(array $spaces, array $data, array $ids, array $questionAttr = []): FormInterface
    {
        return $this->createForm(WikiAiAskType::class, $data, [
            'action'        => isset($this->routes['ai_ask']) ? $this->generateUrl($this->routes['ai_ask']['name']) : '',
            'space_choices' => $this->spaceChoices($spaces),
            'element_ids'   => $ids,
            'question_attr' => $questionAttr,
        ]);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function createImportForm(WikiSpace $space): FormInterface
    {
        return $this->createForm(WikiImportType::class, null, [
            'action'        => $this->generateUrl($this->routes['space_import']['name'], ['spaceSlug' => $space->getSlug()]),
            'csrf_token_id' => 'wiki_import_' . $space->getId(),
        ]);
    }

    /**
     * @param list<WikiSpace> $spaces
     *
     * @return array<string, string> slug => name
     */
    private function spaceChoices(array $spaces): array
    {
        $choices = [];
        foreach ($spaces as $item) {
            $choices[$item->getSlug()] = $item->getName();
        }

        return $choices;
    }

    /**
     * Adds a flash message in the bundle domain: a key (or a text printed as given when the catalogue has no entry for
     * it) or a {@see TranslatableMessage} with parameters (1.12). With the translator it is stored translated, so any
     * host layout prints it without knowing the domain; without one the {@see TranslatableMessage} itself is stored, so
     * a layout that prints flashes through the {@code trans} filter still translates it (never a bare key string).
     */
    private function flash(string $type, string|TranslatableMessage $message): void
    {
        $message = is_string($message) ? new TranslatableMessage($message, [], WikiPages::DOMAIN) : $message;
        $this->addFlash($type, $this->translator instanceof TranslatorInterface ? $message->trans($this->translator) : $message);
    }

    /**
     * The catalogue message of a page create error ({@see WikiPageService} refuses an empty, invalid or duplicate slug); any
     * other reason is wrapped in {@code wiki.page.error.save_failed} (1.12).
     */
    private function pageErrorMessage(InvalidArgumentException $exception): TranslatableMessage
    {
        $key = self::PAGE_ERROR_KEYS[$exception->getMessage()] ?? null;

        return $key !== null
            ? new TranslatableMessage($key, [], WikiPages::DOMAIN)
            : new TranslatableMessage('wiki.page.error.save_failed', ['%reason%' => $exception->getMessage()], WikiPages::DOMAIN);
    }

    private function denyUnlessFeature(string $feature): void
    {
        if ($this->allowUnauthenticated) {
            return;
        }

        $user = $this->currentUser();

        $allowed = match ($feature) {
            'list'    => $this->accessChecker->canList($user),
            'create'  => $this->accessChecker->canCreate($user),
            'edit'    => $this->accessChecker->canEdit($user),
            'history' => $this->accessChecker->canViewHistory($user),
            'archive' => $this->accessChecker->canArchive($user),
            'ai'      => $this->accessChecker->canAskAi($user),
            'import'  => $this->accessChecker->canImport($user),
            'export'  => $this->accessChecker->canExport($user),
            default   => $this->accessChecker->canAccess($user),
        };

        if (!$allowed) {
            throw new AccessDeniedHttpException('Access denied.');
        }
    }

    private function requireUser(): UserInterface
    {
        $user = $this->currentUser();
        if (!$user instanceof UserInterface) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        return $user;
    }

    private function currentUser(): ?UserInterface
    {
        if ($this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted()) {
            return null;
        }

        $user = $this->getUser();

        return $user instanceof UserInterface ? $user : null;
    }

    private function requireAccessibleSpace(UserInterface $user, string $spaceSlug): WikiSpace
    {
        return $this->spaceGuard->requireSpace($user, $spaceSlug);
    }

    /**
     * Restore buttons of the listed revisions, keyed by revision number (none for the current one, none without
     * {@see WikiAction::Restore}).
     *
     * @param list<WikiPageRevision> $revisions
     *
     * @return array<int|string, FormView>
     */
    private function restoreForms(UserInterface $user, WikiSpace $space, WikiPage $page, array $revisions): array
    {
        if (!isset($this->routes['page_restore']) || !$this->spaceGuard->isGranted($user, WikiAction::Restore, $space, $page)) {
            return [];
        }

        $currentId = $page->getCurrentRevision()?->getId();
        $older     = array_filter($revisions, static fn (WikiPageRevision $revision): bool => $revision->getId() !== $currentId);

        return $this->postActionForms(array_values($older), fn (WikiPageRevision $revision): array => [
            $revision->getRevisionNumber(),
            $this->generateUrl($this->routes['page_restore']['name'], [
                'spaceSlug'      => $space->getSlug(),
                'pageSlug'       => $page->getSlug(),
                'revisionNumber' => $revision->getRevisionNumber(),
            ]),
            'wiki_restore_' . $page->getId(),
        ]);
    }

    /**
     * One {@see WikiPostActionType} view per item.
     *
     * @template T of object
     *
     * @param list<T> $items
     * @param callable(T): array{0: int|string, 1: string, 2: string} $describe key, action URL and CSRF token id
     *
     * @return array<int|string, FormView>
     */
    private function postActionForms(array $items, callable $describe): array
    {
        $forms = [];
        foreach ($items as $item) {
            [$key, $action, $tokenId] = $describe($item);
            $forms[$key]              = $this->container->get('form.factory')
                ->createNamed('', WikiPostActionType::class, null, ['action' => $action, 'csrf_token_id' => $tokenId])
                ->createView();
        }

        return $forms;
    }

    /**
     * Copy to new page forms of the listed revisions (1.15, `history.timeline`), for users who may create pages.
     *
     * @param list<WikiPageRevision> $revisions
     *
     * @return array<int|string, FormView>
     */
    private function copyForms(UserInterface $user, WikiSpace $space, WikiPage $page, array $revisions): array
    {
        if (!$this->timeline instanceof WikiHistoryTimeline || !isset($this->routes['page_version_copy']) || !$this->accessChecker->canCreate($user)
            || !$this->spaceGuard->isGranted($user, WikiAction::Create, $space)) {
            return [];
        }

        return $this->postActionForms($revisions, fn (WikiPageRevision $revision): array => [
            $revision->getRevisionNumber(),
            $this->generateUrl($this->routes['page_version_copy']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug(), 'revisionNumber' => $revision->getRevisionNumber()]),
            WikiHistoryController::copyTokenId($revision),
        ]);
    }

    /**
     * The CSRF form of the editor's "Reset collaboration" action (1.13), when co-editing is on.
     */
    private function collabResetForm(WikiSpace $space, WikiPage $page): ?FormView
    {
        if (!$this->collab instanceof WikiCollabService || !isset($this->routes['page_collab'])) {
            return null;
        }

        return $this->postActionForms([$page], fn (WikiPage $item): array => [
            0,
            $this->generateUrl($this->routes['page_collab']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $item->getSlug(), 'action' => 'reset']),
            WikiCollabService::resetTokenId($item),
        ])[0];
    }

    /**
     * Body of the page view: the revision rendered for the viewer (1.13, Milkdown dialect) or its stored HTML.
     *
     * @param array<string, string> $links 2.12.0: set to the page links the render resolved for the viewer (URL => page id)
     */
    private function revisionBody(?WikiPageRevision $revision, array &$links = []): string
    {
        if (!$revision instanceof WikiPageRevision) {
            return '';
        }
        if (!$this->bodyRenderer instanceof WikiRevisionBodyRenderer) {
            return $revision->getContentHtml();
        }
        $body  = $this->bodyRenderer->bodyWithLinks($revision);
        $links = $body['links'];

        return $body['html'];
    }

    /**
     * Revision format written by the page form: Markdown with `editor.type: markdown` (1.11) or `milkdown` (1.13), HTML
     * otherwise.
     */
    private function editorFormat(): string
    {
        return Configuration::storesMarkdown($this->editor['type'] ?? Configuration::EDITOR_TIPTAP)
            ? WikiPageRevision::FORMAT_MARKDOWN
            : WikiPageRevision::FORMAT_HTML;
    }

    /**
     * Body shown in the page form: the HTML for the Tiptap editor (the render cache of a Markdown revision), the
     * Markdown for a Markdown editor (an HTML revision converted, saved as Markdown on the next save) (1.11).
     */
    private function editorBody(?WikiPageRevision $revision): string
    {
        if (!$revision instanceof WikiPageRevision) {
            return '';
        }

        if ($this->editorFormat() === WikiPageRevision::FORMAT_HTML) {
            return $revision->getContentHtml();
        }

        return $revision->getContentMarkdown() ?? $this->markdownConverter->htmlToMarkdown($revision->getContentHtml());
    }

    /**
     * The configured page editor (`tiptap`, `markdown` or `milkdown`): the edit template loads the Tiptap script only for
     * `tiptap` (1.13.1).
     */
    private function editorType(): string
    {
        return $this->editor['type'] ?? Configuration::EDITOR_TIPTAP;
    }

    /**
     * Editor options of {@see WikiPageFormType} from `nowo_wiki.editor`.
     *
     * @return array{tiptap_config: string, editor_type: string, markdown_form_type: string|null}
     */
    private function pageFormOptions(): array
    {
        return [
            'tiptap_config'      => $this->editor['tiptap_config'],
            'editor_type'        => $this->editorType(),
            'markdown_form_type' => $this->editor['markdown_form_type'] ?? null,
            'icon_field'         => $this->pageIconFieldEnabled(),
            // 1.39: the text field or the IconSelector picker, with the accepted prefixes (emoji included when allowed).
            'icon_field_type'    => $this->pageIconFieldType(),
            'icon_field_options' => ['allowed_prefixes' => $this->iconPicker['page']['prefixes'] ?? WikiSpaceIcon::DEFAULT_PREFIXES],
        ];
    }

    /**
     * TiptapEditorType options of the page editor: the upload hook when attachments are enabled, then whatever the
     * host adds through {@see WikiEvents::EDITOR_OPTIONS}.
     *
     * @return array<string, mixed>
     */
    private function editorOptions(UserInterface $user, WikiSpace $space, ?WikiPage $page): array
    {
        $options = [];
        if ($page instanceof WikiPage && $this->attachments['enabled'] && isset($this->routes['attachment_upload'])) {
            $options['upload_url'] = $this->generateUrl($this->routes['attachment_upload']['name'], [
                'spaceSlug' => $space->getSlug(),
                'pageSlug'  => $page->getSlug(),
            ]);
            $options['upload_csrf_token'] = $this->container->get('security.csrf.token_manager')
                ->getToken(WikiAttachmentController::csrfTokenId($page))->getValue();
        }

        // 1.13: co-editing (only on the edit form of an existing page, which already required the edit permission).
        if ($page instanceof WikiPage && $this->collab instanceof WikiCollabService && isset($this->routes['page_collab'])) {
            $url                      = $this->generateUrl($this->routes['page_collab']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug(), 'action' => 'state']);
            $options['collaboration'] = $this->collab->editorOptions($page, $user, substr($url, 0, -strlen('/state')));
        }

        // 1.40: stable heading ids and the link picker (Milkdown >= 1.18); a host listener below may still change them.
        if ($this->linkPickerOptions instanceof WikiLinkPickerEditorOptions) {
            $options = $this->linkPickerOptions->apply($options, $space);
        }

        if (!$this->eventDispatcher instanceof EventDispatcherInterface) {
            return $options;
        }

        $event = new WikiEditorOptionsEvent($space, $page, $user, $options);
        $this->eventDispatcher->dispatch($event, WikiEvents::EDITOR_OPTIONS);

        return $event->options;
    }

    /**
     * Builds the page tree of a space from at most {@code pagination.max_tree_pages} active pages the user may read
     * ({@see WikiAction::View} per page: a hidden page and the pages under it stay out of the tree).
     *
     * 2.19 (`tree.lazy`, `$lazy`): the open part of the tree ({@see WikiTreeLazyLoader::skeleton()}) and the lazy result
     * as the third element; the "Move" form's parents keep the whole capped tree.
     *
     * @return array{0: list<array{page: WikiPage, children: list<mixed>}>, 1: bool, 2: WikiLazyTree|null} tree, whether pages were left out, the lazy result
     */
    private function buildTree(UserInterface $user, WikiSpace $space, ?WikiPage $current = null, bool $lazy = false): array
    {
        if ($lazy && $this->lazyTree instanceof WikiTreeLazyLoader && $this->treeState instanceof WikiTreeStateStoreInterface) {
            $open = $this->lazyTree->skeleton($user, $space, $this->treeState->expanded($user, $space), $current, $this->pageNavPosition() !== null);

            return [$open->tree, $open->truncated, $open];
        }
        $max     = max(1, $this->pagination['max_tree_pages']);
        $visible = $this->visiblePages($user, $space, $this->pageRepository->findActiveBySpace($space, $max + 1));

        // The truncation flag counts readable pages only, so it does not reveal that hidden pages exist.
        return [$this->pageTreeBuilder->build(array_slice($visible, 0, $max)), count($visible) > $max, null];
    }

    /**
     * 1.30 (`web_ui.page_header.path: card`): the space, then the ancestors of the page from the root to its parent.
     * An ancestor the user may not read ({@see WikiAction::View}) has neither label nor link, so neither its title
     * nor its slug reaches the page. A parent cycle stops the walk.
     *
     * @return list<array{label: string|null, href: string|null}>
     */
    private function pagePath(UserInterface $user, WikiSpace $space, WikiPage $page): array
    {
        $ancestors = [];
        $seen      = [$page->getId() => true];
        for ($parent = $page->getParent(); $parent instanceof WikiPage && !isset($seen[$parent->getId()]); $parent = $parent->getParent()) {
            $seen[$parent->getId()] = true;
            $readable               = $this->spaceGuard->isGranted($user, WikiAction::View, $space, $parent);
            $ancestors[]            = [
                'label' => $readable ? $parent->getTitle() : null,
                // Audit MG-2-L4: an archived ancestor (its view is a 404) is plain text.
                'href' => $readable && !$parent->isArchived() ? $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $parent->getSlug()]) : null,
            ];
        }
        $root = ['label' => $space->getName(), 'href' => isset($this->routes['space']) ? $this->generateUrl($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]) : null];

        return [$root, ...array_reverse($ancestors)];
    }

    /**
     * 1.30 (`web_ui.children`): the direct sub-pages of the page the user may read, not archived, in tree order, at
     * most `pagination.max_tree_pages`. Audit MG-2-L1: the cap applies to readable pages: batches of cap + 1 are read
     * until cap + 1 readable ones are found or the children run out, so `truncated` (more than the cap) is honest and
     * the usual case is one query; at most {@see self::CHILDREN_MAX_BATCHES} batches (MG-2-L5), after which, or when a
     * batch brings no new page, the list is marked truncated. Without {@see WikiPageChildrenFinderInterface} the children come from the space's
     * first `max_tree_pages` + 1 active pages, the tree's own bound (audit MG-2-L3); `truncated` is then also set when
     * that list was capped.
     *
     * @return array{items: list<array{label: string, href: string}>, truncated: bool}
     */
    private function pageChildren(UserInterface $user, WikiSpace $space, WikiPage $page): array
    {
        $limit    = max(1, $this->pagination['max_tree_pages']);
        $readable = fn (WikiPage $child): bool => !$child->isArchived() && $this->spaceGuard->isGranted($user, WikiAction::View, $space, $child);
        $found    = [];
        $capped   = false;
        if ($this->pageRepository instanceof WikiPageChildrenFinderInterface) {
            // Audit MG-2-L5/L6: at most CHILDREN_MAX_BATCHES queries, ids deduplicated (offset paging over a total order
            // in the bundle's finder, but a host finder may ignore the offset or repeat rows): a batch that brings no
            // new page, or the batch cap, stops the walk and marks the list truncated.
            $seen = [];
            for ($batchNo = 0;; ++$batchNo) {
                if ($batchNo === self::CHILDREN_MAX_BATCHES) {
                    $capped = true;

                    break;
                }
                $batch = $this->pageRepository->findActiveChildren($page, $limit + 1, $batchNo * ($limit + 1));
                $new   = 0;
                foreach ($batch as $child) {
                    if (isset($seen[$child->getId()])) {
                        continue;
                    }
                    $seen[$child->getId()] = true;
                    ++$new;
                    if ($readable($child)) {
                        $found[] = $child;
                    }
                }
                if (count($found) > $limit || count($batch) <= $limit) {
                    break;
                }
                if ($new === 0) {
                    $capped = true;

                    break;
                }
            }
        } else {
            $pages  = $this->pageRepository->findActiveBySpace($space, $limit + 1);
            $capped = count($pages) > $limit;
            $found  = array_values(array_filter(
                $pages,
                static fn (WikiPage $child): bool => $child->getParent()?->getId() === $page->getId() && $readable($child),
            ));
        }
        $items = [];
        foreach (array_slice($found, 0, $limit) as $child) {
            $items[] = [
                'label' => $child->getTitle(),
                'href'  => $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $child->getSlug()]),
            ];
        }

        return ['items' => $items, 'truncated' => $capped || count($found) > $limit];
    }

    /**
     * Pages the user may read with all their ancestors ({@see WikiAction::View} on each page and each parent): a
     * hidden page hides its whole sub-tree. Shared by the sidebar tree and the space export. Input order kept.
     *
     * @param list<WikiPage> $pages
     *
     * @return list<WikiPage>
     */
    private function visiblePages(UserInterface $user, WikiSpace $space, array $pages): array
    {
        /** @var array<string, bool> $decisions page id => readable with its ancestors */
        $decisions = [];
        $visible   = function (WikiPage $page) use (&$visible, &$decisions, $user, $space): bool {
            $id = $page->getId();
            if (!isset($decisions[$id])) {
                $decisions[$id] = false; // a parent cycle resolves to hidden
                $parent         = $page->getParent();
                $decisions[$id] = $this->spaceGuard->isGranted($user, WikiAction::View, $space, $page)
                    && (!$parent instanceof WikiPage || $visible($parent));
            }

            return $decisions[$id];
        };

        return array_values(array_filter($pages, $visible));
    }

    /**
     * Spaces of the user that the space checker lets them view ({@see WikiAction::View} per space), and optionally
     * also the given action (e.g. {@see WikiAction::AskAi} for a question across spaces).
     *
     * @return list<WikiSpace>
     */
    private function readableSpaces(UserInterface $user, ?WikiAction $action = null): array
    {
        return array_values(array_filter(
            $this->spaceAccessResolver->listSpacesForUser($user),
            fn (WikiSpace $space): bool => $this->spaceGuard->isGranted($user, WikiAction::View, $space)
                && (!$action instanceof WikiAction || $this->spaceGuard->isGranted($user, $action, $space)),
        ));
    }

    /**
     * Search hits / AI sources the user may read ({@see WikiAction::View} on the hit's own space, its page and every
     * ancestor, 1.13.2).
     *
     * @param list<array{page: WikiPage, space: WikiSpace, excerpt: string}> $hits
     *
     * @return list<array{page: WikiPage, space: WikiSpace, excerpt: string}>
     */
    private function readableHits(UserInterface $user, array $hits): array
    {
        $decisions = [];

        return array_values(array_filter($hits, function (array $hit) use ($user, &$decisions): bool {
            return $this->spaceGuard->isPageReadable($user, $hit['space'], $hit['page'], $decisions);
        }));
    }

    private function treeSearchHref(WikiSpace $space): ?string
    {
        return isset($this->routes['search']) ? $this->generateUrl($this->routes['search']['name'], ['space' => $space->getSlug()]) : null;
    }

    /**
     * The layout variables of the read view around the page (1.33: also the edit form with `web_ui.edit_view.layout:
     * read`): the sidebar tree (capped, readable pages only), its UiKit tree (`tree.enabled`) and rail
     * (`web_ui.tree_rail`), the space icon, the page icon (1.38) and the in-wiki path (`page_header.path: card`).
     *
     * @return array<string, mixed>
     */
    private function readLayoutVars(UserInterface $user, WikiSpace $space, WikiPage $page, bool $newPageMenu = false, bool $pageView = false, ?WikiViewerScope $scope = null): array
    {
        [$tree, $truncated, $lazy] = $this->buildTree($user, $space, $page, true);
        $nodes                     = $this->pages()->tree($space, $tree, $page->getSlug());
        $vars                      = [
            'tree'             => $nodes,
            'tree_truncated'   => $truncated,
            'max_tree_pages'   => $this->pagination['max_tree_pages'],
            'tree_search_href' => $this->treeSearchHref($space),
            'space_icon'       => $space->getIcon(),
            // 1.38: the page's icon, shown before its title in the content card.
            'page_icon' => $page->getIcon(),
        ];
        $treeUi = $this->treeUi($user, $space, $nodes, $lazy);
        if ($treeUi !== null) {
            // 1.35: the "New page above / below / as child" menu of the tree (web_ui.new_page_dialog, page view).
            $vars['tree_ui'] = $newPageMenu ? $this->withNewPageMenu($user, $space, $treeUi, $tree) : $treeUi;
            // 1.39 (tree.context_menu): the page view's tree menu replaces the 1.35 new-page menu.
            if ($pageView && $this->treeContextMenu) {
                $vars = $this->withTreeMenu($user, $space, $treeUi, $tree, $newPageMenu) + $vars;
            }
        }
        // 1.29 (web_ui.tree_rail): the tree card folds to a rail.
        if ($this->treeRail instanceof WikiTreeRail) {
            $vars['tree_rail'] = $this->treeRail->rail($this->currentRequest(), $user, $space);
        }
        // 1.30 (web_ui.page_header.path: card): the in-wiki path above the body, hidden ancestors without a name.
        if (($this->layout['path'] ?? 'none') === 'card') {
            $vars['page_path'] = $this->pagePath($user, $space, $page);
        }
        // 1.45: the viewer's favourites and recently viewed pages above the tree (the current page is not a "recent").
        $quick = $this->quickAccessVars($scope ?? $this->viewerScope($user, $space), $page);
        if ($quick !== null) {
            $vars['quick_access'] = $quick;
        }
        // 1.39 (web_ui.page_nav): previous / next page from the tree just built (readable active pages, no query).
        $nav = $this->pageNav($space, $tree, $page, $lazy);
        if ($nav !== null) {
            $vars['page_nav'] = $nav;
        }

        return $vars;
    }

    /**
     * 1.45 (audit VC-9): the scope of the per-viewer lists of one view (the current tenant's readable spaces), or null
     * when favourites, recents and backlinks are all off.
     */
    private function viewerScope(UserInterface $user, WikiSpace $space): ?WikiViewerScope
    {
        return $this->readableSpaces?->forView($user, $space);
    }

    /**
     * 1.45: a HEAD request or a browser prefetch / prerender (`Sec-Purpose: prefetch`, `Purpose: prefetch`,
     * `X-Moz: prefetch`, `X-Purpose: preview`) is not a visit.
     */
    private function isPrefetch(?Request $request): bool
    {
        if (!$request instanceof Request || $request->isMethod('HEAD')) {
            return $request instanceof Request;
        }
        foreach (['Sec-Purpose', 'Purpose', 'X-Moz', 'X-Purpose'] as $header) {
            $value = strtolower((string) $request->headers->get($header, ''));
            if (str_contains($value, 'prefetch') || str_contains($value, 'preview')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 1.45: the sidebar's Favourites and Recently viewed sections of the viewer ({@see WikiQuickAccess}: filtered for the
     * view's scope before they are cut), each item `{id, title, icon, href, space, current}` (`id`: 2.18 the page id of
     * a favourite, for its removal through `favourite_remove`; null for a recent); null when both features are off. The
     * links are the router's: with `tenant_paths` they are each tenant's own routes. 2.18 (#601): the favourites come
     * from the favourite store (`favourites.store`) through {@see WikiQuickAccess::favouriteLinks()}.
     *
     * @return array{favourites: list<array{id: string|null, title: string, icon: string|null, href: string, space: string, current: bool}>|null, recents: list<array{id: string|null, title: string, icon: string|null, href: string, space: string, current: bool}>|null}|null
     */
    private function quickAccessVars(?WikiViewerScope $scope, ?WikiPage $current): ?array
    {
        $quick = $this->quickAccess;
        if (!$quick instanceof WikiQuickAccess || !$scope instanceof WikiViewerScope || !isset($this->routes['page_view'])) {
            return null;
        }
        $items = fn (array $rows): array => array_values(array_map(fn (WikiPageVisit $row): array => [
            'id'      => null,
            'title'   => $row->getPage()->getTitle(),
            'icon'    => $row->getPage()->getIcon(),
            'href'    => $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $row->getPage()->getSpace()->getSlug(), 'pageSlug' => $row->getPage()->getSlug()]),
            'space'   => $row->getPage()->getSpace()->getName(),
            'current' => $current instanceof WikiPage && $row->getPage()->getId() === $current->getId(),
        ], $rows));

        $favourites = $quick->favouritesEnabled() ? array_map(static fn (WikiReadablePageLink $link): array => [
            'id'      => $link->id,
            'title'   => $link->title,
            'icon'    => $link->icon,
            'href'    => $link->url,
            'space'   => $link->spaceTitle,
            'current' => $current instanceof WikiPage && $link->id === $current->getId(),
        ], $quick->favouriteLinks($scope)) : null;

        return [
            'favourites' => $favourites,
            'recents'    => $quick->recentsEnabled() ? $items($quick->recents($scope, $current)) : null,
        ];
    }

    /**
     * 1.45 (`favourites.enabled`): the page view's favourite toggle (whether the page is a favourite and its CSRF form
     * posting the opposite), or null without favourites, the route or a user id.
     *
     * @return array{active: bool, form: FormView}|null
     */
    private function favouriteAction(UserInterface $user, WikiSpace $space, WikiPage $page): ?array
    {
        $quick = $this->quickAccess;
        if (!$quick instanceof WikiQuickAccess || !isset($this->routes['page_favourite']) || !$quick->canKeepFavourites($user)) {
            return null;
        }
        $active = $quick->isFavourite($user, $page);
        $form   = $this->container->get('form.factory')
            ->createNamed('', WikiFavouriteType::class, null, [
                'action'        => $this->generateUrl($this->routes['page_favourite']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]),
                'csrf_token_id' => WikiFavouriteController::tokenId($page),
                'favourite'     => $active ? '0' : '1',
            ])
            ->createView();

        return ['active' => $active, 'form' => $form];
    }

    /**
     * 1.39 (`web_ui.page_nav`): the previous and next page in the tree's reading order ({@see WikiPageNav}), with title,
     * icon and link; null when the option is off or the page has no neighbour in the loaded tree.
     *
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree the sidebar tree of {@see self::buildTree()}
     *
     * @return array{position: string, prev: array{title: string, icon: string|null, href: string}|null, next: array{title: string, icon: string|null, href: string}|null}|null
     */
    private function pageNav(WikiSpace $space, array $tree, WikiPage $page, ?WikiLazyTree $lazy = null): ?array
    {
        $position = $this->pageNavPosition();
        if ($position === null) {
            return null;
        }
        $link = fn (?WikiPage $neighbour): ?array => $neighbour instanceof WikiPage ? [
            'title' => $neighbour->getTitle(),
            'icon'  => $neighbour->getIcon(),
            'href'  => $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $neighbour->getSlug()]),
        ] : null;
        // 2.19 (tree.lazy): the nearest readable pages of the reading-order window (the tree is only its open part).
        $neighbours = $lazy instanceof WikiLazyTree ? ['prev' => $lazy->prev, 'next' => $lazy->next] : WikiPageNav::neighbours($tree, $page);
        $prev       = $link($neighbours['prev']);
        $next       = $link($neighbours['next']);

        return $prev === null && $next === null ? null : ['position' => $position, 'prev' => $prev, 'next' => $next];
    }

    /** 1.39 (`web_ui.page_nav`): top, bottom or both, or null when off (or without the page view route). */
    private function pageNavPosition(): ?string
    {
        $position = $this->layout['page_nav'] ?? 'none';

        return is_string($position) && in_array($position, ['top', 'bottom', 'both'], true) && isset($this->routes['page_view']) ? $position : null;
    }

    /**
     * 1.33 (`web_ui.edit_view.layout: read`): the read view's layout variables for the edit form of a page; none with
     * the form layout (the default).
     *
     * @return array<string, mixed>
     */
    private function editLayoutVars(UserInterface $user, WikiSpace $space, WikiPage $page): array
    {
        return ($this->layout['edit_layout'] ?? 'form') === 'read' ? $this->readLayoutVars($user, $space, $page) : [];
    }

    /**
     * The UiKit tree of the sidebar (1.14), or null without `tree.enabled` (the 1.13 nested list).
     *
     * @param list<array{id: string, title: string, icon: string|null, href: string, current: bool, current_path: bool, space: string, children: list<mixed>}> $nodes
     *
     * 2.19 (`tree.lazy`, `$lazy`): the rows get the UiKit 2.89 keys ({@see WikiLazyTreeUi::decorate()}) and the tree the
     * `lazy_actions` of its JSON rows.
     *
     * @return array{nodes: list<array<string, mixed>>, attr: array<string, bool|string>, movable: bool, lazy_actions?: array<string, string>|null}|null
     */
    private function treeUi(UserInterface $user, WikiSpace $space, array $nodes, ?WikiLazyTree $lazy = null): ?array
    {
        if (!$this->treeState instanceof WikiTreeStateStoreInterface || !isset($this->routes['space_tree'])) {
            return null;
        }

        $pages   = $this->pages();
        $movable = $this->mover instanceof WikiPageMover && $this->accessChecker->canEdit($user) && $this->canMoveIn($user, $space);
        $token   = $this->container->get('security.csrf.token_manager')->getToken(WikiTreeController::csrfTokenId($space))->getValue();

        $ui = [
            'nodes'   => $pages->uiTree($nodes, $this->treeState->expanded($user, $space)),
            'attr'    => $pages->treeAttributes($space, $token, $movable),
            'movable' => $movable,
        ];
        if ($lazy instanceof WikiLazyTree && $this->lazyTreeUi instanceof WikiLazyTreeUi && isset($this->routes['space_tree_children'])) {
            $ui['nodes']                       = $this->lazyTreeUi->decorate($user, $space, $ui['nodes'], $lazy, $movable, fn (string $id): string => $this->generateUrl($this->routes['space_tree_children']['name'], ['spaceSlug' => $space->getSlug(), 'parent' => $id]));
            $ui['attr']['data-wiki-tree-lazy'] = true;
            // The menu of the JSON rows: the same «…» button (readers get no menu, see withTreeMenu()).
            $ui['lazy_actions'] = null;
        }

        return $ui;
    }

    /**
     * Parents a page may move under (1.14): the readable pages of the tree the user may edit, minus the page and its
     * descendants, in tree order, with a label indented by depth.
     *
     * @return array<string, array{page: WikiPage, label: string}>
     */
    private function moveParents(UserInterface $user, WikiSpace $space, WikiPage $page): array
    {
        [$tree]  = $this->buildTree($user, $space);
        $choices = [];
        $walk    = function (array $nodes, int $depth) use (&$walk, &$choices, $user, $space, $page): void {
            foreach ($nodes as $node) {
                /** @var array{page: WikiPage, children: list<array{page: WikiPage, children: list<mixed>}>} $node */
                if ($node['page'] === $page) {
                    continue;
                }
                if ($this->spaceGuard->isGranted($user, WikiAction::Edit, $space, $node['page'])) {
                    $choices[$node['page']->getId()] = ['page' => $node['page'], 'label' => str_repeat('— ', $depth) . $node['page']->getTitle()];
                }
                $walk($node['children'], $depth + 1);
            }
        };
        $walk($tree, 0);

        return $choices;
    }

    /** The current request (null outside one). */
    /**
     * 1.31 (web_ui.breadcrumb_current_label, BreadcrumbKit >= 2.17): the BreadcrumbKit crumb of the page view on the
     * edit, history, compare and move pages is named after the page ({@see WikiBreadcrumbParentLabel}). Called after
     * the viewer passed the page's checks; the title rides on the request being handled, nothing is kept here.
     * 1.33: with the action's route key (its {@see WikiRouteLoader::ROUTE_KEY_OPTION}), so that a tenant copy of the
     * route (`<name_prefix>nowo_wiki_page_edit`) is recognised as well.
     *
     * @param 'page_diff'|'page_edit'|'page_history'|'page_move' $routeKey
     */
    private function nameParentCrumb(?Request $request, WikiPage $page, string $routeKey): void
    {
        if ($request instanceof Request && ($this->layout['breadcrumb_current_label'] ?? false) === true && $this->breadcrumbCurrentLabel instanceof BreadcrumbCurrentLabelInterface) {
            WikiBreadcrumbParentLabel::remember($request, $page->getTitle(), $routeKey);
        }
    }

    /** 1.53 (lazy dialogs): the UiKit remote dialog answers (the host's header names when UiKit is wired). */
    private function dialogs(): RemoteDialogResponder
    {
        return $this->remoteDialogs ?? new RemoteDialogResponder();
    }

    /** 1.53: `web_ui.import_export: dialog`. */
    private function importExportDialog(): bool
    {
        return $this->pages()->hasImportExportDialog() && isset($this->routes['space_import']);
    }

    /**
     * 1.53 (lazy dialogs): the form of the tree menu's "Change icon" (`tree-icon`) or "Move to…" (`tree-move`) dialog,
     * the fragment the dialog loads when it opens. Exactly the decision of {@see self::withTreeMenu()} that offers the
     * entry (the tree menu on, the edit role and Edit on the space; the icon field, or a movable tree): 403 otherwise,
     * 404 for another name. The writes stay the tree endpoints' (CSRF, same origin, the page checked again).
     */
    private function treeMenuDialog(UserInterface $user, WikiSpace $space, string $dialog): Response
    {
        if (!in_array($dialog, ['tree-icon', 'tree-move'], true)) {
            throw new NotFoundHttpException('Not found.');
        }
        $treeUi = $this->treeContextMenu && isset($this->routes['space_tree']) ? $this->treeUi($user, $space, []) : null;
        $edit   = $treeUi !== null && $this->accessChecker->canEdit($user) && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space);
        $icon   = $edit && $this->pageIconFieldEnabled();
        $move   = $edit && ($treeUi['movable'] ?? false);
        if (!($dialog === 'tree-icon' ? $icon : $move)) {
            throw new AccessDeniedHttpException('Access denied.');
        }
        $form = $dialog === 'tree-icon'
            ? $this->createFormBuilder(['icon' => null], ['csrf_protection' => false, 'translation_domain' => WikiPages::DOMAIN])
                ->add('icon', $this->pageIconFieldType(), ['label' => 'wiki.page.icon', 'help' => 'wiki.page.icon_help', 'allowed_prefixes' => $this->iconPicker['page']['prefixes'] ?? WikiSpaceIcon::DEFAULT_PREFIXES])
                ->getForm()
            // 1.41: the "Move to…" dialog's parent field; its choices come from the tree's parents endpoint.
            : $this->createFormBuilder(['parent' => null], ['csrf_protection' => false, 'translation_domain' => WikiPages::DOMAIN])
                ->add('parent', ChoiceType::class, ['label' => 'wiki.tree.move_parent', 'required' => true, 'choices' => [], 'attr' => ['data-wiki-tree-move-parent' => true]])
                ->getForm();

        return $this->dialogs()->fragment($this->render('@NowoWikiBundle/manage/_tree_menu_form.html.twig', [
            'form'   => $form->createView(),
            'kind'   => $dialog === 'tree-icon' ? 'icon' : 'move',
            'bundle' => WikiPages::BUNDLE,
        ], new Response(null, Response::HTTP_OK, ['Cache-Control' => 'private, no-store'])));
    }

    private function currentRequest(): ?Request
    {
        $stack = $this->container->has('request_stack') ? $this->container->get('request_stack') : null;

        return $stack instanceof RequestStack ? $stack->getCurrentRequest() : null;
    }

    /**
     * View models of the pages: the injected factory, else one built from the router and the configured templates.
     */
    private function pages(): WikiPageFactory
    {
        return $this->pageFactory ?? new WikiPageFactory(
            $this->container->get('router'),
            $this->routes,
            new WikiPages($this->templates['layout'] ?? null, $this->templates),
            $this->dashboardRoute,
        );
    }

    /**
     * Renders a page template (`web_ui.templates.<page>` override, else the bundle one) with the shared variables.
     *
     * A submitted, invalid form answers 422 (as AbstractController::render() does for a FormInterface variable).
     *
     * @param array<string, mixed> $vars
     * @param FormInterface<mixed>|null $form form of the page
     * @param array<string, string> $headers response headers
     */
    private function renderPage(string $page, array $vars, ?FormInterface $form = null, array $headers = [], ?int $status = null): Response
    {
        $pages   = $this->pages();
        $invalid = $form instanceof FormInterface && $form->isSubmitted() && !$form->isValid();

        return new Response(
            $this->renderView($pages->template($page), $pages->context($vars)),
            $status ?? ($invalid ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK),
            $headers,
        );
    }

    /**
     * Returns the active page of the slug the user may read; a missing, archived or hidden page answers 404 alike.
     *
     * @throws NotFoundHttpException when the page is missing, archived or {@see WikiAction::View} is denied on it or on
     *                               one of its ancestors (1.13.2)
     */
    private function requirePage(UserInterface $user, WikiSpace $space, string $pageSlug): WikiPage
    {
        $page = $this->pageRepository->findBySlug($space, $pageSlug);
        if (!$page instanceof WikiPage || $page->isArchived()) {
            throw new NotFoundHttpException('Page not found.');
        }

        $this->spaceGuard->requireReadablePage($user, $space, $page);

        return $page;
    }
}
