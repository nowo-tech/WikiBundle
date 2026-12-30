# WikiBundle 2.7 — creator-only spaces and access events: contract for hosts

Status: **v1.0, 2026-12-14** — built for the host application's request WK-CREATOR-ONLY (restricted wikis only their creator can
open). Owner: WikiBundle agent. Spec: [`specs/007-creator-only`](../specs/007-creator-only/spec.md).

## Table of contents

- [0. Principles](#0-principles)
- [1. The rule](#1-the-rule)
- [2. Where the bundle enforces it](#2-where-the-bundle-enforces-it)
- [3. Host ports](#3-host-ports)
- [4. Access events](#4-access-events)
- [5. Operator recovery](#5-operator-recovery)
- [6. What the host must do](#6-what-the-host-must-do)
- [7. Storage](#7-storage)
- [8. Owner decisions (2026-12-14)](#8-owner-decisions-2026-12-14)
- [9. Audit ZJO residuals](#9-audit-zjo-residuals)

## 0. Principles

- **Opt-in.** `nowo_wiki.creator_only.enabled: false` by default: no column is mapped, no creator is recorded, no
  command is registered. The access events (section 4) are dispatched with or without the option.
- **Deny by default.** On a creator-only space every action of everyone but its creator is refused, **before** the
  host's checker and the `nowo_wiki.space.access_check` listeners are asked; the host can narrow what the creator may
  do, never widen what anyone else may do.
- **Not there, rather than forbidden.** Someone else meets a space that does not exist (404, empty list, no hit), so
  neither its name, nor its existence, nor a count gives it away.
- **No automatic hand-over.** When the creator leaves, the space stays closed until an operator names a new creator
  through the audited console command (section 5).
- **Restricted spaces are the host's concept.** The bundle does not know which spaces the host calls restricted nor
  their grants; it reports every access-affecting change of every space and the host keeps the ones it needs.

## 1. The rule

A space is creator-only when `WikiSpace::isCreatorOnly()` is true. Its creator is `WikiSpace::getCreatorId()`, the
id of the `nowo_wiki.user_class` user who created it, compared **byte for byte** (a look-alike id, another case, a
trailing space, a person without an id: not the creator). A viewer's id is taken through `WikiCreatorOnlyViewer`
(audit ZJO-1): only a viewer whose class `user_class` or `accepted_user_classes` accepts (`WikiUserClassPolicy`) has
one, so another user class with the same `getId()` (an Admin #7 next to User #7) is never the creator, on any surface.

`WikiSpace::isHiddenFrom(?string $viewerId)`, `WikiSpaceSnapshot::isVisibleToViewerId(?string $viewerId)` (both take
the id `WikiCreatorOnlyViewer::idOf()` gives, never a bare `getId()`) and the ports below all answer the same rule: visible when the space is not creator-only, or when the viewer is its creator.

- The mode can only be turned on for a space with a known creator. Spaces created before 2.7 (or without
  `WikiNewSpace::$creatorId`) have none: an operator names one first (section 5).
- Only the creator turns the mode on or off (`WikiSpaceAccessModeInterface`), and only with `View` and `Manage` from
  the host; a `nowo_wiki.space.access_check` listener may still refuse it.
- A creator-only space cannot be published (`WikiSpaceStateException::CREATOR_ONLY`); turning the mode on takes the
  publication back and says so: `nowo_wiki.space.unpublished` and the `unpublished` access change (audit ZJO-2).
- A trusted call without a person (`actor: null`) may **only delete** a creator-only space (the host's erasure, the
  trash retention); every other lifecycle change without a person answers *not found*.

## 2. Where the bundle enforces it

Two decorators wrap the host's ports when the option is on:

- `WikiCreatorOnlySpaceAccessChecker` decorates `WikiSpaceAccessCheckerInterface` (outermost, before the archived
  rule): every action of everyone but the creator is `false`.
- `WikiCreatorOnlySpaceReach` decorates the reach (`WikiSpaceAccessResolverInterface`): the space is never listed for
  anyone else and `canAccessSpace()` is `false`.

Through them, every surface of the bundle leaves the space out for everyone but its creator:

| Surface | Answer for someone else |
| ------- | ----------------------- |
| Web UI: space list, space page, page view / edit / new / move / history / diff, tree, comments, co-editing | not listed; 404 |
| Web UI: search (all spaces, one space) | no hit; the space is not offered as a filter |
| Web UI: link picker (`link_candidates`, `link_sections`) | not offered, not even across wikis; the empty answer / 404 |
| Web UI: favourites, recents, backlinks (viewer scope) | left out |
| Web UI: trash page of the space, export, import | 404 |
| REST API / MCP: wiki list, wiki, pages, tree, search, trash, writes (`WikiApiGuard`) | not listed; `ACCESS_001` 404 |
| AI tools, SearchKit provider, `WikiPageAccess` | left out |
| Space lifecycle: rename, icon, archive, unarchive, trash, restore, purge | `WikiSpaceNotFoundException` |
| Publication: publish / unpublish a space or a page | refused (`CREATOR_ONLY`), or not found for someone else |
| Console `wiki:export` / `wiki:import` | refused as *not found* (a console has no person) |
| `WikiTrashService::entriesOf($spaceIds, viewer: …)` | its batches left out (also with a null viewer) |
| `WikiSpaceQuery` with `WikiSpaceCriteria::$visibleTo` | left out of the rows and of the count |

## 3. Host ports

| Service | Use |
| ------- | --- |
| `WikiSpaceCreatorOnlyPolicyInterface` | `isVisibleTo(?WikiUserRef, string $spaceId)`, `visibleSpaceIds(?WikiUserRef, list<string>)`: the rule by id (an unknown id is not visible); `isSnapshotVisibleTo(?WikiUserRef, WikiSpaceSnapshot)` without a query. The viewer's class is checked |
| `WikiCreatorOnlyVoter` (`security.voter`) | `isGranted('NOWO_WIKI_SPACE_VISIBLE', $spaceIdOrSnapshot)`; abstains on any other attribute or subject |
| `WikiSpaceAccessModeInterface` | `isEnabled()`, `canChange($spaceId, $actor)`, `enableCreatorOnly()`, `disableCreatorOnly()` (optional `$expectedVersion`) |
| `WikiSpaceAccessEventsInterface` | `recordGrantChange($change, $spaceId, $actor, $before, $after)`: the host reports its own grant changes (at most 32 values per side, names of 1 to 64 bytes, strings of at most 1024 bytes; audit ZJO-4) |
| `WikiSpaceImportEventsInterface` (2.17.0) | `recordImportReport($space, $actor, $format, $report)`: a host application that runs `WikiDocumentImporter` itself reports the import, once and after it returned (not for a dry run); the wiki and `wiki:import` report through it too |
| `WikiSpaceOperationsInterface::createSpaceFrom()` | `WikiNewSpace::$creatorId` (the creator: a `user_class` id), `$creatorOnly` (create closed) |
| `WikiSpaceSnapshot` | `creatorId`, `creatorOnly`, `isVisibleToViewerId()` (with `WikiCreatorOnlyViewer::idOf()` only) |

**API-created wikis.** The REST API creates a wiki through the host's `wiki_management` hook
(`WikiApiWikiManagementInterface::create($principal, $wiki)`): the host passes the token person's id,
`$principal->userRef()->id`, as `WikiNewSpace::$creatorId` when it creates the space — when that person is a
`user_class` user (otherwise `WikiCreatorOnlyViewer::idOf($principal->userRef())` is null: record no creator).

The bundle answers no host surface: the host's own lists, counts, notifications, mentions, templates and its own
grants UI must ask the voter or the policy (section 6).

## 4. Access events

`nowo_wiki.space.access_changed` — `WikiSpaceAccessChangedEvent` (`change`, `spaceId`, `actor` (null for a trusted
call), `before`, `after`, `space` (snapshot after the change, null after a delete), `at`; `actorId()`,
`isCreatorOnly()`). Dispatched after the change is committed (inside a wiki unit, at its end), for **every** space, and
logged on the `nowo_wiki` channel with ids only (`warning` for an owner recovery, `info` otherwise).

| `change` | Source | Before / after keys |
| -------- | ------ | ------------------- |
| `grant_added`, `grant_removed`, `grant_changed` | the host, `WikiSpaceAccessEventsInterface::recordGrantChange()` | as the host gives them (scalars or null) |
| `creator_only_enabled`, `creator_only_disabled` | `WikiSpaceAccessModeInterface` | `creator_only`, `creator_id` |
| `owner_recovered` | `wiki:space:recover-owner` | `creator_id`, `creator_only` (after: also `reason`) |
| `renamed` | `nowo_wiki.space.renamed` | `name`, `slug` |
| `archived`, `unarchived` | `nowo_wiki.space.archived` / `.unarchived` | `archived` |
| `trashed`, `restored` | `nowo_wiki.page.trashed` / `nowo_wiki.trash.restored` of a space batch | `trashed` (after of `trashed`: also `trash_batch_id`, `pages`) |
| `deleted` | `nowo_wiki.space.purged` | before: `exists`, `name`, `slug`; after: `exists`, `pages` |
| `published`, `unpublished` | `nowo_wiki.space.published` / `.unpublished` | `published` |
| `imported` | web UI import, `wiki:import` (not a dry run), the host through `WikiSpaceImportEventsInterface::recordImportReport()` | after: `format` (as asked, it can be `auto`), `created`, `updated`, `skipped`, `failed` (2.17.0); also when every document failed |
| `exported` | web UI export, `wiki:export` | after: `format`, `pages` |

A host grant change of an unknown space (or a look-alike id) throws `WikiSpaceNotFoundException`; a `change` that is
not a grant change, or a non-scalar value, throws `InvalidArgumentException`; nothing is dispatched then.

## 5. Operator recovery

```bash
php bin/console wiki:space:recover-owner <space-id> <user-id> --reason="Ana left the company" [--confirm=<space-id>]
```

Registered only with `creator_only.enabled`. It names `<user-id>` (a `user_class` id) the creator of the space (the
mode is left as it is), shows the current creator first, and asks to type the space id again (or `--confirm` with the
same id, for a non-interactive run). Exit codes: 0 named; 2 (`INVALID`) no `--reason` or one over 500 characters;
1 (`FAILURE`) an invalid user id, an unknown space or no confirmation — nothing is written then. Every success
dispatches `owner_recovered` (actor null, the reason in `after`) and logs a **warning** with `space_id`,
`creator_id_before`, `creator_id_after` and the reason (audit ZJO-4). It is also how a space created before 2.7 gets a
creator.

## 6. What the host must do

- **Enforce the voter on its own surfaces**: lists and counts of spaces, its grants / "who can access" UI (no manager
  or administrator may grant themselves into a creator-only space), notifications, mentions, templates, activity
  feeds, global search, exports and any API of its own that names a space.
- Pass the creator on create (`WikiNewSpace::$creatorId`), and report its grant changes through
  `WikiSpaceAccessEventsInterface` for restricted spaces.
- Pass the viewer to `WikiTrashService::entriesOf()` and `WikiSpaceCriteria::$visibleTo` where it lists for a person.
- Keep its own audit trail from `nowo_wiki.space.access_changed`.

## 7. Storage

Two columns on the spaces table, mapped only with the option: `creator_id` (`VARCHAR(128) NULL`, binary collation on
MySQL / MariaDB, REQ-SEC-006) and `creator_only` (boolean, default false). SQL in
[UPGRADING › To 2.7.0](UPGRADING.md#to-270).

**Turning the option off reopens every creator-only space (audit ZJO-5).** With `creator_only.enabled: false` the
columns are not mapped: every space reads as an ordinary one, visible to whoever the host lets in, and no event says
so. Treat the option as one-way once a space is closed.

## 8. Owner decisions (2026-12-14)

Accepted by the owner on 2026-12-14, all seven as recommended in PR #217:

1. A trusted call without a person (`actor: null`) may still **delete** a creator-only space (erasure, retention);
   every other change without a person answers *not found*.
2. `WikiSpaceQuery::usage()` still counts creator-only spaces (quotas); `WikiSpaceQuery` / `WikiPageQuery` stay
   Host-trusted, with the opt-in `WikiSpaceCriteria::$visibleTo`.
3. Console `wiki:export` / `wiki:import` refuse creator-only spaces outright (no operator override).
4. A creator-only space cannot be published; closing a space unpublishes it.
5. Access events are dispatched for every space; the host filters its restricted ones.
6. Spaces created before 2.7 have no creator; the operator names one with `wiki:space:recover-owner` (or the host
   back-fills `creator_id` with SQL from its own data).
7. The bundle has no toggle UI of its own; the host's "Who can access" calls `WikiSpaceAccessModeInterface`.

## 9. Audit ZJO residuals

See [SECURITY › Creator-only spaces](SECURITY.md#creator-only-spaces-27): the slug-taken refusal on create / rename
(ZJO-3), short pages of `entriesOf()` (ZJO-3), the public cache of a just-closed published space (ZJO-2), Mercure
subscriber cookies issued before a toggle (ZJO-6), the option turned off (ZJO-5) and the host-trusted page services
(ZJO-7).
