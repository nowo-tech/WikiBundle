<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Ui;

use DateTimeInterface;
use Nowo\UiKitBundle\Listing\SortRequest;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\AreaNav;
use Nowo\UiKitBundle\View\AreaNavItem;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\Crumb;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\ShowPage;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Link\WikiLinkedObject;
use Nowo\WikiBundle\Member\WikiMemberBadge;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Template\WikiTemplateSummary;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unshift;
use function count;
use function is_array;

/**
 * Builds the UiKit view models of the wiki pages (REQ-UI-003): page headers (title, intro, actions, breadcrumbs, back
 * link), columns, value-free rows, row actions (POST + CSRF FormViews behind a Confirm for restore / archive), the
 * pagination and the empty states, plus the value-free data of the wiki-specific regions (page tree, archived pages,
 * "Used in", search hits). Templates never receive an entity through a view model: rows and tree nodes are plain
 * arrays of strings, booleans and URLs. The controller and the page contract test share it, so the test renders exactly
 * the view models the application gets. Stateless: safe in worker mode.
 *
 * @phpstan-type TreeNode array{id: string, title: string, icon: string|null, href: string, current: bool, current_path: bool, space: string, children: list<mixed>}
 * @phpstan-type UiTreeNode array{id: string, label: string, page_icon: string|null, href: string, current: bool, expanded: bool, children: list<mixed>}
 * @phpstan-type SourceNode array{page: WikiPage, children: list<mixed>}
 * @phpstan-type Hit array{page: WikiPage, space: WikiSpace, excerpt: string}
 */
