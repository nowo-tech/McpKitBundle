# Tasks: 002-request-id (1.3)

- [x] T001 `Correlation\McpRequestCorrelation` (provider or null provider, `requestId()`, `stamp()`; never throws)
- [x] T002 `McpToolInvoker`: tool error bodies and `SAVED_001` carry the id
- [x] T003 `McpEndpointController`: `error.data.request_id` on every JSON-RPC error with a body
- [x] T004 `NowoMcpKitExtension` registers the service with an optional reference to `CorrelationIdProviderInterface`
- [x] T005 Tests: unit, DI, kernel (id present, no provider, no id, failing provider, two requests in one kernel, inbound headers)
- [x] T006 Docs: USAGE, UPGRADING, CHANGELOG [Unreleased], code inventory
