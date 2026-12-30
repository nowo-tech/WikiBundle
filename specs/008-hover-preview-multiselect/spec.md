# Feature Specification: hover preview and tree multi-select (WikiBundle 2.12)

**Feature Branch**: `feat/2.12.0-preview-multiselect`
**Created**: 2026-12-16
**Status**: Implemented for 2.12.0
**Input**: host application request WK-OUTLINE-PARITY (2026-12-15), items 1 and 2: a hover preview of page links and mentions in
the page body, and multi-select in the page tree with bulk Move, Archive, Delete (to the trash) and Export.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#hover-preview-212),
[`docs/USAGE.md`](../../docs/USAGE.md#tree-multi-select-212),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#hover-preview-and-tree-multi-select-212),
[`docs/SECURITY.md`](../../docs/SECURITY.md#hover-preview-and-tree-multi-select-212),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2120).

## User stories

1. **As a reader**, when I hover or focus a link to another wiki page (or a mention of a person), I see a small card
   with its title, wiki, an excerpt and when it was last edited (or the person's name, role and avatar) without
   leaving the page.
2. **As an editor**, I select several pages in the tree (Ctrl / Cmd + click, Shift + click, Space, Shift + Space,
   Ctrl + A) and move, archive, delete or export them in one action; if I may not act on one of them nothing happens
   and I am told which page stopped it.
3. **As a host**, I plug my own person directory into the mention cards, and I receive one event per page of a bulk
   action for my audit log.

## Requirements

### Hover preview (`preview.enabled`, opt-in)

- **FR-PREVIEW-001** Two internal JSON routes, `GET …/spaces/{spaceSlug}/preview/{pageId}` (page) and
  `GET …/spaces/{spaceSlug}/preview/people/{handle}` (person), registered only with the feature on (404 otherwise).
- **FR-PREVIEW-002** Whatever is not shown — a missing page, a page the reader may not read (or below one), an
  archived page, a page of an archived or trashed wiki, a page of another tenant, an invalid id, a missing or
  unreadable wiki, an unknown or invalid handle — answers **exactly** like a missing page: 404, body
  `{"error":"not_found"}`, the same headers. A forbidden page is never named.
- **FR-PREVIEW-003** Same tenant only: a page of the asking wiki, or of another wiki of the same tenant
  (`WikiLinkTenantResolverInterface`, a null key matches nothing) that the reader may view.
- **FR-PREVIEW-004** The excerpt is the reader's own render of the page (per-viewer Markdown render, then the page
  sanitizer) reduced to plain text without control or format characters, capped at `preview.excerpt_length`
  characters; raw Markdown or HTML never leaves the server.
- **FR-PREVIEW-005** Every answer is `Cache-Control: no-store, private`, `Vary: Cookie`, `nosniff`; the routes ask a
  firewall-trusted user (403), the same origin (403), `Accept: application/json` (406) and a per-user rate limiter
  (`preview.rate_limiter`, required: 429 + `Retry-After`).
- **FR-PREVIEW-006** Person cards come from the host port `Preview\WikiPersonCardProviderInterface` (default: nobody).
  The bundle validates the handle before asking, strips control / format characters, caps the texts and keeps only
  `https:` or same-site path URLs.
- **FR-PREVIEW-007** The page body marks only the page links the render resolved for the reader and the mentions
  (`nowo_wiki_preview_marks`, after `nowo_wiki_safe_html`). The Stimulus controller `nowo-wiki-preview` opens the card
  300 ms after hover **and** keyboard focus, as a `role="tooltip"` hint referenced by the trigger's
  `aria-describedby`; the focus never moves into it; Escape and leaving close it; a manual popover where supported,
  else a fixed box; text only.

### Tree multi-select (`tree.multi_select`, opt-in, needs `tree.context_menu`)

- **FR-BULK-001** One route `POST …/spaces/{spaceSlug}/tree/bulk/{move|archive|delete|export|parents}` with a JSON
  body; the tree's CSRF token, the same origin, a firewall-trusted user, at most `tree.max_batch` ids (422
  `too_many`).
- **FR-BULK-002** The server never trusts the list: each id is read again; a missing, archived, other-wiki or
  unreadable page refuses everything with a generic 404 (never named).
- **FR-BULK-003** All or nothing: the rights of the action are checked on every page (and on the new parent of a
  move) before anything is written; the first page the person may read but not act on refuses the whole action with
  403 naming it.
- **FR-BULK-004** One transaction of the wiki's runner (its private entity manager, never the host's); a change by
  another request meanwhile, or a lock conflict, rolls everything back and answers 409 with `X-Conflict-Code`
  (REQ-RUNTIME-003).
- **FR-BULK-005** One `nowo_wiki.page.bulk_action` event (`WikiTreeBulkActionEvent`: operation id, action, page,
  position / total, actor) per page, after the commit; none after a rollback. The pages' own events (moved, archived,
  trashed) are deferred the same way.
