# Feature Specification: `request_id` in tool errors and JSON-RPC errors (McpKitBundle 1.3)

**Feature Branch**: `002-request-id`
**Created**: 2026-11-29
**Status**: Implemented for 1.3.0
**Input**: A host that traces its requests wants the id of the request in every error an MCP client sees, so that a
support case quotes one value. The id comes from the host's own provider, through the light contract package
`nowo-tech/correlation-contract` (^0.1), never from a request header.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#tools), [`docs/UPGRADING.md`](../../docs/UPGRADING.md).

---

## Summary

Two places gain one optional field, `request_id`, when the host registers a
`Nowo\CorrelationContract\CorrelationIdProviderInterface` service and that provider has an id at the moment of the answer:

```json
{"ECODE": "ACCESS_001", "err": "Not found"}
{"ECODE": "ACCESS_001", "err": "Not found", "request_id": "3f9c1d0a7b2e4c58"}
```

```json
{"jsonrpc": "2.0", "id": 1, "error": {"code": -32601, "message": "Method not found"}}
{"jsonrpc": "2.0", "id": 1, "error": {"code": -32601, "message": "Method not found", "data": {"request_id": "3f9c1d0a7b2e4c58"}}}
```

Without a provider, without an id, or when the provider throws, the bodies are exactly the 1.2 bodies: the field is
left out (never `null`, never made up). An error that already has `data` (`-31001` `{"limit"}`, `-31007`
`{"code", "retry_after"}`) keeps it and gains the field.

## Requirements

- **FR-RID-001**: every tool error result (`isError: true`: `McpToolError` refusals, `TOKEN_001`, `INPUT_001/002`,
  `AUDIT_001`, `OUTPUT_001`, `CONFLICT_002`, and the committed-write `SAVED_001`) carries `request_id` in its JSON body.
- **FR-RID-002**: every JSON-RPC error answer with a body carries `error.data.request_id`. The empty answers (404 of a
  disabled endpoint, 405) have no body and stay empty.
- **FR-RID-003**: the id is read from the provider at every answer and kept nowhere (REQ-RUNTIME-003: worker mode, kernel
  reset off): two requests served by one kernel never see each other's id.
- **FR-RID-004**: no inbound header (`X-Request-Id`, `X-Correlation-Id`, `traceparent`) is read or echoed by the bundle.
- **FR-RID-005**: successful results, resource reads and the audit event (`McpToolCallEvent`) are unchanged.
- **FR-RID-006**: `nowo-tech/correlation-contract` is the only new dependency; the bundle registers no provider (the
  contract's `NullCorrelationIdProvider` is the fallback inside `Correlation\McpRequestCorrelation`).
- **FR-RID-007**: a `request_id` a tool puts in `McpToolError::$extra` is replaced by the provider's id, or dropped
  when there is none: the field always means the request.

## Out of scope

- Generating an id when the host has none; response headers; a `request_id` on the audit event.
