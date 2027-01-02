<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\DependencyInjection;

use InvalidArgumentException;
use Nowo\MilkdownEditorBundle\Form\MilkdownEditorType;
use Nowo\WikiBundle\Attachment\WikiAttachmentLimits;
use Nowo\WikiBundle\Collaboration\WikiCollabService;
use Nowo\WikiBundle\Comment\WikiCommentService;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportImporter;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\BooleanNodeDefinition;
use Symfony\Component\Config\Definition\Builder\EnumNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function array_filter;
use function array_key_exists;
use function array_values;
use function class_exists;
use function explode;
use function implode;
use function is_array;
use function is_bool;
use function is_string;
use function preg_match;
use function sprintf;
use function str_starts_with;

/**
 * Configuration tree for WikiBundle.
 */
final class Configuration implements ConfigurationInterface
{
    /** 2.14.0 (WK-IMPORT-HOST): the values of `web_ui.import_export_dialog.actions_order`. */
    public const IMPORT_EXPORT_DIALOG_ACTIONS_ORDERS = ['primary_first', 'cancel_first'];

    public const ALIAS = 'nowo_wiki';

    /** Composer package (deprecation notices). */
    public const PACKAGE = 'nowo-tech/wiki-bundle';

    /** editor.type: HTML pages edited with TiptapEditorType (default). */
    public const EDITOR_TIPTAP = 'tiptap';

    /** editor.type: Markdown pages (1.11). */
    public const EDITOR_MARKDOWN = 'markdown';

    /**
     * editor.type: Markdown pages in the nowo-tech/milkdown-editor-bundle dialect (1.13): MilkdownEditorType as the page
     * body, the dialect renderer (page links, mentions, Tabler icons, directives, math, Mermaid) and its limits.
     */
    public const EDITOR_MILKDOWN = 'milkdown';

