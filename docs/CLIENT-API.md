# Client API (2.10.0)

A stateless JSON API for a first-party desktop app: list and read wikis and pages in the viewer view, search, download
the files a page shows, and read and write page-level comments. It runs over the [REST API](API.md)'s guard, operations
and hooks, under its own prefix and firewall, with tokens of a host-issued client family. Machine-readable contract:
[openapi-client.yaml](openapi-client.yaml).

## Table of contents

- [Enable it](#enable-it)
- [Host ports](#host-ports)
- [Authentication, scopes and contexts](#authentication-scopes-and-contexts)
- [Routes](#routes)
- [Comments](#comments)
- [Files](#files)
- [Web URLs](#web-urls)
- [Logout](#logout)
- [Errors](#errors)
- [Rate limits, idempotency and conflicts](#rate-limits-idempotency-and-conflicts)
- [Worker mode](#worker-mode)
- [Security decisions](#security-decisions)
- [Not in v1](#not-in-v1)

## Enable it

The client API needs the REST API (`api.enabled`, its hooks) and is off until `client_api.principal_resolver` is set.
Without it nothing is registered: no route, service, listener or parameter.

```yaml
nowo_wiki:
    api:
        enabled: true
        hooks: { authenticator: App\Wiki\ApiTokens, directory: App\Wiki\Directory, rate_limiter: App\Wiki\RateLimiter }
    client_api:
        principal_resolver: App\Wiki\DesktopTokens        # required: WikiClientPrincipalResolverInterface
        context_policy: App\Wiki\DesktopContexts          # required: WikiClientContextPolicyInterface
        token_revoker: App\Wiki\DesktopTokens             # optional: POST logout revokes the token
        web_url_resolver: App\Wiki\DesktopWebUrls         # optional: absolute web_url fields (null without it)
        prefix: /api/wiki-client/v1                       # default; must not overlap api.prefix
        base_url: ~                                       # optional: https://wiki.example (file links)
        context_header: X-Beacon-Context                  # default
```

```yaml
# security.yaml: the client API's own stateless firewall, BEFORE the REST API's (its pattern matches it too)
security:
    firewalls:
        wiki_client:
            pattern: ^/api/wiki-client/v1/
            stateless: true
            provider: app_users
            custom_authenticators: [nowo_wiki.client_api.authenticator]
            entry_point: nowo_wiki.client_api.authenticator
        wiki_api:
            pattern: ^/api/
            # …
```

The build fails when `client_api.principal_resolver` is set without `api.enabled`, without `context_policy`, or with a
prefix that overlaps `api.prefix`. Without the firewall in front of the routes every call answers `500 server_error`
(fail closed). See [CONFIGURATION › Client API](CONFIGURATION.md#client-api-210).

## Host ports

| Port | Required | Contract |
|---|---|---|
| `ClientApi\Contract\WikiClientPrincipalResolverInterface::resolve($bearer, $request)` | yes | The person, scopes, token id and name and optional bound context of a token of the host's `wiki` client family. Called once per request, never cached (worker mode). Compare in constant time. `null` for an unknown, expired or revoked token, another family's token, a disabled account. Throw `WikiClientModuleForbiddenException` (with the principal) for a valid token whose person lost the wiki module: `403 module_forbidden`. May throw `WikiClientApiException` 429 with `Retry-After` for a limiter of its own: `429 rate_limited`. |
| `ClientApi\Contract\WikiClientContextPolicyInterface` | yes | `contextsFor()` (the `me` list), `allows()` (membership, asked on every request) and `whereFor()`: the REST API's `WikiApiWhere` of a context (its owners and wikis). Never `WikiApiWhere::everything()`: the call fails closed with `500`. |
| `ClientApi\Contract\WikiClientTokenRevokerInterface::revoke($bearer, $principal, $request)` | no | Revokes the presented token only; idempotent; committed before it returns; a failure is thrown (the client retries). Without it logout answers `204` but the token stays valid until it expires. |
| `ClientApi\Contract\WikiClientWebUrlResolverInterface::urlFor($target)` | no | The absolute web URL of a wiki, page, thread or comment. Default: none (`web_url: null`). |

The REST API's hooks keep their roles: the rate limiter (`consume()` per token, `failedTokenState()` /
`registerFailedToken()` per IP), the plan gate, the users hook (`author.id`, `user.id`), the files hook (downloads) and
the idempotency store.

## Authentication, scopes and contexts

- **Token.** `Authorization: Bearer <token>` only (never a query string or cookie), at most 4096 bytes. The REST API's
  tokens are not client tokens and the reverse.
- **Scopes.** `wiki:read` on every route; comment writes need `wiki:comment` too (`403 insufficient_scope` with
  `WWW-Authenticate: Bearer error="insufficient_scope", scope="wiki:read wiki:comment"`). `POST logout` needs none.
- **Context.** The `X-Beacon-Context` header (`client_api.context_header`, at most 128 characters, `[A-Za-z0-9:._-]`),
  or the context the token is bound to (a header naming another one is `403 context_forbidden`). Missing: `400
  context_required`; malformed: `400 invalid_context`; not one of the person's: `403 context_forbidden`. The context's
  *where* limits every route, so another context's wikis, pages, threads, search hits and files answer `404`.
- **Level.** Every call runs as a REST API principal at level `read`, on channel `app`: the person's access (the space
  checker and role gate) ∩ the context's *where* ∩ the read level. A token never widens what its person can see.
- **Order.** IP failed-token budget (429) → token (401) → token budget (429) → account (`401`, `account_inactive`
  event) → module (`403 module_forbidden`) → scopes (403) → context (400 / 403).

## Routes

Relative to the prefix. All answers are JSON with `Cache-Control: no-store, private` and `nosniff`, never a cookie.

| Route | Scope | Answer |
|---|---|---|
| `GET me` | read | `{api_version: 1, user: {id}, scopes, context, contexts: [{key, label}], features: {comments, comment_writes, server_logout}}` |
| `POST logout` | none | `204` ([Logout](#logout)) |
| `GET wikis?page=` | read | `{wikis, last_page}`, each with `web_url` |
| `GET wikis/{wiki}` | read | one wiki with `web_url` |
| `GET wikis/{wiki}/pages?parent=&updated_since=&page=` | read | `{pages, last_page}`: live pages only, each with `web_url` |
| `GET wikis/{wiki}/pages/{page}` | read | the page in the viewer view (`content_view: viewer`, never the source), its host files pointing to the download, `web_url` |
| `GET wikis/{wiki}/pages/{page}/threads` | read | `{threads, truncated}`: page-level threads only |
| `GET wikis/{wiki}/pages/{page}/threads/{thread}` | read | one page-level thread |
| `POST wikis/{wiki}/pages/{page}/threads` | read + comment | `201` the new thread; `{body}` |
| `POST wikis/{wiki}/pages/{page}/threads/{thread}/comments` | read + comment | `201` the thread; `{body}` |
| `PATCH wikis/{wiki}/pages/{page}/comments/{comment}` | read + comment | the thread; `{body}`; one's own comment only |
| `DELETE wikis/{wiki}/pages/{page}/comments/{comment}` | read + comment | `204`; one's own comment only |
| `GET search?q=&wiki=&page=` | read | `{hits: [{page, excerpt, web_url}], total, truncated, last_page}` |
| `GET wikis/{wiki}/files/{file}` | read | the file's bytes ([Files](#files)) |

Page, thread, comment and file ids are UUIDs; anything else is `404`. Route names: `nowo_wiki_client_v1_<name>`.

## Comments

- **Page-level only.** Inline (anchored) threads stay in the web editor: they are not listed, and reading, replying to,
  editing or deleting one answers `404`. A thread created with a non-null `anchor` or `quote` is `403
  anchor_not_supported` (with `field`); `anchor: null` is a page-level thread.
- **Level.** The writes run with the call's read principal. Their level step is the comment level policy: the bundle
  decorates the host's `WikiApiCommentLevelPolicyInterface` with `WikiClientCommentLevelPolicy`, which lets **only the
  current client call's own principal** (the object built for this request, compared by identity; naming the channel
  `app` elsewhere gains nothing) comment, edit and delete its own comments, and only with `wiki:comment`. Every other
  token keeps the host's policy: `api.read_level_comments` stays as configured. The person's `Comment` right, reach,
  `ViewComments` and the archived wiki (`403 forbidden`) still apply, and the write is audited
  (`WikiApiWriteEvent`, channel `app`, the client token's id).
- **Never moderation.** Someone else's comment is never edited or deleted from the client (`403 forbidden`, also for a
  moderator); resolving has no route; page writes, archive, trash and the page source are never reached.
- **Fields.** Each comment carries `author: {id, name}`, `can_edit`, `can_delete` and `web_url`. `can_edit` /
  `can_delete` are true only for one's own comment, with `wiki:comment`, on a writable wiki where the person may comment.
  `author.id` is the users hook's public id, given only for one's own comment or beside a real name (`history.show_names`);
  beside an opaque *Editor xxxx* label it is `null`, so the id never links an anonymised author.
- **Answers.** A write answers the thread as `GET …/threads/{thread}` does (the viewer view of every body).

## Files

- The page body and comment bodies are the viewer view: host files (`host_schemes` references and
  `host_url_patterns` URLs) the host's contextual resolver lets the viewer see point to
  `<base>/<prefix>/wikis/{wiki}/files/{uuid}` (absolute), where `{wiki}` is the wiki of the page that showed the file;
  files it refuses read *Content not visible*, with no URL, alt text or file name.
- `<base>` is `client_api.base_url` when set (`https`; plain `http` only for `localhost` or `127.0.0.1`), else the request's scheme, host and base path
  (`Request::getUriForPath()`). Behind a proxy configure `framework.trusted_proxies` / `trusted_headers` (so the scheme
  is `https`) and `framework.trusted_hosts` (so a forged `Host` cannot pick the links' host), or set `base_url`.
- The download runs the REST API's files hook with the read principal: the wiki in the context, the person's `View`
  on it, then the host's check that the file is that wiki's (`null` answers `404`). The answer is the bytes, `200`,
  `Content-Disposition: attachment`, a sandboxing `Content-Security-Policy`, never a redirect: the bundle streams what
  `WikiApiFileStoreInterface::download()` returns, and a files hook that answers anything but `2xx` fails closed (`500`,
  no `Location` passed on).
- Bundle-local attachments (`attachments.enabled`) keep their web URLs in v1.
- **Where a client sends its token (audit ZKR-L-1).** A client sends its Bearer token only to the exact origin
  (scheme, host and port) and prefix of the client API it was configured with, never to a URL because its path looks
  like `…/wikis/{wiki}/files/{uuid}`: page and comment authors can write absolute URLs of that shape on any host
  (`https://elsewhere.example/api/wiki-client/v1/wikis/x/files/<uuid>`). Any other URL is fetched without
  `Authorization`, or opened in the browser.
- **Rendering (audit ZKR-I-7).** Clients render page and comment bodies as Markdown with raw HTML disabled.

## Web URLs

`web_url` is on wikis, pages, search hits, threads and comments, **always present**: the resolver's absolute
`http(s)` URL with a host (at most 2048 bytes, no whitespace or control characters), else `null` (no resolver, a
resolver answering `null`, an invalid URL, or a resolver that throws: logged by class). The target
(`WikiClientWebUrlTarget`) carries the kind, the reader, the context key, the wiki slug, the space id, the page id and
slug, and the thread and comment ids. Search hits pass `spaceId: null`: a resolver must work from the wiki slug, page id
and slug alone.

## Logout

`POST logout` signs the client out: the revoker revokes the presented token (only it), the idempotency store forgets
that token's kept answers, and `WikiEvents::CLIENT_API_LOGGED_OUT` (`WikiClientLoggedOutEvent`: token id, user id,
`revoked`, network) is dispatched.

- Always `204` with no body when a Bearer token is sent — also for a token already revoked, expired or unknown (no
  oracle; such a call is counted against the IP's failed-token budget and reported as `logout_unknown_token`), so a
  client may retry freely. No Bearer token: `401 invalid_token`.
- No scope, account, module or context check: a token may always be given up, also after its person lost the wiki.
- Budgets: the IP's failed-token budget (`429` before the resolver), then the token's own logout budget (`consume()`
  under token id `logout:<tokenId>`, apart from its other calls).
- A failing revoker is `500 server_error` (`409 unavailable` on a lock conflict): the token is still valid; retry.
- Without `client_api.token_revoker` nothing is revoked: `204`, `revoked: false`, `me.features.server_logout: false`.
  Wire a revoker to really sign out.

## Errors

`{ok: false, error, request_id}` plus the fields below; `request_id` is the correlation id when one exists.

| Status | `error` |
|---|---|
| 400 | `invalid_json`, `invalid_field` (`field`), `context_required`, `invalid_context` |
| 401 | `invalid_token` (`WWW-Authenticate: Bearer error="invalid_token"`) |
| 403 | `insufficient_scope`, `module_forbidden` (`message`, `module: wiki`; also for a plan without the wiki), `context_forbidden`, `forbidden`, `plan_limit` (`reason: limit`), `anchor_not_supported` (`field`) |
| 404 | `not_found`: unknown, out of reach, another context's, a wrong method, a malformed id — one answer |
| 409 | `unavailable` (`code: CONFLICT_001`, `Retry-After`), `partial` (`code: CONFLICT_002`), `conflict`, `idempotency_in_flight`, `idempotency_mismatch` |
| 413 / 415 / 422 | `too_large`, `unsupported_media_type`, `comment_limit` |
| 429 | `rate_limited` (`Retry-After`) |
| 500 / 503 | `server_error`; `idempotency_unavailable`, `audit_unavailable` |

Refusals from authentication on dispatch `WikiEvents::CLIENT_API_DENIED` (`WikiClientApiDeniedEvent`: reason, token id
and user id when known, the client's `/24` or `/64` network). Ids and codes only.

## Rate limits, idempotency and conflicts

- **Rate limits.** The REST API's limiter: every call spends the token's budget (`consume()` with the client token's
  id) before any refusal, so a client looping on a 401 or 403 is bounded; answers carry `X-RateLimit-*`. A failed token
  (unknown, or a malformed `Authorization` header) is counted per IP, and an IP over its budget is `429` before the
  resolver is asked.
- **Idempotency.** `Idempotency-Key` (optional, ≤ 255 bytes) on every write, scoped to the client token, with the REST
  API's store and rules: a retry with the same key and body replays the first answer (`Idempotency-Replayed: true`).
- **Token ids (audit ZKR-I-4).** The REST API and the client API share the idempotency scope and the rate-limit key,
  both derived from the token id (`WikiApiIdempotencyListener::scopeOfToken()`, `consume()`): the host keeps token ids
  unique across both token families (for example by a family prefix), or two tokens share budgets and kept answers.
- **Conflicts.** A database lock conflict is `409`: `unavailable` (`CONFLICT_001`, nothing stored, `Retry-After`) or
  `partial` (`CONFLICT_002`, part stored, no `Retry-After`; the idempotency claim is kept, so a retry with the same key
  replays it). The host EntityManager is never cleared, reset or closed.

## Worker mode

Every service is stateless: the principal, the call, the rate-limit state and the file links live in the request
attributes and the render frame only; nothing is memoised on a service, and the resolver is asked on every request. No
kernel reset is needed (FrankenPHP worker mode).

## Security decisions

- Deny by default: off until configured; the client API's prefix and firewall are its own; a missing firewall, a context
  of everything, a resolver refusal other than 429 and a non-2xx download fail closed (`500`).
- One answer (`404`) for everything out of reach, so ids cannot be probed across wikis or contexts.
- Comments at level `read` through a policy only the current call's principal passes; no Edit principal exists.
- `author.id` only beside a real name or for oneself; comment and page bodies are always the viewer view.
- No token, header, body or user text is logged (exception classes only).

## Not in v1

Resolving threads, inline comments, page writes, attachments uploads, cursors (lists page by number) and push events.
