# Feature Specification: creator-only spaces and access events (WikiBundle 2.7)

**Feature Branch**: `feat/2.7.0-creator-only`
**Created**: 2026-12-14
**Status**: Implemented for 2.7.0
**Input**: host application request WK-CREATOR-ONLY (2026-12-14): a restricted wiki can be closed so that only its creator can
open it — no manager, administrator or delegated caller can read, change or even see it — with an audit trail of
every access-affecting change and an operator-only recovery.

**Related docs**: [`docs/SPACE-ACCESS-CONTRACT.md`](../../docs/SPACE-ACCESS-CONTRACT.md),
[`docs/USAGE.md`](../../docs/USAGE.md#creator-only-spaces-27),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#creator-only-spaces-27),
[`docs/SECURITY.md`](../../docs/SECURITY.md#creator-only-spaces-27),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-270).

## User stories

1. **As the creator of a restricted wiki**, I turn it creator-only, and from then on nobody else — space managers,
   organisation / project / instance administrators, API tokens, MCP clients, console callers — can read, edit,
   rename, archive, restore, delete, import, export or change its access, nor learn its name or that it exists.
2. **As a host**, I enforce the same rule on my own surfaces through a voter / port, and I receive one event for every
   access-affecting change (with actor, space id, before and after) for my audit log.
3. **As the operator**, when the creator leaves, I name a new creator through an audited console command with an
   explicit confirmation; nothing hands the space over automatically.

## Requirements

- **FR-001** Opt-in `creator_only.enabled` (literal boolean, default false); off = no column mapped.
- **FR-002** The creator (`WikiUserRef` id) is recorded at creation; compared byte for byte; binary collation on MySQL.
- **FR-003** Only the creator (with the host's `View` + `Manage`) turns the mode on / off, under the space lock.
- **FR-004** On a creator-only space every action of everyone else is refused before the host's checker and the
  access-check listeners (deny by default); the answer is *not found*, never *forbidden*.
- **FR-005** The space is absent from every bundle surface for everyone else: lists, counts, search, link picker,
  backlinks, favourites, recents, trash, export / import, API, AI, SearchKit, publication.
- **FR-006** A creator-only space is never published; turning the mode on unpublishes it.
- **FR-007** No automatic hand-over; `wiki:space:recover-owner` with a reason and an explicit confirmation, dispatching
  an event and logging a warning.
- **FR-008** `nowo_wiki.space.access_changed` for grants (host-reported), mode, recovery, rename, archive, unarchive,
  trash, restore, delete, publish, unpublish, import, export — actor, space id, before / after.
- **FR-009** Host ports: `WikiSpaceCreatorOnlyPolicyInterface`, `NOWO_WIKI_SPACE_VISIBLE` voter,
  `WikiSpaceSnapshot::isVisibleTo()`, `WikiSpaceCriteria::$visibleTo`, `WikiTrashService::entriesOf(viewer:)`.
- **FR-010** Worker mode (REQ-RUNTIME-003): every new service is stateless; the mode change and the recovery run in
  one wiki unit with the space row locked and re-checked.

## Decisions taken by the bundle (owner questions in the PR)

- A trusted call without a person may still **delete** a creator-only space (erasure, retention); nothing else.
- `WikiSpaceQuery` / `WikiPageQuery` stay host-trusted; the `visibleTo` filter is opt-in; `usage()` still counts.
- Console `wiki:export` / `wiki:import` refuse creator-only spaces outright (no person to compare).
- Access events are dispatched for every space; the host filters its restricted ones.
- Spaces created before 2.7 have no creator; the operator names one with the recovery command.
- The bundle has no "who can access" UI of its own; the host's UI calls `WikiSpaceAccessModeInterface`.