final readonly class WikiPageFactory
{
    /** Id of the AI question dialog of the index (opened by the header action). */
    public const AI_DIALOG_ID = 'nowo-wiki-ai-dialog';

    /** 1.21: id of the Import & export dialog of the space home (`web_ui.import_export: dialog`). */
    public const IMPORT_EXPORT_DIALOG_ID = 'nowo-wiki-import-export-dialog';

    /**
     * 1.53 (lazy dialogs): the attribute that makes a UiKit dialog opener (`dialogId` + `href`) load its page as a
     * remote form dialog (`X-Nowo-Dialog: 1`, posted in place, 422 re-rendered, 204 + X-Nowo-Redirect followed).
     */
    private const REMOTE_DIALOG = ['data-nowo-ui-dialog-form' => true];

    /** Formats of the space export links. */
    public const EXPORT_FORMATS = ['outline', 'notion'];

    /**
     * 1.18 (Beacon spec 177): default icon of each page tab (`web_ui.tab_icons`), so the tab row follows the host's tab
     * style (text / icon and text / icon only). An icon name of the UiKit `icon` component (`tabler:*` renders with the
     * `ux_icon` or `tabler-icons` set, else the label alone).
     */
    public const TAB_ICONS = [
        'page'    => 'tabler:file-text',
        'edit'    => 'tabler:pencil',
        'history' => 'tabler:history',
    ];

    /**
     * @param array<string, array{path: string, name: string}> $routes `nowo_wiki.routes` (route key => path / name)
     * @param string|null $dashboardRoute `nowo_wiki.dashboard_route` (a "Back to dashboard" header action)
     * @param array<string, string|null> $tabIcons 1.18 `web_ui.tab_icons` (page | edit | history => icon name; null or
     *                                             '' = no icon on that tab)
     * @param bool $importExportDialog 1.21 `web_ui.import_export: dialog`: one header action opens the Import & export
     *                                 dialog instead of the export actions (and the import card)
     * @param bool $compactHeader 1.29 `web_ui.page_header.layout: compact`: the page view's header actions use the
     *                            UiKit `split` layout (icon buttons, one primary, a "more" menu) beside the inline tabs
     * @param bool $tabsToolbar 1.31 `web_ui.page_header.tabs: toolbar`: the edit form of a page has no back link and no
     *                          space intro (Back to page is in its toolbar), and Reset collaboration is a danger item of
     *                          the "more" menu (UiKit `split` layout)
     * @param bool $metaInCard 1.31 `web_ui.page_meta: card`: the page view leaves the revision out of the scaffold meta
     *                         (the template prints it as the content card's footer line)
     * @param array{current_tab?: string, back?: string} $editToolbar 1.33 `web_ui.page_header.edit_toolbar`:
     *                                                                current_tab `hidden` leaves the Edit tab out of the
     *                                                                edit form; back `view` adds a "View page" icon button
     */
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private array $routes,
        private WikiPages $pages = new WikiPages(),
        private ?string $dashboardRoute = null,
        private array $tabIcons = self::TAB_ICONS,
        private bool $importExportDialog = false,
        private bool $compactHeader = false,
        private bool $tabsToolbar = false,
        private bool $metaInCard = false,
        private array $editToolbar = [],
        private ?WikiDateFormatterInterface $dateFormatter = null,
    ) {
    }

    /**
     * Template of a page: the `web_ui.templates.<page>` override, else the bundle template.
     */
    public function template(string $page): string
    {
        return $this->pages->template($page);
    }

    /**
     * Page variables plus the shared ones (legacy layout bridge).
     *
     * @param array<string, mixed> $vars
     *
     * @return array<string, mixed>
     */
    public function context(array $vars): array
    {
        return $this->pages->context($vars);
    }

    /**
     * Wiki index: the spaces of the current page as a list (name, slug), Search / Ask AI / dashboard in the header,
     * the global search form in the filters region.
     *
     * @param list<WikiSpace> $spaces spaces of the current page
     */
    public function index(array $spaces, ?Pagination $pagination, FormView $searchForm, bool $canAskAi): ListPage
    {
        $actions = [];
        if ($canAskAi && $this->has('ai_ask')) {
            // 1.53 (lazy dialogs): a link to the ask page, whose fragment the dialog loads when it opens.
            $actions[] = new Action('custom', WikiPages::label('wiki.ai.title'), $this->url('ai_ask'), variant: 'primary', attributes: ['data-testid' => 'wiki-ai-open', ...self::REMOTE_DIALOG], dialogId: self::AI_DIALOG_ID);
        }
        $actions = [...$actions, ...$this->dashboardActions()];

        $rows = [];
        foreach ($spaces as $space) {
            $rows[] = [
                'id'   => $space->getSlug(),
                'name' => $space->getName(),
                'slug' => $space->getSlug(),
                'icon' => $space->getIcon(),
                'href' => $this->url('space', ['spaceSlug' => $space->getSlug()]),
            ];
        }

        return new ListPage(
            header: new PageHeader(WikiPages::label('wiki.index.title'), WikiPages::label('wiki.index.intro'), $actions),
            columns: [
                new Column('name', WikiPages::label('wiki.index.name'), required: true),
                new Column('slug', WikiPages::label('wiki.index.slug'), priority: 2),
            ],
            rows: $rows,
            filters: $searchForm,
            rowActions: static fn (array $row): array => [Action::view((string) $row['href'], WikiPages::label('wiki.index.open'))],
            pagination: $pagination,
            empty: new EmptyState(null, WikiPages::label('wiki.index.empty')),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-spaces'],
            actionsLabel: WikiPages::label('wiki.index.actions'),
            filtersSubmit: new Action('filter', WikiPages::label('wiki.search.submit'), variant: 'primary'),
        );
    }

    /**
     * Space home: New page / exports in the header; the template renders the tree, the search and import forms and the
     * archived pages ({@see self::archived()}).
     *
     * @param array{create: bool, import: bool, export: bool} $can what the user may do in the space
     */
    public function space(WikiSpace $space, array $can): ShowPage
    {
        $actions = [];
        if ($can['create'] && $this->has('page_new')) {
            $actions[] = new Action('create', WikiPages::label('wiki.space.new_page'), $this->url('page_new', ['spaceSlug' => $space->getSlug()]), variant: 'primary', attributes: ['data-testid' => 'wiki-new-page']);
        }
        $exports = $this->exportLinks($space, $can);
        if ($this->importExportDialog && ($exports !== [] || $can['import'])) {
            // 1.21: one secondary action; the dialog (space template, nowo_ui_modals) holds the exports and the import form.
            // 1.53 (lazy dialogs): a link to the dialog's own page (GET of the import route), loaded when it opens.
            $actions[] = new Action('custom', WikiPages::label('wiki.import_export.title'), $this->has('space_import') ? $this->url('space_import', ['spaceSlug' => $space->getSlug()]) : null, attributes: ['data-testid' => 'wiki-import-export-open', ...self::REMOTE_DIALOG], dialogId: self::IMPORT_EXPORT_DIALOG_ID);
        } elseif (!$this->importExportDialog) {
            foreach ($exports as $export) {
                $actions[] = new Action('export', WikiPages::label($export['label']), $export['href']);
            }
        }
        // 1.14: the trash of the space, for users who may delete pages (`trash.enabled`).
        if (($can['trash'] ?? false) && $this->has('space_trash')) {
            $actions[] = new Action('view', WikiPages::label('wiki.trash.title'), $this->url('space_trash', ['spaceSlug' => $space->getSlug()]), attributes: ['data-testid' => 'wiki-trash']);
        }

        return new ShowPage(
            header: new PageHeader(
                $space->getName(),
                // 1.12: "or create one" only for users who may create pages.
                WikiPages::label($can['create'] ? 'wiki.space.pick_page' : 'wiki.space.pick_page_read_only'),
                [...$actions, ...$this->dashboardActions()],
                $this->crumbs($space),
            ),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-space'],
        );
    }

    /**
     * The space export links (Outline, Notion) for a user who may export, else none.
     *
     * @param array{export?: bool} $can what the user may do in the space
     *
     * @return list<array{format: string, label: string, href: string}> label = catalogue key of the bundle domain
     */
    public function exportLinks(WikiSpace $space, array $can): array
    {
        if (!($can['export'] ?? false) || !$this->has('space_export')) {
            return [];
        }

        $links = [];
        foreach (self::EXPORT_FORMATS as $format) {
            $links[] = ['format' => $format, 'label' => 'wiki.export.' . $format, 'href' => $this->url('space_export', ['spaceSlug' => $space->getSlug(), 'format' => $format])];
        }

        return $links;
    }

    /**
     * Page view: Save version / Move / Delete / Archive (POST + CSRF behind a Confirm) in the header, the tab row
     * (Page / Edit / History, {@see self::pageTabs()}), revision meta; the template renders the tree, the sanitized
     * content and "Used in". 1.25 (WK-6): Edit and History are only tabs (until 1.24 they were header actions too).
     *
     * @param array{edit: bool, history: bool, move?: bool, new_page_dialog?: bool} $can what the user may do on the page (1.14: move; 1.35:
     *                                                                                   new_page_dialog = "New page" in the actions, opening the dialog)
     * @param FormView|null $archiveForm CSRF form of the archive action (null = no archive action)
     * @param FormView|null $deleteForm CSRF form of the Delete action (1.14 trash; null = no Delete action)
     * @param array{active: bool, form: FormView}|null $favourite 1.45 (`favourites.enabled`): whether the page is a
     *                                                            favourite and the form that toggles it (null = no action)
     * @param FormView|null $saveAsTemplate 2.19: the CSRF form of Save as template (null = no action)
     */
    public function pageView(WikiSpace $space, WikiPage $page, array $can, ?FormView $archiveForm = null, ?FormView $deleteForm = null, ?array $favourite = null, ?FormView $saveAsTemplate = null): ShowPage
    {
        $params = ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()];
        $tabs   = $this->pageTabs($space, $page, $can, 'page');
        // 1.25 (WK-6): Edit and History are tabs of the tab row (1.16, same rights), never header actions as well.
        $actions = [];
        // 1.45: Add to / Remove from favourites (POST + CSRF, no confirm: it is undone with one click), first.
        if ($favourite !== null && $this->has('page_favourite')) {
            $actions[] = new Action(
                'custom',
                WikiPages::label($favourite['active'] ? 'wiki.favourites.remove' : 'wiki.favourites.add'),
                $this->url('page_favourite', $params),
                method: 'POST',
                variant: 'secondary',
                attributes: ['data-testid' => 'wiki-favourite', 'data-wiki-favourite' => $favourite['active'] ? 'on' : 'off'],
                form: $favourite['form'],
            );
        }
        // 1.35 (web_ui.new_page_dialog): "New page" opens the new-page dialog. 1.53 (lazy dialogs): a link to the
        // new-page form, whose fragment the dialog loads when it opens (the full page without JavaScript).
        if ($can['new_page_dialog'] ?? false) {
            $actions[] = new Action('create', WikiPages::label('wiki.space.new_page'), $this->has('page_new') ? $this->url('page_new', ['spaceSlug' => $space->getSlug()]) : null, attributes: ['data-testid' => 'wiki-new-page', ...self::REMOTE_DIALOG], dialogId: WikiNewPageMenu::DIALOG_ID);
        }
        // 1.15: Save version names the current revision (history.timeline, editors).
        if (($can['version'] ?? false) && $this->has('page_version_save')) {
            $actions[] = new Action('create', WikiPages::label('wiki.history.save_version'), $this->url('page_version_save', $params), attributes: ['data-testid' => 'wiki-save-version']);
        }
        // 2.19 (templates.enabled): Save as template, for the space's template managers (POST + CSRF behind a Confirm
        // that says every template user of the space will see the content (audit ZWC I-3), then the edit form).
        if ($saveAsTemplate instanceof FormView && $this->has('page_save_as_template')) {
            $actions[] = new Action(
                'create',
                WikiPages::label('wiki.template.save_as'),
                $this->url('page_save_as_template', $params),
                method: 'POST',
                confirm: new Confirm(
                    WikiPages::label('wiki.template.save_as_confirm_title'),
                    WikiPages::label('wiki.template.save_as_confirm_message', ['%title%' => $page->getTitle()]),
                    WikiPages::label('wiki.template.save_as'),
                    cancelLabel: WikiPages::label('wiki.action.cancel'),
                ),
                variant: 'secondary',
                attributes: ['data-testid' => 'wiki-save-as-template'],
                form: $saveAsTemplate,
            );
        }
        if (($can['move'] ?? false) && $this->has('page_move')) {
            // 1.29 compact header: Move, Delete and Archive close the "more" menu in the danger style, each with its verb icon.
            $actions[] = $this->compactHeader
                ? new Action('move', WikiPages::label('wiki.tree.move'), $this->url('page_move', $params), variant: 'danger', attributes: ['data-testid' => 'wiki-move'])
                : new Action('edit', WikiPages::label('wiki.tree.move'), $this->url('page_move', $params), attributes: ['data-testid' => 'wiki-move']);
        }
        // 1.14: Delete moves the page and its sub-pages to the trash (POST + CSRF behind a Confirm).
        if ($deleteForm instanceof FormView && $this->has('page_delete')) {
            $actions[] = new Action(
                'delete',
                WikiPages::label('wiki.trash.delete'),
                $this->url('page_delete', $params),
                method: 'POST',
                confirm: new Confirm(
                    WikiPages::label('wiki.trash.delete_confirm_title'),
                    WikiPages::label('wiki.trash.delete_confirm_message', ['%title%' => $page->getTitle()]),
                    WikiPages::label('wiki.trash.delete'),
                    cancelLabel: WikiPages::label('wiki.action.cancel'),
                ),
                attributes: ['data-testid' => 'wiki-delete'],
                form: $deleteForm,
            );
        }
        if ($archiveForm instanceof FormView && $this->has('page_archive')) {
            $actions[] = new Action(
                $this->compactHeader ? 'archive' : 'delete',
                WikiPages::label('wiki.page.archive'),
                $this->url('page_archive', $params),
                method: 'POST',
                confirm: new Confirm(
                    WikiPages::label('wiki.page.archive_confirm_title'),
                    WikiPages::label('wiki.page.archive_confirm_message', ['%title%' => $page->getTitle()]),
                    WikiPages::label('wiki.page.archive'),
                    cancelLabel: WikiPages::label('wiki.action.cancel'),
                ),
                variant: $this->compactHeader ? 'danger' : null,
                form: $archiveForm,
            );
        }

        $revision = $page->getCurrentRevision();
        $meta     = [];
        if ($revision instanceof WikiPageRevision && !$this->metaInCard) {
            $meta[] = new DetailItem(WikiPages::label('wiki.page.revision'), 'v' . $revision->getRevisionNumber());
            $meta[] = new DetailItem(WikiPages::label('wiki.page.updated'), $this->date($revision->getCreatedAt()));
        }

        return new ShowPage(
            header: (new PageHeader($page->getTitle(), $space->getName(), $actions, $this->crumbs($space, $page), actionsLayout: $this->compactHeader ? 'split' : 'toolbar'))->withTabs($tabs),
            meta: $meta,
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-page'],
        );
    }

    /**
     * Page create (no page) / edit form: title + Tiptap content, Save, Cancel back to the page (or the space).
     */
    /**
     * @param array{history?: bool} $can 1.16: what the user may do on the page (the History tab of an existing page)
     * @param array<string, string> $formAttributes extra `<form>` attributes
     */
    public function pageForm(WikiSpace $space, ?WikiPage $page, FormView $form, ?FormView $collabResetForm = null, array $can = [], array $formAttributes = []): FormPage
    {
        $back = $page instanceof WikiPage
            ? $this->url('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()])
            : $this->url('space', ['spaceSlug' => $space->getSlug()]);
        $actions = [];
        // 1.31 (page_header.tabs: toolbar): the edit form of a page shows its toolbar (Back to page / Edit / History);
        // the back link and the space intro would repeat it.
        $toolbar = $this->tabsToolbar && $page instanceof WikiPage;
        // 1.13: co-editing — the editor's explicit reset of the shared session (POST + CSRF behind a confirm).
        if ($page instanceof WikiPage && $collabResetForm instanceof FormView) {
            $actions[] = new Action(
                'delete',
                WikiPages::label('wiki.collab.reset'),
                (string) ($collabResetForm->vars['action'] ?? ''),
                method: 'POST',
                confirm: new Confirm(
                    WikiPages::label('wiki.collab.reset_confirm_title'),
                    WikiPages::label('wiki.collab.reset_confirm_message'),
                    WikiPages::label('wiki.collab.reset'),
                    cancelLabel: WikiPages::label('wiki.action.cancel'),
                ),
                // 1.31: a danger item at the end of the "more" menu (UiKit split layout), not a large button.
                variant: $toolbar ? 'danger' : null,
                attributes: ['data-testid' => 'wiki-collab-reset'],
                form: $collabResetForm,
            );
        }

        $tabs = null;
        if ($page instanceof WikiPage) {
            // 1.16 (B-Q1): the edit view of an existing page gets the tab row (Edit is the current tab); 1.33
            // (edit_toolbar.current_tab: hidden) without the Edit tab.
            $tabs = $this->pageTabs($space, $page, ['edit' => ($this->editToolbar['current_tab'] ?? 'shown') !== 'hidden', 'history' => $can['history'] ?? false], 'edit');
            // 1.33 (edit_toolbar.back: view): a "View page" icon button (UiKit `view` icon); with the tabs in the toolbar it
            // replaces "Back to page" ({@see WikiTabActions}), else it opens the header actions.
            if (($this->editToolbar['back'] ?? 'none') === 'view') {
                if ($toolbar) {
                    $tabs = new AreaNav(array_map(static fn (AreaNavItem $item): AreaNavItem => ($item->attributes['data-testid'] ?? null) === 'wiki-tab-page'
                        ? new AreaNavItem($item->label, $item->href, $item->active, $item->attributes + [WikiTabActions::BACK_VIEW_ATTRIBUTE => 'view'], $item->icon)
                        : $item, $tabs->items), $tabs->label, $tabs->attributes);
                } else {
                    array_unshift($actions, new Action('view', WikiPages::label('wiki.action.view_page'), $back, variant: 'neutral', attributes: ['data-testid' => 'wiki-edit-view-page'], display: 'icon'));
                }
            }
        }

        return new FormPage(
            header: new PageHeader(
                $page instanceof WikiPage ? WikiPages::label('wiki.page.edit_title', ['%title%' => $page->getTitle()]) : WikiPages::label('wiki.page.new'),
                $toolbar ? null : $space->getName(),
                $actions,
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label($page instanceof WikiPage ? 'wiki.page.edit' : 'wiki.page.new')),
                tabs: $tabs,
                back: $toolbar ? null : new BackLink($back, WikiPages::label('wiki.action.back'), 'wiki-back'),
                actionsLayout: $toolbar ? 'split' : 'toolbar',
            ),
            form: $form,
            submitLabel: WikiPages::label('wiki.form.save'),
            cancelHref: $back,
            cancelLabel: WikiPages::label('wiki.action.cancel'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-page-form'],
            formAttributes: $formAttributes,
        );
    }

    /**
     * The confirmation of a restore while the shared session has unsaved changes (audit HO-L3).
     */
    public function restoreConflict(WikiSpace $space, WikiPage $page, FormView $form, ?string $cancelHref): FormPage
    {
        return new FormPage(
            header: new PageHeader(
                WikiPages::label('wiki.collab.restore_conflict_title'),
                WikiPages::label('wiki.collab.restore_conflict_message'),
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label('wiki.collab.restore_conflict_title')),
            ),
            form: $form,
            submitLabel: WikiPages::label('wiki.collab.conflict_replace'),
            cancelHref: $cancelHref,
            cancelLabel: WikiPages::label('wiki.action.cancel'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-collab-restore-conflict'],
        );
    }

    /**
     * The tab row of the read and edit views (1.16, B-Q1): Page (always), Edit (`can.edit`), History (`can.history`);
     * the current view is the active tab (`aria-current="page"`). Rendered at the secondary level, with the comments
     * toggle at the end of the same row when the viewer may see comments. 1.18: each tab carries its icon
     * (`web_ui.tab_icons`, {@see self::TAB_ICONS}).
     *
     * @param array{edit?: bool, history?: bool} $can what the user may do on the page
     * @param string $current page | edit | history (1.30: the history view's toolbar buttons, `page_header.tabs: toolbar`)
     */
    public function pageTabs(WikiSpace $space, WikiPage $page, array $can, string $current): AreaNav
    {
        $params = ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()];
        $items  = [new AreaNavItem(WikiPages::label('wiki.tabs.page'), $this->url('page_view', $params), $current === 'page', ['data-testid' => 'wiki-tab-page'], $this->tabIcon('page'))];
        if (($can['edit'] ?? false) && $this->has('page_edit')) {
            $items[] = new AreaNavItem(WikiPages::label('wiki.tabs.edit'), $this->url('page_edit', $params), $current === 'edit', ['data-testid' => 'wiki-tab-edit'], $this->tabIcon('edit'));
        }
        if (($can['history'] ?? false) && $this->has('page_history')) {
            $items[] = new AreaNavItem(WikiPages::label('wiki.tabs.history'), $this->url('page_history', $params), $current === 'history', ['data-testid' => 'wiki-tab-history'], $this->tabIcon('history'));
        }

        return new AreaNav($items, WikiPages::label('wiki.tabs.label'));
    }

    /**
     * Version history: revision number and date per row, Compare (diff with the next older revision) and Restore
     * (POST + CSRF behind a Confirm) per row, paginated.
     *
     * @param list<WikiPageRevision> $revisions revisions of the current page, newest first
     * @param WikiPageRevision|null $older first revision of the next page (compare target of the last row)
     * @param array<int|string, FormView> $restoreForms revision number => CSRF restore form
     * @param array<int, array{author: string, avatar?: string|null, named?: bool, label: string|null, saves: int, deleted?: bool, badges?: list<WikiMemberBadge>, channel?: string|null, actor_label?: string|null}>|null $timeline 1.15
     *                                                                                                                                                                                                                               timeline rows per revision number (null: the 1.14 list); 1.16: `avatar` / `named`; 1.26: `deleted`
     * @param array<int|string, FormView> $copyForms 1.15 Copy to new page forms per revision number
     */
    public function history(WikiSpace $space, WikiPage $page, array $revisions, ?WikiPageRevision $older, array $restoreForms, ?Pagination $pagination, ?array $timeline = null, array $copyForms = []): ListPage
    {
        $params  = ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()];
        $rows    = [];
        $actions = [];
        foreach ($revisions as $index => $revision) {
            $number = $revision->getRevisionNumber();
            $row    = [
                'id'      => $number,
                'number'  => 'v' . $number,
                'created' => $this->date($revision->getCreatedAt()),
                // 2.6: the instant itself, for <time datetime>.
                'created_at' => $revision->getCreatedAt(),
                'current'    => $revision->getId() === $page->getCurrentRevision()?->getId(),
            ];
            // 1.15 (`history.timeline`): named version, author and the size of the session on its newest row.
            if ($timeline !== null) {
                $entry = $timeline[$number] ?? ['author' => '', 'avatar' => null, 'named' => false, 'label' => null, 'saves' => 0, 'deleted' => false];
                $row += [
                    'label'  => $entry['label'] ?? '',
                    'author' => $entry['author'],
                    // 1.16: the author's picture, only beside a real name (else no avatar at all: avatar contract §11).
                    'author_named'  => $entry['named'] ?? false,
                    'author_avatar' => $entry['avatar'] ?? '',
                    // 1.26: the author's account was deleted (the template shows "Former person").
                    'author_deleted' => $entry['deleted'] ?? false,
                    // Spec 234: the host's badges (WikiMemberBadge value objects, printed escaped) and where the
                    // write came from (channel and actor label, '' when not recorded).
                    'author_badges'      => $entry['badges'] ?? [],
                    'author_channel'     => $entry['channel'] ?? '',
                    'author_actor_label' => $entry['actor_label'] ?? '',
                    // Rows hold scalars: the count of saves (2 or more) on the newest row of a session.
                    'session' => $entry['saves'] > 1 ? $entry['saves'] : '',
                ];
            }
            $rows[]   = $row;
            $previous = $revisions[$index + 1] ?? $older;
            $row      = [];
            if ($previous instanceof WikiPageRevision && $this->has('page_diff')) {
                $row[] = new Action('view', WikiPages::label('wiki.history.diff'), $this->url('page_diff', $params + ['from' => $previous->getRevisionNumber(), 'to' => $number]));
            }
            if (isset($copyForms[$number]) && $this->has('page_version_copy')) {
                $row[] = new Action('create', WikiPages::label('wiki.history.copy'), $this->url('page_version_copy', $params + ['revisionNumber' => $number]), method: 'POST', attributes: ['data-testid' => 'wiki-version-copy'], form: $copyForms[$number]);
            }
            if (isset($restoreForms[$number]) && $this->has('page_restore')) {
                $row[] = new Action(
                    'restore',
                    WikiPages::label('wiki.history.restore'),
                    $this->url('page_restore', $params + ['revisionNumber' => $number]),
                    method: 'POST',
                    confirm: new Confirm(
                        WikiPages::label('wiki.history.restore_confirm_title'),
                        WikiPages::label('wiki.history.restore_confirm_message', ['%number%' => $number]),
                        WikiPages::label('wiki.history.restore'),
                        'primary',
                        WikiPages::label('wiki.action.cancel'),
                    ),
                    form: $restoreForms[$number],
                );
            }
            $actions[$number] = $row;
        }

        return new ListPage(
            header: new PageHeader(
                WikiPages::label('wiki.history.title'),
                $page->getTitle(),
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label('wiki.history.title')),
                back: new BackLink($this->url('page_view', $params), WikiPages::label('wiki.action.back_to_page'), 'wiki-back'),
            ),
            columns: $timeline === null ? [
                new Column('number', WikiPages::label('wiki.history.revision'), required: true, phone: 'primary'),
                new Column('created', WikiPages::label('wiki.history.created')),
            ] : [
                new Column('number', WikiPages::label('wiki.history.revision'), required: true, phone: 'primary'),
                new Column('label', WikiPages::label('wiki.history.label')),
                new Column('author', WikiPages::label('wiki.history.author')),
                new Column('created', WikiPages::label('wiki.history.created')),
                new Column('session', WikiPages::label('wiki.history.session_column')),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => $actions[(int) $row['id']] ?? [],
            pagination: $pagination,
            empty: new EmptyState(null, WikiPages::label('wiki.history.empty')),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-history', 'class' => 'nowo-wiki-history'],
            actionsLabel: WikiPages::label('wiki.index.actions'),
        );
    }

    /**
     * Diff of two revisions; the template renders the lines.
     */
    public function diff(WikiSpace $space, WikiPage $page, int $from, int $to): ShowPage
    {
        $params = ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()];

        return new ShowPage(
            header: new PageHeader(
                WikiPages::label('wiki.diff.title'),
                WikiPages::label('wiki.diff.range', ['%from%' => $from, '%to%' => $to, '%title%' => $page->getTitle()]),
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label('wiki.diff.title')),
                back: $this->has('page_history') ? new BackLink($this->url('page_history', $params), WikiPages::label('wiki.history.title'), 'wiki-back') : null,
            ),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-diff'],
        );
    }

    /**
     * Search: the search form in the filters region, one row per hit (title, space, excerpt), Open per row.
     *
     * @param list<Hit> $hits search hits the user may read
     */
    public function search(FormView $form, array $hits, string $query, bool $global): ListPage
    {
        $rows = [];
        foreach ($hits as $index => $hit) {
            $rows[] = [
                'id'      => $index,
                'title'   => $hit['page']->getTitle(),
                'space'   => $hit['space']->getName(),
                'excerpt' => $hit['excerpt'],
                'href'    => $this->url('page_view', ['spaceSlug' => $hit['space']->getSlug(), 'pageSlug' => $hit['page']->getSlug()]),
            ];
        }

        return new ListPage(
            header: new PageHeader(
                WikiPages::label('wiki.search.title'),
                WikiPages::label($global && $query !== '' ? 'wiki.search.global_results' : 'wiki.search.intro'),
                $this->dashboardActions(),
                [new Crumb(WikiPages::label('wiki.title'), $this->optionalUrl('index')), new Crumb(WikiPages::label('wiki.search.title'))],
            ),
            columns: [
                new Column('title', WikiPages::label('wiki.search.result_title'), required: true),
                new Column('space', WikiPages::label('wiki.search.result_space'), priority: 2),
                new Column('excerpt', WikiPages::label('wiki.search.result_excerpt'), priority: 2),
            ],
            rows: $rows,
            filters: $form,
            rowActions: static fn (array $row): array => [Action::view((string) $row['href'], WikiPages::label('wiki.index.open'))],
            empty: new EmptyState(null, WikiPages::label($query !== '' ? 'wiki.search.empty' : 'wiki.search.help')),
            caption: $rows === [] ? null : WikiPages::label('wiki.search.results_count', ['%count%' => count($rows)]),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-search'],
            actionsLabel: WikiPages::label('wiki.index.actions'),
            filtersSubmit: new Action('filter', WikiPages::label('wiki.search.submit'), variant: 'primary'),
        );
    }

    /**
     * AI question: the question form; the template renders the error, the answer and the sources ({@see self::hits()}).
     */
    /** 1.53: whether the space home's import and exports are one dialog (`web_ui.import_export: dialog`). */
    public function hasImportExportDialog(): bool
    {
        return $this->importExportDialog;
    }

    /**
     * 1.53 (lazy dialogs): the Import & export dialog's own page (no JavaScript, a deep link): the space's crumbs; the
     * template renders the exports and the import form.
     */
    public function importExport(WikiSpace $space): ShowPage
    {
        return new ShowPage(
            header: new PageHeader(WikiPages::label('wiki.import_export.title'), WikiPages::label('wiki.import_export.intro'), [], $this->crumbs($space, null, WikiPages::label('wiki.import_export.title'))),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-import-export-page'],
        );
    }

    public function aiAsk(FormView $form, bool $answered): FormPage
    {
        return new FormPage(
            header: new PageHeader(
                WikiPages::label('wiki.ai.title'),
                WikiPages::label('wiki.ai.intro'),
                $this->dashboardActions(),
                [new Crumb(WikiPages::label('wiki.title'), $this->optionalUrl('index')), new Crumb(WikiPages::label('wiki.ai.title'))],
            ),
            form: $form,
            submitLabel: WikiPages::label($answered ? 'wiki.ai.follow_up' : 'wiki.ai.submit'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-ai'],
        );
    }

    /**
     * Value-free page tree: id (1.14), title, icon (1.38, null for none), URL, current flag, (1.38) current_path (the
     * current page is below it) and space (the space id), and children per node.
     *
     * @param list<SourceNode> $nodes {@see WikiPageTreeBuilder::build()} nodes
     *
     * @return list<TreeNode>
     */
    public function tree(WikiSpace $space, array $nodes, ?string $currentSlug = null): array
    {
        $tree = [];
        foreach ($nodes as $node) {
            /** @var list<SourceNode> $children */
            $children = is_array($node['children']) ? $node['children'] : [];
            $below    = $this->tree($space, $children, $currentSlug);
            $tree[]   = [
                'id'      => $node['page']->getId(),
                'title'   => $node['page']->getTitle(),
                'icon'    => $node['page']->getIcon(),
                'href'    => $this->url('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $node['page']->getSlug()]),
                'current' => $currentSlug !== null && $node['page']->getSlug() === $currentSlug,
                // 1.38: the current page is below this one (its row starts open in the nested tree); the space keys the
                // fold state the browser remembers.
                'current_path' => array_filter($below, static fn (array $child): bool => $child['current'] || $child['current_path']) !== [],
                // Audit QY-I5: the space id, not its slug (two tenants' spaces may share a slug on one origin).
                'space'    => $space->getId(),
                'children' => $below,
            ];
        }

        return $tree;
    }

    /**
     * Nodes of the UiKit `tree` partial (1.14, `tree.enabled`): the {@see self::tree()} nodes with the fold state of the
     * user (`expanded` for the ids in it; the current branch is always unfolded by the partial).
     *
     * @param list<TreeNode> $nodes
     * @param list<string> $expanded ids of the pages the user expanded
     *
     * @return list<UiTreeNode>
     */
    public function uiTree(array $nodes, array $expanded): array
    {
        $open = array_fill_keys($expanded, true);
        $map  = static function (array $nodes) use (&$map, $open): array {
            $out = [];
            foreach ($nodes as $node) {
                /** @var TreeNode $node */
                /** @var list<TreeNode> $children */
                $children = $node['children'];
                $out[]    = [
                    'id'    => $node['id'],
                    'label' => $node['title'],
                    // 1.38: the page icon, drawn by the tree's leading template (UiKit's `icon` is plain text).
                    'page_icon' => $node['icon'] ?? null,
                    'href'      => $node['href'],
                    'current'   => $node['current'],
                    'expanded'  => isset($open[$node['id']]),
                    'children'  => $map($children),
                ];
            }

            return $out;
        };

        /* @var list<UiTreeNode> */
        return $map($nodes);
    }

    /**
     * Root attributes of the page tree (1.14): the endpoints and CSRF token read by wiki.js, `data-wiki-tree-movable`
     * when the user may move pages of the space.
     *
     * @return array<string, bool|string>
     */
    public function treeAttributes(WikiSpace $space, string $token, bool $movable): array
    {
        $attributes = [
            'id'                   => 'nowo-wiki-tree',
            'data-wiki-tree'       => true,
            'data-wiki-tree-state' => $this->url('space_tree', ['spaceSlug' => $space->getSlug(), 'action' => 'state']),
            'data-wiki-tree-token' => $token,
            'data-testid'          => 'wiki-tree',
        ];
        if ($movable) {
            $attributes['data-wiki-tree-move'] = $this->url('space_tree', ['spaceSlug' => $space->getSlug(), 'action' => 'move']);
        }

        return $attributes;
    }

    /**
     * 2.19 (`templates.enabled`): the space's templates, a list page for its managers — title, source (space or host),
     * purpose, last change; Edit and Delete (POST + CSRF behind a Confirm) on the space's own templates; "New template".
     *
     * @param list<WikiTemplateSummary> $templates
     * @param array<string, FormView> $deleteForms template key => the CSRF form of its Delete
     *
     * @return array{items: list<array<string, mixed>>, page: ListPage}
     */
    public function spaceTemplates(WikiSpace $space, array $templates, array $deleteForms): array
    {
        $items = [];
        foreach ($templates as $template) {
            $own     = !$template->isHost();
            $params  = ['spaceSlug' => $space->getSlug(), 'templateId' => $template->key];
            $items[] = [
                'id'          => $template->key,
                'title'       => $template->title,
                'icon'        => $template->icon,
                'source'      => $template->source,
                'purpose'     => $template->purpose ?? '',
                'description' => $template->description ?? '',
                'updated'     => $template->updatedAt ?? '',
                'actions'     => $own ? [
                    new Action('edit', WikiPages::label('wiki.template.edit'), $this->url('space_template_edit', $params), attributes: ['data-testid' => 'wiki-template-edit']),
                    ...(isset($deleteForms[$template->key]) ? [new Action(
                        'delete',
                        WikiPages::label('wiki.template.delete'),
                        $this->url('space_template_delete', $params),
                        method: 'POST',
                        confirm: new Confirm(
                            WikiPages::label('wiki.template.delete_confirm_title'),
                            WikiPages::label('wiki.template.delete_confirm_message', ['%title%' => $template->title]),
                            WikiPages::label('wiki.template.delete'),
                            cancelLabel: WikiPages::label('wiki.action.cancel'),
                        ),
                        attributes: ['data-testid' => 'wiki-template-delete'],
                        form: $deleteForms[$template->key],
                    )] : []),
                ] : [],
            ];
        }
        $new = new Action('create', WikiPages::label('wiki.template.new'), $this->url('space_templates', ['spaceSlug' => $space->getSlug(), 'new' => 1]), attributes: ['data-testid' => 'wiki-template-new']);

        return ['items' => $items, 'page' => new ListPage(
            header: new PageHeader(
                WikiPages::label('wiki.template.title'),
                WikiPages::label('wiki.template.intro'),
                [$new],
                $this->crumbs($space, null, WikiPages::label('wiki.template.title')),
                back: new BackLink($this->url('space', ['spaceSlug' => $space->getSlug()]), WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            columns: [
                new Column('title', WikiPages::label('wiki.template.column.title'), sortable: true, required: true, phone: 'primary'),
                new Column('source', WikiPages::label('wiki.template.column.source'), sortable: true, phone: 'meta'),
                new Column('purpose', WikiPages::label('wiki.template.column.purpose'), sortable: true, priority: 2),
                new Column('updated', WikiPages::label('wiki.template.column.updated'), sortable: true, priority: 2),
            ],
            rows: $items,
            rowActions: static fn (array $row): array => $row['actions'],
            empty: new EmptyState(null, WikiPages::label('wiki.template.empty')),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-templates-page', 'class' => 'nowo-wiki-templates'],
            actionsLabel: WikiPages::label('wiki.index.actions'),
            clientSort: true,
        )];
    }

    /**
     * 2.19 (`templates.enabled`): the new / edit form of a space template (Save, Cancel back to the list).
     */
    public function templateForm(WikiSpace $space, ?WikiTemplateSummary $template, FormView $form): FormPage
    {
        $back  = $this->url('space_templates', ['spaceSlug' => $space->getSlug()]);
        $title = $template instanceof WikiTemplateSummary ? WikiPages::label('wiki.template.edit_title', ['%title%' => $template->title]) : WikiPages::label('wiki.template.new');

        return new FormPage(
            header: new PageHeader(
                $title,
                $space->getName(),
                [],
                breadcrumbs: $this->crumbs($space, null, $title),
                back: new BackLink($back, WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            form: $form,
            submitLabel: WikiPages::label('wiki.template.save'),
            cancelHref: $back,
            cancelLabel: WikiPages::label('wiki.action.cancel'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-template-form'],
        );
    }

    /**
     * The "Move" form of a page (1.14): new parent and position, Move, Cancel back to the page.
     */
    public function pageMove(WikiSpace $space, WikiPage $page, FormView $form): FormPage
    {
        $back = $this->url('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);

        return new FormPage(
            header: new PageHeader(
                WikiPages::label('wiki.tree.move_title', ['%title%' => $page->getTitle()]),
                $space->getName(),
                [],
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label('wiki.tree.move')),
                back: new BackLink($back, WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            form: $form,
            submitLabel: WikiPages::label('wiki.tree.move'),
            cancelHref: $back,
            cancelLabel: WikiPages::label('wiki.action.cancel'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-page-move'],
        );
    }

    /**
     * The Save version form of a page (1.15): the label of the current revision.
     */
    public function pageVersion(WikiSpace $space, WikiPage $page, FormView $form): FormPage
    {
        $back = $this->url('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]);

        return new FormPage(
            header: new PageHeader(
                WikiPages::label('wiki.history.save_version_title', ['%title%' => $page->getTitle()]),
                $space->getName(),
                [],
                breadcrumbs: $this->crumbs($space, $page, WikiPages::label('wiki.history.save_version')),
                back: new BackLink($back, WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            form: $form,
            submitLabel: WikiPages::label('wiki.history.save_version'),
            cancelHref: $back,
            cancelLabel: WikiPages::label('wiki.action.cancel'),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-page-version'],
        );
    }

    /**
     * The trash of a space (1.14), a list page since 2.6 (like the host's Trash): one row per deletion — title and
     * parent path, number of pages, who deleted it, when, and when the retention deletes it for good — with Restore
     * (POST + CSRF) and Delete for good (a link to the second confirmation) per row.
     *
     * @param list<array{title: string, deleted: DateTimeInterface, pages: int, restore: FormView, purge: bool, batch: string, purge_on?: DateTimeInterface|null, path?: string, deleted_by?: string}> $rows
     * @param FormView|null $filters 2.6 (`trash.filters`): the GET filter form (who deleted it, page size)
     * @param Pagination|null $pagination 2.6: with the filters, the page of rows given
     * @param SortRequest|null $sorting 2.6: the rows come sorted by the controller (null: they sort in the browser)
     *
     * @return array{page: ListPage, items: list<array{id: string, title: string, path: string, deleted: string, deleted_at: DateTimeInterface, deleted_ts: int, pages: int, deleted_by: string, purge_on: string|null, purge_on_at: DateTimeInterface|null, purge_on_ts: int|null, actions: list<Action>}>}
     */
    public function trash(WikiSpace $space, array $rows, int $retentionDays, ?FormView $filters = null, ?Pagination $pagination = null, ?SortRequest $sorting = null): array
    {
        $items = [];
        foreach ($rows as $row) {
            $params  = ['spaceSlug' => $space->getSlug(), 'batchId' => $row['batch']];
            $purgeOn = $row['purge_on'] ?? null;
            $items[] = [
                'id'         => $row['batch'],
                'title'      => $row['title'],
                'path'       => $row['path'] ?? '',
                'deleted'    => $this->date($row['deleted']),
                'deleted_at' => $row['deleted'],
                'deleted_ts' => $row['deleted']->getTimestamp(),
                'pages'      => $row['pages'],
                'deleted_by' => $row['deleted_by'] ?? '',
                // 2.4: absent from rows built by an older caller; 2.6: the date only (the retention runs by the day).
                'purge_on'    => $purgeOn instanceof DateTimeInterface ? $this->date($purgeOn, WikiDateFormatterInterface::KIND_DATE) : null,
                'purge_on_at' => $purgeOn instanceof DateTimeInterface ? $purgeOn : null,
                'purge_on_ts' => $purgeOn instanceof DateTimeInterface ? $purgeOn->getTimestamp() : null,
                'actions'     => [
                    new Action('restore', WikiPages::label('wiki.trash.restore'), $this->url('trash_restore', $params), method: 'POST', attributes: ['data-testid' => 'wiki-trash-restore'], form: $row['restore']),
                    ...($row['purge'] ? [new Action('delete', WikiPages::label('wiki.trash.purge'), $this->url('trash_purge', $params), attributes: ['data-testid' => 'wiki-trash-purge'])] : []),
                ],
            ];
        }

        return ['items' => $items, 'page' => new ListPage(
            header: new PageHeader(
                WikiPages::label('wiki.trash.title'),
                WikiPages::label('wiki.trash.intro', ['%days%' => $retentionDays]),
                [],
                $this->crumbs($space, null, WikiPages::label('wiki.trash.title')),
                back: new BackLink($this->url('space', ['spaceSlug' => $space->getSlug()]), WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            columns: [
                new Column('title', WikiPages::label('wiki.trash.column.item'), sortable: true, required: true, phone: 'primary'),
                new Column('pages', WikiPages::label('wiki.trash.column.pages'), sortable: true, align: 'end', sortFirst: 'desc', sortType: 'number', phone: 'meta'),
                new Column('deleted_by', WikiPages::label('wiki.trash.column.deleted_by'), sortable: true, priority: 2),
                new Column('deleted', WikiPages::label('wiki.trash.column.deleted'), sortable: true, sortFirst: 'desc', sortType: 'number', sortValueKey: 'deleted_ts'),
                new Column('purge_on', WikiPages::label('wiki.trash.column.purge_on'), sortable: true, priority: 2, sortType: 'number', sortValueKey: 'purge_on_ts'),
            ],
            rows: $items,
            filters: $filters,
            rowActions: static fn (array $row): array => $row['actions'],
            pagination: $pagination,
            empty: new EmptyState(null, WikiPages::label('wiki.trash.empty')),
            filtersClearHref: $this->url('space_trash', ['spaceSlug' => $space->getSlug()]),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-trash-page', 'class' => 'nowo-wiki-trash'],
            actionsLabel: WikiPages::label('wiki.index.actions'),
            filtersSubmit: new Action('filter', WikiPages::label('wiki.search.submit'), variant: 'primary'),
            sorting: $sorting,
            clientSort: !$sorting instanceof SortRequest,
        )];
    }

    /**
     * The second confirmation of a purge (1.14): what will be deleted for good, and the final button (POST + CSRF
     * behind a Confirm).
     */
    public function trashPurge(WikiSpace $space, string $batchId, string $title, int $pages, FormView $form): ShowPage
    {
        $trash = $this->url('space_trash', ['spaceSlug' => $space->getSlug()]);

        return new ShowPage(
            header: new PageHeader(
                WikiPages::label('wiki.trash.purge_title', ['%title%' => $title]),
                WikiPages::label('wiki.trash.purge_intro', ['%count%' => $pages]),
                [new Action(
                    'delete',
                    WikiPages::label('wiki.trash.purge'),
                    $this->url('trash_purge', ['spaceSlug' => $space->getSlug(), 'batchId' => $batchId]),
                    method: 'POST',
                    confirm: new Confirm(
                        WikiPages::label('wiki.trash.purge_confirm_title'),
                        WikiPages::label('wiki.trash.purge_confirm_message', ['%title%' => $title, '%count%' => $pages]),
                        WikiPages::label('wiki.trash.purge'),
                        cancelLabel: WikiPages::label('wiki.action.cancel'),
                    ),
                    attributes: ['data-testid' => 'wiki-trash-purge-confirm'],
                    form: $form,
                )],
                $this->crumbs($space, null, WikiPages::label('wiki.trash.title')),
                back: new BackLink($trash, WikiPages::label('wiki.action.back'), 'wiki-back'),
            ),
            bundle: WikiPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'wiki-trash-purge-page'],
        );
    }

    /**
     * Archived pages of a space: title and the Restore page action (POST + CSRF form).
     *
     * @param list<WikiPage> $pages archived pages the user may read
     * @param array<int|string, FormView> $forms page id => CSRF unarchive form
     *
     * @return list<array{title: string, action: Action|null}>
     */
    public function archived(WikiSpace $space, array $pages, array $forms): array
    {
        $items = [];
        foreach ($pages as $page) {
            $form    = $forms[$page->getId()] ?? null;
            $items[] = [
                'title'  => $page->getTitle(),
                'action' => $form instanceof FormView && $this->has('page_unarchive')
                    ? new Action('restore', WikiPages::label('wiki.page.unarchive'), $this->url('page_unarchive', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]), method: 'POST', form: $form)
                    : null,
            ];
        }

        return $items;
    }

    /**
     * Value-free search hits / AI sources: title, space name, excerpt and URL.
     *
     * @param list<Hit> $hits
     *
     * @return list<array{title: string, space: string, excerpt: string, href: string}>
     */
    public function hits(array $hits): array
    {
        $items = [];
        foreach ($hits as $hit) {
            $items[] = [
                'title'   => $hit['page']->getTitle(),
                'space'   => $hit['space']->getName(),
                'excerpt' => $hit['excerpt'],
                'href'    => $this->url('page_view', ['spaceSlug' => $hit['space']->getSlug(), 'pageSlug' => $hit['page']->getSlug()]),
            ];
        }

        return $items;
    }

    /**
     * Value-free "Used in" entries (the resolver already kept only the objects the viewer may open).
     *
     * @param array<string, list<WikiLinkedObject>> $usedIn object type => objects
     *
     * @return list<array{type: string, label: string, href: string, badge: string|null}>
     */
    public function usedIn(array $usedIn): array
    {
        $items = [];
        foreach ($usedIn as $objects) {
            foreach ($objects as $object) {
                $items[] = ['type' => $object->type, 'label' => $object->label, 'href' => $object->url, 'badge' => $object->badge];
            }
        }

        return $items;
    }

    /**
     * @return list<Action>
     */
    private function dashboardActions(): array
    {
        if ($this->dashboardRoute === null || $this->dashboardRoute === '') {
            return [];
        }

        return [new Action('prev', WikiPages::label('wiki.back_dashboard'), $this->urlGenerator->generate($this->dashboardRoute))];
    }

    /**
     * Wiki > space (> page (> current)) trail.
     *
     * @return list<Crumb>
     */
    private function crumbs(WikiSpace $space, ?WikiPage $page = null, ?Label $current = null): array
    {
        $crumbs = [
            new Crumb(WikiPages::label('wiki.title'), $this->optionalUrl('index')),
            new Crumb($space->getName(), $page instanceof WikiPage || $current instanceof Label ? $this->optionalUrl('space', ['spaceSlug' => $space->getSlug()]) : null),
        ];
        if ($page instanceof WikiPage) {
            $crumbs[] = new Crumb($page->getTitle(), $current instanceof Label ? $this->optionalUrl('page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()]) : null);
        }
        if ($current instanceof Label) {
            $crumbs[] = new Crumb($current);
        }

        return $crumbs;
    }

    /**
     * Icon of a page tab: the configured one (`web_ui.tab_icons.<tab>`), else the default; null or '' = no icon.
     *
     * @param 'edit'|'history'|'page' $tab
     */
    private function tabIcon(string $tab): ?string
    {
        $icon = array_key_exists($tab, $this->tabIcons) ? $this->tabIcons[$tab] : self::TAB_ICONS[$tab];

        return $icon === null || $icon === '' ? null : $icon;
    }

    private function has(string $route): bool
    {
        return isset($this->routes[$route]);
    }

    /**
     * URL of a configured route, null when the route is not configured (a trail entry without link).
     *
     * @param array<string, int|string> $params
     */
    private function optionalUrl(string $route, array $params = []): ?string
    {
        return $this->has($route) ? $this->url($route, $params) : null;
    }

    /**
     * @param array<string, int|string> $params
     */
    private function url(string $route, array $params = []): string
    {
        return $this->urlGenerator->generate($this->routes[$route]['name'], $params);
    }

    /**
     * 2.6 (`web_ui.date_formatter`): the host's formatter when set, else the default `Y-m-d H:i` / `Y-m-d`.
     *
     * @param string $kind {@see WikiDateFormatterInterface::KIND_DATETIME} or {@see WikiDateFormatterInterface::KIND_DATE}
     */
    private function date(DateTimeInterface $date, string $kind = WikiDateFormatterInterface::KIND_DATETIME): string
    {
        return ($this->dateFormatter ?? new WikiDefaultDateFormatter())->format($date, $kind);
    }
}
