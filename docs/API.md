# Wiki REST API

A first-party desktop app uses the separate client API instead (2.10.0): [CLIENT-API.md](CLIENT-API.md).

A JSON API so that scripts and agents can read and write wikis with a personal token issued by the host (spec 218,
since 1.24). It is off unless `nowo_wiki.api.enabled: true`. With the API off, the bundle registers no route, service,
listener or parameter, and adds no table. The full contract is [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1).
`ApiOpenApiTest` keeps that document in step with the routes and the answers.

## Table of contents

- [Turning it on](#turning-it-on)
- [What a host provides](#what-a-host-provides)
- [Firewall](#firewall)
- [Access](#access)
- [Bodies](#bodies)
- [Endpoints](#endpoints)
  - [Comment levels](#comment-levels)
- [Creating a page](#creating-a-page)
- [Saving a page](#saving-a-page)
- [Idempotency](#idempotency)
- [Errors](#errors)
- [Events](#events)
- [Known limits](#known-limits)

## Turning it on

> 2.19: page templates (`templates.enabled`) have no REST or client API endpoint yet (owner decision D-20270102-03);
> hosts use `WikiTemplatesInterface` (service `nowo_wiki.templates`, [USAGE › Page templates](USAGE.md#page-templates-219)).
> A page created from a template is an ordinary page for the API. The lazy tree changes nothing here: `GET …/tree`
> still answers the whole readable tree within its caps.

1. Implement the hooks below and name them under `nowo_wiki.api.hooks`. The `authenticator` and the `directory` are
   required. Every other hook has a default, and each default denies.
2. Put the prefix behind a stateless firewall that authenticates the token ([Firewall](#firewall)).
3. Listen to `WikiEvents::API_WRITE`, which is the audit of every write, and to `WikiEvents::QUOTA_CHECK`, which applies
   the plan limits on page create and unarchive. Without an audit listener, every write is refused. Without a quota
   listener, page creates and unarchives are refused, unless you set `api.quota_listener_required: false`.
4. Create the `<table_prefix>_api_idempotency` table (`doctrine:migrations:diff`), unless you set
   `api.hooks.idempotency_store`. Schedule `nowo:wiki:api:purge-idempotency`. Call `forget()` on token revocation and
   on account erasure.

```yaml
nowo_wiki:
    editor: { type: milkdown }          # the reader's Markdown follows the per-viewer render
    api:
        enabled: true
        prefix: /api/wiki/v1
        quota_listener_required: true
        max_body_bytes: 1048576
        search_candidates: 500
        read_level_comments: false      # 2.8: true lets Read tokens start threads and reply
        hooks:
            authenticator: App\Api\WikiApiAuthenticator
            directory: App\Wiki\Api\WikiApiDirectory
            rate_limiter: App\Api\SharedRateLimiter
            plan_gate: App\Wiki\Api\WikiApiPlanGate
            users: App\Api\ApiUsers
            wiki_management: App\Wiki\Api\WikiApiManagement
            files: App\Files\Api\WikiApiFiles
            idempotency_store: ~
            comment_level: ~            # 2.8: WikiApiCommentLevelPolicyInterface
```

The build refuses `api.enabled` in three cases:
- `security.allow_unauthenticated` is set.
- The access checker is `AllowAllWikiAccessChecker`, however it is wired.
- The page repository does not implement `WikiPageLockInterface`.

## What a host provides

The bundle stores no tokens. Each hook is an interface in `Nowo\WikiBundle\Api\Hook` (2.0: the framework-free ports only; the 1.x `WikiApiAuthenticatorInterface`, `WikiApiDirectoryInterface`, `WikiApiPlanGateInterface` and `WikiApiFilesInterface` were removed).

| `api.hooks.*` | Interface | Without it |
|---|---|---|
| `authenticator` | `WikiApiRequestAuthenticatorInterface`: answers a `WikiApiPrincipal` (the user, the level, *where*, the token id and name), or `Invalid`, `ApiDisabled` or `NoWikiLevel` | The container does not build |
| `directory` | `WikiApiWikiDirectoryInterface`: lists and finds the wikis the token may see (a read never creates one) and provisions a wiki on its first write | The container does not build |
| `rate_limiter` | `WikiApiRateLimiterInterface`: one bucket per token, plus a failed-token limit per IP | Every request gets 429 |
| `plan_gate` | `WikiApiPlanPolicyInterface` | 403 `PLAN_001` |
| `users` | `WikiApiUsersInterface`: the `id` shown for the token's own user | People have no `id` |
| `wiki_management` | `WikiApiWikiManagementInterface`: the owner key of a new wiki, then create; rename, archive and unarchive wikis | 403 `WIKI_001` |
| `files` | `WikiApiFileStoreInterface`: list, upload and download, with every check of the file | No files (403 `FILE_001`, empty lists) |
| `idempotency_store` | `WikiApiIdempotencyStoreInterface` | The bundle's table |
| `comment_level` (2.8) | `WikiApiCommentLevelPolicyInterface`: the level step of starting a thread and replying ([Comment levels](#comment-levels)) | `api.read_level_comments` decides |

Every operation is a public service in `Nowo\WikiBundle\Api\Operation`: `WikiApiWikiOperations`,
`WikiApiPageReadOperations`, `WikiApiRevisionOperations`, `WikiApiSearchOperations`,
`WikiApiCommentReadOperations`, `WikiApiPageWriteOperations`, `WikiApiCommentWriteOperations` and
`WikiApiDelegatedOperations`. `WikiApiGuard` is public too. An in-process caller, such as an MCP server, gets the same
checks without making an HTTP call. It must still run on a request behind the firewall, because the per-viewer render
reads the security token.

## Firewall

The API must sit behind a **stateless, secured firewall** whose security user is the token's user. The access checkers
and the per-viewer render read the security token, and `WikiTokenGuard` trusts that token only on a secured firewall.
If the API is mounted on `security: false`, every request answers 500 `SERVER_001` and one error is logged. When a token
is bad, the firewall should let the request through with no user; the bundle then answers, so every refusal has the
same shape. Do not add an `access_control` rule that redirects on the prefix.

```yaml
security:
    firewalls:
        api:
            pattern: ^/api/(tasks|wiki)/
            stateless: true
            custom_authenticators: [App\Api\TokenAuthenticator]
```

## Access

Every request is decided as level ∩ the person's access ∩ *where*, checked again on each request. The checks run in
this order, and the first one that fails answers:

| Check | Answer |
|---|---|
| Out of reach: missing, outside *where*, a page of another wiki, a page or an ancestor hidden, an archived page the token may not see | 404 `ACCESS_001`, always the same body |
| The plan has no wiki module | 403 `PLAN_001` |
| A write on an archived wiki | 403 `WIKI_002` |
| The level may not | 403 `TOKEN_001` |
| The person may not (the space checker and the role gate) | 403 `ACCESS_002` |

**Levels** form a closed table over `WikiAction` (`WikiApiCapability`). A new action is denied until it is added there.

| `WikiAction` | Read | Edit | Full |
|---|---|---|---|
| View, History, ViewComments | yes | yes | yes |
| Create, Edit, ResolveComment | no | yes | yes |
| Comment | no (yes for new threads and replies with `api.read_level_comments`, 2.8) | yes | yes |
| Archive | no | own pages | any page |
| Delete (2.4: the trash, `trash.enabled`) | no | own pages | any page |
| Restore, ModerateComments, Manage | no | no | yes |
| Import, Export, AskAi, Purge | no | no | no |

**Where only narrows.** `WikiApiWhere::everything($exceptOwnerKeys)` gives the person's whole reach.
`WikiApiWhere::limitedTo($ownerKeys, $wikiSlugs)` limits it to the owners and wikis named. A restricted wiki is reached
only when its slug is named. An empty or unreadable scope must be `limitedTo([], [])`.

**Archived pages** need an Edit token, the role gate's `canArchive()`, and `Archive` granted on the page. A Read token
never sees them.

## Bodies

Dates are Unix milliseconds. Ids are UUID strings. Wikis are named by their slug. Lists hold 100 rows per page, start at
`page=0`, and say `last_page`. Writes list ignored fields in `warnings`, each with the reason `unknown` or
`not_supported`.

`content_view` is `source` only when the token's level is Edit or higher **and** the person may edit the page. In every
other case it is `viewer`. The viewer Markdown is built from the reader's own render (`WikiViewerMarkdownView`). Links to
pages the reader may open come back as `[[wiki:<uuid>]]`. Pages the reader may not open, or that lie outside the token's
*where*, read *Content not visible*. Whatever the render hides is absent, such as reference definitions, link targets,
directive attributes, and raw HTML when it is stripped. A page over the renderer's limits gives a fixed placeholder
instead of its text. Comment bodies follow the same rule.

**Sections (1.40).** The page body (`GET …/pages/{page}` and the write answers) lists `sections: [{id, level, text}]`,
the headings a link can point at (`[[wiki:<uuid>#<id>]]`; the read view's DOM id is `nowo-h-<id>`), in document order,
at most 200, in the same view as the content: every heading of the source's render for `source`, the headings of the
reader's render (with the token's reach) for `viewer`. `text` is the heading's own text, without titles of linked
pages or mentions. An HTML page has none. The viewer Markdown keeps links to a section as `[[wiki:<uuid>#<id>]]` and
writes a heading's id as `## Title {#id}` when it differs from the slug of its text.

Host files (1.25) go through the host's file resolver with the token's reach. This covers Milkdown host references
and, with Milkdown's `host_url_patterns`, plain URLs such as `/files/<uuid>/original`. A file whose wiki lies outside
*where*, or that the person may not read, reads *Content not visible*, without its uuid, alt text or name. See
[CONFIGURATION](CONFIGURATION.md) (`editor.milkdown.host_files`).

Not covered by the reach (audit IJ-L4, IJ-I7):

- **`content_view: source`** (an Edit-or-higher token whose person may edit the page) is the raw Markdown, with every
  file uuid, including files outside *where*. Editors need the source.
- **Search** matches and quotes `content_text`, the plain text of the viewer-neutral render. For a Markdown page this
  keeps the **text of links and the labels of `::file` cards** (often file names) even when the file is outside the
  token's *where*; uuids, alt texts and URLs are attributes and are not in it. An HTML-format revision's `content_text`
  (returned as `content_text`) is the same plain text. The reader view hides these; search and HTML revisions do not yet.
  Fix planned: build excerpts from a render that refuses host files.

People appear as `{"id", "name"}`. The name is whatever the history policy shows (`WikiAuthorLabel`). The id is filled
only for the token's own user.

Write provenance (spec 234, additive fields; see [USAGE](USAGE.md#member-badges-and-write-provenance)):

- Pages (lists, bodies, write answers) add `created_by` (the author of the page's oldest stored revision, a person like
  `updated_by`), `channel` and `token_name` of the last write.
- Revisions add `channel` and `token_name` of that write (`author` is who made it).
- `channel` is `web`, `app`, `api`, `mcp` or `cli` (`WikiWriteProvenance::CHANNELS`), as the host's `WikiWriteProvenanceProviderInterface` recorded it (decided
  by the host from the request path, never from client input; a stored value outside that list reads null). `token_name`
  is the host's actor label: plain text, at most 120 characters, never a secret. Both are null when nothing was
  recorded (no provider, or a write made before the columns existed), and `token_name` is null once its author's
  account is deleted.
- `token_name` is answered only for the token's own writes, or beside an author named by a real name with
  `history.show_actor_labels` on (default `history.show_names`) and a label that passes the safe-name rule. Beside an
  opaque "Editor xxxx" it is null: it would link and name the person (audit PQ-M1).
- Values are plain JSON strings (no HTML; `json_encode` escapes `<` and `>`): escape them when you render HTML.
- A page list reads creators and provenance in two extra queries, whatever the number of rows.

## Endpoints

| Endpoint | Level |
|---|---|
| `GET /wikis`, `GET /wikis/{wiki}` | Read |
| `POST /wikis`, `PATCH /wikis/{wiki}`, `POST /wikis/{wiki}/archive`, `/unarchive` (host hook) | Full |
| `GET /wikis/{wiki}/pages` (`parent`, `archived`, `updated_since`), `GET …/pages/{page}` | Read |
| `POST /wikis/{wiki}/pages`, `PUT …/pages/{page}`, `POST …/move` | Edit |
| `POST …/archive`, `/unarchive` | Edit for your own pages, Full for any page |
| `POST …/trash` (2.4) | Edit for your own pages, Full for any page; `Delete` on the page |
| `GET /wikis/{wiki}/trash`, `POST /wikis/{wiki}/trash/{batch}/restore` (2.4) | Edit (restore: your own pages), Full; `Delete` |
| `GET …/revisions`, `GET …/revisions/{number}` | Read |
| `GET …/revisions/{number}/diff?against=` | Edit (source) |
| `POST …/revisions/{number}/restore` | Full |
| `GET /search?q=&wiki=` | Read |
| `GET …/threads`, `GET …/threads/{thread}` | Read |
| `POST …/threads`, `POST …/threads/{thread}/comments` | Edit (2.8: Read with `api.read_level_comments`, or as `api.hooks.comment_level` decides) |
| `PATCH …/threads/{thread}`, `PATCH …/comments/{comment}` (your own) | Edit |
| `DELETE …/comments/{comment}` | Edit for your own comments, Full with `ModerateComments` for anyone's |
| `DELETE …/threads/{thread}` | Full with `ModerateComments` |
| `GET …/pages/{page}/files`, `GET /wikis/{wiki}/files/{file}` (host hook) | Read |
| `POST /wikis/{wiki}/files` (host hook, multipart field `file`) | Edit |

In the table, `…` stands for `/wikis/{wiki}/pages/{page}`.

**Trash (2.4, host application spec 274 block C).** With `trash.enabled` (else the three routes answer 404):
`POST …/pages/{page}/trash` moves a live page and its sub-pages to the trash as one batch (the UI's *Delete*: role gate
`canArchive()` and `Delete` on the page; an archived wiki answers `WIKI_002`; at Edit every page of the sub-tree must be
the token user's own and readable to them, else 403 `TOKEN_001`); `GET /wikis/{wiki}/trash` lists the
wiki's page batches whose page the person may read, newest first (at most 200); `POST /wikis/{wiki}/trash/{batch}/restore`
brings one back, with the same rights checked again on the batch's page, the plan limits (`nowo_wiki.quota.check`,
action `trash_restore`, with the pages it brings back) and `nowo_wiki.trash.restore_check` (a refusal is 403 `PLAN_002`
with the listener's reason). Each answers a `TrashEntry` (`batch_id`, `kind`, `wiki`, `page`, `title`, `pages`,
`trashed_at`, `purge_on` — Unix milliseconds; never who deleted it). Audited as `page.trash` and `page.trash_restore`
(`targetIds.batch`). **No purge**: permanent deletion is for people, in the host's UI, with `Purge`. A wiki whose space
is in the trash is absent from every API answer (lists leave it out, reads answer 404). A page in the trash is reached
through the trash endpoints only: its reads, `?archived=true` lists and `…/unarchive` answer 404.

**Search** covers the wikis in reach and matches titles and plain text, never the Markdown source. Each hit is checked
against the page, its ancestors and its space. Each request reads at most `api.search_candidates` matching rows, and
`truncated` says when that cap stopped it. `total` counts only the hits the reader may read.

**Comments.** New threads are page-level; an `anchor` field is answered with a `not_supported` warning. Other people's
comments are never edited through the API.

### Comment levels

The level each comment write needs (2.8). The person's rights, reach, the page, an archived wiki (`WIKI_002`),
`ViewComments` and the audit apply at every level; the level only decides whether the token may ask.

| Comment write | Read | Edit | Full |
|---|---|---|---|
| Read threads (`GET …/threads`, `GET …/threads/{thread}`) | yes | yes | yes |
| Start a thread (`POST …/threads`) | with `api.read_level_comments` | yes | yes |
| Reply (`POST …/threads/{thread}/comments`) | with `api.read_level_comments` | yes | yes |
| Resolve or reopen (`PATCH …/threads/{thread}`) | no | yes | yes |
| Edit your own comment (`PATCH …/comments/{comment}`) | no | yes | yes |
| Delete your own comment (`DELETE …/comments/{comment}`) | no | yes | yes |
| Edit someone else's comment | no | no | no |
| Delete someone else's comment | no | no | with `ModerateComments` |
| Delete a thread (`DELETE …/threads/{thread}`) | no | no | with `ModerateComments` |

A refused level answers 403 `TOKEN_001`; a refused person 403 `ACCESS_002`.

`api.read_level_comments` (default `false`, the 1.24 table) lets a Read token start threads and reply where its person
may comment (`Comment` granted by the space checker, and the role gate). Use it when everyone who may read a page may
also ask on it.

To decide per channel or per wiki, implement `WikiApiCommentLevelPolicyInterface` and name it in
`api.hooks.comment_level`. It replaces the option and answers the level step of `POST …/threads` and
`POST …/threads/{thread}/comments` (and of `WikiApiCommentWriteOperations::create()` / `reply()` in process). The
default, `ConfiguredWikiApiCommentLevelPolicy`, follows the option. Every other comment write ignores the hook.

```php
use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;

final class McpReadersComment implements WikiApiCommentLevelPolicyInterface
{
    public function allowsComment(WikiApiPrincipal $principal, WikiApiWiki $wiki): bool
    {
        // Read tokens comment through the in-process MCP channel only; REST keeps Edit.
        return $principal->level !== WikiApiLevel::Read || $principal->channel === 'mcp';
    }
}
```

Keep the hook stateless across requests (worker mode): decide from its arguments and request-scoped services only.

`WikiApiPrincipal::$channel` must be set by your authenticator or your in-process caller, from where the request
came in (the REST firewall, your MCP server). Never take it from request input: no header, query parameter or token
claim the client chooses, or any token could claim the channel your policy trusts. `WikiApiPrincipal::of()` accepts a
lowercase slug only (`^[a-z][a-z0-9_-]{0,31}$`) and throws `InvalidArgumentException` on anything else.

**Creating a wiki.** The hook names the new wiki's owner key. If that owner is outside the token's *where*, the answer is
404 and nothing is created. The token that creates a restricted wiki gets it back in the answer. After that, the usual
reach applies: a restricted wiki must be named in *where*.

**Downloads** always leave as an `attachment`, with `X-Content-Type-Options: nosniff` and
`Content-Security-Policy: default-src 'none'; sandbox`.

## Creating a page

`POST /wikis/{wiki}/pages` takes `title` (required), `content_markdown`, `slug`, `parent` (a page id; Edit on that page
is required as well), since 1.38 `icon` and, since 1.35, `position`:

- `icon` (1.38) is the page icon, `<prefix>:<name>` with a prefix of `space_icon.allowed_prefixes` (default `tabler`),
  e.g. `"tabler:rocket"`, at most 64 characters; `null` or `""` for none. Anything else (another prefix, capitals,
  spaces, an emoji, markup, a non-string) answers 400 `INPUT_002` (`Invalid field: icon`) before anything is written.
  With Symfony UX Icons installed, an icon the set does not have is refused the same way. Every page payload carries
  `icon` (`null` without one).

- `position` is the 1-based place among the parent's children (the top level without `parent`), with the same meaning
  as the "Move" form of the UI: `1` is the first place, a number past the last child is the last place. Only the
  siblings the token's user may read are counted; hidden siblings keep their place. An integer between 1 and 100000.
- With `tree.enabled`, a create with `parent` or `position` is created and placed in one transaction that holds the
  space lock, the lock of the tree moves, so placed creates and moves of one space never share or garble a position.
  The siblings are renumbered only when their neighbours leave no gap (sparse positions, as moves). `tree.max_depth`
  applies: a page deeper than it answers 422 `WIKI_MOVE_002`. A `parent` without `position` puts the page last.
- Without `parent` nor `position` the page is created as before (position 0, sorted with the other pages at 0 by
  title; such creates take no lock and may share position 0).
- Without `tree.enabled` there is no ordering nor depth limit: `position` answers 400 `INPUT_002` (`Invalid field:
  position`) and a `parent` alone creates the page under it at position 0.
- The parent archived or deleted meanwhile answers 404. Nothing is written in either case.
- In the answer of a create or a move that placed the page, `position` is its 1-based place among the siblings the
  token's user may read, not the stored sort key (which counts hidden siblings); reads answer the sort key.
- `POST …/move` keeps its 0-based `index`.

## Saving a page

`PUT …/pages/{page}` requires `base_revision`, the revision your text started from. The page row is locked in a
transaction and the revision is compared under that lock:

- The page has moved on: 409 `WIKI_REVISION_CONFLICT`, with `current_revision`, `updated_by` and `updated_at`. Nothing
  is written. Read the page again and decide.
- The same title and body: 200 with the current revision. Nothing is added.
- `icon` (1.38): absent keeps the icon, `null` or `""` clears it, a new value replaces it (checked as on create). It is
  written after the revision in its own transaction under the page lock (not a revision: `updated_at` and `revision`
  follow the text only). A changed icon is audited (`icon` in the changed fields), also when the text is the same.
  When that last step fails (a lock wait on the page row, the page archived meanwhile), the revision stands and the
  answer is the usual 200 (201 on a create) with `{"field": "icon", "reason": "not_applied"}` in `warnings`; the audit
  row and the page's events are not lost. Icon changes made outside the API (page form, import) are not audited.
- An empty body over a page that has content needs `"allow_empty": true`, otherwise 422 `WIKI_EMPTY_BODY`.
- With co-editing on, if the live session holds updates no revision has, the answer is 409 `WIKI_LIVE_SESSION`.
- A lock that cannot be taken (a deadlock or a lock wait timeout) answers 409 `CONFLICT_001` with
  `X-Conflict-Code: CONFLICT_001` and `Retry-After` (since 1.48; `WIKI_SAVE_COLLISION` before). Nothing is written.
  Another save that got there first in a way that is not a lock conflict still answers 409 `WIKI_SAVE_COLLISION` with
  `Retry-After: 1`.

**Heading ids (1.40).** A heading whose id differs from the slug of its text carries it in the Markdown as a `{#id}`
suffix (`## Install guide {#setup}`, written by the editor after a rename or for a repeated heading). Keep these suffixes
when you rewrite a page with `PUT`: the server does not carry ids over from `base_revision` (owner decision O8), so a
dropped suffix gives that heading the id of its text again, and links to the old id then land at the top of the page.

`POST …/revisions/{number}/restore` takes `base_revision` too and always appends a new revision.

## Idempotency

Send `Idempotency-Key` on any write. If you retry with the same key within 24 hours, you get the first successful answer
again, marked `Idempotency-Replayed: true`, and the write does not run twice. Keys are scoped to the token.

| Case | Answer |
|---|---|
| The same key with another request | 409 `IDEMP_002` |
| The same key while the first request is still running | 409 `IDEMP_001`, `Retry-After: 1` |
| A key that is empty or longer than 255 characters | 400 `IDEMP_003` |
| The store fails | 503 `IDEMP_004` |

Refusals and errors are not kept, so a retry is decided afresh. A replay checks the token's reach again. One exception:
a `CONFLICT_002` answer (part of the write was saved) keeps the key, so a retry replays that 409, with its
`X-Conflict-Code`, instead of writing twice.

## Errors

Every error body is `{"err": "...", "ECODE": "..."}`. When the host registers a correlation provider
(`Nowo\CorrelationContract\CorrelationIdProviderInterface`) that has an id for the request, the body also carries
`"request_id"`: quote it in a support request. Without an id the field is absent (never `null`); an `X-Request-Id`
header you send is not echoed.

| ECODE | HTTP | When |
|---|---|---|
| `OAUTH_017` / `OAUTH_019` | 401 | No credential / the token is not valid (also when the role gate refuses the person) |
| `API_001` | 404 | The host switched the API off |
| `ACCESS_001` | 404 | Out of reach, or an unknown path under the prefix |
| `ACCESS_002` | 403 | The person may not |
| `TOKEN_001` | 403 | The level may not, or the token has no wiki level |
| `PLAN_001` / `PLAN_002` | 403 | No wiki module / a plan limit (`err` holds the host's reason) |
| `WIKI_001` / `WIKI_002` | 403 | Wikis are not managed through the API / the wiki is archived |
| `WIKI_003` | 409 | Slug or name taken |
| `WIKI_REVISION_CONFLICT`, `WIKI_SAVE_COLLISION`, `WIKI_LIVE_SESSION`, `WIKI_PAGE_ARCHIVED` | 409 | [Saving a page](#saving-a-page) |
| `WIKI_MOVE_001` / `WIKI_MOVE_002` | 409 / 422 | Stale move or cycle / too deep |
| `WIKI_EMPTY_BODY` | 422 | See [Saving a page](#saving-a-page) |
| `WIKI_TOO_LARGE` | 413 | Over the Markdown limits |
| `COMMENT_001` / `COMMENT_002` | 422 / 409 | A comment cap / the thread changed |
| `FILE_001` | 403 | No files hook; the hook may answer its own `FILE_*` codes |
| `INPUT_001` / `INPUT_002` | 400 | Malformed JSON / an invalid field (`err` names it) |
| `INPUT_003` | 413 | Body over `api.max_body_bytes`, or a comment over 10,000 characters |
| `INPUT_004` | 422 | `base_revision` is missing or not an integer |
| `INPUT_005` | 415 | A write body that is not `application/json` |
| `RATE_001` / `RATE_002` / `RATE_003` | 429 | Token limit / failed tokens per IP / the comment limit shared with the UI |
| `IDEMP_001` – `IDEMP_004` | 409 / 409 / 400 / 503 | See [Idempotency](#idempotency) |
| `AUDIT_001` | 503 | No `API_WRITE` listener |
| `CONFLICT_001` / `CONFLICT_002` | 409 (503 when the host sets the policy so) | A lock conflict (deadlock, lock wait timeout, serialization failure). `CONFLICT_001`: nothing was written, retry after `Retry-After`. `CONFLICT_002`: part of the request may be saved, read again before repeating; no `Retry-After`. The same value is in the `X-Conflict-Code` header. `SERVER_002` before 1.48. See [Concurrency](CONCURRENCY.md#conflict-answers) |
| `SERVER_001` | 500 | Anything else. Only the exception class is logged |

## Events

- `WikiEvents::API_WRITE` (`WikiApiWriteEvent`) fires once per write, after the commit. It carries the principal, the
  operation (such as `page.update`), the ids involved and the names of the changed fields, never page text.
- The usual page and comment events fire as they do in the UI, with the token's user as the actor. Inside an API write
  they fire after the commit. A listener that fails at that point is logged by class; it does not refuse a write that
  has already been stored.

## Known limits

- Inline comment anchors, reactions, import (a host job uses the in-process import port instead, see
  [USAGE › Import port](USAGE.md#import-port-215)), export, AI, deleting pages or wikis, and access settings are not available
  through the API.
- The SECURITY section [REST API](SECURITY.md#rest-api-124-spec-218) covers how long idempotent answers are kept, what
  replays check, and what `truncated` reveals in search.
