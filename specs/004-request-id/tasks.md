# Tasks: 004-request-id (2.2)

- [x] T001 `Correlation\WikiRequestCorrelation` (provider or null provider, `requestId()`, `stamp()`; never throws)
- [x] T002 `WikiApiRequestListener::answer()` takes the optional id; the listener passes it on every answer
- [x] T003 `WikiStorageFailureSubscriber` and `WikiStorageFailureConflictFormatter` carry the id
- [x] T004 `WikiApiIdempotencyListener`: a replayed error answer is re-stamped with the retry's id
- [x] T005 `WikiExtension` registers the service with an optional reference to `CorrelationIdProviderInterface`
- [x] T006 Tests: unit, DI, functional (id present, no provider id, failing provider, two requests in one kernel, replay, inbound headers)
- [x] T007 Docs: API, openapi, UPGRADING, CHANGELOG [Unreleased], code inventory
