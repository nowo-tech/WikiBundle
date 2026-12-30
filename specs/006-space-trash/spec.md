# Feature Specification: space trash, retention per space, trash in the API (WikiBundle 2.4)

**Feature Branch**: `feat/2.4.0-space-trash`
**Created**: 2026-12-02
**Status**: Implemented for 2.4.0
**Input**: host application request WK-TRASH (spec 274 block B / C): deleting a wiki must be reversible like deleting a page,
the retention must be chosen per project / organisation, and the trash must be reachable from the REST API (MCP).

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#space-trash-24),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#trash-114), [`docs/API.md`](../../docs/API.md),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-240).

---

## Owner decisions (spec 274)

- Retention defaults to 30 days and can be changed per project or organisation, through a resolver.
- Whoever may delete may also restore.
- Permanent deletion is for people only, with a purge permission; never through the API or MCP.
- Delete becomes trash everywhere.

## Summary

With `trash.enabled`:

1. **W1 — space trash.** `WikiSpaceLifecycleInterface::trashSpace()` / `restoreSpace()`. A trashed space is archived as
   well and absent from every read path for everyone (lists, tree, search and `content_text`, backlinks and the
   reference index, favourites, recents, page links and mentions, export, AI, published articles, REST API, host read
   ports). Pages already in the page trash keep their own batch. Purge through `WikiSpacePurger`, batch by batch.
2. **W2 — retention per space.** `trash.retention_resolver` (`WikiTrashRetentionInterface`), asked per space on every
   run of the retention and on the trash page; no memo across requests.
3. **W3 — API and host operations.** `POST …/pages/{page}/trash`, `GET …/trash`, `POST …/trash/{batch}/restore`; no
   purge. `WikiTrashService::entriesOf()` lists the batches of several spaces for a host's common trash page.

## Public API

| Piece | Kind | Purpose |
|-------|------|---------|
| `trash.retention_resolver` | config | service id of the retention resolver (null: `retention_days`) |
| `Space\WikiSpaceLifecycleInterface::trashSpace()` / `restoreSpace()` | public service | the space trash |
| `Trash\WikiTrashRetentionInterface` | host port | `retentionDays(WikiSpaceSnapshot): int` |
| `Trash\WikiTrashService::entriesOf()`, `retentionDaysOf()`, `purgeDate()` | public service | common trash list, retention |
| `Trash\WikiTrashBatch`, `Trash\WikiTrashKind`, `Api\Value\WikiApiTrashEntry` | value objects | batches (kind page / space) |
| `Event\WikiTrashRestoreCheckEvent` (`nowo_wiki.trash.restore_check`) | event | a host may refuse a restore (plan limits) |
| `WikiTrashEvent::$kind` | event field | page or space, on the existing trash event names |
| `Trash\WikiTrashRestoreRefusedException` | exception | a refused restore (nothing written) |
| `WikiSpaceLifecycleAction::Trash` / `Restore`, `WikiSpaceStateException::TRASHED` | enum / reason | access check actions, unarchive of a trashed space |

## Rules

- **Access.** Trash and restore: `View`, `Manage` and `Delete` asked of the application's checker whatever the state
  (the archived rule refuses every action on a trashed space), overridable by `nowo_wiki.space.access_check`. The purge
  of a trashed space through the lifecycle with a person also needs `Purge`. Another tenant's space or batch answers
  as an unknown one. API: `Delete` at Edit (own pages) and Full, as archive; `Purge` never.
- **Concurrency (REQ-RUNTIME-003).** One unit of the wiki's runner per trash / restore, under the space row lock; the
  batch is read again under the lock (a restore that lost the race answers not found); a purge that started wins.
- **Worker mode.** No service state; the retention is asked on every run.
- **Personal data.** The erasure forgets who trashed pages / spaces; the export lists them and marks comments on
  trashed data (`in_trash`).

## Out of scope

- A web page of the bundle for trashed spaces (the host's common trash page uses `entriesOf()`).
- A slug suffix on restore: the slug stays reserved while the space is in the trash, so it is never taken meanwhile.
