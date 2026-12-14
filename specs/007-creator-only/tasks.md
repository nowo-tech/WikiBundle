# Tasks: 007-creator-only (2.7)

- [x] T001 Model: `creator_id`, `creator_only` (mapped only with `creator_only.enabled`), XML mapping parity,
      REQ-SEC-006 exact-key column and binary collation
- [x] T002 Rule: `WikiSpace::isHiddenFrom()`, `WikiSpaceSnapshot::isVisibleTo()`; checker and reach decorators
- [x] T003 Lifecycle and publication: creator-only refusals; the null actor may only purge
- [x] T004 Mode service (`WikiSpaceAccessModeInterface`): creator only, lock, version, state re-checks, events
- [x] T005 Host ports: policy, voter, `WikiSpaceCriteria::$visibleTo`, `entriesOf(viewer:)`, API guard
- [x] T006 Access events: `WikiSpaceAccessChangedEvent`, host grant reports, subscriber for space events, import /
      export from the web UI and the console
- [x] T007 Recovery command `wiki:space:recover-owner` (reason, confirmation, event, warning log)
- [x] T008 Tests: per-actor deny matrix, database tests (SQLite / MySQL / MariaDB / PostgreSQL), API + web leak test
- [x] T009 Docs: SPACE-ACCESS-CONTRACT, USAGE, CONFIGURATION, SECURITY, UPGRADING (DDL), CHANGELOG