    /**
     * 1.18 `web_ui.tab_icons.<tab>`: an icon name as `symfony/ux-icons` accepts it (`Icon::isValidName()`), with at most
     * one set prefix: `[prefix:]name`, each part lowercase letters / digits joined by single hyphens (`tabler:file-text`,
     * `bi:clock-history`, `pencil`). The same names render with the UiKit font sets (`ti ti-<name>`, `bi bi-<name>`).
     */
    public const TAB_ICON_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?::[a-z0-9]+(?:-[a-z0-9]+)*)?$/';

    /** 1.25 `editor.milkdown.host_files`: resolve host files only when Milkdown's `host_url_patterns` is set. */
    public const HOST_FILES_AUTO = 'auto';

    /** 1.25 `editor.milkdown.host_files`: resolve host files whenever Milkdown declares host schemes. */
    public const HOST_FILES_ON = 'on';

    /** 1.25 `editor.milkdown.host_files`: never resolve host files (1.24 behaviour). */
    public const HOST_FILES_OFF = 'off';

    /** 1.25 `editor.milkdown.file_cards`: `::file` cards read as a plain link in the per-viewer render (1.24 behaviour). */
    public const FILE_CARDS_LINK = 'link';

    /** 1.25 `editor.milkdown.file_cards`: `::file` cards read as Milkdown's own file card in the per-viewer render. */
    public const FILE_CARDS_CARD = 'card';

    /** Form type of the page body with editor.type milkdown (nowo-tech/milkdown-editor-bundle). */
    public const MILKDOWN_FORM_TYPE = MilkdownEditorType::class;

    /** Default of security.access_roles. */
    public const DEFAULT_ACCESS_ROLES = ['ROLE_USER'];

    /** Default roles per action (security.roles.<action>) when the key is not set. */
    public const DEFAULT_ROLES = [
        'admin'   => ['ROLE_ADMIN'],
        'list'    => ['ROLE_USER'],
        'create'  => ['ROLE_USER'],
        'edit'    => ['ROLE_USER'],
        'history' => ['ROLE_USER'],
        'archive' => ['ROLE_USER'],
        'ai'      => ['ROLE_USER'],
        'import'  => ['ROLE_ADMIN'],
        'export'  => ['ROLE_USER'],
    ];

    /** 2.0: the build error of `database.private_entity_manager: false` (the 1.x shared-manager mode is gone). */
    public const PRIVATE_ENTITY_MANAGER_FALSE = 'nowo_wiki.database.private_entity_manager: false is no longer supported: since 2.0 the wiki reads and writes its rows only through its private entity manager (same connection and tables), and a wiki write never flushes your entity manager. Remove the key (true is accepted until 3.0); flush your own pending changes yourself. See UPGRADING "To 2.0.0" (Private manager only).';

    /**
     * 2.0: the configuration keys 1.x deprecated (1.6, 1.10) and removed in 2.0, by path, with what to use instead.
     *
     * @var array<string, string>
     */
    public const REMOVED_KEYS = [
        'route_prefix' => 'use "nowo_wiki.web_ui.path_prefix"',
        // 2.19: the root `templates` key is the page templates now (WK-TEMPLATES); only the 1.x Twig keys are refused.
        'templates.layout'       => 'use "nowo_wiki.web_ui.layout_template"',
        'templates.index'        => 'use "nowo_wiki.web_ui.templates.index"',
        'templates.space'        => 'use "nowo_wiki.web_ui.templates.space"',
        'templates.page_view'    => 'use "nowo_wiki.web_ui.templates.page_view"',
        'templates.page_edit'    => 'use "nowo_wiki.web_ui.templates.page_edit"',
        'templates.page_history' => 'use "nowo_wiki.web_ui.templates.page_history"',
        'templates.page_diff'    => 'use "nowo_wiki.web_ui.templates.page_diff"',
        'templates.search'       => 'use "nowo_wiki.web_ui.templates.search"',
        'templates.ai_ask'       => 'use "nowo_wiki.web_ui.templates.ai_ask"',
        'firewall'               => 'remove it: it never had an effect (access uses whichever secured firewall handles the wiki routes)',
        'database.driver'        => 'remove it: it never had an effect (the bundle only ships Doctrine ORM repositories)',
        'database.platform'      => 'remove it: it never had an effect (the platform comes from the Doctrine connection)',
        'web_ui.css_framework'   => 'set "nowo_ui_kit.css_framework" (and "icon_set") once for every bundle',
        'security.admin_roles'   => 'use "nowo_wiki.security.roles.admin"',
        'security.list_roles'    => 'use "nowo_wiki.security.roles.list"',
        'security.create_roles'  => 'use "nowo_wiki.security.roles.create"',
        'security.edit_roles'    => 'use "nowo_wiki.security.roles.edit"',
        'security.history_roles' => 'use "nowo_wiki.security.roles.history"',
        'security.archive_roles' => 'use "nowo_wiki.security.roles.archive"',
        'security.ai_roles'      => 'use "nowo_wiki.security.roles.ai"',
        'security.import_roles'  => 'use "nowo_wiki.security.roles.import"',
        'security.export_roles'  => 'use "nowo_wiki.security.roles.export"',
    ];

    /**
     * 2.0: refuses a key of {@see self::REMOVED_KEYS} with the key to use instead.
     *
     * @throws InvalidConfigurationException when one of them is set
     */
    public static function refuseRemovedKeys(mixed $config): mixed
    {
        if (!is_array($config)) {
            return $config;
        }
        foreach (self::REMOVED_KEYS as $path => $instead) {
            $parts = explode('.', $path);
            $node  = $config;
            foreach ($parts as $part) {
                if (!is_array($node) || !array_key_exists($part, $node)) {
                    continue 2;
                }
                $node = $node[$part];
            }

            throw new InvalidConfigurationException(sprintf('The option "nowo_wiki.%s" was removed in 2.0 (deprecated since %s): %s. See UPGRADING "To 2.0.0".', $path, str_starts_with($path, 'database.') || $path === 'firewall' ? '1.6' : '1.10', $instead));
        }

        return $config;
    }

    /**
     * Whether pages of the editor type are stored as Markdown (`markdown` and `milkdown`, 1.13).
     *
     * @param string $editorType value of nowo_wiki.editor.type
     */
    public static function storesMarkdown(string $editorType): bool
    {
        return $editorType === self::EDITOR_MARKDOWN || $editorType === self::EDITOR_MILKDOWN;
    }

    /**
     * Builds the {@code nowo_wiki} configuration tree (user class, tables, routes, templates, security, AI, import/export, pagination, web UI).
     *
     * @return TreeBuilder configuration tree builder
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        $root        = $treeBuilder->getRootNode();

        $this->addUserClassToTenantOnlySections($root);
        $this->addAttachmentsSection($root);
        $this->addCollaborationSection($root);
        $this->addTreeToFavouritesSections($root);
        $this->addRecentsToPageFilesSections($root);
        $this->addCommentsSection($root);
        $this->addPublishedSpacesSection($root);
        $this->addCreatorOnlySection($root);
        $this->addImportApiSection($root);
        $this->addSanitizerToEditorSections($root);
        $this->addSecuritySection($root);
        $this->addSearchToSearchKitProviderSections($root);
        $this->addApiToImportExportSections($root);
        $this->addSpaceIconToAiSections($root);
        $this->addRoutesSection($root);
        $this->addWebUiSection($root);
        // 2.0: the keys 1.x deprecated fail with the key to use instead (never as a bare "unrecognized option").
        $root->beforeNormalization()->always(static fn (mixed $config): mixed => self::refuseRemovedKeys($config))->end();

        return $treeBuilder;
    }

    /**
     * Adds the `user_class` to `tenant_only` settings.
     */
    private function addUserClassToTenantOnlySections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->scalarNode('user_class')
                    ->info('FQCN of the application user entity.')
                    ->isRequired()
                    ->cannotBeEmpty()
                    ->example('App\\Entity\\User')
                ->end()
                ->arrayNode('accepted_user_classes')
                    ->info('Security-user classes other than user_class that map to a user_class row by getId() (wrappers / read models carrying the user_class id). Empty (default): only user_class instances write and own; users of another identity domain fail closed.')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('table_prefix')
                    ->defaultValue('wiki_')
                    ->cannotBeEmpty()
                ->end()
                ->enumNode('space_scope')
                    ->values(['team', 'user'])
                    ->defaultValue('team')
                ->end()
                ->scalarNode('team_membership_resolver')
                    ->defaultNull()
                ->end()
                ->arrayNode('database')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('entity_manager')->defaultValue('default')->end()
                        // 1.36.0 (REQ-ARCH-001): the DDD host path, every option off by default.
                        ->enumNode('mapping_type')
                            ->info('1.36: "attribute" (default) maps the wiki entities from their ORM attributes; "xml" from Resources/config/doctrine-xml (same tables, columns and indexes), for hosts that map everything in XML.')
                            ->values(['attribute', 'xml'])
                            ->defaultValue('attribute')
                        ->end()
                        ->enumNode('user_reference')
                            ->info('1.36: "entity" (default) stores revision authors, link creators, uploaders, comment authors, resolvers and reactions as ManyToOne relations to user_class; "id" stores the user\'s id in a string column (no foreign key, user_class need not be a Doctrine entity; set user_directory for names and avatars).')
                            ->values(['entity', 'id'])
                            ->defaultValue('entity')
                        ->end()
                        ->booleanNode('private_entity_manager')
                            ->info('2.0: no effect, the private entity manager is the only mode (the wiki rows are read and written through a private entity manager on the connection and mapping of entity_manager; a wiki write never flushes, clears or closes the application\'s manager). false fails the build; true is accepted until 3.0. Remove the key.')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value === false)
                                ->thenInvalid(self::PRIVATE_ENTITY_MANAGER_FALSE)
                            ->end()
                            ->setDeprecated(self::PACKAGE, '2.0', 'The option "%path%" has no effect since 2.0 (the private manager is the only mode); remove it.')
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('user_directory')
                    ->info('1.36: service id of a User\\WikiUserDirectoryInterface that finds a user by id (database.user_reference: id; names and avatars of stored users). Null: stored users are shown without a name.')
                    ->defaultNull()
                ->end()
                ->scalarNode('dashboard_route')
                    ->defaultNull()
                ->end()
                ->arrayNode('tenant_paths')
                    ->info('1.9: copies of every space-scoped route under host paths (e.g. /projects/{spaceSlug}/wiki). The first tenant whose slug_requirement matches a space slug owns its URLs.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('path')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->validate()
                                    ->ifTrue(static fn (mixed $path): bool => !is_string($path) || !str_contains($path, '{spaceSlug}'))
                                    ->thenInvalid('A wiki tenant path must contain {spaceSlug}, got %s.')
                                ->end()
                            ->end()
                            ->scalarNode('name_prefix')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('slug_requirement')->defaultValue('[a-z0-9]+(?:-[a-z0-9]+)*')->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('tenant_only')
                    ->info('1.9: when tenant_paths is set, leave out the tenant-less copies of the space-scoped routes.')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    /**
     * Adds the `attachments` section.
     */
    private function addAttachmentsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('attachments')
                    ->info('1.9: page attachments and image upload (private storage, authorized on the page).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('storage_dir')->defaultValue('%kernel.project_dir%/var/wiki-attachments')->info('Directory of the default local storage (keep it outside public/).')->end()
                        ->scalarNode('storage')->defaultNull()->info('Service id of a WikiAttachmentStorageInterface replacing the local directory.')->end()
                        ->scalarNode('scanner')->defaultNull()->info('Service id of a WikiAttachmentScannerInterface (default: accepts every file).')->end()
                        ->integerNode('max_file_bytes')->defaultValue(10485760)->min(1024)->end()
                        ->integerNode('max_space_bytes')->defaultValue(524288000)->min(1024)->end()
                        ->arrayNode('allowed_types')
                            ->info('Extension => accepted MIME types sniffed on the server. SVG, HTML, XML and scripts are refused unless listed (do not).')
                            ->useAttributeAsKey('extension')
                            ->arrayPrototype()->scalarPrototype()->end()->end()
                            ->defaultValue(WikiAttachmentLimits::DEFAULT_ALLOWED_TYPES)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addCollaborationPart(ArrayNodeDefinition $collaboration): void
    {
        $collaboration
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('hub_url')->info('Hub URL the browser subscribes to (same registrable domain as the app, for the cookie).')->defaultValue(WikiCollabService::DEFAULTS['hub_url'])->end()
                ->scalarNode('topic_prefix')->info('Topic IRI prefix; the topic of a page is this prefix + the page id.')->defaultValue(WikiCollabService::DEFAULTS['topic_prefix'])->end()
                ->integerNode('max_update_bytes')->info('Largest decoded update / awareness message.')->min(1024)->defaultValue(WikiCollabService::DEFAULTS['max_update_bytes'])->end()
                ->integerNode('max_snapshot_bytes')->info('Largest decoded compaction snapshot.')->min(1024)->defaultValue(WikiCollabService::DEFAULTS['max_snapshot_bytes'])->end()
                ->integerNode('max_log_bytes')->info('Byte budget of the stored log of a page (snapshot + updates, base64); over it the log is dropped and editors reload.')->min(65536)->defaultValue(WikiCollabService::DEFAULTS['max_log_bytes'])->end()
                ->integerNode('compact_after')->info('Ask clients to compact the log once it holds this many updates.')->min(10)->defaultValue(WikiCollabService::DEFAULTS['compact_after'])->end()
                ->integerNode('max_log_entries')->info('Refuse updates (429) above this many until a client compacts.')->min(20)->defaultValue(WikiCollabService::DEFAULTS['max_log_entries'])->end()
                ->integerNode('seed_timeout')->info('Seconds after which an unfulfilled seed claim may be taken again.')->min(5)->defaultValue(WikiCollabService::DEFAULTS['seed_timeout'])->end()
                ->integerNode('reset_after_idle')->info('Seconds of inactivity after which a log that does not match the current revision is dropped.')->min(0)->defaultValue(WikiCollabService::DEFAULTS['reset_after_idle'])->end()
                ->integerNode('corrupt_resets')->info('Resets a client may trigger by reporting a log it cannot apply, per page and corrupt_window.')->min(1)->defaultValue(WikiCollabService::DEFAULTS['corrupt_resets'])->end()
                ->integerNode('corrupt_window')->info('Window of corrupt_resets, in seconds.')->min(10)->defaultValue(WikiCollabService::DEFAULTS['corrupt_window'])->end()
                ->scalarNode('rate_limiter')->info('Service id of a Symfony RateLimiterFactory applied per user and page to every collaboration request (token, state, update, awareness, compact). Required when collaboration is enabled.')->defaultNull()->end()
                ->scalarNode('update_rate_limiter')->info('1.14.1: service id of a RateLimiterFactory applied per user and page to update requests instead of rate_limiter (e.g. limiter.wiki_collab_update; null: rate_limiter).')->defaultNull()->end()
                ->scalarNode('awareness_rate_limiter')->info('1.14.1: service id of a RateLimiterFactory applied per user and page to presence (awareness) requests instead of rate_limiter (e.g. limiter.wiki_collab_awareness; null: rate_limiter).')->defaultNull()->end()
                ->scalarNode('user_rate_limiter')->info('1.13.1 (CW-I9): service id of a Symfony RateLimiterFactory applied per user across all pages to every collaboration request (null: none).')->defaultNull()->end()
                ->booleanNode('show_names')->info('1.13.1 (CW-I2): co-editors see each other\'s display name (getDisplayName() / getName()) instead of an opaque "Editor xxxx". Values that equal the login identifier or look like an e-mail address are never shown.')->defaultFalse()->end()
                ->booleanNode('save_conflict')->info('A page form saved outside the live session (hub down, editor standalone or offline) while the shared log holds unsaved updates: true (default) asks first and keeps the text in the form; false saves and drops the log, so those updates are lost, as before this option.')->defaultValue(WikiCollabService::DEFAULTS['save_conflict'])->end()
                ->scalarNode('store')->info('Service id of a WikiCollabStateStoreInterface (null: the Doctrine store, tables <prefix>_page_collab_*).')->defaultNull()->end()
                ->scalarNode('publisher')->info('Service id of a WikiCollabPublisherInterface (null: symfony/mercure HubInterface).')->defaultNull()->end()
                ->scalarNode('subscriber_authorizer')->info('Service id of a WikiCollabSubscriberAuthorizerInterface (null: symfony/mercure Authorization cookie).')->defaultNull()->end()
                ->scalarNode('mercure_hub')->info('Mercure hub name for the default publisher / authorizer (null: the default hub).')->defaultNull()->end()
            ->end();
    }

    /**
     * Adds the `collaboration` section; its large children have their own methods.
     */
    private function addCollaborationSection(ArrayNodeDefinition $rootNode): void
    {
        $collaboration = $rootNode->children()->arrayNode('collaboration');
        $collaboration
            ->info('1.13: real-time co-editing of Milkdown pages over Mercure (FR-076). Needs editor.type milkdown, nowo-tech/milkdown-editor-bundle >= 1.2 and symfony/mercure-bundle (or your own publisher / subscriber_authorizer services).')
            ->addDefaultsIfNotSet();
        $this->addCollaborationPart($collaboration);
        $collaboration
            ->validate()
                ->ifTrue(static fn (array $collab): bool => $collab['compact_after'] >= $collab['max_log_entries'])
                ->thenInvalid('nowo_wiki.collaboration.compact_after must be lower than max_log_entries, got %s.')
            ->end();
    }

    /**
     * Adds the `tree` to `favourites` settings.
     */
    private function addTreeToFavouritesSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('tree')
                    ->info('1.14: Outline-style page tree in the sidebar (UiKit tree, nowo-tech/ui-kit-bundle >= 2.24): disclosures, current branch unfolded, fold state per user and space, moves by drag and drop, Alt+arrows and a "Move" form. Off: the 1.13 nested list.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->booleanNode('context_menu')->info('1.39: the page tree\'s context menu (right click, Shift+F10 / ContextMenu key, the row\'s «…» button): Rename, Change icon / emoji (page_icon.form_field), Add child page, Add sibling page, Copy link. 1.41: also Open in new tab, Edit, New page above / below, Duplicate, Move up / down / to…, Archive / Unarchive and Delete (trash.enabled). Each entry only for users who may do it (the server checks every write again); readers get no menu. Opt-in (no change in a minor): true replaces the 1.35 new-page menu of web_ui.new_page_dialog (its "above" stays in this menu); false (default): the 1.38 behaviour.')->defaultFalse()->end()
                        ->booleanNode('multi_select')->info('2.12.0: multi-select in the page tree (Shift / Ctrl / Cmd + click, Space, Shift+Space, Ctrl+A, Escape) and the bulk actions on the selection: Move to…, Archive, Delete (to the trash, trash.enabled) and Export (import_export.enabled). All or nothing: every page is checked again on the server, one page the person may not act on refuses the whole action and names it; one nowo_wiki.page.bulk_action event per page after the commit. Needs tree.enabled and tree.context_menu (its dialogs). Opt-in (no change in a minor).')->defaultFalse()->end()
                        ->integerNode('max_batch')->info('2.12.0: most pages one bulk action of the tree takes (tree.multi_select).')->min(1)->max(500)->defaultValue(100)->end()
                        ->scalarNode('bulk_rate_limiter')->info('2.12.0: service id of a Symfony RateLimiterFactory limiting the bulk actions of the tree per user (required with tree.multi_select), e.g. limiter.wiki_tree_bulk from framework.rate_limiter.wiki_tree_bulk: {policy: sliding_window, limit: 30, interval: "1 minute"}.')->defaultNull()->end()
                        ->integerNode('max_depth')->info('Deepest level of a page after a move (root pages are level 1).')->min(1)->max(50)->defaultValue(10)->end()
                        ->booleanNode('lazy')->info('2.19 (WK-LAZY-TREE): the server renders only the open part of the tree (the current path, its siblings and the branches the person unfolded) and the rest comes from GET tree/children when a row is unfolded (UiKit >= 2.89 lazy nodes), so a space of thousands of pages costs a constant number of queries. Needs tree.enabled. With it the page view lists its children even when web_ui.children is off (the no-JS path, Q-L1). Opt-in (no change in a minor): false renders the 2.18 tree byte for byte.')->defaultFalse()->end()
                        ->integerNode('lazy_max_pages')->info('2.19 (tree.lazy): most page rows the skeleton read takes (id and parent only); beyond it the "more pages" notice shows and those pages are treated as absent from the tree.')->min(100)->max(50000)->defaultValue(10000)->end()
                        ->integerNode('lazy_probe_max')->info('2.19 (tree.lazy): most child rows read in one answer to decide which rows get an unfold arrow; a parent past it gets none (fail-closed, Q-L2: its page lists its children).')->min(50)->max(5000)->defaultValue(1000)->end()
                        ->scalarNode('children_rate_limiter')->info('2.19 (tree.lazy): service id of a Symfony RateLimiterFactory limiting GET tree/children per user (e.g. limiter.wiki_tree from framework.rate_limiter.wiki_tree: {policy: sliding_window, limit: 120, interval: "1 minute"}); a refused request answers 429 with Retry-After (UiKit shows its Retry row). Required with tree.lazy (audit ZWC-2).')->defaultNull()->end()
                        ->scalarNode('state_store')->info('Service id of a WikiTreeStateStoreInterface keeping the fold state (null: the session).')->defaultNull()->end()
                        ->enumNode('default_expanded')
                            ->info('1.38, the nested page tree (enabled: false): which parent rows start open once wiki.js runs (each parent row gets an expand / collapse button; the reader\'s choices are remembered per space in localStorage and win over this default). current_path (default): the ancestors of the current page; all: every row; none: only the ancestors of the current page, which always start open so the current page stays visible. Without JavaScript every row is open.')
                            ->values(['current_path', 'all', 'none'])
                            ->defaultValue('current_path')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('preview')
                    ->info('2.12.0: hover preview of page links and mentions in the page body (on hover and on keyboard focus, after 300 ms): title, wiki, an excerpt of the reader\'s own render and the last edit for a page the person may read; a person card from the host\'s Preview\\WikiPersonCardProviderInterface for a mention. Anything not shown answers exactly like a missing page. Serves the internal JSON routes page_preview and person_preview. Opt-in (no change in a minor).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('rate_limiter')->defaultNull()->info('Service id of a Symfony RateLimiterFactory applied per user to both preview routes (e.g. limiter.wiki_preview). Required when enabled.')->end()
                        ->integerNode('excerpt_length')->info('Longest excerpt, in characters.')->min(40)->max(1000)->defaultValue(200)->end()
                    ->end()
                ->end()
                ->arrayNode('history')
                    ->info('1.15: the history timeline — sessions, author labels, named versions (Save version) and Copy to new page. Off: the 1.14 revision list, no named-version table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('timeline')->defaultFalse()->end()
                        ->integerNode('session_minutes')->info('Saves by the same author less than this many minutes apart form one session.')->min(1)->max(1440)->defaultValue(30)->end()
                        ->booleanNode('show_names')->info('Show display names of authors (only names that say nothing about the login), else an opaque "Editor xxxx" per page, as co-editing.')->defaultFalse()->end()
                        ->scalarNode('show_actor_labels')
                            ->info('Spec 234 (audit PQ-M1): show the actor label of a write (a token name) beside an author shown under a real name, when it passes the same safe-name rule (null: follow show_names). Authors always see their own. Never beside an opaque "Editor xxxx".')
                            ->defaultNull()
                            ->validate()->ifTrue(static fn (mixed $value): bool => $value !== null && !is_bool($value))->thenInvalid('history.show_actor_labels must be true, false or null.')->end()
                        ->end()
                        ->integerNode('retention_days')->info('Revisions older than this are thinned by wiki:history:thin to one per session and day; named versions and the current revision are kept (D-W6).')->min(1)->max(36500)->defaultValue(30)->end()
                        ->arrayNode('write_channel_icons')
                            ->info('2.5.0 (Beacon 2026-12-02): the icon drawn before "via <channel>" on a history row that records where the write came from (`web`, `app`, `api`, `mcp`, `cli`), as "[prefix:]name" (tabler:robot); decorative (aria-hidden), the translated channel stays as the text and the title. null or "" = no icon for that channel. A channel not listed here (or a stored value outside the five) shows the text only.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->append($this->channelIconNode('web', 'tabler:world'))
                                ->append($this->channelIconNode('app', 'tabler:device-desktop'))
                                ->append($this->channelIconNode('api', 'tabler:api'))
                                ->append($this->channelIconNode('mcp', 'tabler:robot'))
                                ->append($this->channelIconNode('cli', 'tabler:terminal-2'))
                            ->end()
                        ->end()
                        ->booleanNode('rendered_diff')->info('1.45: with editor.type milkdown, Compare shows the editor\'s rendered diff of two Markdown revisions (blocks, then words inside a changed paragraph; rendered for the viewer and sanitized) instead of the line diff. HTML revisions keep the line diff. Off (default): the line diff.')->defaultFalse()->end()
                    ->end()
                ->end()
                ->arrayNode('favourites')
                    ->info('1.45: people star pages ("Add to favourites" on the page view) and find them in a Favourites section above the page tree. Per person, filtered again for that person on every request (pages they can no longer read are never listed). Off: no action, no section, no table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('max')->info('Favourites one person may keep; adding one more is refused with a message.')->min(1)->max(500)->defaultValue(100)->end()
                        ->integerNode('shown')->info('Favourites listed in the sidebar section (the most recent first).')->min(1)->max(100)->defaultValue(10)->end()
                        ->scalarNode('store')->defaultNull()->info('2.18: service id of a QuickAccess\\WikiFavouriteStoreInterface that keeps the favourites (a host table). Null: the kit\'s <table_prefix>_page_favourites table. With a host store that table is left out of the schema, the exact-key declaration and the space purge, and the person\'s erasure and export of favourites are the host\'s.')->end()
                    ->end()
                ->end()
                ->arrayNode('templates')
                    ->info('2.19 (WK-TEMPLATES): page templates. Space managers keep templates per space (New template, Save as template); "New page" offers them with Blank; {{placeholders}} are filled once when the page is created (built-ins date, time, datetime, author, space, title; the caller\'s variables; templates.placeholder_resolver). The host adds its own templates with a Template\\WikiTemplateProviderInterface service (autoconfigured). Templates are not pages: no reader surface (tree, search, API, export…) ever lists them. Off: no routes, no picker, no table in the schema, no provider is called. 1.x Twig keys under templates (layout, page_view…) are still refused.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('max_per_space')->info('Templates one space may keep; one more is refused (limit_reached).')->min(1)->max(500)->defaultValue(50)->end()
                        ->integerNode('max_body_bytes')->info('Largest template body, in bytes of Markdown.')->min(1024)->max(16777215)->defaultValue(262144)->end()
                        ->integerNode('max_placeholders')->info('Most {{placeholder}} occurrences in a template (title and body, code left out); a template above it is refused (too_many_placeholders), and at render the occurrences past it stay as written.')->min(1)->max(1000)->defaultValue(100)->end()
                        ->scalarNode('placeholder_resolver')->info('Service id of a Template\\WikiTemplatePlaceholderResolverInterface: the values of the placeholders that are neither built-ins nor the caller\'s variables (null: unknown names stay as written; "": empty). Stateless; asked once per name and page.')->defaultNull()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `recents` to `page_files` settings.
     */
    private function addRecentsToPageFilesSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('recents')
                    ->info('1.45: the pages a person opened last, in a "Recently viewed" section above the page tree. Per person, bounded (keep), filtered again for that person on every request. Off: no section, nothing recorded, no table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('keep')->info('Visits kept per person; each visit deletes the older ones beyond this.')->min(1)->max(200)->defaultValue(20)->end()
                        ->integerNode('shown')->info('Pages listed in the sidebar section (the last opened first; the current page is left out).')->min(1)->max(100)->defaultValue(8)->end()
                        ->integerNode('retention_days')->info('Visits older than this are never listed, are deleted on the person\'s next visit and by wiki:recents:purge (owner decision B: personal data, 90 days by default).')->min(1)->max(3650)->defaultValue(90)->end()
                    ->end()
                ->end()
                ->arrayNode('backlinks')
                    ->info('1.45: a "Linked from" section under the page body: the pages whose current revision links this one ([[wiki:<id>]]), only those the viewer may read. Keeps a reference index (<prefix>_page_references) up to date on every save; fill it once with wiki:backlinks:rebuild. Off: no section, no index, no table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('limit')->info('Linking pages listed at most.')->min(1)->max(200)->defaultValue(20)->end()
                        ->integerNode('candidates')->info('Index rows read at most per page view to find them (the page read rule is the host\'s checker, so it runs on a bounded scan of the rows the SQL already narrowed to the viewer\'s spaces and live pages).')->min(1)->max(5000)->defaultValue(200)->end()
                    ->end()
                ->end()
                ->arrayNode('trash')
                    ->info('1.14 (T065): Delete moves a page and its sub-pages to the trash of the space (restore together, purge for good, retention). Off: no Delete action, no trash table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('retention_days')->info('Days a deletion stays in the trash; wiki:trash:purge removes older ones (D-W4). 2.4: the default of the retention resolver.')->min(1)->max(3650)->defaultValue(30)->end()
                        ->booleanNode('filters')->info('2.6: a GET filter on the space trash (who deleted it, page size); with it the trash is sorted and paged on the server. Off (default): the whole list, sorted in the browser.')->defaultFalse()->end()
                        ->scalarNode('retention_resolver')->info('2.4: service id implementing Nowo\\WikiBundle\\Trash\\WikiTrashRetentionInterface: the retention in days per space (per project / organisation / plan of the host), asked on every run of the purge and on the trash page, never memoised. Null: retention_days for every space.')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('page_files')
                    ->info('1.20: the files a page refers to (Milkdown 1.8 file cards ::file[name]{href size type} and images, from the Markdown). The host owns their storage (its upload_url).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('List them in a "Files" section of the page view (current revision, viewers of the page).')->defaultFalse()->end()
                        ->booleanNode('purge_event')->info('When the trash purges pages for good, dispatch nowo_wiki.page.files_purged (WikiPageFilesPurgedEvent) with the files every revision of those pages referred to, so the host deletes them from its storage. Needs trash.enabled.')->defaultFalse()->end()
                        ->integerNode('max_files')->info('Files listed at most per page (and per revision for the purge event).')->min(1)->max(1000)->defaultValue(200)->end()
                        ->integerNode('max_purge_files')->info('Distinct files one purge event carries at most; beyond it the event is truncated (truncated: true) and a warning is logged.')->min(1)->max(100000)->defaultValue(5000)->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * 2.7: adds the `creator_only` settings (WK-CREATOR-ONLY).
     */
    private function addCreatorOnlySection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('creator_only')
                    ->info('2.7: creator-only spaces. The bundle records who created a space (WikiNewSpace::$creatorId) and its creator may turn the space creator-only (WikiSpaceAccessModeInterface): then nobody else - managers, organisation / project / instance administrators, API, MCP or console callers acting as someone else - may read, change or even see it, on every surface of the bundle; the host enforces it on its own surfaces (WikiSpaceCreatorOnlyPolicyInterface, the NOWO_WIKI_SPACE_VISIBLE voter; a viewer counts as the creator only with the same id and a class user_class or accepted_user_classes accepts). Turning the option off again makes every creator-only space visible to whoever the host lets in. Recovery only through wiki:space:recover-owner. Off: no column (wiki_spaces.creator_id, creator_only) in the schema and no space can be creator-only.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * 2.15: adds the `import_api` settings (Beacon spec 325, the programmatic import port).
     */
    private function addImportApiSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('import_api')
                    ->info('2.15: the programmatic import port (Import\\WikiImportInterface) for a host job that brings pages of another system (ClickUp Docs, ...) into a space: idempotent upserts by external id (the <table_prefix>_import_refs table), parents that may arrive after their children, files through the attachments, no page events (no notifications), one nowo_wiki.import.finished event per finish(). Off: no service and no table in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->info('Literal boolean: the table is part of the schema only when on.')->end()
                        ->scalarNode('policy')->defaultNull()->info('Service id of an Import\\WikiImportPolicyInterface that decides who may import into which space. Null: nobody may (deny by default).')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * 2.3: adds the `published_spaces` settings (public knowledge base).
     */
    private function addPublishedSpacesSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('published_spaces')
                    ->info('2.3: a space can be published as a public knowledge base and its pages marked published; only pages marked published, in a published space, live (not archived or trashed) and saved once are readable by anyone: the space index, the page and a search over public pages, read-only (no comments, history, revisions, author or editor names, attachments). Off: no service, route or column (wiki_spaces.published_at, wiki_pages.published_at / publish_version) in the schema.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->enumNode('owner_scope_type')
                            ->info('Owner kind whose id the {scope} segment of the public routes is (default scope resolver).')
                            ->values(['team', 'user'])
                            ->defaultValue('team')
                        ->end()
                        ->scalarNode('space_segment_resolver')->info('Service id of a WikiPublishedSpaceSegmentResolverInterface mapping a space slug to its public {spaceSlug} segment and back, per owner (null: the segment is the space slug). Use it when slugs carry internal ids.')->defaultNull()->end()
                        ->scalarNode('scope_resolver')->info('Service id of a WikiPublishedScopeResolverInterface mapping the {scope} segment to an owner and back (null: the segment is the owner id of owner_scope_type).')->defaultNull()->end()
                        ->integerNode('max_age')->info('Cache-Control max-age (seconds) of the public pages, sent as "public" with an ETag; 0 sends no-cache (revalidate every time).')->min(0)->max(86400)->defaultValue(300)->end()
                        ->integerNode('search_limit')->info('Hits of the public search page at most.')->min(1)->max(50)->defaultValue(20)->end()
                        ->integerNode('search_min_length')->info('Shortest query searched (characters); a shorter one gives no hit, on the page and through the search port.')->min(1)->max(20)->defaultValue(3)->end()
                        ->scalarNode('search_rate_limiter')->info('Service id of a Symfony RateLimiterFactory applied per client address to the public search (null: none; the host may also limit at its proxy).')->defaultNull()->end()
                        ->scalarNode('layout')->info('Twig template the public pages extend (blocks title, body); null: the bundle\'s minimal standalone layout.')->defaultNull()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `comments` section.
     */
    private function addCommentsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('comments')
                    ->info('1.16: comments of a page (Milkdown 1.6 inline threads and page-level comments) in a right-side panel toggled from the page tabs. Needs editor.type milkdown and nowo-tech/milkdown-editor-bundle >= 1.6. Off: no toggle, no panel, no route, no comment table in the schema. Rights: WikiAction::ViewComments, Comment, ResolveComment, ModerateComments (granted only by a host access checker).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('rate_limiter')->info('Service id of a Symfony RateLimiterFactory applied per user, across all pages, to every comment write (e.g. limiter.wiki_comments). Required when comments are enabled.')->defaultNull()->end()
                        ->scalarNode('page_rate_limiter')->info('Optional service id of a Symfony RateLimiterFactory applied per user and page to every comment write, on top of rate_limiter (null: none).')->defaultNull()->end()
                        ->arrayNode('limits')
                            ->info('Caps per page, thread and comment; a write beyond them answers 422 limit_reached.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('threads_per_page')->info('Open threads of one page (resolved ones do not count).')->min(1)->max(100000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['threads_per_page'])->end()
                                ->integerNode('total_threads_per_page')->info('1.16.1: every thread of one page, resolved ones included (they are kept until a moderator deletes them or the page is purged).')->min(1)->max(100000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['total_threads_per_page'])->end()
                                ->integerNode('user_threads_per_page')->info('1.16.1: open threads one user started on one page.')->min(1)->max(100000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['user_threads_per_page'])->end()
                                ->integerNode('comments_per_thread')->min(1)->max(100000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['comments_per_thread'])->end()
                                ->integerNode('reactions_per_comment')->info('Distinct emoji on one comment.')->min(1)->max(1000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['reactions_per_comment'])->end()
                                ->integerNode('user_reactions_per_comment')->info('Reactions of one user on one comment.')->min(1)->max(1000)->defaultValue(WikiCommentService::DEFAULT_LIMITS['user_reactions_per_comment'])->end()
                            ->end()
                        ->end()
                        ->scalarNode('state_store')->info('Service id of a WikiPanelStateStoreInterface keeping the open / closed state of the panel per user (null: the session).')->defaultNull()->end()
                        ->booleanNode('moderation_panel')->info('1.21, literal boolean. true: users with ModerateComments get "Moderate threads" in the comments panel: every thread of the page with "Delete thread" behind a confirm dialog (DELETE …/comments/threads/{id}). false (default): no such section (the endpoint stays).')->defaultFalse()->end()
                        ->booleanNode('error_notices')->info('1.21. true: a comment write refused for a cap (422 limit_reached) or the rate limit (429) shows its own text (a UiKit toast when the UiKit toast script is loaded, else a notice in the panel). false (default): only the editor\'s "could not be saved".')->defaultFalse()->end()
                        ->enumNode('dock_min_width')
                            ->info('1.29: from which width the comments panel docks as a column beside the page (UiKit side panel drawer_below): md (default, 768 px, as before), lg (1200 px) or xl (1440 px); below it the panel is an overlay drawer. A panel the server renders open starts closed under lg / xl (it opens as a drawer from the toggle). lg is recommended with the page tree.')
                            ->values(['md', 'lg', 'xl'])
                            ->defaultValue('md')
                        ->end()
                        ->enumNode('layout')
                            ->info('1.31: how the comments panel opens (UiKit side panel layout). inline (default, as in 1.30): a column beside the page from dock_min_width, a drawer below it. overlay: a drawer over the page at every width (the text keeps its width); it starts closed on every page (the remembered open state is not applied; ?comments=1 still opens it after load).')
                            ->values(['inline', 'overlay'])
                            ->defaultValue('inline')
                        ->end()
                        ->enumNode('thread_list')
                            ->info('1.31: the thread list of the comments panel (the Milkdown thread component). plain (default, as in 1.30): the component\'s own list. uikit: wiki.js gives it UiKit list rows, a neutral badge with the plural count of each thread ("1 comment", "3 comments", CLDR plural rules of the page language), a UiKit checkbox for "Show resolved", and "Comment thread" for a thread without a title, in the wiki\'s translations.')
                            ->values(['plain', 'uikit'])
                            ->defaultValue('plain')
                        ->end()
                        ->booleanNode('read_view_source')->info('Literal boolean. true: on the read view, viewers with ViewComments who may not edit the page also get its Markdown source (the read-only Milkdown mount with inline highlights; HTML comments, link targets, reference definitions and directive arguments included). false (default): only editors do; the others see the threads rendered by the server.')->defaultFalse()->end()
                        ->scalarNode('shortcut')
                            ->info('Keyboard shortcut of the comments toggle, e.g. "Alt+Shift+C" (exposed as aria-keyshortcuts); null: none.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_string($value) || preg_match('/^(?:(?:Control|Alt|Shift|Meta)\+){1,3}[A-Za-z0-9]$/D', $value) !== 1))
                                ->thenInvalid('nowo_wiki.comments.shortcut must be modifiers and one key, e.g. "Alt+Shift+C", got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `sanitizer` to `editor` settings.
     */
    private function addSanitizerToEditorSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('sanitizer')
                    ->info('1.11: extra HTML allowed in page bodies (e.g. the <details> / <summary> or data-* attributes of a Markdown dialect). script, style, iframe, forms, embeds, style= and on* handlers are always refused.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('extra_allowed_elements')
                            ->info('Element => extra attributes of that element, e.g. {details: [open], summary: []}.')
                            ->useAttributeAsKey('element')
                            ->arrayPrototype()->scalarPrototype()->end()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('extra_allowed_attributes')
                            ->info('Attributes allowed on every allowed element, e.g. [data-callout].')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static function (mixed $sanitizer): bool {
                            try {
                                WikiHtmlSanitizer::assertSafeAllowlist($sanitizer['extra_allowed_elements'] ?? [], $sanitizer['extra_allowed_attributes'] ?? []);
                            } catch (InvalidArgumentException) {
                                return true;
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_wiki.sanitizer: an extra element or attribute is not allowed (script, style, iframe, forms, embeds, URL attributes, style= and on* handlers are always refused), got %s.')
                    ->end()
                ->end()
                ->arrayNode('editor')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('type')
                            ->info('1.11: tiptap = pages are HTML edited with TiptapEditorType; markdown = pages are stored as Markdown (content_markdown, the source) with content_html as its sanitized render cache, edited in a textarea or in markdown_form_type. 1.13: milkdown = markdown with nowo-tech/milkdown-editor-bundle (MilkdownEditorType and its dialect renderer).')
                            ->values([self::EDITOR_TIPTAP, self::EDITOR_MARKDOWN, self::EDITOR_MILKDOWN])
                            ->defaultValue(self::EDITOR_TIPTAP)
                        ->end()
                        ->scalarNode('tiptap_config')->defaultValue('notion')->end()
                        ->scalarNode('markdown_form_type')
                            ->info('1.11: FQCN of the form type of the page body when type is markdown (e.g. a Markdown editor bundle type); null = a plain textarea. It receives the editor options (WikiEvents::EDITOR_OPTIONS).')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_string($value) || !class_exists($value)))
                                ->thenInvalid('nowo_wiki.editor.markdown_form_type must be the class name of a form type, got %s.')
                            ->end()
                        ->end()
                        ->arrayNode('milkdown')
                            ->info('1.13: options of editor.type milkdown.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('page_resolver')
                                    ->info('Service id of the Nowo\\MilkdownEditorBundle\\Markdown\\Resolver\\PageResolverInterface that resolves [[wiki:<uuid>]] links for the viewer in wiki pages; null = the bundle resolver (wiki pages the viewer may read, page_view URLs).')
                                    ->defaultNull()
                                ->end()
                                ->booleanNode('copy_markdown')
                                    ->info('1.15: a "Copy as Markdown" button on the page view, for users who may edit the page only (the raw source holds page ids and directive attributes). Needs nowo-tech/milkdown-editor-bundle >= 1.5.')
                                    ->defaultFalse()
                                ->end()
                                ->enumNode('host_files')
                                    ->info('1.25: resolve host file references (nowo_milkdown_editor.markdown.host_schemes and host_url_patterns) in the per-viewer render of pages and comments, through the host HostFileResolverInterface with the render\'s WikiRenderFrame (space, page, the API\'s reach). auto (default): only when host_url_patterns is set; on: also with host_schemes alone; off: never (as 1.24). Under a reach, a resolver that is not a ContextualHostFileResolverInterface resolves nothing.')
                                    ->values([self::HOST_FILES_AUTO, self::HOST_FILES_ON, self::HOST_FILES_OFF])
                                    ->defaultValue(self::HOST_FILES_AUTO)
                                ->end()
                                ->enumNode('file_cards')
                                    ->info('1.25 (WK-8): how ::file[name]{href size type} cards read in the per-viewer render of pages and comments (UI and API reader view) when no host DirectiveRendererInterface supports "file". link (default, as 1.24): a plain link to the card\'s href. card: Milkdown\'s own file card (FileCard: badge, name, size, link / icon / card views), linked to the URL Milkdown\'s host file resolution gave it (host_files), so a refused file reads *Content not visible*; a host renderer for "file" is then no longer needed. The neutral content_html render keeps the link.')
                                    ->values([self::FILE_CARDS_LINK, self::FILE_CARDS_CARD])
                                    ->defaultValue(self::FILE_CARDS_LINK)
                                ->end()
                                ->booleanNode('file_previews')
                                    ->info('1.28 (Symfony Beacon spec 212 block B): with file_cards: card, a view="preview" card of the per-viewer render frames the preview URL the host\'s Milkdown FilePreviewResolverInterface gives it (inside the render\'s WikiRenderFrame; under the API\'s reach only host-reference cards are asked), sandboxed with nowo_milkdown_editor.markdown.file_preview_sandbox, lazy and without referrer. Milkdown\'s default resolver answers only for its preview templates, so without a host resolver or a preview template nothing changes. The page CSP needs frame-src for the preview origin. false: preview cards read as cards (as 1.27).')
                                    ->defaultTrue()
                                ->end()
                                ->booleanNode('stable_heading_ids')
                                    ->info('1.40 (Milkdown >= 1.18 stable_heading_ids): heading ids stay the same while a page is edited (a renamed heading keeps its id, written as the {#id} suffix when it differs from the text\'s slug), so links to a section keep working. false: the editor computes ids from the text, as before 1.40.')
                                    ->defaultTrue()
                                ->end()
                                ->arrayNode('link_picker')
                                    ->info('1.40 (Milkdown >= 1.18 link_picker): one picker for the link button, Ctrl+K and [[ — a wiki page of this wiki or another wiki of the same tenant, then a section; or an external http, https or mailto URL. Serves the internal JSON routes link_candidates and link_sections. Needs editor.type milkdown and a rate limiter.')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultFalse()->end()
                                        ->booleanNode('cross_wiki')->defaultTrue()->info('Also offer pages of the other wikis of the same tenant (tenant_paths row, or a host LinkPicker\\WikiLinkTenantResolverInterface); never with search.scope: space nor from search.excluded_spaces. Read per request through LinkPicker\\WikiLinkPickerSettingsInterface.')->end()
                                        ->scalarNode('rate_limiter')->defaultNull()->info('Service id of a Symfony RateLimiterFactory applied per user to both picker routes (e.g. limiter.wiki_link_picker). Required when enabled.')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addSecurityPart(ArrayNodeDefinition $security): void
    {
        $security
            ->children()
                ->scalarNode('access_checker')->defaultNull()->end()
                ->arrayNode('access_roles')
                    ->info('General gate of the wiki (REQ-UI-002). An empty list grants nothing through this gate.')
                    ->scalarPrototype()->end()
                    ->defaultValue(self::DEFAULT_ACCESS_ROLES)
                ->end()
                ->arrayNode('roles')
                    ->info('Roles per action (REQ-UI-003 security.roles.<action>). null = the default. admin = every action; an empty list grants that action to nobody but the admin roles.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->rolesNode('admin'))
                        ->append($this->rolesNode('list'))
                        ->append($this->rolesNode('create'))
                        ->append($this->rolesNode('edit'))
                        ->append($this->rolesNode('history'))
                        ->append($this->rolesNode('archive'))
                        ->append($this->rolesNode('ai'))
                        ->append($this->rolesNode('import'))
                        ->append($this->rolesNode('export'))
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `ai_roles` to `allow_unauthenticated` settings.
     */
    private function addSecurityAiRolesToAllowUnauthenticatedSections(ArrayNodeDefinition $security): void
    {
        $security
            ->children()
                ->booleanNode('allow_unauthenticated')
                    ->info('DEV / DEMO ONLY: allow every wiki action without a role check. Literal boolean; refused in the prod environment and in non-debug kernels (test* environments excepted).')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    /**
     * Adds the `security` section; its large children have their own methods.
     */
    private function addSecuritySection(ArrayNodeDefinition $rootNode): void
    {
        $security = $rootNode->children()->arrayNode('security');
        $security
            ->addDefaultsIfNotSet();
        $this->addSecurityPart($security);
        $this->addSecurityAiRolesToAllowUnauthenticatedSections($security);
    }

    /**
     * Adds the `search` to `search_kit_provider` settings.
     */
    private function addSearchToSearchKitProviderSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('search')
                    ->info('1.21: the search page (routes.search).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('scope')
                            ->info('all (default): one space (?space=) or every space the user may read. space: always one space — a request without a valid ?space= is 404, and the space becomes the request attribute spaceSlug (as on the space pages, for host listeners, tabs and breadcrumbs).')
                            ->values(['all', 'space'])
                            ->defaultValue('all')
                        ->end()
                        ->arrayNode('excluded_spaces')
                            ->info('With scope: space, the space slugs that have no search page (404). Default: none.')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('search_kit_provider')
                    ->info('1.44 (SearchKit spec 240), 1.46 (SearchKit provider base): wiki pages in SearchKit\'s "search everywhere" (header search, palette, results page, recents) through the wiki\'s own read rules. Off by default; `true` turns it on (literal boolean). Needs nowo-tech/search-kit-bundle >= 1.10.1 (optional, PHP >= 8.3; a security requirement): without it, or with an older one, nothing is registered. See docs/USAGE.md "SearchKit provider".')
                    ->canBeEnabled()
                    ->children()
                        ->integerNode('priority')->defaultValue(40)->info('Tag priority of the provider: SearchKit lists its groups highest first.')->end()
                        ->integerNode('candidates')->defaultValue(200)->min(10)->max(1000)->info('Matching rows a search reads at most (one query, title matches first) before the page / ancestor read rule: only the readable ones are shown and counted; the total is exact unless the readable rows fill this window.')->end()
                        ->enumNode('scope')
                            ->info('What a SearchKit scope id selects. owner (default): the spaces whose owner id it is (e.g. a project UUID). slug: the space with that slug. An unknown or forbidden scope finds nothing.')
                            ->values(['owner', 'slug'])
                            ->defaultValue('owner')
                        ->end()
                        ->scalarNode('viewer_resolver')->defaultNull()->info('Service id of a Search\\WikiSearchViewerResolverInterface (the user of a SearchKit user identifier). null: user_provider.')->end()
                        ->scalarNode('user_provider')->defaultValue('security.user_providers')->info('Without viewer_resolver: the Symfony user provider service that loads the viewer by identifier (default: every provider of the security configuration). Missing: no rows.')->end()
                        ->scalarNode('icon')->defaultNull()->info('UX Icons name of the rows (e.g. tabler:notes). null: SearchKit\'s icon of the "wiki" kind (nowo_search_kit.icons.wiki).')->end()
                        ->enumNode('tenant')
                            ->info('1.46: which spaces the palette searches. current (default; owner decision of 2026-11-19 for every quick-access list): only the spaces of the current tenant(s) — their LinkPicker\\WikiLinkTenantResolverInterface key is exactly one of the tenant_resolver\'s current tenant keys (1.47: a list); none: nothing. all: every space the viewer may read (the 1.44/1.45 behaviour).')
                            ->values(['current', 'all'])
                            ->defaultValue('current')
                        ->end()
                        ->scalarNode('tenant_resolver')->defaultNull()->info('1.46: service id of a Search\\WikiSearchTenantResolverInterface (one current tenant) or, 1.47, a Search\\WikiSearchTenantsResolverInterface (a list of current tenants). null: Search\\WikiTenantPathsSearchTenantResolver (without tenant_paths every space is one tenant; with tenant_paths: none, so alias your own or set tenant: all).')->end()
                        ->booleanNode('sensitive')->defaultFalse()->info('1.46: page titles are sensitive: the group is then off while SearchKit keeps recents in the browser without revalidating them (recent.enabled true, recent.revalidate false). Literal boolean.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `api`, `client_api` (2.10.0) and `import_export` settings.
     */
    private function addApiToImportExportSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('api')
                    ->info('1.24 (spec 218): a REST API for scripts and agents with a host token. Off: no route, service, listener or table. See docs/API.md.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('prefix')
                            ->defaultValue('/api/wiki/v1')
                            ->info('Base path of the API. Not affected by web_ui.path_prefix or the tenant paths.')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !is_string($value) || preg_match('#^(/[a-z0-9][a-z0-9._-]*)+$#D', $value) !== 1)
                                ->thenInvalid('api.prefix must be a path such as /api/wiki/v1, without a trailing slash.')
                            ->end()
                        ->end()
                        ->booleanNode('quota_listener_required')
                            ->defaultTrue()
                            ->info('Page creates and unarchives through the API are refused unless a listener answers nowo_wiki.quota.check. false: a host with no plan limits.')
                        ->end()
                        ->integerNode('max_body_bytes')->defaultValue(1048576)->min(1024)->max(16777216)->info('Largest JSON body, in bytes (413 above). Uploads are the files hook\'s business.')->end()
                        ->integerNode('search_candidates')->defaultValue(500)->min(100)->max(5000)->info('Rows a search request reads at most before filtering what the reader may see (owner Q-O6).')->end()
                        ->booleanNode('read_level_comments')
                            ->defaultFalse()
                            ->info('2.8: a Read token may start a thread and reply, where its person may comment (the space checker and the role gate still decide). Resolving, editing or deleting one\'s own comment stay at Edit, moderation at Full. Ignored when api.hooks.comment_level names a policy. false: comments need Edit (the 1.24 table).')
                        ->end()
                        ->arrayNode('hooks')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('authenticator')->defaultNull()->info('Required with enabled: Api\\Hook\\WikiApiAuthenticatorInterface.')->end()
                                ->scalarNode('directory')->defaultNull()->info('Required with enabled: Api\\Hook\\WikiApiDirectoryInterface.')->end()
                                ->scalarNode('rate_limiter')->defaultNull()->info('Api\\Hook\\WikiApiRateLimiterInterface. null: every request 429.')->end()
                                ->scalarNode('plan_gate')->defaultNull()->info('Api\\Hook\\WikiApiPlanGateInterface. null: 403 PLAN_001.')->end()
                                ->scalarNode('users')->defaultNull()->info('Api\\Hook\\WikiApiUsersInterface. null: no person has an id.')->end()
                                ->scalarNode('idempotency_store')->defaultNull()->info('Api\\Hook\\WikiApiIdempotencyStoreInterface. null: the bundle table <table_prefix>_api_idempotency.')->end()
                                ->scalarNode('wiki_management')->defaultNull()->info('Api\\Hook\\WikiApiWikiManagementInterface. null: 403 WIKI_001.')->end()
                                ->scalarNode('files')->defaultNull()->info('Api\\Hook\\WikiApiFilesInterface. null: no files (403 FILE_001, empty lists).')->end()
                                ->scalarNode('comment_level')->defaultNull()->info('2.8: Api\\Hook\\WikiApiCommentLevelPolicyInterface, the level step of starting a thread and replying (per channel, per wiki). null: api.read_level_comments decides.')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('client_api')
                    ->info('2.10.0 (Beacon spec 281 D1): the stateless client API v1 for a first-party desktop app, with its own prefix, firewall and family tokens (scopes wiki:read, wiki:comment). Off until principal_resolver is set; needs api.enabled. See docs/CLIENT-API.md.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('principal_resolver')->defaultNull()->info('Service id of a ClientApi\\Contract\\WikiClientPrincipalResolverInterface. null: no client API (no route, service, listener or parameter).')->end()
                        ->scalarNode('context_policy')->defaultNull()->info('Required with principal_resolver: ClientApi\\Contract\\WikiClientContextPolicyInterface (contexts, and the where of each).')->end()
                        ->scalarNode('token_revoker')->defaultNull()->info('ClientApi\\Contract\\WikiClientTokenRevokerInterface: POST logout revokes the presented token (spec 281 FR-014). null: logout answers 204 but the token stays valid until it expires (me.features.server_logout false).')->end()
                        ->scalarNode('web_url_resolver')->defaultNull()->info('ClientApi\\Contract\\WikiClientWebUrlResolverInterface: absolute web_url of wikis, pages, threads and comments. null: every web_url is null.')->end()
                        ->scalarNode('prefix')
                            ->defaultValue('/api/wiki-client/v1')
                            ->info('Base path of the client API (exposed as %nowo_wiki.client_api.prefix% for security.yaml). Must not overlap api.prefix.')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !is_string($value) || preg_match('#^(/[a-z0-9][a-z0-9._-]*)+$#D', $value) !== 1)
                                ->thenInvalid('client_api.prefix must be a path such as /api/wiki-client/v1, without a trailing slash.')
                            ->end()
                        ->end()
                        ->scalarNode('base_url')
                            ->defaultNull()
                            ->info('Absolute URL the app is served from (scheme, host and base path, no trailing slash), such as https://wiki.example (https; http only for localhost or 127.0.0.1): file links are <base_url><prefix>/wikis/{wiki}/files/{uuid}. null: the request\'s (configure framework.trusted_proxies and trusted_hosts).')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_string($value) || preg_match('#^(?:https://[A-Za-z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?::\d{1,5})?(?:/[A-Za-z0-9._~-]+)*$#D', $value) !== 1))
                                ->thenInvalid('client_api.base_url must be an absolute https URL (http only for localhost or 127.0.0.1) without a trailing slash, query or fragment, such as https://wiki.example.')
                            ->end()
                        ->end()
                        ->scalarNode('context_header')
                            ->defaultValue('X-Beacon-Context')
                            ->info('The header naming the context of a request (personal, org:<uuid>), unless the token is bound to one.')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => !is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $value) !== 1)
                                ->thenInvalid('client_api.context_header must be an HTTP header name such as X-Beacon-Context.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('import_export')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->integerNode('max_upload_bytes')->defaultValue(52428800)->min(1048576)->max(524288000)->end()
                        ->integerNode('max_document_bytes')->defaultValue(WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES)->min(1024)->max(WikiArchiveHelper::DEFAULT_MAX_UNCOMPRESSED_BYTES)->info('1.21.1: largest Markdown document an import accepts, in bytes. A ZIP entry over it is refused before anything is extracted (or as soon as a lying entry passes it), and a file over it in a directory source (wiki:import) before anything is written.')->end()
                        ->integerNode('max_json_bytes')->defaultValue(WikiArchiveHelper::DEFAULT_MAX_JSON_BYTES)->min(1024)->max(WikiArchiveHelper::DEFAULT_MAX_UNCOMPRESSED_BYTES)->info('2.11.0: largest JSON file of a JSON outline export an import accepts, in bytes. Refused before anything is extracted (or as soon as a lying entry passes it); the JSON files are also checked against memory_limit from their structure (every object or array counted at 512 bytes once decoded) before any is decoded.')->end()
                        ->integerNode('max_attachments_per_import')->defaultValue(WikiJsonExportImporter::DEFAULT_MAX_ATTACHMENTS_PER_IMPORT)->min(0)->info('2.11.0: most files one JSON outline import stores as attachments (each file of the export is stored once and linked from every page pointing at it); the others are skipped and reported.')->end()
                        ->integerNode('max_attachments_per_page')->defaultValue(WikiJsonExportImporter::DEFAULT_MAX_ATTACHMENTS_PER_PAGE)->min(0)->info('2.11.0: most files a JSON outline import stores for one page; the others are skipped and reported.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `space_icon` to `ai` settings.
     */
    private function addSpaceIconToAiSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('space_icon')
                    ->info('1.32: the optional UX icon of a wiki space (WikiSpace::icon).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('allowed_prefixes')
                            ->info('Icon set prefixes accepted in `<prefix>:<name>` (the setter and the form field reject any other).')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->validate()->ifTrue(static fn (array $v): bool => array_filter($v, static fn (mixed $p): bool => !is_string($p) || preg_match('/^[a-z0-9-]+$/D', $p) !== 1) !== [])->thenInvalid('Each prefix must match [a-z0-9-]+.')->end()
                            ->defaultValue(['tabler'])
                        ->end()
                        ->append($this->iconPickerNode('space'))
                        ->append($this->iconEmojiNode('space'))
                    ->end()
                ->end()
                ->arrayNode('page_icon')
                    ->info('1.38: the optional icon of a page (WikiPage::icon): the space icon\'s format (`<prefix>:<name>`, a prefix of space_icon.allowed_prefixes). A page with an icon shows it before its title in the page tree and next to the page title; the REST API and import / export read and write it.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('form_field')->defaultFalse()->info('true: the page form (new and edit) gets an optional "Icon" field. false (default): no field, the icon is kept as it is when the page is saved.')->end()
                        ->append($this->iconPickerNode('page'))
                        ->append($this->iconEmojiNode('page'))
                    ->end()
                ->end()
                ->arrayNode('pagination')
                    ->info('REQ-PERF-001: caps on the list pages of the manage UI.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('spaces_per_page')->defaultValue(24)->min(1)->max(500)->info('Space cards per page on the wiki index (?page=N).')->end()
                        ->integerNode('revisions_per_page')->defaultValue(25)->min(1)->max(500)->info('Revisions per page on the page history (?page=N).')->end()
                        ->integerNode('max_tree_pages')->defaultValue(500)->min(10)->max(10000)->info('Maximum pages loaded into the sidebar page tree; a notice links to search when more exist.')->end()
                    ->end()
                ->end()
                ->arrayNode('ai')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('agent')->defaultValue('wiki_assistant')->cannotBeEmpty()->end()
                        ->booleanNode('context_injection')->defaultTrue()->info('Inject search hits into the system prompt (in addition to optional agent tools).')->end()
                        ->integerNode('max_context_pages')->defaultValue(8)->min(1)->max(25)->end()
                        ->integerNode('max_context_chars')->defaultValue(12000)->min(1000)->max(100000)->end()
                        ->scalarNode('system_prompt')->defaultNull()->end()
                        ->integerNode('http_timeout')->defaultValue(30)->min(1)->max(600)->info('Idle timeout and max duration (seconds) of the nowo_wiki.ai.http_client service; set it as http_client of your AI platform.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addRoutesPart(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('index')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_index')->end()
                ->end()->end()
                ->arrayNode('space')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space')->end()
                ->end()->end()
                ->arrayNode('page_view')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_view')->end()
                ->end()->end()
                ->arrayNode('page_edit')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/edit')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_edit')->end()
                ->end()->end()
                ->arrayNode('page_new')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/new')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_new')->end()
                ->end()->end()
                ->arrayNode('page_history')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/history')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_history')->end()
                ->end()->end()
                ->arrayNode('page_diff')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/diff')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_diff')->end()
                ->end()->end()
                ->arrayNode('page_archive')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/archive')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_archive')->end()
                ->end()->end()
                ->arrayNode('search')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/search')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_search')->end()
                ->end()->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addRoutesPart2(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('ai_ask')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/ask')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_ai_ask')->end()
                ->end()->end()
                ->arrayNode('space_export')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/export')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_export')->end()
                ->end()->end()
                ->arrayNode('space_import')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/import')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_import')->end()
                ->end()->end()
                ->arrayNode('page_unarchive')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/unarchive')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_unarchive')->end()
                ->end()->end()
                ->arrayNode('page_restore')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/revisions/{revisionNumber}/restore')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_restore')->end()
                ->end()->end()
                ->arrayNode('attachment_upload')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/attachments')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_attachment_upload')->end()
                ->end()->end()
                ->arrayNode('attachment_download')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/attachments/{attachmentId}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_attachment_download')->end()
                ->end()->end()
                ->arrayNode('page_favourite')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/favourite')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_favourite')->end()
                ->end()->end()
                ->arrayNode('favourite_remove')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/favourites/{favouriteId}/remove')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_favourite_remove')->end()
                ->end()->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addRoutesPart3(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('page_version_save')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/versions/new')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_version_save')->end()
                ->end()->end()
                ->arrayNode('page_version_copy')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/revisions/{revisionNumber}/copy')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_version_copy')->end()
                ->end()->end()
                ->arrayNode('page_delete')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/delete')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_delete')->end()
                ->end()->end()
                ->arrayNode('space_trash')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/trash')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_trash')->end()
                ->end()->end()
                ->arrayNode('trash_restore')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/trash/{batchId}/restore')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_trash_restore')->end()
                ->end()->end()
                ->arrayNode('trash_purge')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/trash/{batchId}/purge')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_trash_purge')->end()
                ->end()->end()
                ->arrayNode('page_move')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/move')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_move')->end()
                ->end()->end()
                ->arrayNode('space_tree')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/tree/{action}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_tree')->end()
                ->end()->end()
                ->arrayNode('page_comments')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/comments/{path}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_comments')->end()
                ->end()->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addRoutesPart4(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('space_panel_state')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/panel-state')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_panel_state')->end()
                ->end()->end()
                ->arrayNode('page_collab')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/collab/{action}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_collab')->end()
                ->end()->end()
                ->arrayNode('link_candidates')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/link-candidates')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_link_candidates')->end()
                ->end()->end()
                ->arrayNode('link_sections')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/link-candidates/{pageId}/sections')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_link_sections')->end()
                ->end()->end()
                ->arrayNode('space_tree_bulk')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/tree/bulk/{action}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_tree_bulk')->end()
                ->end()->end()
                ->arrayNode('page_preview')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/preview/{pageId}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_preview')->end()
                ->end()->end()
                ->arrayNode('person_preview')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/preview/people/{handle}')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_person_preview')->end()
                ->end()->end()
                ->arrayNode('space_tree_children')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/tree/children')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_tree_children')->end()
                ->end()->end()
                ->arrayNode('space_templates')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/templates')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_templates')->end()
                ->end()->end()
                ->arrayNode('space_template_edit')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/templates/{templateId}/edit')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_template_edit')->end()
                ->end()->end()
                ->arrayNode('space_template_delete')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/templates/{templateId}/delete')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_space_template_delete')->end()
                ->end()->end()
                ->arrayNode('page_save_as_template')->addDefaultsIfNotSet()->children()
                    ->scalarNode('path')->defaultValue('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/save-as-template')->end()
                    ->scalarNode('name')->defaultValue('nowo_wiki_page_save_as_template')->end()
                ->end()->end()
            ->end();
    }

    /**
     * Adds the `routes` section; its large children have their own methods.
     */
    private function addRoutesSection(ArrayNodeDefinition $rootNode): void
    {
        $routes = $rootNode->children()->arrayNode('routes');
        $routes
            ->addDefaultsIfNotSet();
        $this->addRoutesPart($routes);
        $this->addRoutesPart2($routes);
        $this->addRoutesPart3($routes);
        $this->addRoutesPart4($routes);
    }

    /**
     * Adds the `enabled` to `reading_align` settings.
     */
    private function addWebUiEnabledToReadingAlignSections(ArrayNodeDefinition $webUi): void
    {
        $webUi
            ->children()
                ->booleanNode('enabled')
                    ->info('false: the nowo_wiki route loader registers no route.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('space_index')
                    ->info('1.21: false = the tenant-less space index (routes.index, /tools/wiki) is not registered (no route, so 404), for hosts whose spaces live under their own pages (tenant_paths). Its breadcrumb link disappears with it.')
                    ->defaultTrue()
                ->end()
                ->enumNode('import_export')
                    ->info('1.21: where the space home offers import and export. page (default) = the Outline / Notion exports in the header and the import card on the page; dialog = one "Import & export" header action that opens a dialog with both.')
                    ->values(['page', 'dialog'])
                    ->defaultValue('page')
                ->end()
                ->arrayNode('import_export_dialog')
                    ->info('2.14.0 (WK-IMPORT-HOST): the Import & export dialog of the space home (web_ui.import_export: dialog; its content template is web_ui.templates.import_export_form).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('actions_order')
                            ->values(self::IMPORT_EXPORT_DIALOG_ACTIONS_ORDERS)
                            ->defaultValue('primary_first')
                            ->info('2.14.0: order of the buttons of the dialog footer. primary_first (default, the UiKit form actions) = Import, then Cancel. cancel_first = Cancel, then Import last. The DOM order is the visual and the focus order. The template gets it as actions_order.')
                        ->end()
                        ->booleanNode('register_modal')
                            ->info('2.14.0: true (default) = the space page registers _import_export_dialog.html.twig in nowo_ui_modals. false = it does not: the host draws its own dialog (and its "Import & export" action opens the import route as before).')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('assets')
                    ->info('1.21: the bundle\'s own wiki.css / wiki.js tags in nowo_ui_styles / nowo_ui_scripts. false (or styles: false / scripts: false) for hosts that bundle the sources themselves (Vite, AssetMapper): the block then prints nothing of the bundle (styles: false also leaves out the UiKit stylesheet the scaffold adds, scripts: false the UiKit / rich-content scripts the page adds).')
                    ->addDefaultsIfNotSet()
                    ->beforeNormalization()
                        ->ifTrue(static fn (mixed $v): bool => is_bool($v))
                        ->then(static fn (bool $v): array => ['styles' => $v, 'scripts' => $v])
                    ->end()
                    ->children()
                        ->booleanNode('styles')->defaultTrue()->end()
                        ->booleanNode('scripts')->defaultTrue()->end()
                    ->end()
                ->end()
                ->booleanNode('tree_rail')
                    ->info('1.29, literal boolean. true: the page tree card of the space home and the page view gets a collapse button (UiKit rail_toggle) that folds it to a thin rail; the state is kept per user in the panel state store (comments.state_store, default the session; localStorage without a session) and ?tree=rail|full overrides it. false (default): no button, as before.')
                    ->defaultFalse()
                ->end()
                ->enumNode('tree_collapsed_mode')
                    ->info('1.30, with tree_rail: what a collapsed tree leaves on the page view. rail (default, as in 1.29): a thin rail with the vertical "Pages" title. hidden: nothing (the main column takes the whole width); an expand button (UiKit rail_toggle) appears in the page header toolbar, before the comments toggle, and reopens it. The state is kept as with rail (panel state store, ?tree=rail|full). The space home (no tab row) keeps the rail.')
                    ->values(['rail', 'hidden'])
                    ->defaultValue('rail')
                ->end()
                ->arrayNode('read_view')
                    ->info('1.30: the read-only editor of the page view (commenters with the page source, comments.read_view_source).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('seamless_swap')
                            ->info('1.30, literal boolean. true: the read-only editor is mounted in the same box as the server-rendered body (one grid cell, the larger height reserved, no reflow), styled with the same typography (--nowo-wiki-read-* tokens on both) and cross-faded in when ready (no fade with prefers-reduced-motion). false (default): as in 1.29, the editor replaces the hidden body when ready.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('edit_view')
                    ->info('1.33: the edit form of an existing page.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('layout')
                            ->info('1.33. form (default, as in 1.32): the UiKit form scaffold (header, tab row, the form). read: the read view\'s layout around the form: the page tree (with tree_rail, its fold state and its toolbar button), the reading column (reading_width / reading_align), the card toolbar (page_header.toolbar_position: card) and the in-wiki path (page_header.path: card); the form takes the place of the page body (block wiki_page_form_body, in .nowo-wiki-edit-body, which gives the editor the read view\'s typography). The new-page form keeps the form layout.')
                            ->values(['form', 'read'])
                            ->defaultValue('form')
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('new_page_dialog')
                    ->info('1.35, literal boolean. true: "New page" opens a dialog with the new-page form: from the page actions of the page view, and from a menu on each row of the page tree (tree.enabled; right click, the row\'s «…» button, or the ContextMenu key / Shift+F10) with "New page above", "New page below" and "New page as child", each opening the dialog with the place filled in. The menu shows only the choices the user may take (the create right on the space, Edit on the parent page); the server checks them again. The new-page form then takes the hidden parent / position fields (also as ?parent=&position= on its own page). false (default): no dialog, no menu, the new-page form as in 1.34.')
                    ->defaultFalse()
                ->end()
                ->enumNode('page_nav')
                    ->info('1.39: previous / next page links on the page view, in the tree\'s reading order (depth first: a page, its children, then its next sibling), with each neighbour\'s icon and title. Built from the sidebar tree the view already loaded (readable, active pages, at most pagination.max_tree_pages; no extra query); nothing at the ends. top: under the in-wiki path and the card toolbar; bottom: at the end of the content; both; none (default): no links.')
                    ->values(['none', 'top', 'bottom', 'both'])
                    ->defaultValue('none')
                ->end()
                ->enumNode('children')
                    ->info('1.30: the direct sub-pages of the page view (readable, not archived, tree order, one query): a "N subpages" chip near the top of the page that opens the list, and a "Pages in this section" card after the body. never (default, as in 1.29): neither; always: both; auto: only while the tree is collapsed or on one column (under 62rem).')
                    ->values(['never', 'auto', 'always'])
                    ->defaultValue('never')
                ->end()
                ->booleanNode('breadcrumb_current_label')
                    ->info('1.30, literal boolean, needs nowo-tech/breadcrumb-kit-bundle >= 2.17 (optional). true: the page view names the current BreadcrumbKit crumb after the page title (BreadcrumbCurrentLabelInterface). Without BreadcrumbKit, or with an older one, nothing happens.')
                    ->defaultFalse()
                ->end()
                ->enumNode('narrow_tree_position')
                    ->info('1.29: where the page tree goes on the page view below 62rem (one column): before (default, as before) or after the page.')
                    ->values(['before', 'after'])
                    ->defaultValue('before')
                ->end()
                ->enumNode('reading_width')
                    ->info('1.29: width of the page view\'s main column. full (default, as before): the whole column; readable: centred, at most --nowo-wiki-reading-width (default the UiKit --nowo-ui-reading-width, 75ch). 1.38 text: the content card takes the whole main column (no empty band beside it on a wide screen) and the text inside it (path, title, body, editor, revision line) keeps that measure, placed by reading_align.')
                    ->values(['full', 'readable', 'text'])
                    ->defaultValue('full')
                ->end()
                ->enumNode('page_meta')
                    ->info('1.31: where the page view shows the revision and its date. scaffold (default, as in 1.30): the UiKit show scaffold\'s meta list (Revision / Updated, Y-m-d H:i). card: one muted footer line of the content card ("v3 · Updated …"), the date in the reader\'s locale (medium date, short time; Y-m-d H:i without the intl extension).')
                    ->values(['scaffold', 'card'])
                    ->defaultValue('scaffold')
                ->end()
                ->enumNode('reading_align')
                    ->info('1.30, with reading_width: readable: where the column sits in the main area. center (default, as in 1.29): centred; start: at the start, next to the tree, with the same maximum width. 1.38, with reading_width: text: where the text sits inside the full-width card (start: aligned to the card\'s start edge).')
                    ->values(['center', 'start'])
                    ->defaultValue('center')
                ->end()
            ->end();
    }

    /**
     * Adds the `page_header` to `layout_template` settings.
     */
    private function addWebUiPageHeaderToLayoutTemplateSections(ArrayNodeDefinition $webUi): void
    {
        $webUi
            ->children()
                ->arrayNode('page_header')
                    ->info('1.29: header of the page view and the edit form.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('layout')
                            ->info('stacked (default, as before): the UiKit header, then the tab row (Page / Edit / History + the comments toggle). compact: the tabs and the actions (icon buttons and a "more" menu, the comments toggle at the end) on one row under the title (UiKit tabs_inline).')
                            ->values(['stacked', 'compact'])
                            ->defaultValue('stacked')
                        ->end()
                        ->enumNode('title')
                            ->info('both (default): the header title and the page body as written. dedupe: on the read view (server body and the read-only editor), a first body heading <h1> whose text equals the page title (trimmed, spaces collapsed, case-insensitive) is not shown; the stored revision, the editor, search, export and the API are unchanged. 1.30 body: the other way round: when the body starts with that <h1>, the page view header shows neither the title nor the space subtitle (UiKit compact presentation: the title stays as a visually hidden <h1>; the tabs, actions and toolbar stay) and the body keeps its heading; without such a heading the header is unchanged. 1.31 card: the page view header never shows the title (as with body); when the body does not start with that <h1>, the title is printed as the <h1> of the content card, after the path / sub-pages head and before the body (--nowo-wiki-read-h1-size).')
                            ->values(['both', 'dedupe', 'body', 'card'])
                            ->defaultValue('both')
                        ->end()
                        ->enumNode('tabs')
                            ->info('1.30. row (default, as in 1.29): the Page / Edit / History tabs (tab row, or inline in the compact header). toolbar: no tabs; on the page view Edit (pencil) and History (clock) are icon buttons of the toolbar (tree toggle, Edit, History, host buttons, comments, then the actions and the "more" menu); on the edit form and the history "Back to page" replaces the Page tab; the current view keeps aria-current="page". Uses the one-row header whatever layout is.')
                            ->values(['row', 'toolbar'])
                            ->defaultValue('row')
                        ->end()
                        ->enumNode('toolbar_position')
                            ->info('1.30. header (default, as in 1.29): the page view toolbar is in the page header. card: it moves to the top right of the content (server body and read-only editor), sticky while the page scrolls; the header keeps the title (or nothing with title: body) and the tabs (unless tabs: toolbar).')
                            ->values(['header', 'card'])
                            ->defaultValue('header')
                        ->end()
                        ->arrayNode('edit_toolbar')
                            ->info('1.33: the tabs / toolbar of the edit form of a page.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->enumNode('current_tab')
                                    ->info('shown (default, as in 1.32): the Edit tab (or toolbar button) stays, marked current. hidden: the edit form leaves it out (Page / History only).')
                                    ->values(['shown', 'hidden'])
                                    ->defaultValue('shown')
                                ->end()
                                ->enumNode('back')
                                    ->info('none (default, as in 1.32): no extra button. view: a "View page" icon button (UiKit `view` icon, an eye) among the header actions of the edit form; with tabs: toolbar it takes the place of "Back to page".')
                                    ->values(['none', 'view'])
                                    ->defaultValue('none')
                                ->end()
                            ->end()
                        ->end()
                        ->enumNode('path')
                            ->info('1.30. none (default, as in 1.29). card: the in-wiki path (space › ancestors) above the page body of the page view, each level a link; more than three levels fold the middle ones into a "…" menu; under 30rem only "‹ parent". An ancestor the viewer may not read is "…" without link, title or name.')
                            ->values(['none', 'card'])
                            ->defaultValue('none')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('slots')
                    ->info('1.21: host templates drawn in place of a part of the pages (included with the page variables; null = the bundle part). sidebar: the page tree card of the space home and the page view; space_intro: the search card of the space home; page_header_extra: after the page header of the page view (before the tab row); 1.30 page_header_toolbar: host buttons in the page header toolbar of the page view and the edit form (compact header: before the tree and comments toggles; stacked header: at the end of the tab row).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('sidebar')->defaultNull()->end()
                        ->scalarNode('space_intro')->defaultNull()->end()
                        ->scalarNode('page_header_extra')->defaultNull()->end()
                        ->scalarNode('page_header_toolbar')->defaultNull()->end()
                    ->end()
                ->end()
                ->scalarNode('path_prefix')
                    ->info('Prefix of every wiki route path (e.g. /admin). null = none.')
                    ->defaultNull()
                ->end()
                ->scalarNode('layout_template')
                    ->info('Layout the pages extend. null = nowo_ui_kit.layouts.admin. It must render the UiKit canonical blocks (2.0: a pre-1.10 layout is no longer wrapped in a bridge).')
                    ->defaultNull()
                ->end()
                ->scalarNode('date_formatter')
                    ->info('2.6: service id implementing Nowo\\WikiBundle\\Ui\\WikiDateFormatterInterface::format(DateTimeInterface $at, string $kind): string (kinds "datetime" and "date"): how the trash and the version history print their dates (the host\'s own format, locale and time zone). Null: Y-m-d H:i / Y-m-d.')
                    ->defaultNull()
                ->end()
            ->end();
    }

    /**
     * Adds the `templates` to `css_framework` settings.
     */
    private function addWebUiTemplatesToCssFrameworkSections(ArrayNodeDefinition $webUi): void
    {
        $webUi
            ->children()
                ->arrayNode('templates')
                    ->info('Per-page template overrides (page id => template); null = the bundle template.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('index')->defaultNull()->end()
                        ->scalarNode('space')->defaultNull()->end()
                        ->scalarNode('page_view')->defaultNull()->end()
                        ->scalarNode('page_edit')->defaultNull()->end()
                        ->scalarNode('page_history')->defaultNull()->end()
                        ->scalarNode('page_diff')->defaultNull()->end()
                        ->scalarNode('search')->defaultNull()->end()
                        ->scalarNode('ai_ask')->defaultNull()->end()
                        ->scalarNode('page_move')->defaultNull()->end()
                        ->scalarNode('trash')->defaultNull()->end()
                        ->scalarNode('page_version')->defaultNull()->end()
                        ->scalarNode('trash_purge')->defaultNull()->end()
                        ->scalarNode('space_templates')->defaultNull()->info('2.19 (templates.enabled): the space\'s template list; null = @NowoWikiBundle/manage/space_templates.html.twig.')->end()
                        ->scalarNode('space_template_edit')->defaultNull()->info('2.19 (templates.enabled): the new / edit template form; null = @NowoWikiBundle/manage/space_template_edit.html.twig.')->end()
                        ->scalarNode('import_export_form')->defaultNull()->info('2.14.0: the content of the Import & export dialog (the GET fragment, the 422 answer and the body of the full page); null = @NowoWikiBundle/manage/_import_export_form.html.twig. Gets import_form, export_links, bundle, dialog (true in the dialog, false on the page), actions_order and, on the page, space_href.')->end()
                    ->end()
                ->end()
                ->arrayNode('tab_icons')
                    ->info('1.18: icon of each page tab (Page / Edit / History), so the tab row follows the host tab style (text, icon and text, icon only). A UiKit icon name, [prefix:]name in lowercase letters, digits and single hyphens (tabler:* renders with the ux_icon or tabler-icons set); null or "" = no icon on that tab.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->tabIconNode('page'))
                        ->append($this->tabIconNode('edit'))
                        ->append($this->tabIconNode('history'))
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `web_ui` section; its large children have their own methods.
     */
    private function addWebUiSection(ArrayNodeDefinition $rootNode): void
    {
        $webUi = $rootNode->children()->arrayNode('web_ui');
        $webUi
            ->info('Wiki Web UI (REQ-UI-001 / REQ-UI-003): the pages extend the UiKit page scaffolds; the CSS stack, icons and row actions come from nowo_ui_kit.')
            ->addDefaultsIfNotSet();
        $this->addWebUiEnabledToReadingAlignSections($webUi);
        $this->addWebUiPageHeaderToLayoutTemplateSections($webUi);
        $this->addWebUiTemplatesToCssFrameworkSections($webUi);
    }

    /**
     * Resolved roles per action: security.roles.<action>, else the default ({@see self::DEFAULT_ROLES}).
     *
     * @param array<string, mixed> $security processed `security` node
     *
     * @return array<string, list<string>> action => roles
     */
    public static function resolveRoles(array $security): array
    {
        $roles = [];
        foreach (self::DEFAULT_ROLES as $action => $default) {
            $value          = $security['roles'][$action] ?? $default;
            $roles[$action] = array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $role): bool => is_string($role) && $role !== ''));
        }

        return $roles;
    }

    /**
     * 1.18 `web_ui.tab_icons.<tab>`: an icon name ({@see self::TAB_ICON_PATTERN}, checked when the container is built,
     * so a malformed name never fails at render time), or null / '' for no icon.
     */
    /**
     * 1.39 `<page|space>_icon.picker`: text (default, a text input as before) or icon_selector (the visual picker of
     * nowo-tech/icon-selector-bundle >= 1.6, limited to the allowed prefixes; the text input stays the no-JS fallback).
     *
     * @return EnumNodeDefinition<null>
     */
    private function iconPickerNode(string $scope): EnumNodeDefinition
    {
        return (new EnumNodeDefinition('picker'))
            ->info(sprintf('1.39: the %s icon field. text (default): a text input, as before. icon_selector: the visual picker of nowo-tech/icon-selector-bundle (>= 1.6; search + grid limited to space_icon.allowed_prefixes, the same "<prefix>:<name>" value; the text input stays the no-JS fallback).', $scope))
            ->values(['text', 'icon_selector'])
            ->defaultValue('text');
    }

    /**
     * 1.39 `<page|space>_icon.emoji`: also accept one emoji, stored as `emoji:<grapheme>`.
     *
     * @return BooleanNodeDefinition<null>
     */
    private function iconEmojiNode(string $scope): BooleanNodeDefinition
    {
        return (new BooleanNodeDefinition('emoji'))
            ->info(sprintf('1.39: the %s icon may also be one emoji, stored as "emoji:<grapheme>" and checked against the RGI emoji catalogue of nowo-tech/icon-selector-bundle (>= 1.6, required); with picker: icon_selector the picker gets its Emoji tab. Emoji are always rendered as escaped text.', $scope))
            ->defaultFalse();
    }

    private function tabIconNode(string $tab): ScalarNodeDefinition
    {
        $node = new ScalarNodeDefinition($tab);
        $node
            ->defaultValue(WikiPageFactory::TAB_ICONS[$tab])
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => $value !== null && !is_string($value))
                ->thenInvalid('Expected an icon name (string) or null, got %s.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => is_string($value) && $value !== '' && preg_match(self::TAB_ICON_PATTERN, $value) !== 1)
                ->thenInvalid('Invalid icon name %s: expected "[prefix:]name" with lowercase letters, digits and single hyphens (e.g. "tabler:file-text", "bi:pencil"), or null / "" for no icon.')
            ->end();

        return $node;
    }

    /**
     * 2.5.0 `history.write_channel_icons.<channel>`: an icon name ({@see self::TAB_ICON_PATTERN}) or null / "" for none.
     */
    private function channelIconNode(string $channel, string $default): ScalarNodeDefinition
    {
        $node = new ScalarNodeDefinition($channel);
        $node
            ->defaultValue($default)
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => $value !== null && !is_string($value))
                ->thenInvalid('Expected an icon name (string) or null, got %s.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => is_string($value) && $value !== '' && preg_match(self::TAB_ICON_PATTERN, $value) !== 1)
                ->thenInvalid('Invalid icon name %s: expected "[prefix:]name" with lowercase letters, digits and single hyphens (e.g. "tabler:robot"), or null / "" for no icon.')
            ->end();

        return $node;
    }

    /**
     * `security.roles.<action>`: list of roles, null = the default.
     */
    private function rolesNode(string $action): VariableNodeDefinition
    {
        $node = new VariableNodeDefinition($action);
        $node
            ->info(sprintf('Roles granted the "%s" action (default %s). An explicit null (`~`) means no role, like [].', $action, implode(', ', self::DEFAULT_ROLES[$action])))
            // An explicit `~` grants nothing (as 1.9 did); only an absent key falls back to the default.
            ->treatNullLike([])
            ->defaultNull()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => $value !== null && !self::isRoleList($value))
                ->thenInvalid('Expected a list of role names, got %s.')
            ->end();

        return $node;
    }

    /**
     * Whether a value is a list of role names (strings).
     */
    public static function isRoleList(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $role) {
            if (!is_string($role)) {
                return false;
            }
        }

        return true;
    }
}
