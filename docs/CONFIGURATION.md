# Configuration — WikiBundle

Root key: `nowo_wiki`.

| Key | Default | Description |
|-----|---------|-------------|
| `user_class` | *(required)* | Application user entity FQCN (the security user may be another class with the same `getId()` when listed in `accepted_user_classes`, 1.27) |
| `accepted_user_classes` | `[]` | 1.27: security-user classes other than `user_class` stored as `user_class` by their `getId()` (wrappers / read models). Empty: only `user_class` instances write and own comments; any other user is refused, so overlapping ids of another identity domain fail closed. Ids ≤ 0 and empty ids are refused |
| `table_prefix` | `wiki_` | DB table prefix |
| `space_scope` | `team` | `team` or `user` |
| `team_membership_resolver` | null | Service id implementing `WikiTeamMembershipSourceInterface` |
| `database.entity_manager` | `default` | Doctrine entity manager used by the wiki repositories and search |
| `database.mapping_type` | `attribute` | 1.36: `xml` maps the 16 wiki entities (13 before 1.45) from `Resources/config/doctrine-xml` (same schema) on `database.entity_manager`. Literal value only (read before the configuration is processed). See [ARCHITECTURE](ARCHITECTURE.md#mapping-and-user-references) |
| `database.user_reference` | `entity` | 1.36: `id` stores revision authors, link creators, uploaders, comment authors, resolvers and reactions as the user's id (`VARCHAR(128)`, binary collation on MySQL / MariaDB, no foreign key); `user_class` need not be a Doctrine entity. Schema migration: [UPGRADING](UPGRADING.md#to-1340) |
| `database.private_entity_manager` | (none) | 2.0: no effect, the private entity manager is the only mode (the wiki rows are read and written through a private manager on the connection and mapping of `database.entity_manager`; a wiki write never flushes, clears or closes your manager). `false` fails the build; `true` triggers a deprecation notice and is accepted until 3.0: remove the key |
| `user_directory` | `null` | 1.36: service id of a `User\WikiUserDirectoryInterface` (`find(string $id): ?object`, exact id) for names and avatars of users stored by id |
| `sanitizer.extra_allowed_elements` | `{}` | 1.11: extra elements kept in page bodies, element => its extra attributes (e.g. `{details: [open], summary: []}`); see [Sanitizer allowlist](#sanitizer-allowlist-111) |
| `sanitizer.extra_allowed_attributes` | `[]` | 1.11: attributes kept on every allowed element (e.g. `[data-callout]`). 1.16.2: an `id` listed here (or under `extra_allowed_elements`) has no effect — only the renderer anchors `nowo-h-…` / `nowo-fn-…` are kept, every other id is dropped, and a deprecation is logged at container build; `name` is refused (configuration error) |
| `editor.type` | `tiptap` | `tiptap`: HTML pages edited with TiptapEditorType; `markdown` (1.11): Markdown pages (`content_markdown` is the source, `content_html` its sanitized render cache), see [Markdown pages](#markdown-pages-111); `milkdown` (1.13): Markdown pages in the nowo-tech/milkdown-editor-bundle dialect, see [Milkdown editor](#milkdown-editor-113) |
| `editor.tiptap_config` | `notion` | TiptapEditorBundle config profile name |
| `editor.markdown_form_type` | null | 1.11: form type FQCN of the page body when `editor.type` is `markdown` (e.g. a Markdown editor bundle); null = a plain textarea (`MilkdownEditorType` with `milkdown`) |
| `editor.milkdown.page_resolver` | null | 1.13: service id of the Milkdown `PageResolverInterface` that resolves `[[wiki:<uuid>]]` in wiki pages for the viewer; null = `WikiMilkdownPageResolver` (pages the viewer may read, `page_view` URLs) |
| `security.access_checker` | null | Custom `WikiAccessPolicyInterface` service id |
| `security.access_roles` | `[ROLE_USER]` | General gate of the wiki (REQ-UI-002); an empty list grants nothing through it |
| `security.roles.<action>` | see [Roles per action](#roles-per-action-req-ui-003) | Roles per action (`admin`, `list`, `create`, `edit`, `history`, `archive`, `ai`, `import`, `export`); `null` = the default key, else the default |
| `security.allow_unauthenticated` | `false` | DEV/DEMO only — wires AllowAll checker; requires SecurityBundle when `false` |
| `routes.*` | see defaults | Path and route name per action |
| `ai.enabled` | `false` | Enable Symfony AI assistant (`composer require symfony/ai-bundle`) |
| `ai.agent` | `wiki_assistant` | Agent name from `config/packages/ai.yaml` (service `ai.agent.{name}`) |
| `ai.context_injection` | `true` | Inject wiki search hits into the system prompt |
| `ai.max_context_pages` | `8` | Max pages in injected context |
| `ai.max_context_chars` | `12000` | Max characters of wiki context |
| `ai.system_prompt` | null | Optional override of the default system prompt |
| `ai.http_timeout` | `30` | Timeout and max duration (seconds, 1–600) of `nowo_wiki.ai.http_client`; set it as `http_client` of your AI platform |
| `import_export.enabled` | `true` | Enable import/export UI and console commands |
| `import_export.max_upload_bytes` | `52428800` | Max upload size for space import (bytes) |
| `import_export.max_document_bytes` | `8388608` | Largest Markdown document an import accepts (bytes, 1024 to 536870912). A ZIP entry that declares more is refused before anything is extracted, one that holds more while it is written, and a file over it in a directory source (`wiki:import`) before anything is written. It bounds one document, not the sum: the sum is checked against `memory_limit`, see [SECURITY](SECURITY.md) |
| `import_export.max_json_bytes` | `33554432` | 2.11.0: largest JSON file of a JSON outline export (bytes, 1024 to 536870912), refused before anything is extracted; the JSON files are also checked against `memory_limit` before they are decoded, from their structure (every object or array at 512 bytes, every member or string at 64, plus twice their size), which must fit in 75 % of the free memory less `max(64 MiB, 8 × max_document_bytes)`. With `memory_limit = -1` that check is skipped: only this limit and the archive limits bound the input |
| `import_export.max_attachments_per_import` | `10000` | 2.11.0: most files one JSON outline import stores (each file of the export once, linked from every page pointing at it); the rest are skipped and reported |
| `import_export.max_attachments_per_page` | `200` | 2.11.0: most files a JSON outline import stores for one page; the rest are skipped and reported |
| `web_ui.enabled` | `true` | `false`: the `nowo_wiki` route loader registers no route |
| `web_ui.path_prefix` | null | Prefix of every wiki route path (e.g. `/admin`); null = none |
| `web_ui.layout_template` | null | Layout the pages extend; null = `nowo_ui_kit.layouts.admin` (see [TEMPLATES](TEMPLATES.md#layout)) |
| `web_ui.templates.<page>` | null | Per-page template override (`index`, `space`, `page_view`, `page_edit`, `page_history`, `page_diff`, `search`, `ai_ask`); null = the bundle page |
| `web_ui.templates.import_export_form` | null | 2.14.0: content of the Import & export dialog (GET fragment, 422 answer, body of the full page); null = `@NowoWikiBundle/manage/_import_export_form.html.twig`. Variables: `import_form`, `export_links`, `bundle`, `dialog` (`true` in the dialog, `false` on the page), `actions_order`, and `space_href` on the page |
| `web_ui.import_export_dialog.actions_order` | `primary_first` | 2.14.0: `primary_first` (Import, then Cancel) or `cancel_first` (Cancel, then Import last); the DOM order is the visual and focus order |
| `web_ui.import_export_dialog.register_modal` | `true` | 2.14.0: `false` leaves `_import_export_dialog.html.twig` out of `nowo_ui_modals` (the host draws its own dialog) |
| `web_ui.tab_icons.<tab>` | `page`: `tabler:file-text`, `edit`: `tabler:pencil`, `history`: `tabler:history` | 1.18: icon of each page tab (Page / Edit / History) passed to the UiKit `tabs` partial, so the row follows the host's tab style (text, icon and text, icon only); null or `''` = no icon on that tab; a name must be `[prefix:]name` in lowercase letters, digits and single hyphens (checked at container build) |
| `space_icon.allowed_prefixes` | `[tabler]` | 1.32: icon set prefixes accepted for `WikiSpace::icon` (`<prefix>:<name>`, each prefix `[a-z0-9-]+`); the setter and `WikiSpaceIconType` reject any other. 1.38: also for `WikiPage::icon` (form, API, import) |
| `tree.default_expanded` | `current_path` | 1.38, the nested page tree (`tree.enabled: false`): which parent rows start open once `wiki.js` runs. `current_path`: the ancestors of the current page; `all`: every row; `none`: none but the current page's ancestors (they always start open). The reader's own choices, remembered per space in localStorage (`nowo-wiki-tree:<space id>`), win. Without JavaScript every row is open |
| `page_icon.form_field` | `false` | 1.38: `true` adds the optional "Icon" field (`WikiSpaceIconType`, `wiki.page.icon`) to the page form, new and edit. The page icon itself is always shown when set and always read / written by the API and import / export |
| `page_icon.picker` / `space_icon.picker` | `text` | 1.39: the icon field of the page form / of `WikiSpaceType`. `text`: a text input, as before. `icon_selector`: the visual picker of `nowo-tech/icon-selector-bundle` (>= 1.6, optional dependency; >= 1.8 recommended: its own texts whatever the wiki's translation domain, UiKit theme, no inline style; `WikiIconPickerType`): search + grid limited to `space_icon.allowed_prefixes` (its `icon_prefixes` option), the same `<prefix>:<name>` value, the same checks and setter as the text field; with JavaScript off the field stays a text input. The pages load `icon-selector.js` themselves; the host imports the IconSelector API routes (`@NowoIconSelectorBundle/Resources/config/routes.yaml`) and runs `assets:install`. Without IconSelector the container build fails with a clear message |
| `page_icon.emoji` / `space_icon.emoji` | `false` | 1.39: the icon may also be one emoji, stored as `emoji:<grapheme>` (e.g. `emoji:🚀`; ZWJ sequences, skin tones, flags, keycaps). Every writer (form fields, tree menu, REST API, import) accepts it only when IconSelector's catalogue (>= 1.6, required) reports exactly one RGI emoji; the entity setters keep a shape guard (no ASCII text, controls, bidi, zero-width or other invisible characters, at most 64 bytes). With `picker: icon_selector` the picker gets its Emoji tab. Emoji are always rendered as escaped text (`_page_icon.html.twig`, decorative like the icons), whatever this option says now. **MySQL / MariaDB**: emoji need a `utf8mb4` connection and columns (`?charset=utf8mb4` in the DSN, the default of DoctrineBundle recipes); with `utf8`/`utf8mb3` the write fails |
| `tree.context_menu` | `false` | 1.39, opt-in, with `tree.enabled`: the page tree's context menu on the page view and the space home (right click on a row, Shift+F10 / the ContextMenu key, the row's «…» button for touch): **Rename** (the row's title becomes a text field; a new revision with the current body, as the edit form; `409` when the page changed meanwhile or co-editors hold unsaved text), **Change icon / emoji** (with `page_icon.form_field`; the page icon field in a dialog, `WikiPageIconService`, no revision), **Add child page**, **Add sibling page** (and "Add page above" with `web_ui.new_page_dialog`; the dialog when the page has it, else the new-page form with `?place=`), **Copy link**. Entries only for users who may do them (edit role + `WikiAction::Edit` on the space; create right for the "Add" entries; one check per page), and the endpoints (`POST tree/rename`, `POST tree/icon`, same origin, CSRF token of the tree) check the page itself on every write; readers get no menu (the browser's own). When on it replaces the 1.35 menu of `web_ui.new_page_dialog` and the new-page form takes `?place=` without the dialog too. 1.41: also Open in new tab, Edit, New page above / below (two entries), Duplicate (`POST tree/duplicate`, the page only), Move up / down / to… (`POST tree/parents` + the tree's move), Archive with an Unarchive undo (`POST tree/archive`, `tree/unarchive`; archive role + `WikiAction::Archive`) and, with `trash.enabled`, Delete (`POST tree/delete`; archive role + `WikiAction::Delete`), a long press on touch screens; see [USAGE](USAGE.md#tree-menu-entries-141). `false` (default): the 1.38 pages, byte for byte (the 1.35 menu with `web_ui.new_page_dialog`) |
| `pagination.spaces_per_page` | `24` | Space cards per wiki index page (`?page=N`, 1–500) |
| `pagination.revisions_per_page` | `25` | Revisions per page history page (`?page=N`, 1–500) |
| `pagination.max_tree_pages` | `500` | Pages loaded into the sidebar tree (10–10000); a notice links to search when more exist |
| `favourites.*`, `recents.*`, `backlinks.*` | off | 1.45: see [Favourites, recents and backlinks](#favourites-recents-and-backlinks-145) |
| `history.rendered_diff` | `false` | 1.45: see [History timeline](#history-timeline-115) |

## Table of contents

- [Markdown pages (1.11)](#markdown-pages-111)
- [Milkdown editor (1.13)](#milkdown-editor-113)
  - [Collaboration (1.13)](#collaboration-113)
  - [Section anchors and the link picker (1.40)](#section-anchors-and-the-link-picker-140)
  - [Embeds (2.13)](#embeds-213)
- [Page tree (1.14)](#page-tree-114)
  - [Lazy page tree (2.19)](#lazy-page-tree-219)
- [Page templates (2.19)](#page-templates-219)
- [Trash (1.14)](#trash-114)
- [Page files (1.20)](#page-files-120)
- [History timeline (1.15)](#history-timeline-115)
- [Favourites, recents and backlinks (1.45)](#favourites-recents-and-backlinks-145)
  - [Host favourite store (2.18)](#host-favourite-store-218)
- [Published spaces (2.3)](#published-spaces-23)
- [Hover preview and tree multi-select (2.12)](#hover-preview-and-tree-multi-select-212)
- [Creator-only spaces (2.7)](#creator-only-spaces-27)
- [Import port (2.15)](#import-port-215)
- [Comments (1.16)](#comments-116)
- [Avatars (1.16)](#avatars-116)
- [Search text (1.16)](#search-text-116)
- [Sanitizer allowlist (1.11)](#sanitizer-allowlist-111)
- [Space access and tenant paths (1.9)](#space-access-and-tenant-paths-19)
- [Attachments (1.9)](#attachments-19)
- [Web UI (REQ-UI-001 / REQ-UI-003)](#web-ui-req-ui-001--req-ui-003)
- [Host hooks (1.21)](#host-hooks-121)
  - [Quota event](#quota-event)
  - [Tree tokens](#tree-tokens)
- [Page layout (1.29)](#page-layout-129)
- [REST API (1.24)](#rest-api-124)
- [Client API (2.10)](#client-api-210)
- [Roles per action (REQ-UI-003)](#roles-per-action-req-ui-003)
- [Pagination (REQ-PERF-001)](#pagination-req-perf-001)
- [Import / export](#import--export)
- [Symfony AI integration](#symfony-ai-integration)
  - [Timeout hierarchy (REQ-RUNTIME-001)](#timeout-hierarchy-req-runtime-001)
- [Logging (REQ-OBS-001)](#logging-req-obs-001)

## Markdown pages (1.11)

```yaml
nowo_wiki:
    editor:
        type: markdown                       # default: tiptap
        markdown_form_type: null             # e.g. App\Form\MarkdownEditorType; null = textarea
```

- Revisions store `format` (`html` | `markdown`); with `markdown` the Markdown (`content_markdown`) is the source and `content_html` the render cache (sanitized). HTML revisions stay readable and are converted when edited, or in bulk with `bin/console wiki:convert-markdown` ([USAGE](USAGE.md#markdown-pages-111)).
- The renderer is `Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface` (default `WikiMarkdownRenderer`: CommonMark + GFM, raw HTML escaped, unsafe links dropped). Add syntax with services implementing `WikiMarkdownExtensionInterface` (autoconfigured, tag `nowo_wiki.markdown_extension`), or replace the alias.
- A host `markdown_form_type` receives the editor options (`upload_url`, `upload_csrf_token` when attachments are enabled, plus whatever `WikiEvents::EDITOR_OPTIONS` listeners add): it must accept them, or a listener removes them.
- Schema: see [UPGRADING](UPGRADING.md#to-1110) (two columns on `<prefix>_page_revisions`).

## Milkdown editor (1.13)

```bash
composer require nowo-tech/milkdown-editor-bundle   # ^1.2, register NowoMilkdownEditorBundle
```

```yaml
nowo_wiki:
    editor:
        type: milkdown                       # default: tiptap
        markdown_form_type: null             # null = Nowo\MilkdownEditorBundle\Form\MilkdownEditorType
        milkdown:
            page_resolver: null              # null = WikiMilkdownPageResolver

nowo_milkdown_editor:
    markdown:                                # the limits and safety settings wiki pages are rendered with
        max_input_length: 100000
        max_inline_markers: 10000
        max_references: 500
        icon_sprite_url: '/build/tabler.svg'
        icons: [home, bell, alert-triangle]
```

- Everything of `markdown` applies (Markdown source, `content_html` render cache, `wiki:convert-markdown`), plus the **Milkdown ↔ wiki bridge**: `WikiMarkdownRendererInterface` is `MilkdownWikiMarkdownRenderer` (CommonMark + GFM + the Milkdown dialect + your `nowo_wiki.markdown_extension` services) with the `nowo_milkdown_editor.markdown` options: `html_input` (`escape` / `strip`), `allow_remote_images`, `math`, `max_nesting_level`, `max_input_length`, `max_inline_markers`, `max_references`, `mark_colors`. Unsafe links are always dropped. See [USAGE](USAGE.md#milkdown-editor-113).
- The sanitizer keeps the dialect markup on top of your `sanitizer` lists: `details` (`open`) / `summary`, and `role`, `aria-label`, `data-math`, `data-directive`, `data-icon` on every allowed element (`WikiExtension::MILKDOWN_SANITIZER_ELEMENTS` / `MILKDOWN_SANITIZER_ATTRIBUTES`). SVG is never allowed: icons are drawn after sanitizing from the icon allowlist.
- `nowo_milkdown_editor.markdown.icons` / `icon_sprite_url` decide which `:tabler-<name>:` icons are drawn; mentions are resolved by the Milkdown `UserResolverInterface` alias (yours) and host leaf directives by `DirectiveRendererInterface` services.
- The container refuses to compile when the package is missing or `NowoMilkdownEditorBundle` is not registered.

### Collaboration (1.13)

| Key | Default | Meaning |
|-----|---------|---------|
| `collaboration.enabled` | `false` | Co-editing of Milkdown pages over Mercure (needs `editor.type: milkdown`, symfony/mercure-bundle unless `publisher` and `subscriber_authorizer` are yours) |
| `collaboration.hub_url` | `/.well-known/mercure` | Hub URL the browser subscribes to (same registrable domain as the app, for the cookie) |
| `collaboration.topic_prefix` | `urn:nowo-wiki:page:` | Topic of a page = prefix + page id |
| `collaboration.max_update_bytes` | 262144 | Largest decoded update / presence message (413 above) |
| `collaboration.max_snapshot_bytes` | 4194304 | Largest decoded compaction snapshot |
| `collaboration.max_log_bytes` | 16777216 | Byte budget of a page's stored log (snapshot + updates); over it the log is dropped and editors reload (409 `log_reset`) |
| `collaboration.compact_after` | 200 | Ask clients to compact once the log holds this many updates |
| `collaboration.max_log_entries` | 2000 | Refuse updates (429 `log_full`) above this until a client compacts |
| `collaboration.seed_timeout` | 30 | Seconds after which an unfulfilled seed claim may be taken again |
| `collaboration.corrupt_resets` / `corrupt_window` | 3 / 600 | Resets clients may trigger by reporting a log they cannot apply, per page and window (seconds) |
| `collaboration.reset_after_idle` | 300 | Idle seconds after which a log not matching the current revision is dropped |
| `collaboration.rate_limiter` | null | **Required** with `enabled`: service id of a `RateLimiterFactory` per user and page, applied to every request (token, state, update, awareness, compact) |
| `collaboration.update_rate_limiter` / `awareness_rate_limiter` | null | 1.14.1: per user and page budgets for `update` and `awareness` requests instead of `rate_limiter` (e.g. `limiter.wiki_collab_update`, `limiter.wiki_collab_awareness`) |
| `collaboration.user_rate_limiter` | null | 1.13.1 (CW-I9): service id of a `RateLimiterFactory` per **user** across all pages (optional, on top of `rate_limiter`) |
| `collaboration.save_conflict` | `true` | A page form saved outside the live session (hub down, editor standalone or offline), or a restore, while the shared log holds updates no version has: `true` saves nothing, answers 409 and keeps the text in the form, with the live version and "Replace for everyone" (any editor; the same right as "Reset collaboration"). `false`: saves and drops the log, so those updates are lost. It also never asks about the log's name: a save from a replaced log wins (an update from one is still refused) |
| `collaboration.show_names` | `false` | 1.13.1 (CW-I2): co-editors see display names instead of "Editor xxxx" (never an identifier or e-mail-shaped value) |
| `collaboration.store` / `publisher` / `subscriber_authorizer` | null | Your services instead of the Doctrine store and the Mercure defaults |
| `collaboration.mercure_hub` | null | Mercure hub name of the defaults |
| `routes.page_collab` | `…/pages/{pageSlug}/collab/{action}` | The collaboration endpoints (`action`: token, state, update, awareness, compact, corrupt, reset) |

Schema: `<prefix>_page_collab_documents` and `<prefix>_page_collab_updates`, part of the generated schema only while `collaboration.enabled` is true (1.13.1; see [UPGRADING](UPGRADING.md#to-1131)).

**Personal data (2.0.1).** The seed claim of a page's log (`seeded_by`) holds `h1:` + HMAC-SHA256 of the claimant's
user identifier, keyed by a subkey of `kernel.secret`, plus the tab id; never the identifier (co-editing therefore needs a
non-empty `kernel.secret`). `wiki:comments:erase-user <user>` exports (`--export`, key `collab_seed_claims`, shown as
`seeded_by: "you"`) and clears a person's claims; `wiki:collab:seed-claims:clear` clears the raw identifiers 2.0.0
stored (`--all`: every claim, after `kernel.secret` changed). See [UPGRADING](UPGRADING.md#to-201).

**Host files (1.25).** `editor.milkdown.host_files` decides whether the per-viewer render (page body, comments, the API
reader view) resolves host file references through Milkdown's `HostFileResolverInterface`, with the render's
`WikiRenderFrame` (space, page, reach) as context:

- `auto` (default): only when `nowo_milkdown_editor.markdown.host_url_patterns` is set.
- `on`: also with `host_schemes` alone.
- `off`: never, as in 1.24.

A refused file reads *Content not visible*, without URL, alt text or name. Under the API's reach, a resolver that is
not a `ContextualHostFileResolverInterface` resolves nothing. The neutral render (`content_html`) never resolves host
files. See [UPGRADING](UPGRADING.md#to-1260).

**File cards (1.25, WK-8).** `editor.milkdown.file_cards` decides how a `::file[name]{href size type}` card that no host
`DirectiveRendererInterface` supports reads in the per-viewer render (page body, comments, the API reader view):

- `link` (default): a plain link to the card's `href` with its label, as in 1.24.
- `card`: Milkdown's own file card (badge, name, size; `link`, `icon` and `card` views; 1.28: preview frames, see below), linked to the
  URL Milkdown's host file resolution gave it (see `host_files`) and only if that URL also passes the wiki link policy.
  A refused file reads *Content not visible*, without uuid, name or link. In the API reader view a card reads
  `[name](url)`.

The neutral render (`content_html`) keeps the link either way.

**File previews (1.28, host application spec 212 block B).** `editor.milkdown.file_previews` (default `true`) applies only
with `file_cards: card`: a `view="preview"` card frames the preview URL the host's Milkdown `FilePreviewResolverInterface`
gives it, called inside the render's `WikiRenderFrame` (under the API's reach, only for host-reference cards). The frame
uses Milkdown's `file_preview_sandbox`, `loading="lazy"` and `referrerpolicy="no-referrer"`, the URL must pass the wiki
link policy, and it reaches the page through `nowo_wiki_safe_html` only (a per-request placeholder survives the
sanitizer; see [SECURITY](SECURITY.md)). Milkdown's default resolver answers only for `preview` templates, so without a
host resolver or a template nothing changes. The page's CSP needs `frame-src` for the preview origin. `false`: preview
cards read as plain cards (as 1.27).

```yaml
nowo_wiki:
    editor:
        type: milkdown
        milkdown:
            file_cards: card
            file_previews: true   # 1.28, default
```

`card` hides nothing by itself (audit IK-I4): a refused file reads *Content not visible* only while host files are
resolved (`host_files: auto` with Milkdown's `host_url_patterns` set, or `on`); otherwise the card links its written
`href` like `link`. With a `url: resolved` pattern or a scheme value, a visible card shows the resolver's URL, name and
type (IK-I5). Before replacing a host `file` renderer with `card`, see [UPGRADING](UPGRADING.md#to-1260): Milkdown
≥ 1.14 and every link host in `host_url_hosts` (IK-L1).

**Copy as Markdown (1.15).** `editor.milkdown.copy_markdown: true` (default `false`, needs Milkdown ≥ 1.5) adds a "Copy
as Markdown" button to the page view, for users who may edit the page only. It copies the stored Markdown, raw: page
ids of `[[wiki:<id>]]` links (also of pages the reader may not see), mention handles and directive attributes. That
is why readers never get it (Milkdown audit DN-I2). A page view that renders the button answers
`Cache-Control: private, no-store`, so no shared cache (reverse proxy, CDN) keeps the source and serves it to another
user (audit DR-I1). If you cache wiki pages in front of Symfony, keep that header.

### Section anchors and the link picker (1.40)

Needs `editor.type: milkdown` and nowo-tech/milkdown-editor-bundle >= 1.18.

```yaml
framework:
    rate_limiter:
        wiki_link_picker: { policy: sliding_window, limit: 120, interval: '1 minute' }

nowo_wiki:
    editor:
        type: milkdown
        milkdown:
            stable_heading_ids: true          # default
            link_picker:
                enabled: true                 # default false
                cross_wiki: true              # default
                rate_limiter: limiter.wiki_link_picker   # required when enabled
```

| Key | Default | Effect |
|---|---|---|
| `editor.milkdown.stable_heading_ids` | `true` | Milkdown's `stable_heading_ids` in the page editor: a heading keeps its id while edited; the editor writes `{#id}` when the id differs from the heading's slug (owner decision O1). `false`: ids follow the text, as in 1.39. The read view honours `{#id}` either way. |
| `editor.milkdown.link_picker.enabled` | `false` | Milkdown's `link_picker` (link button, `Ctrl+K`, `[[`, *Edit link…*) with the bundle's routes `link_candidates` / `link_sections` as `suggestions['[[']` / `link_sections` (a host's own values, set through `WikiEvents::EDITOR_OPTIONS`, win). External URLs: `http`, `https`, `mailto` (owner decision O5, Milkdown's default). Off: no route, no service. |
| `editor.milkdown.link_picker.cross_wiki` | `true` | Also offer pages of the other wikis of the same tenant (from 2 characters; never with `search.scope: space`). Read per request through `LinkPicker\WikiLinkPickerSettingsInterface`: alias it to read the value from elsewhere (for instance the database). |
| `editor.milkdown.link_picker.rate_limiter` | `null` | Service id of a Symfony `RateLimiterFactory`, applied per user to both routes (429 + `Retry-After`). Required when enabled. |
| `routes.link_candidates` | `/tools/wiki/spaces/{spaceSlug}/link-candidates`, `nowo_wiki_link_candidates` | Candidates `{here: [{id, label, url}], others: [{wiki, pages}]}`; copied under every `tenant_paths` row. |
| `routes.link_sections` | `/tools/wiki/spaces/{spaceSlug}/link-candidates/{pageId}/sections`, `nowo_wiki_link_sections` | Sections `{sections: [{id, level, text}]}` of one page, or 404. |

**Same tenant (owner decision O4).** Other wikis are offered only from the current wiki's tenant: by default the
`tenant_paths` row whose `slug_requirement` matches the space slug first (without `tenant_paths`, every space is one
tenant; with `tenant_only`, a space outside every row has none). Alias
`Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface` (`tenantOf(WikiSpaceSnapshot): ?string`) to group wikis
by your own tenant. A wiki in `search.excluded_spaces` gets no candidates. See [SECURITY](SECURITY.md) for the rules.

**Read view.** Every heading gets a "link to this section" control (Twig filter `nowo_wiki_section_links` in
`page_view.html.twig`, after `nowo_wiki_safe_html`), and links to a section read `Title › Section text` (section text
from the linked page's top-level headings, only for pages the viewer may open).

### Embeds (2.13)

No `nowo_wiki` key: with `nowo-tech/milkdown-editor-bundle` **>= 1.20** the page view renders Milkdown's
`::embed{provider=<name> id=<id>}` from the providers the editor offers. Configure them once, on Milkdown's default
profile (or serve them at runtime through Milkdown's `EmbedProviderSourceInterface`):

```yaml
nowo_milkdown_editor:
    profiles:
        wiki:                                 # the default profile (default_profile)
            embeds:
                own_origins: ['https://wiki.example.com']   # your application's origins: never framed
                providers:
                    - name: youtube
                      match: '^https://(?:www\.)?youtube\.com/watch\?v=([\w-]{11})'
                      id: '[\w-]{11}'
                      template: 'https://www.youtube-nocookie.com/embed/{id}'
                      aspect: '16/9'
                      title: 'Video'
```

- **Registry port.** `Nowo\WikiBundle\Embed\WikiEmbedProviderRegistryInterface::embedProviders(): array` returns the
  raw provider entries (Milkdown's keys). The default, `WikiMilkdownEmbedProviderRegistry`, returns what Milkdown's
  `EmbedProviderSourceInterface` answers for the default profile, else that profile's `embeds.providers`. Alias the
  port to your own service when the page field uses another profile or your providers live elsewhere; every entry is
  validated again (`EmbedProviders::fromUntrusted()`): invalid ones are dropped.
- **Own origins.** `embeds.own_origins` of every Milkdown profile (their union), the origin of the current request
  and that request's host over `https` are never framed (a template on them is dropped), whatever the registry returns.
  List every public origin of the application here (other hostnames, ports, a CDN in front of it): the request alone
  does not know them.
- **Keep the provider source cheap.** The registry (or Milkdown's `EmbedProviderSourceInterface`) is asked once per
  rendered document that holds an embed, on every page view: return a static list or a request-free cached lookup,
  not a query or an HTTP call per render.
- **At most 50 frames per page**: further accepted embeds of the same page render as link cards.
- **CSP.** Add each provider's template origin, and only those, to `frame-src` (for example
  `frame-src 'self' https://www.youtube-nocookie.com`). Never `*` or `https:` for embeds.
- Without providers, or with Milkdown older than 1.20, nothing changes: `::embed` reads as text. See
  [USAGE](USAGE.md#embeds-213) and [SECURITY](SECURITY.md#embeds-213).

## Page tree (1.14)

```yaml
nowo_wiki:
    tree:
        enabled: true          # literal boolean; off = the 1.13 nested list, no tree routes
        max_depth: 10          # deepest level after a move (root pages are level 1)
        state_store: null      # service id of a WikiTreeStatesInterface (null: the session)
        default_expanded: current_path   # 1.38, the nested list (enabled: false): current_path | all | none
    page_icon:
        form_field: false      # 1.38: the page form's optional icon field
```

| Key | Default | Meaning |
|-----|---------|---------|
| `tree.enabled` | `false` | UiKit tree in the sidebar with fold state and moves (drag, Alt+arrows, Move form) |
| `tree.max_depth` | 10 | A move that would put a page deeper is refused (`too_deep`) |
| `tree.state_store` | null | Where the expanded pages of each user and space are kept (default: the session, 500 ids per space) |
| `routes.page_move` | `…/pages/{pageSlug}/move` | The Move form (GET, POST + CSRF) |
| `routes.space_tree` | `…/spaces/{spaceSlug}/tree/{action}` | JSON endpoints `move` and `state` (POST, same origin, CSRF per space) |
| `web_ui.templates.page_move` | null | Template of the Move form |

Who may move: the role gate `canEdit()` and `WikiAction::Edit` on the page, on its current parent and on the new parent
(the space for the top level); a page or parent the user may not read **with every ancestor** answers 404 (as the
sidebar hides a whole hidden branch). Positions count the siblings the user can see. A page moves with its whole
sub-tree, including descendants the actor cannot see: their readers become those of the new branch. The tree is only movable for users with
`Edit` on the space.

Decisions (2026-11-03, see [ROADMAP › Decided](ROADMAP.md#decided)): pages move within their space only (D-W1); the
depth limit defaults to 10 (D-W2); sibling order uses sparse integers in the existing `position` column (D-W27, no
schema change); the fold state lives in the session unless `tree.state_store` names a per-user store (D-W28).

## Lazy page tree (2.19)

```yaml
nowo_wiki:
    tree:
        enabled: true
        lazy: true                  # literal boolean; needs tree.enabled (silently off without it)
        lazy_max_pages: 10000       # 100..50000: the skeleton read (id, parent) of the space's active pages
        lazy_probe_max: 1000        # 50..5000: child rows probed for the disclosures of the rendered rows
        children_rate_limiter: limiter.wiki_tree_children # required with lazy: a RateLimiterFactory for tree/children (per user)
```

| Key | Default | Meaning |
|-----|---------|---------|
| `tree.lazy` | `false` | The sidebar renders the open part only (the current path, its siblings, the open branches, at most `pagination.max_tree_pages` rows); UiKit (>= 2.89) loads the other rows from `tree/children` |
| `tree.lazy_max_pages` | 10000 | Pages of the skeleton read; past it the "more pages" notice shows and the rest is treated as absent |
| `tree.lazy_probe_max` | 1000 | A rendered row gets a disclosure when one of its probed children is readable; a parent past the probe gets none (its page lists its children). Also the rows read past the render cap: when more than this many hidden rows come first, the sidebar can be incomplete without a notice (fail-closed); raise it for spaces with many restricted pages |
| `tree.children_rate_limiter` | null | **Required with `tree.lazy`** (the container build fails without it, like `tree.bulk_rate_limiter`): 429 with `Retry-After` past it (UiKit shows its Retry row), e.g. `framework.rate_limiter.wiki_tree_children: {policy: sliding_window, limit: 120, interval: "1 minute"}` |
| `routes.space_tree_children` | `…/spaces/{spaceSlug}/tree/children` | GET, `?parent=<page id>`, `Accept: application/json`, same origin |

The answer is a bare JSON array of at most min(500, `pagination.max_tree_pages`) rows (camelCase keys of the UiKit
lazy contract: `id`, `label`, `href`, `itemAttr`, `actions`, `icon`, `hasChildren`, `childrenUrl`, `draggable`,
`dragKind`, `drop`); when readable children are left out the last row is "more", a link to the parent page. Every
refusal is the same `404 {"error":"not_found"}` (see [SECURITY › Page templates and the lazy tree](SECURITY.md#page-templates-and-the-lazy-tree-219)).
With `tree.lazy` and `web_ui.children: never`, pages list their children (`always`) so a browser without JavaScript
still reaches every page (Q-L1). With `tree.lazy: false` the tree is exactly the 2.18 one.

## Page templates (2.19)

```yaml
nowo_wiki:
    templates:
        enabled: true               # literal boolean; off = no table, no routes, no services
        max_per_space: 50           # 1..500, held under concurrency (unique slots)
        max_body_bytes: 262144      # 1024..16777215
        max_placeholders: 100       # 1..1000, filled per page (title first, then the body)
        placeholder_resolver: null  # service id of a WikiTemplatePlaceholderResolverInterface
```

| Key | Default | Meaning |
|-----|---------|---------|
| `templates.enabled` | `false` | The `<prefix>_page_templates` table, the template pages, "Save as template" and the Template choice of "New page" |
| `templates.max_per_space` | 50 | The space's templates at most (host templates do not count) |
| `templates.max_body_bytes` | 262144 | Largest template body |
| `templates.max_placeholders` | 100 | Placeholders a template may hold and the renderer fills |
| `templates.placeholder_resolver` | null | Asked for the names that are neither built-ins nor the caller's variables |
| `routes.space_templates` | `…/spaces/{spaceSlug}/templates` | The list (GET), `?new=1` the new-template form, POST creates |
| `routes.space_template_edit` | `…/templates/{templateId}/edit` | The edit form (GET, POST + CSRF, optimistic `version`) |
| `routes.space_template_delete` | `…/templates/{templateId}/delete` | POST + CSRF |
| `routes.page_save_as_template` | `…/pages/{pageSlug}/save-as-template` | POST + CSRF, then the edit form |
| `web_ui.templates.space_templates` / `space_template_edit` | null | Templates of the two pages |

Who may **use** templates: the role gates `canCreate()` and `canEdit()` and `View`, `Create` and `Edit` on the space.
Who may **manage** them: the same plus `Manage`. Everyone else meets template pages that do not exist (404). Host
templates come from services implementing `WikiTemplateProviderInterface` (see [USAGE › Page templates](USAGE.md#page-templates-219)).
The 1.x key `nowo_wiki.templates.<page>` (removed in 2.0) still fails with a pointer to `web_ui.templates`.

## Trash (1.14)

```yaml
nowo_wiki:
    trash:
        enabled: true          # literal boolean; off = no Delete action, no trash routes, no trash table
        retention_days: 30     # wiki:trash:purge deletes older deletions for good (D-W4)
        retention_resolver: ~  # 2.4: service id of a WikiTrashRetentionInterface (retention per space)
        filters: false         # 2.6: who-deleted-it + page-size filter on the space trash (server-side sort and paging)
```

| Key | Default | Meaning |
|-----|---------|---------|
| `trash.enabled` | `false` | *Delete* moves a page and its sub-pages to the trash (restore together, purge for good) |
| `trash.retention_days` | 30 | Age at which `wiki:trash:purge` removes a deletion (2.4: the default of the resolver) |
| `trash.retention_resolver` | null | 2.4: service id implementing `Nowo\WikiBundle\Trash\WikiTrashRetentionInterface::retentionDays(WikiSpaceSnapshot $space): int` — the days per space (per project, organisation or plan). Asked for every space on every run of the purge and on the trash page ("Deleted for good on …"), never memoised across requests (FrankenPHP worker mode); answers are clamped to 1 – 3650. Null: `retention_days` for every space |
| `trash.filters` | `false` | 2.6, opt-in: a GET filter above the space trash (who deleted it, rows per page 10 / 25 / 50) and server-side sort and paging; people are listed by name only with `history.show_names` (real names), else the filter offers *Everyone* / *Deleted by me* only; off: the whole list, sorted in the browser |
| `web_ui.date_formatter` | null | 2.6: service id implementing `Nowo\WikiBundle\Ui\WikiDateFormatterInterface::format(DateTimeInterface $at, string $kind): string` (kinds `datetime`, `date`) for every date of the trash and the version history and the "Updated" date of the page meta line; null: `Y-m-d H:i` / `Y-m-d` |
| `routes.page_delete` | `…/pages/{pageSlug}/delete` | *Delete* (POST + CSRF, behind a confirm) |
| `routes.space_trash` | `…/spaces/{spaceSlug}/trash` | The trash list |
| `routes.trash_restore` | `…/trash/{batchId}/restore` | *Restore* (POST + CSRF) |
| `routes.trash_purge` | `…/trash/{batchId}/purge` | GET: the confirmation page; POST: purge (CSRF, behind a second confirm) |
| `web_ui.templates.trash` / `trash_purge` | null | Templates of the two pages |

Who may: the role gate `canArchive()`, then `WikiAction::Delete` for *Delete*, the trash list and *Restore*, and
`WikiAction::Purge` for *Delete for good* (the 1.x mapping: archive roles delete, import / manage roles purge, D-W5).
A purge is irreversible: when the deletion holds pages the user may not read, it also needs `WikiAction::Manage` on the
space (otherwise a neutral notice says so). The trash list counts only the pages the user may read.
Only deletions whose page the user may read with every ancestor are listed; on the purge page, pages the user may not
read are counted, not named. Schedule the retention, e.g. with cron: `0 3 * * * bin/console wiki:trash:purge`.

**Space trash (2.4).** With the trash on, a whole space can go to the trash too
(`WikiSpaceLifecycleInterface::trashSpace()` / `restoreSpace()`, see [USAGE › Space trash](USAGE.md#space-trash-24)):
five nullable / defaulted columns of the spaces table (`trashed_at`, `trashed_by`, `trash_batch_id`,
`trash_was_archived`, `trash_page_count`) and `deleted_by` of the trash table, mapped only with `trash.enabled` — see
[UPGRADING › To 2.4.0](UPGRADING.md#to-240). The REST API gains the page trash and restore (never a purge).

Decisions (2026-11-03, see [ROADMAP › Decided](ROADMAP.md#decided)): a delete takes the page and its whole sub-tree,
and a restore brings them back together (D-W29); pages archived before the delete stay archived (D-W30); a restored
page whose parent is gone meanwhile comes back at the top level (D-W31).

## Page files (1.20)

The files a page refers to: Milkdown 1.8 file cards `::file[name]{href="…" size="…" type="…"}` (uploads that are not
images, MilkdownEditorBundle feature `file_cards`) and images `![alt](url)`. The host owns their storage (its
`upload_url`); the bundle only reads the Markdown.

```yaml
nowo_wiki:
    page_files:
        enabled: false        # a "Files" card in the page view (current revision, everyone who may read the page)
        purge_event: false    # nowo_wiki.page.files_purged when the trash purges pages for good (needs trash.enabled)
        max_files: 200        # files listed at most per page (and per revision for the event)
        max_purge_files: 5000 # files one purge event carries at most (then truncated: true and a warning)
```

| Key | Default | Meaning |
|-----|---------|---------|
| `page_files.enabled` | `false` | The page view lists the files of the current revision (variable `page_files`, list of `PageFile\WikiPageFile` with `url`, `name`, `kind` = `file` / `image`, `size`, `type`, `sizeLabel()`) |
| `page_files.purge_event` | `false` | After a purge commits, dispatch `WikiEvents::PAGE_FILES_PURGED` (`WikiPageFilesPurgedEvent`: `space`, `batchId`, `pageIds`, `files`, `actor`) with the files of **every revision** of the purged pages, once each |
| `page_files.max_files` | 200 | Cap per page / revision (1–1000) |
| `page_files.max_purge_files` | 5000 | Cap of distinct files per purge event (1–100000); beyond it the event has `truncated: true` and a warning is logged |

Only relative and http(s) URLs are listed (no `javascript:`, `data:` or `//host`); names lose control and invisible
format characters and are cut at 200 characters; code blocks, code spans and HTML comments are ignored; HTML
revisions list nothing. The event is not sent on *Delete* (a restore needs the files) nor when the purged pages
referred to no file; it is sent after the purge committed, also when a `nowo_wiki.trash.purged` listener throws.

The list is **best effort** (a pattern match, not a CommonMark parser): cards on their own line, also in block quotes
and list items; a repeated attribute keeps its last value, as the renderer does; reference-style images
`![alt][ref]` and `<img>` in raw HTML are not listed. Keep `page_files.enabled` off if a host
`DirectiveRendererInterface` renders `::file` differently from Milkdown (e.g. hides some files from some readers):
the list reads the Markdown, not the host's rendering.

**`files` are untrusted, editor-supplied URLs.** Any editor of a purged page could have written any URL into one of
its revisions — including a file of another space or user. Map URLs to your files by **lookup** (never build a path
from a URL: relative URLs may contain `..`), delete only files recorded for **this space / these pages** at upload
time, and skip files something else still refers to:

```php
// A host listener (the host application owns the storage of its upload endpoint)
#[AsEventListener(WikiEvents::PAGE_FILES_PURGED)]
public function onFilesPurged(WikiPageFilesPurgedEvent $event): void
{
    foreach ($event->files as $file) {
        $stored = $this->files->findOneByPublicUrl($file->url);   // lookup only: no path built from the URL
        if ($stored === null
            || $stored->getSpaceId() !== $event->space->getId()     // ownership recorded at upload time
            || !\in_array($stored->getPageId(), $event->pageIds, true)
            || $this->references->isReferencedElsewhere($stored, $event->pageIds)) {
            continue;
        }
        $this->storage->delete($stored);
    }
    if ($event->truncated) {
        $this->logger->notice('Wiki purge reported only part of its files; run the orphan sweep.');
    }
}
```

## History timeline (1.15)

```yaml
nowo_wiki:
    history:
        timeline: true         # literal boolean; off = the 1.14 revision list, no named-version routes or table
        session_minutes: 30    # saves by the same author less than this apart form one session
        show_names: false      # true = display names that say nothing about the login, else "Editor xxxx"
        show_actor_labels: ~   # spec 234: token names beside real names only (null = follow show_names)
        write_channel_icons:   # 2.5.0: icon before "via <channel>" in the history (null / '' = none)
            web: 'tabler:world'
            app: 'tabler:device-desktop'
            api: 'tabler:api'
            mcp: 'tabler:robot'
            cli: 'tabler:terminal-2'
        retention_days: 30     # wiki:history:thin thins older revisions to one per session and day (D-W6)
```

| Key | Default | Meaning |
|-----|---------|---------|
| `history.timeline` | `false` | Version name, author and session columns; *Save version*; *Copy to new page* |
| `history.session_minutes` | 30 | Gap (1–1440 minutes) that ends a session of saves by one author |
| `history.show_names` | `false` | Show safe display names (`getDisplayName()` / `getName()`, the co-editing rule) instead of opaque labels |
| `history.show_actor_labels` | `null` (= `show_names`) | Spec 234 (audit PQ-M1): show a write's actor label (token name) in the history and the API `token_name`, only beside an author shown under a real name and only when it passes the same safe-name rule; never beside an opaque "Editor xxxx". The author always sees their own labels |
| `history.write_channel_icons.<web\|app\|api\|mcp\|cli>` | `tabler:world`, `tabler:device-desktop`, `tabler:api`, `tabler:robot`, `tabler:terminal-2` | 2.5.0: `[prefix:]name` icon drawn (decorative, `aria-hidden`) before the "via <channel>" text of a history row; `null` or `""` = no icon. The row's span carries `data-channel` for the five known channels only; an unknown stored channel is text only. Icon set: `tabler-icons` draws `tabler:` names; `ux_icon` needs the `tabler` set to resolve (or `ux_icons.ignore_not_found`, or `null` icons) else the history page throws `IconNotFoundException`; `bootstrap-icons` draws nothing for `tabler:` defaults, so use `bi:` names. |
| `history.retention_days` | 30 | Age at which `wiki:history:thin` thins revisions |
| `history.rendered_diff` | `false` | 1.45, needs `editor.type: milkdown`: *Compare* shows the editor's rendered diff of two Markdown revisions (blocks matched, a changed paragraph diffed word by word), rendered for the viewer and sanitized; HTML revisions keep the line diff. Literal boolean |
| `routes.page_version_save` | `…/pages/{pageSlug}/versions/new` | *Save version* (GET form, POST + CSRF) |
| `routes.page_version_copy` | `…/pages/{pageSlug}/revisions/{revisionNumber}/copy` | *Copy to new page* (POST + CSRF) |
| `web_ui.templates.page_version` | null | Template of the *Save version* form |

Who may: *Save version* needs the role gate `canEdit()` and `WikiAction::Edit` on the page (D-W7: every editor);
*Copy to new page* needs `WikiAction::History` on the page, `canCreate()` and `WikiAction::Create` on the space.
The copy is a new **top-level** page (title "<title> (vN)" and slug "<slug>-vN", cut to the column limits), so it
takes the space's visibility: content from a branch with restricted rights becomes visible to everyone who may read
the space's top level. That is by design (audit DT-I1); restrict `Create` or move the copy if it must stay private. Both
answer 404 for a page the user may not read with every ancestor.

Authors are labelled per page with an HMAC of `kernel.secret` (the co-editing labels): the same person has the same
label on one page and unrelated labels on other pages, and a label cannot be matched against a user directory. With
`show_names`, a display name that contains the login, its local part or an e-mail address falls back to the label.

**Retention.** `wiki:history:thin` (add `--dry-run` to count only) removes, for every page, the revisions older than
`retention_days` except the newest of each session and day. A session ends when the author changes, after
`session_minutes` without a save, at midnight (the stored time) and at a named version (a session of its own). Named
versions, the current revision and the newest revision are always kept. Revision numbers are never reused, so a thinned
history has gaps. Run it from a single scheduler, e.g. `30 3 * * * bin/console wiki:history:thin`. Without the
timeline the command does nothing.

## Favourites, recents and backlinks (1.45)

```yaml
nowo_wiki:
    favourites:
        enabled: true     # literal boolean; off = no action, no section, no route, no table
        max: 100          # favourites one person may keep (1–500); one more is refused with a message
        shown: 10         # listed in the sidebar section (1–100), newest first
        store: ~          # 2.18: service id of your WikiFavouriteStoreInterface; ~ = the kit's table
    recents:
        enabled: true     # literal boolean; off = nothing recorded, no section, no table
        keep: 20          # visits kept per person (1–200); each visit deletes the older ones
        shown: 8          # listed in the sidebar section (1–100), last opened first, current page left out
        retention_days: 90  # visits older than this are never listed and are deleted (1–3650)
    backlinks:
        enabled: true     # literal boolean; off = no section, no index, no table
        limit: 20         # linking pages listed at most (1–200)
        candidates: 200   # index rows read at most per page view (1–5000)
```

| Key | Default | Meaning |
|-----|---------|---------|
| `favourites.enabled` | `false` | *Add to favourites* / *Remove from favourites* in the page actions (POST + CSRF) and a **Favourites** section above the page tree (page view, edit form, space home). Table `<prefix>_page_favourites` |
| `favourites.max` | 100 | Favourites per person |
| `favourites.shown` | 10 | Rows of the sidebar section |
| `favourites.store` | `null` | 2.18: the service id of a host store (`QuickAccess\WikiFavouriteStoreInterface`) that keeps the favourites instead of the kit's table. See [Host favourite store](#host-favourite-store-218) |
| `recents.enabled` | `false` | A **Recently viewed** section above the page tree; every page view records the visit. Table `<prefix>_page_visits` |
| `recents.keep` | 20 | Visits kept per person (the bound of the table) |
| `recents.shown` | 8 | Rows of the sidebar section |
| `recents.retention_days` | 90 | Visits older than this are never listed, are deleted on the person's next visit and by `bin/console wiki:recents:purge` (bounded batches on the `visited_at` index; a visit refreshed meanwhile is kept; run it daily). Owner decision B |
| `backlinks.enabled` | `false` | **Linked from** after the page body (block `wiki_page_backlinks`); the reference index `<prefix>_page_references` is written after every save. Run `bin/console wiki:backlinks:rebuild` once after turning it on |
| `backlinks.limit` | 20 | Linking pages listed |
| `backlinks.candidates` | 200 | Index rows read per page view to find them (the bound of the per-viewer scan) |
| `routes.page_favourite` | `…/pages/{pageSlug}/favourite` | The favourite toggle (POST; registered only with `favourites.enabled`) |
| `routes.favourite_remove` | `/tools/wiki/favourites/{favouriteId}/remove` | Removes one of the person's favourites, whatever its page (POST + CSRF token id `wiki_favourite_remove`; the same answer whether it exists or not; registered only with `favourites.enabled`). 2.18: `{favouriteId}` is the **page id**; the kit's store still accepts a 2.17 row id until 2.19 |

**Who sees what.** Favourites and visits belong to one person: the user's `getId()` as a string, when it is a valid
stored id (`WikiStoredUserRef::isValid()`: 1 to 128 printable characters; any other user gets no button and no list).
Every list is built once per view and filtered before it is cut:

- **the current tenant only** (owner decision A): the spaces with the same tenant key as the space being viewed, from
  the link picker's tenant port `LinkPicker\WikiLinkTenantResolverInterface` (`tenant_paths` rows by default; alias it
  to your organisation resolver, as for the link picker). A space without a tenant key keeps the lists to itself.
  With any of the three lists on, your resolver is called on **every view**, once for the space being viewed and once
  for each space the viewer may list, also when the link picker is off: it must be stateless (no state kept between
  calls or requests, FrankenPHP worker mode) and cheap (no query per call, or a request-free lookup);
- of those, only the spaces the viewer may read now reach the SQL (the role gate `list`, the tenant / team resolver,
  `View` on the space), and only live pages (archived and trashed pages are left out);
- then `View` on the page and every ancestor (the page view's rule).

A page the viewer lost access to is never listed; its row stays, and the page shows again if access comes back. Only
the favourites the viewer can still read in this tenant count toward `favourites.max`; a hidden one never blocks an add,
and the refusal says nothing about it. The same scope decides *Linked from*. The links are the router's, so with
`tenant_paths` they are each tenant's own routes. Pages that list them are sent with `Cache-Control: private, no-store`.

**Visits.** A visit is recorded server-side by the page view (`GET`), never for a `HEAD` request or a browser prefetch
or prerender (`Sec-Purpose: prefetch`, `Purpose: prefetch`, `X-Moz: prefetch`, `X-Purpose: preview`). Remaining
limits: a link checker or a bot signed in as a person, and a reload, count as visits; the edit form and the history do
not record one. A failure of this bookkeeping never fails the page (it is logged).

**Personal data.** Favourites and recent visits are personal data (which pages a person reads, and when). The rows keep
the user id without a foreign key (they outlive an account); visits are kept at most `recents.retention_days`.
`bin/console wiki:comments:erase-user <user>` (the wiki's person erasure) exports (`--export`, key `quick_access`) and
erases them with the person's comments and actor labels; `WikiCommentService::exportAuthorData()` carries them as
`quick_access` too, and `WikiCommentService::eraseAuthor()` erases them (through `nowo_wiki.comment.author_erased`); `bin/console wiki:quick-access:erase-user <id> [--export]` does only these rows.
Both are always available and act on every table of the two that exists, whatever the switches say now. The backlink
index holds no personal data. Since 2.0.1 the same command also exports (`collab_seed_claims`) and clears the person's
co-editing seed claims (see [Collaboration](#collaboration-113)).

### Host favourite store (2.18)

```yaml
nowo_wiki:
    favourites:
        enabled: true
        store: App\Wiki\BookmarkFavouriteStore   # implements Nowo\WikiBundle\QuickAccess\WikiFavouriteStoreInterface
```

With `store` set, the favourites are the host's (e.g. a bookmarks table shared with other modules): the kit calls
`add(userId, pageId, limit)`, `remove(userId, pageId)`, `pageIdsOf(userId, limit)` and `countOf(userId)`, and nothing
else. The toggle, the sidebar section, the `max` refusal (422), 404 / 409 and the JSON answers are unchanged.

- **`limit`** is `favourites.max` plus the person's favourites the viewer cannot read now (at most 1000 of them), so a
  hidden favourite never blocks an add, as with the kit's table. The store must keep the limit under concurrency
  itself: at most `limit` favourites for the person after any number of concurrent `add()` calls (the kit's own store
  does it with a unique slot per person, see [CONCURRENCY](CONCURRENCY.md#favourites-218)).
- **`pageIdsOf()`** gives the order of the sidebar section (the kit's store: newest first). The kit filters the ids
  through the page view's read rule before it lists or counts them; ids of deleted pages are skipped.
- **Ids are compared exactly**, as the kit does (REQ-SEC-006): `Alice` and `alice` are two people.
- **The kit's table is no longer written**, and it leaves the exact-key column declaration (`WikiExactKeyColumns`) and
  the space purge. While it exists it **stays in the generated schema** (a schema diff never drops it, audit ZVV-L1),
  so copy the rows to your store and then drop it by hand ([UPGRADING › To 2.18.0](UPGRADING.md#to-2180)). A database
  without it never gets it.
- **Personal data**: your store's own personal-data flow covers the favourites it keeps. While the kit's table exists,
  the wiki's erasure and export (`wiki:comments:erase-user`, `exportAuthorData()`) still cover the rows left in it
  (audit ZVV-M1). Recent visits stay the kit's.
- The service must be stateless (FrankenPHP worker mode) and is called on every page view with the section on.

## Published spaces (2.3)

```yaml
nowo_wiki:
    published_spaces:
        enabled: true            # literal boolean; off (default) = no service, route or column
        owner_scope_type: team   # default scope resolver: the {scope} URL segment is an owner id of this kind (team | user)
        scope_resolver: null     # service id of a WikiPublishedScopeResolverInterface (segment <-> owner)
        space_segment_resolver: null # service id of a WikiPublishedSpaceSegmentResolverInterface (space slug <-> public {spaceSlug})
        max_age: 300             # Cache-Control max-age of the public pages (0-86400; 0 = no-cache, revalidate)
        search_limit: 20         # hits of the public search page (1-50)
        search_min_length: 3     # shortest query searched (1-20); shorter: no hit (page and search port)
        search_rate_limiter: null # service id of a RateLimiterFactory, per client address, on searches only (429)
        layout: null             # Twig template the public pages extend (blocks title, body); null = the bundle's minimal layout
```

A page is **public** when it is marked published, its space is published (not archived, not being purged), the page
is not archived or trashed and it was saved once. Columns (mapped only with the option on; DDL in
[UPGRADING](UPGRADING.md#to-230)): `<prefix>_spaces.published_at`, `<prefix>_pages.published_at`,
`<prefix>_pages.publish_version`.

The anonymous routes are a separate resource the application imports where it wants them, outside every firewall that
requires a login:

```yaml
# config/routes/nowo_wiki_published.yaml
nowo_wiki_published:
    resource: .
    type: nowo_wiki_published
    prefix: /kb
```

| Route | Path | Answer |
|-------|------|--------|
| `nowo_wiki_published_spaces` | `GET /{scope}` (`?q=`, `?space=`) | the owner's published spaces; with `q` the search over their public pages |
| `nowo_wiki_published_space` | `GET /{scope}/{spaceSlug}` | the space's public pages |
| `nowo_wiki_published_page` | `GET /{scope}/{spaceSlug}/{pageSlug}` | the public page |

`{scope}` accepts `[A-Za-z0-9][A-Za-z0-9_.-]{0,63}`; a custom scope resolver gives segments of that form. The default
resolver shows the raw owner id: with sequential ids or user-owned spaces configure a resolver with an opaque public
slug. Likewise `{spaceSlug}` is the space slug unless `space_segment_resolver` maps it: use one when slugs carry
internal ids. A segment matches `[a-z0-9]+(?:-[a-z0-9]+)*` and is unique per owner; it resolves only when the mapping
gives it back, so a mapped internal slug answers 404. The route parameter names stay `{scope}`, `{spaceSlug}`,
`{pageSlug}`; `WikiPublishedSpace::$slug`, `WikiPublishedArticle::$spaceSlug` / `$routeParameters` / `$url` and the
`?space=` filter all use the public segment. See
[USAGE](USAGE.md#published-spaces-public-knowledge-base-23) and [SECURITY](SECURITY.md#published-spaces-23).

## Hover preview and tree multi-select (2.12)

Both are off by default (no route, no change in the pages).

```yaml
framework:
    rate_limiter:
        wiki_preview: { policy: sliding_window, limit: 300, interval: '1 minute' }
        wiki_tree_bulk: { policy: sliding_window, limit: 30, interval: '1 minute' }

nowo_wiki:
    preview:
        enabled: true
        rate_limiter: limiter.wiki_preview   # required with enabled: one limit per user for both preview routes
        excerpt_length: 200                  # 40..1000 characters
    tree:
        enabled: true
        context_menu: true                   # required by multi_select
        multi_select: true
        max_batch: 100                       # 1..500 pages per bulk action
        bulk_rate_limiter: limiter.wiki_tree_bulk  # required with multi_select: one limit per user
```

| Key | Default | Effect |
|---|---|---|
| `preview.enabled` | `false` | Hover preview of page links and mentions in the page body; routes `page_preview` (`GET /tools/wiki/spaces/{spaceSlug}/preview/{pageId}`) and `person_preview` (`GET /tools/wiki/spaces/{spaceSlug}/preview/people/{handle}`). |
| `preview.rate_limiter` | `null` | Service id of a `RateLimiterFactory`; the container build fails without it when enabled. |
| `preview.excerpt_length` | `200` | Longest excerpt (characters). |
| `tree.multi_select` | `false` | Multi-select and bulk actions in the tree; route `space_tree_bulk` (`POST /tools/wiki/spaces/{spaceSlug}/tree/bulk/{action}`). Needs `tree.context_menu: true` (the build fails otherwise). Archive needs the archive routes, Delete `trash.enabled`, Export `import_export.enabled`. |
| `tree.max_batch` | `100` | Most pages of one bulk action. |
| `tree.bulk_rate_limiter` | `null` | Service id of a `RateLimiterFactory` limiting the bulk actions per user (429 with `Retry-After`); the container build fails without it when `multi_select` is on. |

Mention cards come from your `Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface` alias (default: none, and then
mentions are not marked for a preview at all). A page of another wiki is previewed only when that wiki has the same
tenant key (`WikiLinkTenantResolverInterface`: `tenant_paths` by default, as the link picker) and is one of the
reader's wikis (`WikiSpaceAccessResolverInterface`, as the favourites and recent pages). The routes can be renamed or moved under `routes.page_preview`, `routes.person_preview` and
`routes.space_tree_bulk` like any other route.

## Creator-only spaces (2.7)

```yaml
nowo_wiki:
    creator_only:
        enabled: false   # literal boolean; true maps wiki_spaces.creator_id / creator_only and registers wiki:space:recover-owner
```

Off (default): no column is mapped, no creator is recorded, `WikiNewSpace::$creatorOnly` is refused and the recovery
command does not exist; the access events (`nowo_wiki.space.access_changed`) are dispatched either way.

> **Turning it off again reopens every creator-only space** (audit ZJO-5): the columns are no longer read, so each
> closed space becomes visible to whoever the host's rules let in, without an event. Treat the option as one-way once
> a space is closed.

The creator is a `user_class` id; a viewer of another class with the same id is never the creator (only classes
`accepted_user_classes` lists count as the same person, audit ZJO-1). With co-editing, keep the Mercure subscriber
cookie short-lived (`cookie_lifetime`): a subscription issued before the mode was turned on lasts until it expires
(audit ZJO-6). On: run the
schema change of [UPGRADING › To 2.7.0](UPGRADING.md#to-270). See [USAGE](USAGE.md#creator-only-spaces-27),
[SECURITY](SECURITY.md#creator-only-spaces-27) and [SPACE-ACCESS-CONTRACT](SPACE-ACCESS-CONTRACT.md).

## Import port (2.15)

```yaml
nowo_wiki:
    import_api:
        enabled: false   # literal boolean; true maps <table_prefix>_import_refs and registers WikiImportInterface
        policy: null     # service id of a WikiImportPolicyInterface; null = DenyingWikiImportPolicy (every call refused)
```

Off (default): no table (unless it exists already), no service, no alias. On: run the schema change of [UPGRADING › Unreleased](UPGRADING.md#to-2150),
then name a policy. The policy is asked on every call. Bodies are held to `import_export.max_document_bytes`, placements
to `tree.max_depth` (whether `tree.enabled` is on or not). Files go through `attachments` (off: `attachFile()` refuses
with `attachments_disabled`). Turning the option off again keeps an existing table in the schema (no `DROP TABLE` in a
schema diff). See
[USAGE › Import port](USAGE.md#import-port-215) and [SECURITY › Import port](SECURITY.md#import-port-215).

## Comments (1.16)

```yaml
framework:
    rate_limiter:
        wiki_comments: { policy: sliding_window, limit: 60, interval: '1 minute' }

nowo_wiki:
    editor:
        type: milkdown                         # required (nowo-tech/milkdown-editor-bundle ^1.6)
    comments:
        enabled: true                          # literal boolean; off = no toggle, panel, route or comment table
        rate_limiter: limiter.wiki_comments    # required when enabled: comment writes per user, across all pages
        page_rate_limiter: null                # optional: a second budget per user and page
        limits:                                # 422 limit_reached beyond these
            threads_per_page: 500              # open threads (resolved ones do not count, 1.16.1)
            user_threads_per_page: 50          # 1.16.1: open threads one user starts on one page
            total_threads_per_page: 1000       # 1.16.1: every thread of a page, resolved ones included
            comments_per_thread: 500
            reactions_per_comment: 20          # distinct emoji on one comment
            user_reactions_per_comment: 10
        state_store: null                      # a WikiPanelStatesInterface service id (null: the session)
        read_view_source: false                # true: non-editors get the page Markdown on the read view (see below)
        shortcut: null                         # e.g. 'Alt+Shift+C' (aria-keyshortcuts); none by default
```

| Key | Default | Meaning |
|-----|---------|---------|
| `comments.enabled` | `false` | The comments toggle and panel, the endpoints and the three comment tables |
| `comments.rate_limiter` | null (required when on) | `RateLimiterFactory` service id, keyed by **user identifier, across all pages**, on every write (429) |
| `comments.page_rate_limiter` | null | Optional `RateLimiterFactory` service id keyed by user identifier + page id, on top of `rate_limiter` |
| `comments.limits.*` | 500 / 50 / 1000 / 500 / 20 / 10 | Open threads per page, open threads one user starts on one page (1.16.1), every thread of a page including resolved ones (1.16.1), comments per thread, distinct emoji per comment, reactions of one user per comment (422 `limit_reached` beyond) |
| `comments.state_store` | null | Service id of a `WikiPanelStatesInterface` (open / closed per user); the session by default |
| `comments.read_view_source` | `false` | Literal boolean. `false`: on the read view only editors get the read-only Milkdown mount (inline highlights) and so the page source; other commenters get the threads rendered by the server. `true`: every viewer with `ViewComments` gets the mount **and the Markdown source** ([SECURITY](SECURITY.md#comments-threat-model-116)) |
| `comments.moderation_panel` | `false` | 1.21, literal boolean. `true`: users with `ModerateComments` get *Moderate threads* in the panel: the threads of the page (at most the 50 of `GET …/threads`), each with *Delete thread* behind a confirm dialog (`DELETE …/threads/{id}`). The endpoint exists either way |
| `comments.error_notices` | `false` | 1.21. `true`: a write refused with 422 or 429 shows its own text (a UiKit toast when the toast script is loaded, else a notice in the panel). The Milkdown event only carries the status, so every 422 reads as `wiki.comments.error.limit_reached` |
| `comments.dock_min_width` | `md` | 1.29: `md` (768 px, as before), `lg` (1200 px) or `xl` (1440 px) — from this width the panel docks as a column, below it is an overlay drawer (UiKit `drawer_below`). A remembered "open" panel starts closed under `lg` / `xl`; `?comments=1` still opens it ([Page layout](#page-layout-129)) |
| `comments.shortcut` | null | Modifiers + one key (`Control`, `Alt`, `Shift`, `Meta`), e.g. `Alt+Shift+C` |
| `routes.page_comments` | `…/pages/{pageSlug}/comments/{path}` | The thread component's endpoints (a custom path must end with `/{path}`) |
| `routes.space_panel_state` | `…/spaces/{spaceSlug}/panel-state` | `POST {panel: "comments", open}` (204); 1.29 also `{panel: "tree_rail", open}` with `web_ui.tree_rail` (registered with either feature) |

The tab row (*Page* / *Edit* / *History*) is rendered with or without comments. The toggle and the panel appear only
for viewers with `WikiAction::ViewComments`. **Rights** are default deny: the host's `WikiSpaceAccessPolicyInterface`
grants `ViewComments`, `Comment`, `ResolveComment` and `ModerateComments` (the host application maps them to its View, Edit, manage
and manage permissions); the 1.x legacy mapping denies them all. Every endpoint also applies the read rule (View on the
page and every ancestor): an unreadable page answers 404, a missing right 403.

Tables (`<prefix>` = `table_prefix` without its trailing `_`): `<prefix>_comment_threads` (page, opaque anchor JSON,
quote copy, resolved by / at, created by / at, updated at), `<prefix>_comments` (thread, author, Markdown body,
position, created / edited / deleted at), `<prefix>_comment_reactions` (comment, user, emoji). Threads are deleted with
their page (purge) and hidden with it (archive, trash). A deleted user's comments stay, shown as *Former person* (1.26; as do their page revisions).

## Avatars (1.16)

```yaml
# config/services.yaml
services:
    Nowo\WikiBundle\Avatar\WikiUserAvatarSourceInterface: '@App\Wiki\WikiAvatarUrls'
```

`WikiUserAvatarSourceInterface::urlsFor(list<WikiUserRef>, int $size): array<string, ?string>` is called once per
response, keyed by `WikiAvatarKey::of($user)` (`getId()` as a string, else the user identifier), with `$size` 32 (CSS
pixels). Return a stable, access-checked URL: `https://` without userinfo, or a same-origin path starting with one `/`
(the UiKit avatar URL policy drops anything else, and initials are shown). The default
(`NullWikiUserAvatarResolver`) returns none. **Privacy:** pictures follow the names — only authors shown under their
real name (`history.show_names: true`, and a name that passes the `isSafeName()` rule) are ever passed to the
resolver; opaque "Editor xxxx" authors get no avatar and no resolution.

## Search text (1.16)

The search matches the revision's `content_text` (plain text of the sanitized HTML, filled on save). Fill it for
revisions written before 1.16 with `bin/console wiki:search:backfill-text` (`--dry-run` counts, `--batch-size=N`,
`--all` recomputes every revision). `content_text` is public API: filter on it in SQL, and use
`Nowo\WikiBundle\Search\WikiPlainText::fromMarkdown()` for text you only have as Markdown.

## Sanitizer allowlist (1.11)

1.31: the built-in allowlist keeps the disabled task checkbox of MilkdownEditorBundle >= 1.17
(`li.nowo-milkdown-task > input.nowo-milkdown-task__box`): an `<input>` survives only as the first child of a
`li.nowo-milkdown-task`, rebuilt as `type="checkbox" class="nowo-milkdown-task__box" disabled` plus `checked` and
`aria-label` when present (`WikiHtmlSanitizer::TASK_BOX_ATTRIBUTES`); any other `<input>`, and any other attribute
(`on*`, `name`, `value`, `form`, `formaction`, `src`, `style`), is removed. `input` stays forbidden in
`extra_allowed_elements`.
HTML revisions (authored HTML) also lose the renderers' reference classes (`nowo-md-ref`, `nowo-md-ref--*`) on save, so
only rendered Markdown carries the hidden-reference marker that plain text and search drop (audit NB-W-1).

Page bodies (HTML revisions and the render cache of Markdown revisions) go through `WikiHtmlSanitizer`. An editor dialect that emits more markup declares it here:

```yaml
nowo_wiki:
    sanitizer:
        extra_allowed_elements:
            details: [open]
            summary: []
        extra_allowed_attributes: [data-callout, data-align]
```

- Names must be plain element / attribute names. The container refuses to compile with `script`, `style`, `iframe`, `object`, `embed`, forms and form controls, `svg`, `math`, `template`, `link`, `meta`, `base`…, with the attributes `style`, `href`, `src`, `srcset`, `srcdoc`, `action`, `formaction`… or any `on*` handler (`WikiHtmlSanitizer::FORBIDDEN_ELEMENTS` / `FORBIDDEN_ATTRIBUTES`). `class` is already allowed on every element.
- A blocked-by-default element (e.g. `section`) listed here is kept.
- 1.16.2: `name` is refused too (it clobbers `document.<name>` and form controls). `id` is accepted but **has no effect**: the sanitizer keeps an `id` only when it is a Markdown renderer anchor — `nowo-h-<slug>` on `h1`…`h6`, `nowo-fn-<8 hex>-<n>` on `li`, `nowo-fn-ref-<8 hex>-<n>[__<k>]` on `sup` — and drops every other id on every element (DOM clobbering of globals, `Object.prototype` and host element ids). Listing `id` logs a deprecation at container build; remove it.

## Space access and tenant paths (1.9)

```yaml
nowo_wiki:
    # Copies of every space-scoped route; the first tenant whose slug_requirement matches a space slug owns its URLs.
    tenant_paths:
        - { path: '/projects/{spaceSlug}/wiki', name_prefix: 'app_project_', slug_requirement: '[0-9a-f-]{36}' }
        - { path: '/wiki/{spaceSlug}', name_prefix: 'app_', slug_requirement: 'general|user-[0-9a-f-]{36}' }
    tenant_only: true   # leave out /tools/wiki/spaces/{spaceSlug}/… (index, search and ask stay; 1.12: the search keeps its space, no "All spaces" picker)
```

```yaml
# config/services.yaml — decide per space / page and create spaces on the first visit
services:
    Nowo\WikiBundle\Security\WikiSpaceAccessPolicyInterface: '@App\Wiki\Security\MyWikiAccessPolicy'
    Nowo\WikiBundle\Service\WikiSpaceIdLocatorInterface: '@App\Wiki\Tenancy\MySpaceLocator'
```

## Attachments (1.9)

```yaml
nowo_wiki:
    attachments:
        enabled: true
        storage_dir: '%kernel.project_dir%/var/wiki-attachments'   # private; never under public/
        # storage: App\Storage\MyWikiStorage          # a WikiAttachmentStorageInterface service
        # scanner: App\Security\MyAntivirusScanner     # a WikiAttachmentScannerInterface service
        max_file_bytes: 10485760
        max_space_bytes: 524288000
        # allowed_types: { png: [image/png], pdf: [application/pdf], … }   # extension => sniffed MIME types
```

Limits per space can come from host settings: alias `WikiAttachmentLimitsPolicyInterface` to your service.

## Web UI (REQ-UI-001 / REQ-UI-003)

Since 1.10 every wiki page extends a [UiKitBundle](https://github.com/nowo-tech/UiKitBundle) page scaffold (list, show, form): the host sets its layout and theme **once** in UiKit and every bundle follows. Page → scaffold, view models and data blocks: [TEMPLATES.md](TEMPLATES.md).

```yaml
# config/packages/nowo_ui_kit.yaml — once for every UiKit bundle
nowo_ui_kit:
    css_framework: bootstrap5        # or tailwind | foundation | custom | none
    icon_set: bootstrap-icons
    layouts:
        admin: 'layouts/admin.html.twig'   # the project layout (or a bridge) rendering the UiKit canonical blocks
```

```yaml
# config/packages/nowo_wiki.yaml — all optional
nowo_wiki:
    web_ui:
        enabled: true
        path_prefix: null                  # e.g. /admin
        layout_template: null              # wiki-only layout override; null = nowo_ui_kit.layouts.admin
        templates:
            page_view: 'wiki/page_view.html.twig'   # thin override: {% extends '@NowoWikiBundle/manage/page_view.html.twig' %} + one block
        tab_icons:                         # 1.18: page tab icons; ~ or '' = no icon on that tab
            page: 'tabler:file-text'
            edit: 'tabler:pencil'
            history: 'tabler:history'
```

- **Layout:** a host layout that renders the canonical blocks (`nowo_ui_document_title`, `nowo_ui_styles`, `nowo_ui_page_header`, `nowo_ui_flashes`, `nowo_ui_content`, `nowo_ui_modals`, `nowo_ui_scripts`) is used as is — the reference is a one-file bridge that `{% use '@NowoUiKit/layout/_bridge.html.twig' %}` (see `demo/symfony8/templates/layouts/admin.html.twig`). 2.0: a layout that only renders `{% block body %}` (a pre-1.10 layout) fails with a `LogicException` naming it when a page renders (the 1.10 bridge was removed).
- **CSS stack:** the pages emit `nowo-ui-*` classes plus the theme slots of `nowo_ui_kit.theme` (Bootstrap 5, Tailwind, Foundation, `custom` / `none` = semantic classes only); the bundle loads no framework and no CDN. Switch the stack with `nowo_ui_kit.css_framework`, re-skin with `nowo_ui_kit.theme` (classes, attributes, partials, `--nowo-ui-*` tokens).
- **Assets:** each page stacks `{{ parent() }}` + `wiki.css` (asset package `nowo_wiki`) in `nowo_ui_styles`; the page editor adds the TiptapEditorBundle script in `nowo_ui_scripts` (with the request attribute `csp_nonce` when set). `wiki.css` only lays out the wiki-specific regions (tree, two columns, page body, diff) with the `--nowo-ui-*` tokens.
- **Form fields:** the form types carry no framework class; the host form theme (`twig.form_themes`, e.g. `bootstrap_5_layout.html.twig`) or the FormKit `wiki` profile styles them.
- **Dialogs:** the AI question of the index is a UiKit `<dialog>` (`data-nowo-ui-dialog-open`); Archive and Restore go through the UiKit confirm `<dialog>` (POST + CSRF). Load the UiKit runtime scripts in the host layout (`{{ include(nowo_ui_partial('scripts')) }}`, done by the UiKit layouts and the bridge).
- **Flashes:** messages are translated in the `NowoWikiBundle` domain when they are added, so the layout's `nowo_ui_flashes` prints them as given.
- **CSRF (fail closed):** with `web_ui.enabled: true` the container refuses to compile without `framework.csrf_protection` / `framework.form.csrf_protection` (`symfony/security-csrf`).

## Host hooks (1.21)

Options for a host that keeps its own shell around the wiki. Every default is the 1.20 behaviour.

```yaml
# config/packages/nowo_wiki.yaml
nowo_wiki:
    web_ui:
        space_index: true          # false: the index route is not registered (404, no breadcrumb link); literal boolean
        import_export: page        # dialog: one "Import & export" header action opens a dialog with both
        assets: true               # false, or {styles: false} / {scripts: false}
        slots:                     # host templates, included with the page variables; null = the bundle part
            sidebar: null          # the page tree card (space home, page view)
            space_intro: null      # the search card (space home)
            page_header_extra: null  # after the page header, before the tab row (page view)
            page_header_toolbar: null  # 1.30: host buttons in the page header toolbar (page view, edit form)
    search:
        scope: all                 # space: a request without a valid ?space= is 404
```

| Key | Default | Meaning |
|-----|---------|---------|
| `web_ui.space_index` | `true` | `false`: `routes.index` is unset, so `/tools/wiki` is 404 and the breadcrumbs lose its link. For hosts whose spaces live under their own pages (`tenant_paths`). Literal boolean |
| `search.excluded_spaces` | `[]` | With `search.scope: space` (anything else is a compile error): these exact space slugs have no search page (404) |
| `search.scope` | `all` | `space`: `WikiSearchScopeListener` (`kernel.request`, priority 30, registered only with this value) answers 404 without a valid `?space=` and sets the request attribute `spaceSlug`, for host listeners, tabs and breadcrumbs. Access to the space is still checked by the controller. The search page has no space choice and the index search form no "all spaces" choice |
| `search_kit_provider` | off | 1.44: SearchKit group of wiki pages (1.46: SearchKit >= 1.10.1 provider base, PHP >= 8.3); `true` or `{enabled, priority: 40, candidates: 200, scope: owner\|slug, viewer_resolver, user_provider: security.user_providers, icon, tenant: current\|all, tenant_resolver, sensitive: false}`. `tenant` (1.46): `current` searches only the spaces of the current tenant (`tenant_resolver`: a `Search\WikiSearchTenantResolverInterface`, or 1.47 a `Search\WikiSearchTenantsResolverInterface` returning several keys, searched as a union), `all` every readable space. `candidates`: rows read and checked per search (10–1000, title matches first); `sensitive` (1.46, literal boolean): the group is off while SearchKit keeps recents without revalidation. Literal boolean. Host rules: the `nowo_wiki.search_kit.spaces` event and SearchKit's `nowo_search_kit.item_visibility`. See [USAGE › SearchKit provider](USAGE.md#searchkit-provider-144) |
| `web_ui.import_export` | `page` | `dialog`: the exports leave the header and the import card leaves the page, into `manage/_import_export_dialog.html.twig` (1.53: an empty UiKit remote dialog that loads its content from a GET of `space_import` when it opens; users who may neither import nor export get neither the action nor the dialog) |
| `web_ui.assets` | `true` | `false` or `{styles: false, scripts: false}`: the `nowo_ui_styles` / `nowo_ui_scripts` blocks of every page print nothing. That also leaves out what the scaffold prints there: the UiKit stylesheet and tokens, and the UiKit runtime scripts. A host bundling the assets loads `src/Resources/assets/src/wiki.css`, `wiki.ts` and the UiKit equivalents itself. Form widgets print their own assets, which this does not remove: on the page view and edit with Milkdown, `milkdown-editor.js` and its CSS stay, so a host bundling Milkdown as well loads it twice. Literal booleans (an env placeholder counts as `true`) |
| `web_ui.slots.*` | null | A template name; the bundle part is not drawn. The same places are the blocks `wiki_sidebar`, `wiki_space_intro`, `wiki_page_header_extra` and (1.30) `wiki_page_header_toolbar`, for a `web_ui.templates.<page>` that extends the bundle page. Slot templates are trusted host code; escape what they print |

### Quota event

`nowo_wiki.quota.check` (`WikiEvents::QUOTA_CHECK`, `WikiQuotaCheckEvent`) runs **before** a metered write, after the
access and CSRF checks. `deny(reason)` refuses it and stops the other listeners. Without a listener nothing changes.

| `action` | When | `count` | `bytes` | Refusal |
|----------|------|---------|---------|---------|
| `page_create` | New page; *Copy to new page* of a version | 1 | 0 | Error flash on the form, 422 (the copy: error flash, redirect to the history) |
| `page_unarchive` | An archived page comes back | 1 | 0 | Error flash, redirect to the space |
| `trash_restore` | A deletion comes back from the trash | Pages of the deletion | 0 | Error flash, redirect to the trash |
| `import` | An import archive | Markdown documents of the archive | Archive size | Error flash, redirect to the space; nothing is written |
| `attachment_upload` | A file attached to a page | 1 | File size | 422 `{"error": "quota_exceeded", "reason": "…"}` |

The event also has `space`, `user` and `page` (the page concerned, null for a new page or an import). `reason` is plain
text: control and format characters are removed (invalid UTF-8 is scrubbed), it is cut at 500 characters and escaped
wherever it is shown; an empty one becomes `wiki.quota.denied`. A listener that throws fails the request.

An import's `count` is an upper bound of the new pages: a document that later updates an existing page, is skipped or
fails still counts. The archive is read for it only when a listener exists.

Limits: the check and the write are not one transaction, so a strict quota must also be enforced where the host counts
(two parallel requests can both pass). `wiki:import` and direct calls to `WikiPageService` do not dispatch the event.
**Not metered:** page edits (a body can grow), revision restore, comments and co-editing updates. `page_create` reports
`bytes: 0` and an import the compressed size, so the event is no hook for a quota on page bytes.

### Tree tokens

`wiki.css` reads these on `.nowo-wiki-tree` (set them on `.nowo-wiki-sidebar` or any ancestor); the defaults are the 1.20
values. They style the nested list; `tree.enabled` draws the UiKit `tree` partial, which has its own tokens.

| Token | Default |
|-------|---------|
| `--nowo-wiki-tree-gap` | `0` |
| `--nowo-wiki-tree-indent` | `0.85rem` |
| `--nowo-wiki-tree-guide` | `var(--nowo-ui-border, #e2e8f0)` |
| `--nowo-wiki-tree-link-padding` | `0.25rem 0.5rem` |
| `--nowo-wiki-tree-font-size` / `--nowo-wiki-tree-line-height` | `inherit` |
| `--nowo-wiki-tree-radius` | `var(--nowo-ui-radius, 0.375rem)` |
| `--nowo-wiki-tree-hover-bg` | `var(--nowo-ui-surface-muted, #f6f8fb)` |
| `--nowo-wiki-tree-current-bg` | `var(--nowo-ui-surface-muted, #f6f8fb)` |
| `--nowo-wiki-tree-current-fg` | `var(--nowo-ui-primary, #2563eb)` |

## Page layout (1.29)

Options of the page view (and, for the header and the comments dock, the edit form and the space home). Every default
keeps the 1.28 layout. They need UiKit ^2.48 (required by the bundle).

```yaml
nowo_wiki:
    web_ui:
        tree_rail: false               # literal boolean: a collapse button folds the page tree card to a thin rail
        narrow_tree_position: before   # after: under 62rem the page tree follows the page (page view)
        reading_width: full            # readable: the main column centred at --nowo-wiki-reading-width; 1.38 text: full-width card, text at the measure
        tree_collapsed_mode: rail      # 1.30 hidden: a collapsed tree disappears; its expand button is in the toolbar
        reading_align: center          # 1.30 start: the readable column next to the tree
        read_view:
            seamless_swap: false       # 1.30 true: the read-only editor swaps in with no reflow and the same typography
        page_header:
            layout: stacked            # compact: tabs and actions (split, comments toggle at the end) on one row
            title: both                # dedupe: a first body <h1> equal to the title is not shown twice
                                       # 1.30 body: the header leaves its title (and subtitle) to that <h1>
                                       # 1.31 card: never in the header; the card prints it when the body has none
            tabs: row                  # 1.30 toolbar: Edit / History (Back to page) as toolbar icon buttons
            toolbar_position: header   # 1.30 card: the toolbar sticky at the top right of the content
            path: none                 # 1.30 card: Space › ancestors above the body (hidden ones as "…")
            edit_toolbar:
                current_tab: shown     # 1.33 hidden: the edit form leaves its own Edit tab / button out
                back: none             # 1.33 view: a "View page" eye button on the edit form
        edit_view:
            layout: form               # 1.33 read: the edit form in the page view's layout (tree, card, path)
        new_page_dialog: false         # 1.35 true: "New page" dialog + the page tree's "New page above / below / as child" menu
        children: never                # 1.30 auto / always: "N subpages" chip + "Pages in this section"
        breadcrumb_current_label: false  # 1.30: BreadcrumbKit >= 2.17 names its current crumb after the page
        page_meta: scaffold            # 1.31 card: "v3 · Updated …" (reader's locale) as the card's footer line
    comments:
        dock_min_width: md             # lg / xl: dock from 1200 / 1440 px, a drawer below
        layout: inline                 # 1.31 overlay: a drawer at every width, starting closed
        thread_list: plain             # 1.31 uikit: UiKit rows, plural count badges, UiKit checkbox
```

| Key | Default | Meaning |
|-----|---------|---------|
| `web_ui.tree_rail` | `false` | Literal boolean. The tree card (space home, page view) gets the UiKit `rail_toggle`; collapsed it is `--nowo-ui-rail-width` (2.75rem) wide with "Pages" written vertically. Remembered per user in the panel state store (`comments.state_store`, default the session; `WikiPanelStateStoreInterface::TREE_RAIL`, "open" = collapsed), `?tree=rail` / `?tree=full` for one request. Without a session: `localStorage` (`nowo-ui-rail:wiki-tree`). Not applied when `web_ui.slots.sidebar` replaces the card |
| `web_ui.narrow_tree_position` | `before` | `after`: one column (under 62rem), the page first, then its tree (page view). Visual order only (CSS `order`): the DOM / focus order stays tree first (audit MA-I2) |
| `web_ui.reading_width` | `full` | `readable`: the page view's main column is at most `--nowo-wiki-reading-width` wide (default `var(--nowo-ui-reading-width, 75ch)`), centred. 1.38 `text`: the main column and the content card take the whole width (`.nowo-wiki-reading-text`); the text inside the card (`.nowo-wiki-page-head`, `.nowo-wiki-page-title`, `.nowo-wiki-content`, `.nowo-wiki-comments-view__body`, `.nowo-wiki-edit-body`, `.nowo-wiki-page-meta`) is at most `--nowo-wiki-reading-width`, centred, or at the card's start edge with `reading_align: start` (`.nowo-wiki-reading-text--start`) |
| `web_ui.page_header.layout` | `stacked` | `compact`: UiKit `tabs_inline` on the read and edit views; the read view's actions use the `split` layout; the comments toggle ends the row; no separate tab row |
| `web_ui.page_header.title` | `both` | `dedupe`: on the read view, a leading body `<h1>` whose normalised text equals the title is dropped (server body; its `id`s stay on empty anchors) or hidden (read-only Milkdown view); a heading with an image, media or math is kept |
| `web_ui.tree_collapsed_mode` | `rail` | 1.30, with `tree_rail` on the page view. `hidden`: a collapsed tree is not drawn (`display: none`, the main column takes the width) and its expand button (UiKit `rail_toggle`, `data-testid="wiki-tree-toggle"`) is in the page toolbar before the comments toggle (the tab row with the stacked header), visible only while the tree is collapsed. Same state store and `?tree=` as the rail. The space home keeps the rail (it has no toolbar) |
| `web_ui.reading_align` | `center` | 1.30, with `reading_width: readable`. `start`: the column at the start of the main area (next to the tree), same maximum width. 1.38, with `reading_width: text`: `start` puts the text against the card's start edge |
| `web_ui.page_header.title` (1.30) | | `body`: when the body starts with an `<h1>` equal to the title (the `dedupe` match), the page view header uses the UiKit compact presentation: no visible title, no subtitle, no breadcrumbs or back link; the title stays a visually hidden `<h1>`, and tabs, actions and toolbar stay. The body (server and read-only editor) keeps its heading. Otherwise the header is unchanged |
| `web_ui.page_header.tabs` | `row` | 1.30. `toolbar`: no tabs. Page view: Edit (pencil) and History (clock) icon buttons, toolbar order tree toggle, Edit, History, host buttons, comments, actions / "more". Edit form and history: "Back to page", Edit, History; the current one has `aria-current="page"`. Implies the one-row header (whatever `layout` is). Icons follow `web_ui.tab_icons` when the UiKit icon set can draw them |
| `web_ui.page_header.toolbar_position` | `header` | 1.30, page view. `card`: the toolbar (tree toggle, tab buttons with `tabs: toolbar`, host buttons, comments toggle, actions) leaves the header for the top right of the content, sticky (`role="group"` named "Page actions": its buttons stay in the normal tab order). The header keeps the title and the tabs (unless `tabs: toolbar`); with `title: body` and `tabs: toolbar` it is not printed at all (the body's `<h1>` is the page's only one). Tokens: `--nowo-wiki-card-toolbar-top` (0.5rem: the sticky offset; a host with a sticky top bar sets it to that bar's height plus a gap, e.g. `calc(var(--app-navbar-height) + 0.5rem)`), `--nowo-wiki-card-toolbar-inset` (0.75rem); wiki.js sets `--nowo-wiki-card-toolbar-width` (12rem without it) and `--nowo-wiki-card-toolbar-height` (3rem without it). Focusable elements in the content get `scroll-margin-block-start` = top + height + inset, so a focused link scrolled into view is never under the toolbar (WCAG 2.4.11). Known limit (audit MG-1-I4): `scroll-margin` only acts when the browser scrolls; an element that receives focus while already in view but under the sticky toolbar (focus moved by script, or the page scrolled by hand) is not moved. A host that needs it can add a `focusin` listener on `[data-nowo-wiki-card-frame]` that calls `window.scrollBy()` by the overlap with `[data-nowo-wiki-card-toolbar]` |
| `web_ui.read_view.seamless_swap` | `false` | 1.30, literal boolean, page view with the read-only editor (commenters with the page source). The editor and the server body share one grid cell (`.nowo-wiki-read-swap`, `data-nowo-wiki-read-swap="pending|ready"`), the editor in the same UiKit `card` / `card_body` box, invisible until ready, then cross-faded (`--nowo-wiki-read-swap-duration`, 150ms; none with reduced motion). Both bodies use the `--nowo-wiki-read-*` typography tokens below; every other child of the box (the server body, also a host `wiki_page_body` without `data-nowo-wiki-server-body`) becomes `inert` / `aria-hidden` and is faded out after the swap, and focus inside it first moves to the same link in the editor, else to the view (`tabindex="-1"`). Audit MG-3-I1: the swap is now invisible, so a difference between the server render and the editor render (a Markdown feature one of them draws differently, a host style that only targets one body) no longer shows as a style change: what readers see after the fade is the editor's version; keep the read tokens mapped and compare both renders when you change the body styles. MG-3-I2: without JavaScript the editor never mounts and the box keeps the server body (plus at most the height of the editor's raw textarea, invisible). Off: the 1.29 swap (hidden body, shown editor) |
| `web_ui.page_header.path` | `none` | 1.30, page view. `card`: the in-wiki path above the body (`data-testid="wiki-page-path"`): the space, then the ancestors, each a link (an archived ancestor is plain text). More than three levels: the middle ones in a "…" disclosure menu. Under 30rem only "‹ Parent". An ancestor the viewer may not read renders "…" (hidden text "Restricted page"), without link, title or name. Tokens `--nowo-wiki-path-separator` ("›"), `--nowo-wiki-path-item-max` (14rem), `--nowo-wiki-path-font-size` |
| `web_ui.children` | `never` | 1.30, page view. The direct sub-pages the viewer may read, not archived, in tree order: a "N subpages" chip above the body (disclosure with the list) and a "Pages in this section" card after the body. `always`: both; `auto`: only while the tree is collapsed (`tree_rail`) or under 62rem. Usually one query (`WikiPageChildrenFinderInterface::findActiveChildren(parent, limit, offset)`, refreshed rows; batches of `max_tree_pages` + 1 until enough readable ones), at most 3 batches (`WikiManageController::CHILDREN_MAX_BATCHES`) over a total order (position, title, id), ids deduplicated; a batch with no new page or the batch cap marks the list truncated), else `findActiveBySpace()` bounded like the tree. At most `pagination.max_tree_pages` readable pages; more shows as "N+ subpages". Audit MG-2-I4: without the finder, only the sub-pages among the space's first `max_tree_pages` + 1 active pages are listed (then marked truncated); a host page repository should implement `WikiPageChildrenFinderInterface` |
| `web_ui.breadcrumb_current_label` | `false` | 1.30, literal boolean. With `nowo-tech/breadcrumb-kit-bundle` >= 2.17: the page view calls `BreadcrumbCurrentLabelInterface::setCurrentLabel(<page title>)` (BreadcrumbKit scopes the label to the current route and its parameters; outside a routed request it is a no-op; safe in worker mode). 1.31: the edit, history, compare (`page_diff`) and move pages name their page crumb after the page too: once the viewer passed the page's checks the controller puts the title on the request (attribute `_nowo_wiki_crumb_page_title`), and a `BreadcrumbTrailBuiltEvent` listener (`Ui\WikiBreadcrumbParentLabel`, registered only with the option and BreadcrumbKit) renames the non-current crumb whose URL path is that page's view; nothing is kept in a service. 1.33 (fix): the controller also puts the route key of the action on the request (`_nowo_wiki_crumb_route_key`, the `nowo_wiki_route` option the route loader now sets on every route), so tenant copies of the routes (`tenant_paths.name_prefix`, e.g. `app_project_nowo_wiki_page_edit`) are recognised and the page view URL is generated with the same prefix: "Project › Wiki › <title> › Edit" instead of a generic "Page" Without BreadcrumbKit or with an older one: nothing. No `conflict`: the integration is optional |
| `web_ui.page_header.title` (1.31) | | `card`: the page view header never shows the title (the `body` header). When the body does not start with the title `<h1>`, the title is printed in the content card after the path / sub-pages head and before the body (`.nowo-wiki-page-title`, `data-testid="wiki-page-title"`, `--nowo-wiki-read-h1-size`, heading weight / line height / font tokens, `--nowo-wiki-page-title-gap` 0.75rem below). It is an `<h1>` when the header is not printed (`toolbar_position: card` + `tabs: toolbar`, no status), else a `<p aria-hidden="true">` beside the header's visually hidden `<h1>` (one `<h1>` per page either way) |
| `web_ui.page_meta` | `scaffold` | 1.31, page view. `card`: no scaffold meta list; "v3 · Updated <date>" as the muted footer line of the content (`.nowo-wiki-page-meta`, `data-testid="wiki-page-meta"`; 1.38: in the footer slot `card_footer` of one UiKit card `.nowo-wiki-page-card` around the body, inside `.nowo-wiki-card-frame` with `toolbar_position: card`), `<time datetime="ISO 8601">`. The date is `IntlDateFormatter` MEDIUM date + SHORT time in the request locale and the date's time zone (Twig filter `nowo_wiki_datetime(locale)`); without ext-intl, or for a locale the polyfill cannot format, `Y-m-d H:i`. Keys `wiki.page.meta_revision`, `wiki.page.meta_updated`; token `--nowo-wiki-page-meta-font-size` |
| `web_ui.edit_view.layout` | `form` | 1.33, edit form of an existing page. `read`: the page view's layout around the form (`_read_scaffold.html.twig`, shared with the page view): the tree aside (`wiki_sidebar` block / `slots.sidebar`; with `tree_rail` its fold state, remembered as on the page view, and with `tree_collapsed_mode: hidden` its expand button in the toolbar), the main column (`reading_width` / `reading_align`), the card frame and its sticky toolbar with `page_header.toolbar_position: card` (tab buttons with `tabs: toolbar`, host buttons, comments toggle, Reset collaboration), and the page head with the in-wiki path (`page_header.path: card`). The form (title + editor, Save / Cancel) takes the place of the page body: block `wiki_page_form_body` inside `.nowo-wiki-edit-body` (`data-testid="wiki-edit-body"`), which gives the editor the read typography (`--nowo-wiki-read-*` tokens). The controller then also passes `tree`, `tree_truncated`, `max_tree_pages`, `tree_search_href`, `tree_ui`, `tree_rail`, `space_icon` and `page_path` (the page view's values). The new-page form keeps the form layout. `form`: the 1.32 edit form |
| `web_ui.page_nav` | `none` | 1.39, page view: previous / next page links in the tree's reading order (depth first: a page, its children, then its next sibling), each with the neighbour's icon (emoji included) and title, `rel="prev"` / `rel="next"` and a translated accessible name ("Previous page: …"). Built from the sidebar tree the view already loaded (readable, active pages, at most `pagination.max_tree_pages`): no extra query, no state kept between requests; nothing at the ends. `top`: under the in-wiki path and the card toolbar; `bottom`: after the content; `both`; `none` |
| `web_ui.new_page_dialog` | `false` | 1.35, literal boolean. `true`: the page view gets a "New page" action in its header actions (`create`, `data-testid="wiki-new-page"`) that opens a dialog (`<dialog id="nowo-wiki-new-page-dialog">`, UiKit `dialog` partial, wide) with the new-page form (`WikiPageFormType` with `placement: true`: title, editor, hidden `place`; CSRF token `wiki_new_<space id>`; posted to `page_new`). With `tree.enabled`, users who may also edit in the space (role gate `canEdit()` and `WikiAction::Edit` on the space, one check per page) get a menu on each row of the page tree of the page view and the space home (right click, the row's «…» button, the ContextMenu key or Shift+F10): "New page above", "New page below", "New page as child", each opening the dialog with the place (`child:` / `above:` / `below:<page id>`, also `?place=` on the new-page page) filled in; the server computes the position, checks `tree.max_depth`, the role gate `canEdit()` and `WikiAction::Edit` on the parent. Only users with the create right on the space (role gate `canCreate()` and `WikiAction::Create`) get the dialog. Cost: those users' page views build the form (one `nowo_wiki.editor_options` event), mint a CSRF token, load the editor script and are sent `private, no-store`. The space home's "New page" stays a link. `false`: no dialog, no menu, no new field: the 1.34 pages |
| `web_ui.page_header.edit_toolbar.current_tab` | `shown` | 1.33, edit form. `hidden`: the Edit tab (tab row, compact header) or Edit button (`tabs: toolbar`) is left out while editing; Page / History stay |
| `web_ui.page_header.edit_toolbar.back` | `none` | 1.33, edit form. `view`: a "View page" icon button (UiKit `view` icon, an eye; `wiki.action.view_page`, `data-testid="wiki-edit-view-page"`) opens the header actions, linking to the page view. With `tabs: toolbar` it replaces "Back to page" in the toolbar (`data-testid="wiki-toolbar-view"`). `none`: as in 1.32 |
| `web_ui.slots.page_header_toolbar` | null | 1.30. Template of host buttons for the page header toolbar (page view, edit form; only pages with tabs). Same place as the block `wiki_page_header_toolbar` |
| `comments.dock_min_width` | `md` | See [Comments](#comments-116) |
| `comments.layout` | `inline` | 1.31. `overlay`: the panel is UiKit's side panel with `layout: overlay` — a drawer over the page at every width (`nowo-ui-side-panel--overlay`), the text keeps its width. It starts closed: the remembered open state (`state_store`, `localStorage`) is not applied and the drawer's open / close is not stored; `?comments=1` renders it open (notification links, the reload of a server-rendered list). `dock_min_width` has no effect |
| `comments.thread_list` | `plain` | 1.31. `uikit`: the comments mount carries `data-nowo-wiki-thread-list` (UiKit `list` / `list_item` macro classes, `badge_neutral`, `check`, `check_input`, the translated labels) and wiki.js decorates the Milkdown thread component's list on every redraw: list rows, the count as a badge with the plural form of `wiki.comments.list.count_one|many|other` (`#` = the number; `Intl.PluralRules` of the page `lang`, `other` when a category has no form), a UiKit checkbox for "Show resolved", and `wiki.comments.list.thread` instead of the component's "Open thread" |

Read typography tokens (1.30, `read_view.seamless_swap`; 1.33 also the editor of `edit_view.layout: read`, in
`.nowo-wiki-edit-body`; set them on `.nowo-wiki-read-swap`, `.nowo-wiki-edit-body` or an ancestor — they
style the server body and the read-only editor alike, so match them to your Markdown typography instead of styling
the body with your own class): `--nowo-wiki-read-font-family` (inherit), `--nowo-wiki-read-font-size` (inherit),
`--nowo-wiki-read-line-height` (1.7), `--nowo-wiki-read-color` (inherit), `--nowo-wiki-read-h1-size` (2em),
`--nowo-wiki-read-h2-size` (1.5em), `--nowo-wiki-read-h3-size` (1.25em), `--nowo-wiki-read-heading-line-height` (1.25),
`--nowo-wiki-read-heading-weight` (600), `--nowo-wiki-read-heading-font-family` (inherit),
`--nowo-wiki-read-heading-margin` (1.5em 0 0.5em), `--nowo-wiki-read-block-margin` (0 0 1em: p, lists, pre,
blockquote, tables), `--nowo-wiki-read-list-indent` (1.5em), `--nowo-wiki-read-list-item-margin` (0.25em 0),
`--nowo-wiki-read-code-font-family` (ui-monospace…), `--nowo-wiki-read-code-font-size` (0.875em),
`--nowo-wiki-read-code-padding` (0.1em 0.3em), `--nowo-wiki-read-code-color` (inherit),
`--nowo-wiki-read-code-background` (`--nowo-ui-surface-muted`), `--nowo-wiki-read-code-radius` (`--nowo-ui-radius`),
`--nowo-wiki-read-pre-padding` (0.75rem 1rem), `--nowo-wiki-read-link-color` (`--nowo-ui-primary`),
`--nowo-wiki-read-blockquote-padding` (0.25rem 1rem), `--nowo-wiki-read-blockquote-border` (3px solid
`--nowo-ui-border-strong`), `--nowo-wiki-read-blockquote-color` (`--nowo-ui-muted`), `--nowo-wiki-read-table-width`
(auto), `--nowo-wiki-read-cell-padding` (0.4rem 0.6rem), `--nowo-wiki-read-swap-duration` (150ms). 1.31:
`--nowo-wiki-read-h4-size` (1em), `--nowo-wiki-read-h5-size` (0.875em), `--nowo-wiki-read-h6-size` (0.85em) (h4–h6 also
take the heading margin, weight, line height and font); callouts (`.nowo-md-callout`, `--{type}`, `__icon`, `__body`,
the server render and the read-only editor of MilkdownEditorBundle >= 1.17): `--nowo-wiki-read-callout-margin` (the
block margin), `--nowo-wiki-read-callout-padding` (0.5rem 0.75rem), `--nowo-wiki-read-callout-radius`
(`--nowo-ui-radius`), `--nowo-wiki-read-callout-gap` (0.5rem, icon / body), `--nowo-wiki-read-callout-icon-size`
(1.25em); the body's first and last blocks have no outer margin. A leading `.ProseMirror-widget` (Crepe) is not a block:
it has no margin and the first block after it is the one without a top margin (1.31 fix).

Tokens: `--nowo-wiki-reading-width` (reading column), 1.30 `--nowo-wiki-card-toolbar-top` / `-inset` (card toolbar), UiKit `--nowo-ui-rail-width` (rail), `--nowo-ui-reading-width`,
`--nowo-ui-side-panel-width` (comments panel, 22rem).

Always on since 1.29: the main column never grows past its track (long code lines and wide tables scroll inside it),
the body is UiKit rendered content (`data-nowo-ui-rendered-content`: tables as wide as their content, at most the
column, each in a labelled scroll box that keeps the table semantics) and the read view loads UiKit `js/nowo-ui-scroll-region.js` (keyboard access to overflowing blocks). See
[UPGRADING](UPGRADING.md#to-1290).

## REST API (1.24)

`nowo_wiki.api` (off by default) turns on the JSON API of spec 218 under `api.prefix` (`/api/wiki/v1`). With it off,
nothing is registered. See [API.md](API.md) for the hooks, the firewall, the levels and the errors.

| Key | Default | Meaning |
|---|---|---|
| `api.enabled` | `false` | Literal switch; needs `hooks.authenticator` and `hooks.directory` |
| `api.prefix` | `/api/wiki/v1` | Base path; not affected by `web_ui.path_prefix` or `tenant_paths` |
| `api.quota_listener_required` | `true` | Page creates and unarchives are refused unless a `nowo_wiki.quota.check` listener exists |
| `api.max_body_bytes` | `1048576` | Largest JSON body (413 above) |
| `api.search_candidates` | `500` | Rows a search reads at most before filtering |
| `api.read_level_comments` | `false` | 2.8: a Read token may start threads and reply where its person may comment; resolving, editing or deleting one's own comment stay at Edit, moderation at Full ([API › Comment levels](API.md#comment-levels)) |
| `api.hooks.*` | `~` | `authenticator`, `directory`, `rate_limiter`, `plan_gate`, `users`, `wiki_management`, `files`, `idempotency_store`, `comment_level` (2.8) |

## Client API (2.10)

`nowo_wiki.client_api` (off until `principal_resolver` is set; needs `api.enabled`) turns on the desktop client API
under its own prefix and firewall. See [CLIENT-API.md](CLIENT-API.md).

| Key | Default | Meaning |
|---|---|---|
| `client_api.principal_resolver` | `~` | `WikiClientPrincipalResolverInterface` service; null: no client API at all |
| `client_api.context_policy` | `~` | Required with the resolver: `WikiClientContextPolicyInterface` |
| `client_api.token_revoker` | `~` | `WikiClientTokenRevokerInterface`: `POST logout` revokes the token; null: logout answers 204 without revoking |
| `client_api.web_url_resolver` | `~` | `WikiClientWebUrlResolverInterface`; null: every `web_url` is `null` |
| `client_api.prefix` | `/api/wiki-client/v1` | Base path (`%nowo_wiki.client_api.prefix%`); must not overlap `api.prefix` |
| `client_api.base_url` | `~` | Absolute `https` URL the app is served from (`https://wiki.example`; `http` only for `localhost` / `127.0.0.1`), for file links; null: the request's (configure `trusted_proxies` and `trusted_hosts`) |
| `client_api.context_header` | `X-Beacon-Context` | Header naming the context of a request |

## Roles per action (REQ-UI-003)

```yaml
nowo_wiki:
    security:
        access_roles: [ROLE_USER]      # general gate
        roles:
            admin: [ROLE_ADMIN]        # every action
            list: [ROLE_USER]          # index, space, page view, search
            create: [ROLE_USER]
            edit: [ROLE_USER]          # also attachment upload
            history: [ROLE_USER]       # history and diff (restore needs edit + history)
            archive: [ROLE_USER]       # archive and unarchive
            ai: [ROLE_USER]
            import: [ROLE_ADMIN]
            export: [ROLE_USER]
```

An empty list grants that action to nobody but the `admin` roles. When `access_roles` and every list are empty (and there is no `access_checker` and `allow_unauthenticated` is false), the container refuses to compile. The 1.x keys `security.<action>_roles` were removed in 2.0 (the build names `security.roles.<action>`). Space- and page-level decisions stay with the space access policy (`WikiSpaceAccessPolicyInterface`, alias it to your service).

## Pagination (REQ-PERF-001)

```yaml
nowo_wiki:
    pagination:
        spaces_per_page: 24
        revisions_per_page: 25
        max_tree_pages: 500
```

Details per page in [USAGE.md](USAGE.md#pagination-and-list-limits-req-perf-001).

## Import / export

Supports Outline and Notion Markdown directory trees and ZIP archives, and (2.11.0, import only) JSON outline exports with their attachments. Disable entirely with `import_export.enabled: false` if your app does not need interchange.

See [USAGE.md](USAGE.md) for routes and console commands.

The Markdown the bundle writes (exports, `wiki:convert-markdown`, the Markdown editor and the viewer's Markdown view) is
CommonMark with GitHub-flavoured extensions (tables, task lists, strikethrough). Inline code is always a backtick code
span (2.16.0), so read exports with a CommonMark / GFM parser: parsers that do not follow CommonMark may read emphasis,
link or strikethrough delimiters inside a code span.

## Symfony AI integration

1. `composer require symfony/ai-bundle`
2. Configure `config/packages/ai.yaml` with a platform (OpenAI, Ollama, etc.) and agent `wiki_assistant`
3. Enable in `nowo_wiki`:

```yaml
nowo_wiki:
    ai:
        enabled: true
        agent: wiki_assistant
```

To bound LLM calls (important with FrankenPHP workers), set `http_client: 'nowo_wiki.ai.http_client'` on the platform in `config/packages/ai.yaml`; its timeout comes from `ai.http_timeout`.

The bundle registers `Nowo\WikiBundle\Ai\Tool\WikiKnowledgeSearchTool` for agent toolboxes. Add it under `agent.wiki_assistant.tools` or rely on `context_injection` for one-shot answers.

See `demo/symfony8/config/packages/ai.yaml` for a working example.

### Timeout hierarchy (REQ-RUNTIME-001)

The only blocking third-party call is the LLM request made by the AI platform. Bound it with the bundle client and keep each outer layer strictly larger, innermost first:

| Layer | Default / demo | Role |
| ----- | -------------- | ---- |
| `nowo_wiki.ai.http_timeout` (`nowo_wiki.ai.http_client`: `timeout` + `max_duration`) | 30 s | Fires first; the transport error is logged and the page shows `wiki.ai.error` |
| PHP `max_execution_time` / `max_input_time` | 60 s in the demo | Must be greater than `http_timeout` |
| Caddy `servers.timeouts.write` (FrankenPHP) | 75 s in the demo | Must be greater than PHP |
| FrankenPHP `max_wait_time` | 30 s in the demo | Caps the wait for a free PHP thread (504) so slow LLM calls do not queue forever |

When you raise `http_timeout`, raise the PHP and HTTP write deadlines in the same change. Without `http_client: 'nowo_wiki.ai.http_client'` on the platform, the call only has the timeouts of `framework.http_client` (Symfony default: none beyond `default_socket_timeout`). Imports and exports work on local files and are bounded by the upload cap (`import_export.max_upload_bytes`), the ZIP entry/size limits of `WikiArchiveHelper` and PHP `max_execution_time`. The demo stack is documented in [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeouts-req-runtime-001).

## Logging (REQ-OBS-001)

The bundle logs through PSR-3 `Psr\Log\LoggerInterface` (`@?logger`, tagged `monolog.logger` channel **`nowo_wiki`**; nothing is logged when no logger service exists):

| Event | Level | Context |
| ----- | ----- | ------- |
| Import started / finished / failed | info / info / error | `space`, `format`, `update_existing`, `dry_run`, counters, `exception_class` |
| Export started / finished / failed | info / info / error | `space`, `format`, `pages_exported`, `exception_class` |
| Page archived | info | `space`, `page` (slugs) |
| AI agent call started / succeeded / failed / non-text result | info / info / error / error | `space`, `question_length`, `context_pages`, `answer_length`, `exception_class`, `result_type` |

Never logged: page content, question or answer text, user identifiers, API keys or exception messages (which may contain provider URLs). Route the channel with Monolog, e.g. `monolog.handlers.wiki: { type: stream, path: '%kernel.logs_dir%/wiki.log', channels: [nowo_wiki] }`.

See `src/DependencyInjection/Configuration.php` for the full tree.
