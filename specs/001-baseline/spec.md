# Feature Specification: McpKitBundle baseline (100% code coverage)

**Feature Branch**: `001-baseline`  
**Created**: 2026-11-08  
**Status**: Active  

**Package**: `nowo-tech/mcp-kit-bundle`  
**Configuration root**: `nowo_mcp_kit`  
**Code inventory**: [`code-inventory.md`](code-inventory.md)  
**Integrator spec**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md)  
**Source contract**: host application spec 219 (MCP server), contract v1.0 (decisions of 2026-11-08)

---

## Summary

A Model Context Protocol server endpoint for Symfony hosts. The bundle supplies the transport (stateless Streamable
HTTP, JSON only), protocol versions (modern 2026-07-28, legacy 2025-11-25 and 2025-06-18), the order of refusals,
host hooks for authentication, authorization, budgets and availability, a compiled tool registry with JSON Schema
validation, the untrusted envelope, size caps and an audit event. The host registers the tools.

## User Scenarios & Testing

### User story 1 - Expose host tools to an MCP client (Priority: P1)

As a host developer, I register my own tools and turn the endpoint on, so an MCP client (an IDE agent, a chat
assistant) can discover and call them over stateless Streamable HTTP.

**Acceptance scenarios**

1. **Given** `enabled: true`, an authenticator hook and a tagged tool, **when** a modern client sends `tools/list`,
   **then** the answer lists the tool with its JSON Schema and caching hints (FR-PROTO-004, FR-TOOL-*).
2. **Given** the same setup, **when** the client calls the tool with arguments that fail its input schema, **then**
   the call is refused with a JSON-RPC error and the tool code never runs.
3. **Given** `enabled: false`, **when** anything requests the configured path, **then** no route answers
   (FR-CFG-001, FR-ROUTE-001).

### User story 2 - Keep unauthenticated and abusive callers out (Priority: P1)

As a host operator, I want every request authenticated by my own token check and bounded by budgets, so a leaked
URL or a noisy client cannot run tools or exhaust the server.

**Acceptance scenarios**

1. **Given** a request without a valid token, **when** it reaches the endpoint, **then** it is refused before the
   body is parsed and the failure counts against the caller IP (FR-HTTP-002, FR-SEC-001).
2. **Given** a caller over its token budget, **when** it sends another request, **then** it gets 429 `-31001` with
   `Retry-After` (FR-SEC-003).
3. **Given** a foreign `Origin`, a wrong `Content-Type` or an oversized body, **then** the endpoint answers 403,
   415 or 413 (FR-HTTP-003).

### User story 3 - Older clients keep working (Priority: P2)

As an integrator with a client that only speaks a legacy protocol version, I can still `initialize`, `ping` and call
tools without a session (FR-PROTO-002).

### User story 4 - Switch MCP off at runtime (Priority: P2)

As an operator, I can turn the endpoint off through my availability hook (an instance setting, maintenance) and
clients get a retryable refusal instead of a broken call (FR-SEC-*, `maintenance_retry_after`).

### Edge cases

- Notifications answer 202 with no body (FR-HTTP-004); unknown methods answer `-32601` (FR-PROTO-004).
- Header and body disagree on `Mcp-Method` / `Mcp-Name`: refused (FR-PROTO-003).
- The kernel is kept alive in FrankenPHP worker mode with reset false: no request data survives between requests
  (`tests/Integration/Kernel/WorkerModeTest.php`).

## Requirements

### Bundle and DI

- **FR-BUNDLE-001** The bundle path is the package root; the extension alias is `nowo_mcp_kit`.
- **FR-CFG-001** `enabled` (default false) and `path` (default `/mcp`, absolute) configure the endpoint; with
  `enabled: false` nothing reachable is registered.
- **FR-CFG-002** `server_info`, `allowed_origins`, `legacy`, `cache`, `limits`, `maintenance_retry_after`,
  `firewall_check` and `hooks` are validated strictly; `hooks.authenticator` is required when enabled.
- **FR-ROUTE-001** `config/routes/mcp.yaml` imports the `nowo_mcp_kit` route loader: one stateless route for every
  method at `path`, or nothing when disabled.

### Transport (HTTP)

- **FR-HTTP-001** POST only (405 `Allow: POST` otherwise); JSON answers only; no session id issued or honoured.
- **FR-HTTP-002** Fixed order of checks (docs/USAGE.md "Order of checks"); authentication and the token budget run
  before the body is parsed.
- **FR-HTTP-003** `Origin` allowlist (403), `Content-Type` (415), `Accept` (406), body cap (413).
- **FR-HTTP-004** Notifications answer 202 with no body.
- **FR-HTTP-005** Every answer carries `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff` and the
  rate-limit headers once known.

### Protocol

- **FR-PROTO-001** Modern requests carry `_meta` protocol version and client capabilities; the version header must
  match (`-32020`); unsupported versions answer `-32022` with the supported list.
- **FR-PROTO-002** Legacy `initialize` negotiates a legacy version without a session; legacy requests carry the
  version header.
