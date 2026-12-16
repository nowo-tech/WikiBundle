# Tasks: 008-hover-preview-multiselect (2.12)

- [x] T001 Preview service: same-wiki / same-tenant reach, per-page read rule, archived / trashed refusals, excerpt
      from the reader's sanitized render, capped and stripped of format characters
- [x] T002 Person cards: host port, null default, handle validation, text and URL cleaning
- [x] T003 Preview routes: neutral 404 parity, trusted user, same origin, JSON only, rate limiter, no-store
- [x] T004 Page body marks (render frame URL → id map, `nowo_wiki_preview_marks`) and the `nowo-wiki-preview`
      Stimulus controller (300 ms on hover and focus, tooltip + `aria-describedby`, popover with fallback, Escape)
- [x] T005 Bulk service: re-read every id, all-or-nothing rights naming the forbidden page, top-most pages, one
      transaction, deferred per-page events, export of readable sub-trees
- [x] T006 Bulk route: CSRF, origin, body and batch checks, refusals (404 / 403 / 422 / 409), ZIP answer
- [x] T007 Tree UI: multi-select keys and pointer, bulk bar, bulk dialog, Move to… parents, export download
- [x] T008 Configuration, DI, translations (de, en, es, fr, it, nl, pt)
- [x] T009 Tests: denied / missing parity, cross-tenant, partial-forbidden refusal, CSRF, rollback without events, TS
- [x] T010 Docs: USAGE, CONFIGURATION, SECURITY, UPGRADING, CHANGELOG
- [x] T011 Audit ZLF fixes: one lock per batch + bulk rate limiter (L-1), archive no-op conflict (L-2), delete rule for
      hidden / undeletable sub-pages in bulk and single Delete (I-1), reader's wikis for cross-wiki previews (I-3), no
      mention marks with the null provider (I-4), body read cap and aborted-download ZIP removal (I-6)