- **FR-BULK-006** Export takes the selected pages and their sub-pages the person may read (a hidden page hides its
  sub-tree), as the wiki export does (Markdown or Notion layout), and records the export access event.
- **FR-BULK-007** Keyboard and pointer: Ctrl / Cmd + click toggles, Shift + click selects a range, Space toggles,
  Shift + Space selects a range, Ctrl / Cmd + A selects every visible row, Escape clears; `aria-multiselectable` and
  `aria-selected`; a labelled bulk bar with the count; refusals said in the polite status line and the named row
  focused.

## Decisions taken by the bundle

- The preview routes are scoped to the asking wiki (`…/spaces/{spaceSlug}/preview/…`) so the same-tenant reach has a
  starting point and tenant route copies apply.
- A bulk delete makes one trash batch per top-most selected page (each restores on its own, as a single Delete).
- A move or a delete of a page and one of its sub-pages takes the top-most page only (the sub-page moves / goes with
  it); an archive takes every selected page (it does not archive sub-trees).
- `tree.multi_select` needs `tree.context_menu` (its confirm dialog conventions); a container build fails otherwise.
- Stimulus is bundled into `wiki.js` (its own application, started only on a page with a wiki controller).

## Independent audit ZLF (2026-12-16)

- **ZLF-L-1**: a bulk move or delete takes the space lock and reads the tree once (`WikiPageMover::moveMany()`,
  `WikiTrashService::deleteMany()`); the bulk route needs `tree.bulk_rate_limiter` (429 + `Retry-After`).
- **ZLF-L-2**: an archive re-reads each page under its row lock; one archived meanwhile refuses the whole action (409
  `CONFLICT_001`, no event).
- **ZLF-I-1**: a delete (bulk, tree menu, page view) takes only sub-trees whose every page the person may read and
  delete (`Trash\WikiTrashTakeRule`, the REST API's `$mayTake` rule); else 403 `forbidden_subtree` / an error message,
  the blocking sub-page never named.
- **ZLF-I-3**: a preview across wikis also needs the wiki among the reader's wikis (`WikiReadableSpaces`).
- **ZLF-I-4**: mentions are marked only with a host person card provider.
- **ZLF-I-6**: the bulk body is read up to 64 KiB + 1 from the stream; the export ZIP is also removed at shutdown /
  the archive helper's reset (an aborted download).

## Code inventory

| Source file | Requirement IDs |
| --- | --- |
| `Controller/WikiPreviewController.php` | FR-PREVIEW-001 / 002 / 005 |
| `Controller/WikiTreeBulkController.php` | FR-BULK-001 / 002 / 003 / 004 |
| `Event/WikiTreeBulkActionEvent.php` | FR-BULK-005 |
| `Preview/WikiPagePreview.php` | FR-PREVIEW-001 |
| `Preview/WikiPagePreviewService.php` | FR-PREVIEW-002 / 003 / 004 |
| `Preview/WikiPersonCard.php` | FR-PREVIEW-006 |
| `Preview/WikiPersonCardProviderInterface.php` | FR-PREVIEW-006 |
| `Preview/NullWikiPersonCardProvider.php` | FR-PREVIEW-006 |
| `Preview/WikiPersonCards.php` | FR-PREVIEW-006 |
| `Preview/WikiPreviewMarks.php` | FR-PREVIEW-007 |
| `Tree/WikiTreeBulk.php` | FR-BULK-002 / 003 / 004 / 005 / 006 |
| `Tree/WikiTreeBulkAction.php` | FR-BULK-001 |
| `Tree/WikiTreeBulkRefusedException.php` | FR-BULK-002 / 003 |
| `Trash/WikiTrashTakeRule.php` | FR-BULK-003 (ZLF-I-1) |
| `Resources/assets/src/wiki-preview.ts` | FR-PREVIEW-007 |
| `Resources/assets/src/wiki-tree-select.ts` | FR-BULK-007 |
| Changed: `Controller/WikiManageController.php`, `DependencyInjection/Configuration.php`, `DependencyInjection/WikiExtension.php`, `Event/WikiEvents.php`, `Markdown/WikiRenderFrame.php`, `Markdown/WikiRevisionBodyRenderer.php`, `Routing/WikiRouteLoader.php`, `Service/WikiPageService.php`, `Service/WikiPageMover.php`, `Trash/WikiTrashService.php`, `Trash/WikiTrashSubTreeRefusedException.php`, `Controller/WikiTreeController.php`, `Controller/WikiTrashController.php`, `Preview/WikiPagePreviewService.php`, `Twig/WikiHtmlTwigExtension.php`, `Resources/config/services.yaml`, `Resources/views/manage/page_view.html.twig`, `Resources/views/manage/_tree_menu.html.twig`, `Resources/assets/src/wiki.ts`, `Resources/assets/src/wiki.css`, `Resources/public/wiki.css`, `Resources/public/wiki.js`, `Resources/translations/*.yaml` | FR-PREVIEW-001..007, FR-BULK-001..007 |
