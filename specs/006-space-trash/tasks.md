# Tasks: 006-space-trash (2.4)

- [x] T001 Model: space trash columns (mapped only with `trash.enabled`), `deleted_by` of page batches, XML mapping parity
- [x] T002 Access: trashed spaces refused every action by the archived-space checker; trash / restore rights state-free
- [x] T003 Lifecycle: `trashSpace()` / `restoreSpace()` (lock, version, restore check, events with `kind`)
- [x] T004 Trash service: space batch purge through the space purger, per-space retention, `entriesOf()`
- [x] T005 Read paths: host read ports, API guard, export command; tests per path (search, backlinks, favourites,
      recents, mentions, export, AI, published, API)
- [x] T006 REST API: trash, trash list, restore; capability table; OpenAPI
- [x] T007 Personal data: erasure listener, export `trash` / `in_trash`
- [x] T008 Trash page: purge date per row; translations (7 locales)
- [x] T009 Docs: USAGE, CONFIGURATION, API, UPGRADING (DDL MySQL / PostgreSQL / SQLite), CHANGELOG, demo migration
