# Feature Specification: published spaces — a public knowledge base (WikiBundle 2.3)

**Feature Branch**: `feat/2.3.0-published-spaces`
**Created**: 2026-11-29
**Status**: Implemented for 2.3.0
**Input**: A host publishes one or more spaces of an owner (a tenant, a team) as a public knowledge base. Only pages
marked published are public, read-only, without comments, revisions or author names, with a search over public pages
only; a suggester of the host searches the same pages to insert a public link in a reply.

**Related docs**: [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#published-spaces-23),
[`docs/USAGE.md`](../../docs/USAGE.md#published-spaces-public-knowledge-base-23),
[`docs/SECURITY.md`](../../docs/SECURITY.md#published-spaces-23), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-230).

---

## Summary

`nowo_wiki.published_spaces.enabled: true` (default `false`) adds two publication marks: a space can be **published**
(the knowledge-base switch) and each page can be **marked published**. A page is **public** when all of these hold:

1. the page is marked published (`wiki_pages.published_at` set);
2. its space is published (`wiki_spaces.published_at` set), not archived and not being purged;
3. the page is not archived (a trashed page is archived);
4. the page has a current revision (a page never saved is a draft).

Nothing else is ever readable anonymously. Another owner's space is never listed; any hidden page or space answers
**404, never 403**.

## Public API

| Piece | Kind | Purpose |
|-------|------|---------|
| `published_spaces.enabled` / `owner_scope_type` / `scope_resolver` / `max_age` / `search_limit` / `search_min_length` / `search_rate_limiter` / `space_segment_resolver` / `layout` | config | opt-in switch and public route settings |
| `Published\WikiPublishedReaderInterface` | port (public alias) | `spaces(scope)`, `space(scope, spaceSlug)`, `page(scope, spaceSlug, pageSlug)` |
| `Published\WikiPublishedArticleSearchInterface` | port (public alias) | `search(scope, query, limit, ?spaceSlug): list<WikiPublishedArticle>` for a host suggester |
| `Published\WikiPublicationOperationsInterface` | port (public alias) | `publishSpace`, `unpublishSpace`, `publishPage`, `unpublishPage`, `pagePublication` |
| `Published\WikiPublishedSpaceSegmentResolverInterface` | host port | space slug ⇄ public `{spaceSlug}` segment (default: the slug) |
| `Published\WikiPublishedScopeResolverInterface` | host port | `{scope}` URL segment ⇄ owner (default: the owner id of `owner_scope_type`) |
| `Published\WikiPublishedScope`, `WikiPublishedSpace`, `WikiPublishedSpaceIndex`, `WikiPublishedPageSummary`, `WikiPublishedPageView`, `WikiPublishedArticle`, `WikiPagePublication` | value objects | framework-free, no author / editor / revision data |
| `Published\WikiPublishVersionConflictException` | exception | page publication optimistic lock (409, no `Retry-After`) |
| `Published\WikiPagePublicationEvent`, `WikiEvents::SPACE_PUBLISHED`, `SPACE_UNPUBLISHED`, `PAGE_PUBLISHED`, `PAGE_UNPUBLISHED` | events | audit trail, after commit |
| `WikiSpaceLifecycleAction::Publish`, `Unpublish`, `PublishPage`, `UnpublishPage` | enum cases | actions of `nowo_wiki.space.access_check` |
| `nowo_wiki_published` route resource | routes | `nowo_wiki_published_spaces` `GET /{scope}` (search with `?q=`), `nowo_wiki_published_space` `GET /{scope}/{spaceSlug}`, `nowo_wiki_published_page` `GET /{scope}/{spaceSlug}/{pageSlug}` |
| `wiki_spaces.published_at`, `wiki_pages.published_at`, `wiki_pages.publish_version` | columns | mapped only with the option on |

## Requirements

- **FR-PUB-001**: the option is off by default; off, no service, route or column exists (byte-identical schema and routes).
- **FR-PUB-002**: public = the four conditions of the summary; every public read applies them in SQL, in the scope's
  owner only (`owner_scope_type` and `owner_scope_id` compared byte for byte).
- **FR-PUB-003**: hidden is 404 (unknown scope, another owner, unpublished space, unpublished / draft / archived /
  trashed page), never 403; the answers of a hidden page and of an unknown slug are the same.
- **FR-PUB-004**: read-only: no comments, history, revisions, author or editor names or ids, no member badges, no
  avatars; mentions are not resolved to a person.
- **FR-PUB-005**: page links (`[[wiki:<uuid>]]` and plain links to the private page route of the owner's spaces) to a
  page that is public point at its public URL; to any other page they read as plain text (no URL, slug, id or title of
  the target: a `[[wiki:…]]` link reads *Content not visible*, a plain link keeps only its own label).
- **FR-PUB-006**: attachments are denied by default: images of the bundle's attachments are removed, links to them
  lose their URL; host file references are not resolved.
- **FR-PUB-007**: search over public pages only (title first, then the plain text of the current revision); results
  carry title, excerpt, slugs / route parameters / public URL and update time, never author data.
- **FR-PUB-008**: publish / unpublish space and page: `Manage` on the space (else "not found" when the person cannot see
  the space, "access denied" otherwise), overridable by `nowo_wiki.space.access_check`; one unit of work per call with
  the row locked; optimistic versions (space `lock_version`, page `publish_version`); idempotent repeats write nothing;
  lock conflicts are the runner's `CONFLICT_001` / `CONFLICT_002` (409 + `Retry-After`); the host entity manager is
  never cleared, reset or closed. Publishing an archived or purging space is refused.
- **FR-PUB-009**: audit: an info log line (ids only) and an event after each committed change.
- **FR-PUB-010**: public responses: `Cache-Control: public, max-age=<max_age>` with a strong `ETag` (304 on match),
  no session, no cookie; 404 answers are not cacheable as public.
- **FR-PUB-011**: stateless services (FrankenPHP worker mode with kernel reset off); breadcrumb ancestors read fresh.
- **FR-PUB-012** (audits ZEM-M1, ZEM-v-M1): deny by default — every occurrence of a private wiki or API mount (from the
  routes, once per kernel) in the decoded public body, attributes, link targets and search text is replaced by the
  public URL of a public page or space, else hidden; the request `Host` never decides what is private.
- **FR-PUB-013** (audit ZEM-L1): search reads about `search_limit` rows per pass, needs `search_min_length` characters,
  optional `search_rate_limiter`.
- **FR-PUB-015** (host request): `space_segment_resolver` maps the internal space slug to the public `{spaceSlug}`
  segment everywhere; a mapped internal slug answers 404; `search_rate_limiter` answers 429 + `Retry-After`, no-store,
  before any read.
- **FR-PUB-014** (audit ZEM-L3): archive and trash clear the published mark; publishing does not freeze a revision;
  renames break old public links (documented).

## Out of scope (2.3.0)

- The publish switch UI in the wiki's own pages (the host calls the operations port); a REST API endpoint.
- Public attachments (a public attachment route for files of public pages).
- Content security policy and breadcrumbs of the host's layout (the host's layout).