- **FR-PROTO-003** `Mcp-Method` and `Mcp-Name` (Base64 sentinel decoded) must match the body.
- **FR-PROTO-004** Methods: `server/discover` (modern), `initialize` and `ping` (legacy), tools and resources; anything
  else `-32601` (modern 404, legacy 200). Modern results carry `resultType`, `serverInfo` in `_meta`, and caching hints
  on cacheable results.

### Security hooks

- **FR-SEC-001** The host authenticator answers a principal or a failure per request; failed tokens are counted per IP.
- **FR-SEC-002** The firewall user must be the principal's user behind a secured firewall (`firewall_check`).
- **FR-SEC-003** Budgets: failed tokens per IP, then the token budget, each 429 `-31001` with `data.limit` and
  `Retry-After`.
- **FR-SEC-004** Availability: disabled 404 (empty), maintenance 503 `-31005`.
- **FR-CTX-001** `McpCallContext` (era, version, sanitised client, cleaned User-Agent) lives on the request.

### Tools

- **FR-TOOL-001** Tools are services with a static definition; the registry is compiled at build time and the build
  fails on an invalid or duplicate definition (`McpSchemaRules`).
- **FR-TOOL-002** `tools/list` lists, in a fixed order, the tools the authorizer allows; destructive tools need the
  principal's tick.
- **FR-TOOL-003** `tools/call` order: unknown name, arguments shape, tick / authorizer (`TOKEN_001`), unknown argument
  (`INPUT_001`), schema (`INPUT_002`), audit listener (`AUDIT_001`), write budget (429), tool, output schema, result cap
  (`OUTPUT_001`).
- **FR-TOOL-004** Business errors are `isError` results `{ECODE, err}` with extra fields; other failures `-32603`,
  except after a committed write, which answers a success with its ids and a fixed notice.
- **FR-TOOL-005** With `write_unit.enabled` (nowo-tech/transaction-doctrine ^1.3), the execution of an additive or
  destructive tool runs as a write unit inside the invoker: a lock conflict replays the tool, not the request; the
  write budget and the audit event happen once per call, after the outcome; read-only tools are never wrapped; a
  conflict that outlives the retries answers `-31007` with `data.code` `CONFLICT_001` and `retry_after`; when the
  failed attempt had already committed, the `isError` result `CONFLICT_002` (saved, do not repeat). After a replay or a
  conflict the principal is refreshed before the event (hook, else the firewall user provider); a failed refresh never
  drops the event. Option off: unchanged.
- **FR-ENV-001** Untrusted groups are emitted under `untrusted` behind the fixed notice; the text block escapes hidden
  characters.
- **FR-AUDIT-001** One `McpToolCallEvent` per call that reaches the registry, ids and field names only; a throwing
  listener does not change the answer.

### Resources and paging

- **FR-RES-001** Resource templates are services with a static definition (RFC 6570 level 1, one regex per variable),
  checked at build time; `resources/templates/list` lists those the authorizer allows; `resources/list` is empty.
- **FR-RES-002** `resources/read` matches allowed templates in order; unmatched, hidden or refused URIs answer the same
  `-32602` (with `data.uri` when short visible ASCII); contents carry the envelope (`notice` first) and `ttlMs: 0`.
- **FR-PAGE-001** `McpTextSlice` pages text by characters; `McpCursor` encodes and strictly decodes opaque cursors;
  `McpLimits` exposes the configured page sizes.

### Conformance

- **FR-CONF-001** The official MCP conformance runner, pinned exactly, passes the `2026-07-28` and `2025-11-25`
  requirement sets against the demo, except the per-check entries of `tests/Conformance/expected-failures-*.yml`.

## Success Criteria

- **SC-001**: [`code-inventory.md`](code-inventory.md) maps every production file: **70/70** files under `src/` plus the
  shipped route import `config/routes/mcp.yaml`.
- **SC-002**: PHPUnit passes with 100 % coverage of `src/` (`composer test-coverage-100`).
- **SC-003**: PHPStan reports no errors (`composer phpstan`).
- **SC-004**: the official MCP conformance runner passes the `2026-07-28` and `2025-11-25` requirement sets against the
  demo, apart from the listed expected failures (FR-CONF-001).
- **SC-005**: the worker-mode test shows that no request data survives between requests with the kernel kept alive
  (`tests/Integration/Kernel/WorkerModeTest.php`).

## Non-goals

Not offered by design in v1:

- Sessions, SSE and a GET stream; answers are JSON only.
- Prompts, completions, logging, sampling, elicitation, multi round-trip requests, subscriptions and progress.
- Binary, image or audio content in tool results and resources.
- OAuth: the host checks a Bearer token through its authenticator hook, and clients that only speak OAuth cannot
  connect. The bundle stores no tokens.
- Ready-made tools: the host registers them.

## Validation commands

```bash
make cs-check            # PHP-CS-Fixer (dry run)
make rector-dry          # Rector (dry run)
make phpstan             # PHPStan
make validate-phpdoc     # PHPDoc on every class and public method of src/
make igor                # worker-mode audit
make test-coverage-100   # PHPUnit, 100 % of src/
make test-conformance    # MCP conformance runner and SDK client against the demo
make release-check       # the release gate
```
