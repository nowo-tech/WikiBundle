# Feature Specification: `request_id` in the REST API's error bodies (WikiBundle 2.2)

**Feature Branch**: `004-request-id`
**Created**: 2026-11-29
**Status**: Implemented for 2.2.0
**Input**: A host that traces its requests wants the id of the request in every error an API client sees, so that a
support case quotes one value. The id comes from the host's own provider, through the light contract package
`nowo-tech/correlation-contract` (^0.1), never from a request header.

**Related docs**: [`docs/API.md`](../../docs/API.md#errors), [`docs/UPGRADING.md`](../../docs/UPGRADING.md),
[`docs/openapi.yaml`](../../docs/openapi.yaml).

---

## Summary

Every JSON error of the REST API (`{"err", "ECODE"}` and its extra fields) gains one optional field, `request_id`, when
the host registers a `Nowo\CorrelationContract\CorrelationIdProviderInterface` service and that provider has an id at
the moment of the answer. Without a provider, without an id, or when the provider throws, the body is exactly the 2.1
body: the field is left out (never `null`, never made up).

```json
{"err": "Not found", "ECODE": "ACCESS_001"}
{"err": "Not found", "ECODE": "ACCESS_001", "request_id": "3f9c1d0a7b2e4c58"}
```

## Requirements

- **FR-RID-001**: the answers built by `WikiApiRequestListener::answer()` (authentication, rate limit, guard refusals,
  unknown path, unexpected error as `SERVER_001`) carry `request_id`.
- **FR-RID-002**: the lock-conflict answers of the API (`CONFLICT_001`, `CONFLICT_002`, `WIKI_CONFLICT`), from
  `WikiStorageFailureSubscriber` and `WikiStorageFailureConflictFormatter`, carry it too.
- **FR-RID-003**: a replayed idempotent error answer (a stored `CONFLICT_002`) carries the id of the retry, not the one
  stored with the first answer; without an id on the retry the stored one is dropped.
- **FR-RID-004**: the id is read from the provider at every answer and kept nowhere (REQ-RUNTIME-003: worker mode, kernel
  reset off): two requests served by one kernel never see each other's id.
- **FR-RID-005**: no inbound header (`X-Request-Id`, `X-Correlation-Id`, `traceparent`) is read or echoed by the bundle.
- **FR-RID-006**: successful answers, the internal JSON endpoints (`{"error", "code"}`) and the HTML pages are unchanged.
- **FR-RID-007**: `nowo-tech/correlation-contract` is the only new dependency; the bundle registers no provider (the
  contract's `NullCorrelationIdProvider` is the fallback inside `Correlation\WikiRequestCorrelation`).

## Out of scope

- Generating an id when the host has none; response headers; the internal JSON endpoints.
