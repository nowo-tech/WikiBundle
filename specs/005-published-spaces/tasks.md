# Tasks: 005-published-spaces (2.3)

- [x] T001 Contract: configuration `published_spaces`, columns, value objects, ports, events, enum cases, design note
- [x] T002 Metadata: columns mapped only with the option on; XML mapping parity
- [x] T003 Read model: `WikiPublishedReader` (spaces, space index, page) with the public rule in SQL
- [x] T004 Public render: page links to public pages only, attachments and host files denied, mentions unresolved
- [x] T005 Search: `WikiPublishedArticleSearch` over public pages only, no author fields
- [x] T006 Operations: publish / unpublish space and page (access check, lock, versions, events, logs)
- [x] T007 Public routes and controller (`nowo_wiki_published`), templates, translations, cache headers
- [x] T008 Tests: unit, DI, database (hidden = 404 cases, other owner, search, link leak), functional
- [x] T009 Docs: USAGE, CONFIGURATION, SECURITY, UPGRADING (DDL), CHANGELOG [Unreleased]
