# Tasks: 005-published-spaces (2.3)

- [x] T001 Contract: configuration `published_spaces`, columns, value objects, ports, events, enum cases, design note
- [ ] T002 Metadata: columns mapped only with the option on; XML mapping parity
- [ ] T003 Read model: `WikiPublishedReader` (spaces, space index, page) with the public rule in SQL
- [ ] T004 Public render: page links to public pages only, attachments and host files denied, mentions unresolved
- [ ] T005 Search: `WikiPublishedArticleSearch` over public pages only, no author fields
- [ ] T006 Operations: publish / unpublish space and page (access check, lock, versions, events, logs)
- [ ] T007 Public routes and controller (`nowo_wiki_published`), templates, translations, cache headers
- [ ] T008 Tests: unit, DI, database (hidden = 404 cases, other owner, search, link leak), functional
- [ ] T009 Docs: USAGE, CONFIGURATION, SECURITY, UPGRADING (DDL), CHANGELOG [Unreleased]
