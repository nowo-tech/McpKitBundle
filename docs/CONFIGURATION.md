# Configuration

All options with their defaults. Everything is opt-in: with `enabled: false` the bundle registers nothing reachable
(the route import loads an empty collection).

```yaml
nowo_mcp_kit:
    enabled: false
    path: /mcp                  # absolute, outside any locale prefix
    server_info:                # serverInfo: configuration only (container parameters allowed), never request data
        name: app
        title: null
        version: '0.0.0'
    allowed_origins: []         # scheme://host[:port]; empty: any request carrying Origin gets 403
    legacy:
        enabled: true           # serve initialize-based clients statelessly
        versions: ['2025-11-25', '2025-06-18']
    cache:                      # ttlMs hints; cacheScope is always "private"
        discover_ttl_ms: 300000
        tools_list_ttl_ms: 300000
        templates_list_ttl_ms: 300000
        resources_list_ttl_ms: 300000
    limits:
        max_body_bytes: 1048576 # 413 above (Content-Length and streamed read)
        max_json_depth: 64      # 400 -32700 above
        max_text_chars: 100000  # default page of McpTextSlice
        max_list_rows: 50       # default page of list tools
        max_result_bytes: 2097152 # serialized tool result cap (OUTPUT_001)
        slow_call_ms: 2000      # slower calls are logged at warning level
    maintenance_retry_after: 60 # Retry-After of the maintenance 503
    firewall_check: true        # 500 unless the firewall user is the principal's user behind a secured, stateless firewall
                                # false: tests only, refused unless kernel.debug is true
    write_unit:
        enabled: false          # true: write tools run as transaction-doctrine (^1.3) write units inside the invoker
    hooks:
        authenticator: ~        # McpRequestAuthenticatorInterface service id: required when enabled
        authorizer: ~           # McpToolAuthorizerInterface: default allows no tool
        rate_limiter: ~         # McpRateLimiterInterface: default refuses every request (429)
        availability: ~         # McpRequestAvailabilityInterface: default always available
        principal_refresher: ~  # McpPrincipalRefresherInterface (write_unit only): default the firewall user provider
```

## Table of contents

- [Route](#route)
- [Hooks](#hooks)
- [Firewall](#firewall)
- [Versions](#versions)
- [Write units](#write-units)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)

## Route

```yaml
# config/routes/nowo_mcp_kit.yaml
nowo_mcp_kit:
    resource: '@NowoMcpKitBundle/config/routes/mcp.yaml'
```

The route accepts every method: the endpoint itself answers 405 to anything but POST. Import it outside any locale
prefix.

## Hooks

| `hooks.*` | Interface | Without it |
| --- | --- | --- |
| `authenticator` | `Security\McpRequestAuthenticatorInterface` (or the deprecated `McpAuthenticatorInterface`): a `McpPrincipal` per request, or `McpAuthFailure::Invalid` (401) / `Disabled` (404) | The container does not build |
| `authorizer` | `Security\McpToolAuthorizerInterface`: which tools a principal may list and call (levels and ticks only) | No tool listed; every call `TOKEN_001` |
| `rate_limiter` | `Security\McpRateLimiterInterface`: token budget, write budget, failed tokens per IP | Every request 429 |
| `availability` | `Security\McpRequestAvailabilityInterface` (or the deprecated `McpAvailabilityInterface`): `Available`, `Disabled` (404) or `Maintenance` (503) | Always available |

## Firewall

The endpoint must sit behind a **stateless, secured firewall** whose security user is the token's user: tools read
access through the security token. A bad token should pass through with no user, so the bundle answers its own 401.
No `access_control` rule on the path.

```yaml
security:
    firewalls:
        mcp:
            pattern: ^/mcp$
            stateless: true
            custom_authenticators: [App\Security\BearerTokenAuthenticator]
```

With `firewall_check: true` (default), a principal whose user is not the firewall user, or a request that did not go
through a secured **stateless** firewall, answers 500 and logs one error. A stateful firewall would store the
bearer-authenticated token in a session and turn an agent token into a full web session. `firewall_check: false` is for
tests only: the container refuses it unless `kernel.debug` is true.

## Versions

Modern `2026-07-28` is always served. `legacy.versions` is a non-empty subset of `2025-11-25` and `2025-06-18`, newest
first; an `initialize` asking for another version gets the first one.

## Write units

`write_unit.enabled: true` needs `nowo-tech/transaction-doctrine` ^1.3 with its bundle enabled (the container refuses to
build otherwise). The tool's execution then runs inside transaction-doctrine's `WriteUnitInterface` service, so its
`max_attempts`, `backoff`, `replay_on` and `commit_detection` apply, and the conflict answer reads the status and
`Retry-After` of its `conflict_response` (`ConflictResponsePolicy`). Do **not** also list the MCP route in
transaction-doctrine's `controller_routes`: the invoker answers the conflict itself, so a route-level unit never sees
it, and replaying the request would consume the write budget and write the audit row twice. See
[USAGE.md](USAGE.md#write-units).

## Runtime settings (REQ-RUNTIME-004)

**No setting of this bundle can come from the database.** They are security controls of an endpoint that agents call,
limits that protect the system, and compile-time wiring. What a host changes at runtime (who may call which tool, the
budgets, whether the endpoint is available now) is asked to its own services on every request: see [Hooks](#hooks).

| Key | Type | Default | Secret | Env-only | Why env-only |
| --- | --- | --- | --- | --- | --- |
| `enabled`, `path` | bool / string | `false` / `/mcp` | no | yes | compile-time wiring: whether the route exists, and where |
| `server_info.name`, `.title`, `.version` | string / string\|null / string | `app` / `null` / `0.0.0` | no | yes | identity of the server, part of the deployment |
| `allowed_origins` | list | `[]` (a request with `Origin` gets 403) | no | yes | **security control**: which browser origins may call the endpoint |
| `legacy.enabled`, `.versions` | bool / list | `true` / `['2025-11-25', '2025-06-18']` | no | yes | which protocol versions the endpoint accepts; validated when the container is built |
| `cache.discover_ttl_ms`, `.tools_list_ttl_ms`, `.templates_list_ttl_ms`, `.resources_list_ttl_ms` | int (≥ 0, ms) | `300000` | no | yes | time limits: how long a client may reuse an answer |
| `limits.max_body_bytes`, `.max_json_depth` | int (≥ 1024) / int (8–512) | `1048576` / `64` | no | yes | **security control** and size limits of a request |
| `limits.max_text_chars`, `.max_list_rows`, `.max_result_bytes` | int (≥ 1) / int (≥ 1) / int (≥ 1024) | `100000` / `50` / `2097152` | no | yes | size limits of an answer |
| `limits.slow_call_ms` | int (≥ 0, ms) | `2000` | no | yes | time limit above which a call is logged as slow |
| `maintenance_retry_after` | int (≥ 1, s) | `60` | no | yes | `Retry-After` of the maintenance answer; needed while the database may be down |
| `firewall_check` | bool | `true` | no | yes | **security control**: checks the firewall user; `false` is refused unless `kernel.debug` is true. Literal value only: `%env(...)%` is refused |
| `write_unit.enabled` | bool | `false` | no | yes | compile-time wiring: whether write tools run in a write unit |
| `hooks.authenticator`, `.authorizer`, `.rate_limiter`, `.availability`, `.principal_refresher` | string\|null | `null` (the authenticator is required when `enabled`) | no | yes | compile-time wiring: service ids |

The bundle owns no secret: tokens belong to the host application.
