---
title: "Configuration Reference"
description: "Complete reference for all config options, environment variables, and defaults"
weight: 1
---

# Configuration Reference

All configuration lives in `config/statamic/mcp.php`. Most settings can be controlled via environment variables.

## Web Endpoint

Controls the HTTP-accessible MCP endpoint.

| Key | Env Variable | Default | Description |
|-----|-------------|---------|-------------|
| `web.enabled` | `STATAMIC_MCP_WEB_ENABLED` | `false` | Enable the web MCP endpoint |
| `web.path` | `STATAMIC_MCP_WEB_PATH` | `/mcp/statamic` | URL path for the endpoint |
| `web.require_https` | `STATAMIC_MCP_WEB_REQUIRE_HTTPS` | `true` | Reject plain HTTP requests (skipped in local/testing) |
| `web.allowed_origins` | — | `[]` | Allowed browser origins. Unknown origins receive 403; same-origin and requests without Origin remain allowed |

```php
'web' => [
    'enabled' => env('STATAMIC_MCP_WEB_ENABLED', false),
    'path' => env('STATAMIC_MCP_WEB_PATH', '/mcp/statamic'),
    'require_https' => env('STATAMIC_MCP_WEB_REQUIRE_HTTPS', true),
    'allowed_origins' => [], // e.g. ['https://your-app.com']; ['*'] is rejected in production
],
```

## Dashboard

Controls the CP dashboard at Tools > MCP.

| Key | Env Variable | Default | Description |
|-----|-------------|---------|-------------|
| `dashboard.enabled` | `STATAMIC_MCP_DASHBOARD_ENABLED` | `true` | Show the MCP dashboard in the CP |

```php
'dashboard' => [
    'enabled' => env('STATAMIC_MCP_DASHBOARD_ENABLED', true),
],
```

## Security

Controls authentication enforcement, audit logging, and system hardening.

| Key | Env Variable | Default | Description |
|-----|-------------|---------|-------------|
| `security.force_web_mode` | `STATAMIC_MCP_FORCE_WEB_MODE` | `false` | Require token auth even in CLI context |
| `security.audit_logging` | `STATAMIC_MCP_AUDIT_LOGGING` | `true` | Log all MCP tool calls |
| `security.max_input_bytes` | — | `16777216` | Input traversal byte budget, including encoded asset content |
| `security.max_input_values` | — | `20000` | Maximum nested input values |
| `security.max_input_depth` | — | `64` | Maximum input nesting depth |
| `security.max_upload_size` | `STATAMIC_MCP_MAX_UPLOAD_SIZE` | `10485760` | Max upload size in bytes (10MB) |
| `security.expose_versions` | `STATAMIC_MCP_EXPOSE_VERSIONS` | `false` | Include Statamic/Laravel/PHP versions in `server/discover` only |
| `security.max_token_lifetime_days` | `STATAMIC_MCP_MAX_TOKEN_LIFETIME` | `365` | Maximum token lifetime in days |
| `security.tool_timeout_seconds` | `STATAMIC_MCP_TOOL_TIMEOUT` | `30` | Duration warning budget; does not interrupt PHP or turn completed writes into failures |
| `security.max_response_size` | `STATAMIC_MCP_MAX_RESPONSE_SIZE` | `100000` | Largest tool response in bytes before it is refused; `0` disables the guard |
| `security.reject_unknown_fields` | `STATAMIC_MCP_REJECT_UNKNOWN_FIELDS` | `true` | Refuse writes carrying keys that are not field handles inside a set, grid row or group |
| `security.url_import.enabled` | `STATAMIC_MCP_URL_IMPORT_ENABLED` | `true` | Let `statamic-assets-write` `upload` fetch a file from a URL (`source_url`) |
| `security.url_import.timeout` | `STATAMIC_MCP_URL_IMPORT_TIMEOUT` | `15` | Seconds allowed for the download |
| `security.url_import.allowed_hosts` | `STATAMIC_MCP_URL_IMPORT_ALLOWED_HOSTS` | *(any public host)* | Comma-separated hosts or wildcards (`*.example.com`) files may be fetched from |
| `security.url_import.block_private_ips` | `STATAMIC_MCP_URL_IMPORT_BLOCK_PRIVATE_IPS` | `true` | Refuse private and reserved addresses. Turn off only for local development |
| `security.scopes_follow_permissions` | `STATAMIC_MCP_SCOPES_FOLLOW_PERMISSIONS` | `true` | Offer and accept only the token scopes a user's Statamic permissions let them exercise |

```php
'security' => [
    'force_web_mode' => env('STATAMIC_MCP_FORCE_WEB_MODE', false),
    'audit_logging' => env('STATAMIC_MCP_AUDIT_LOGGING', true),
    'max_upload_size' => env('STATAMIC_MCP_MAX_UPLOAD_SIZE', 10 * 1024 * 1024),
    'expose_versions' => env('STATAMIC_MCP_EXPOSE_VERSIONS', false),
    'max_token_lifetime_days' => env('STATAMIC_MCP_MAX_TOKEN_LIFETIME', 365),
    'tool_timeout_seconds' => env('STATAMIC_MCP_TOOL_TIMEOUT', 30),
    'max_response_size' => (int) env('STATAMIC_MCP_MAX_RESPONSE_SIZE', 100000),
    'reject_unknown_fields' => env('STATAMIC_MCP_REJECT_UNKNOWN_FIELDS', true),
    'scopes_follow_permissions' => env('STATAMIC_MCP_SCOPES_FOLLOW_PERMISSIONS', true),
    'url_import' => [
        'enabled' => env('STATAMIC_MCP_URL_IMPORT_ENABLED', true),
        'timeout' => (int) env('STATAMIC_MCP_URL_IMPORT_TIMEOUT', 15),
        'allowed_hosts' => array_values(array_filter(explode(',', (string) env('STATAMIC_MCP_URL_IMPORT_ALLOWED_HOSTS', '')))),
        'block_private_ips' => env('STATAMIC_MCP_URL_IMPORT_BLOCK_PRIVATE_IPS', true),
    ],
],
```

Input budgets apply before field processing on HTTP and stdio. They do not replace HTTP body limits before JSON parsing. Keep `max_input_bytes` large enough for base64 expansion when raising `max_upload_size`; all three input limits must be positive.

### `max_response_size`

The limit exists to protect the client's context window, not the server: the
response has already been built by the time it is measured. The right ceiling
therefore depends on the client, which is why it is configurable. Setting it to
`0` disables the guard entirely — reasonable for a client with a large context,
but a tool call can then return an arbitrarily large payload.

Lists shorten at whole-record boundaries and return `truncated` and `next_cursor`.
An individually oversized record returns `TOO_LARGE`; use `get` with `fields`
to read selected paths. Successful writes, including replays, return bounded
receipts instead of turning the saved change into an error. Keep the ceiling
large enough for an envelope, a cursor and at least one record; it is not an
HTTP body limit. The blueprint read tool's Claude result-size hint follows this
setting up to that client's 500,000-character cap; disabling the server limit
does not disable the client's cap.

### `reject_unknown_fields`

Inside a replicator set, grid row, bard set or group, a key that is not a field
handle is not an error to Statamic. `Replicator::processRow()` and
`Grid::processRow()` merge the raw row back over the processed one, so the key
is written to the content file as inert data that no template reads — and the
write reports success. For a client that cannot read the blueprint from the
repository, that is undiagnosable, so this refuses the write instead and names
the valid handles at that level.

The check does not apply at the top level of a record. An entry legitimately
carries keys that are not blueprint fields — `template` and `layout` are read
back by `Entry::template()` and `Entry::layout()`, `parent` backs structures —
and no allowlist can enumerate what every addon adds.

## Rate Limiting

Controls request throttling for the web endpoint. Skipped in CLI context.

| Key | Env Variable | Default | Description |
|-----|-------------|---------|-------------|
| `rate_limit.max_attempts` | `STATAMIC_MCP_RATE_LIMIT_MAX` | `60` | Max requests per minute |

```php
'rate_limit' => [
    'max_attempts' => env('STATAMIC_MCP_RATE_LIMIT_MAX', 60),
],
```

## Cache

Statamic does not rebuild the indexes that *depend* on a write, so a write brings them
up to date afterwards. That work runs once the tool call is finished, never in the middle
of it: resetting the stores mid-call once emptied a live site's collection tree (#53).

```php
'cache' => [
    'stache_after_write' => env('STATAMIC_MCP_STACHE_AFTER_WRITE', 'repair'),
    'static_after_write' => env('STATAMIC_MCP_STATIC_AFTER_WRITE'),
    'clear_static_after_write' => env('STATAMIC_MCP_CLEAR_STATIC_AFTER_WRITE', true),
],
```

`stache_after_write` is `repair` by default: the indexes a write leaves stale outside its
own store (term usage, sibling order, URIs of a mounted collection, a changed collection's
entry indexes, role membership) are brought up to date, and nothing else is rebuilt. A write
costs what a Statamic save costs, however large the site. `clear` clears the whole Stache
after every write, as 3.x did (about 1 ms per entry on the site); `none` leaves it alone.
The 3.x switch `clear_stache_after_write => false` is still read as `none`.

`static_after_write` selects `full` (clear after content writes), `statamic` (native
invalidation rules only) or `refresh` (clear, then queue previously cached pages).
When unset, `clear_static_after_write` selects `full` when true or `statamic` when false.
Listing pages, globals and navigation render more than the record written: use native-only
invalidation only when your rules cover those pages. Refresh needs an asynchronous
`statamic.static_caching.warm_queue_connection` and a running worker; a stopped worker
leaves pages uncached, not stale. Native `rules: all` avoids a duplicate flush when
the cache is already empty, including checking actual HTML files for the file driver.
See [search and cache](../tools/search-and-cache.md) for queue behavior and explicit
maintenance. The `statamic-system-admin` tool's `cache_clear` action is unaffected:
that clear runs immediately, because it was asked for.

### `url_import`

`statamic-assets-write` `upload` with a `source_url` makes the server download the file. A
remote client can name an image on the web but cannot reasonably send megabytes of
base64 through a tool call; this is how it adds one.

A server that fetches URLs a client chose is a classic way into its own network
(`http://169.254.169.254/` hands out cloud credentials on many hosts). So every fetch:

- accepts only `http` and `https` on their default ports, without credentials in the URL;
- requires every address the host resolves to be public — private, loopback,
  link-local, CGNAT, multicast, reserved and documentation ranges are refused, for IPv4
  and IPv6, including IPv6 forms that embed an IPv4 address;
- connects to the address it checked, so a second DNS answer cannot redirect it;
- follows at most three redirects, checking each one again (and `allowed_hosts`, if set);
- stops reading once the file passes `max_upload_size`.

The downloaded file then goes through the same allowed-extensions check as every other
upload. Set `enabled` to `false` to switch the feature off, or list `allowed_hosts` to
accept only your own CDN. The OAuth Client ID Metadata Document fetch uses the same
fetcher.

### `scopes_follow_permissions`

Every tool call is already capped by the user's Statamic permissions, so a scope the
user cannot exercise grants nothing. Offering it still misleads: an editor who sees
"Write Users" on a consent screen reads it as something the client is about to do.

With this on, the dashboard's scope picker, token creation and the OAuth consent screen
offer only the scopes the user can exercise. `*`, `system:admin` and the content-facade
scopes are for super admins only. A scope is also withheld from everyone when the site
has closed its domain — the tool switched off, or its resource allowlist set to `[]`.

- Creating a token with an unavailable scope is refused with a 422 naming it.
- Editing a token is capped by its **owner** and, when someone else edits it, by
  the editor too. Only scopes being added are checked — an older token can still
  be renamed without gaining access.
- An OAuth client asking for more than the user can hold is not an error: it is offered
  what the user can hold, and a request for `*` is narrowed to exactly that. Only a
  client asking for nothing the user has is refused with `invalid_scope`.

Turn it off to offer every scope to everyone, as before 3.2. Access is unaffected either
way.

## Resources

The read-only surface includes blueprint schemas, collection/site/fieldtype
catalogs, and entry, collection, taxonomy and form records. See
[resources and completions](../tools/overview.md#resources) for URI templates.

`resources.enabled` controls resources independently. Blueprint resources can
remain readable when `tools.blueprints.enabled` is false, for sites that keep
their content model in Git. Other resources read through their domain router
and retain its tool toggle, profile, scopes, site and record permissions, field
filtering and response-size limit.

```php
'resources' => [
    'enabled' => env('STATAMIC_MCP_RESOURCES_ENABLED', true),
    'require_statamic_permission' => env('STATAMIC_MCP_RESOURCES_REQUIRE_PERMISSION', true),
],
```

`require_statamic_permission` keeps the Statamic permission check (`configure fields`,
`configure collections` or `configure taxonomies`) on top of the token scope and the
resource-policy allowlist. It covers the `statamic-blueprints-read` tool
too (including fieldset and fieldtype reads), so the tool and the resources never
disagree about who may read a schema. Set it to `false` if your editors hold none of
those and you would rather let the token scope you minted decide who may read schema.
Writing a blueprint always requires `configure fields`.

## Tool Catalog

Controls how the tool list is presented to a client when it connects.

By default the catalog lists all permitted read and write/admin facets directly,
plus `statamic-discover`. Token scopes and the installation profile filter what
the caller sees; actual calls still check resource and native permissions.

```php
'catalog' => [
    'searchable' => env('STATAMIC_MCP_SEARCHABLE_CATALOG', false),
],
```

Set it to `true` for a client without its own tool search. The entries and
blueprints facets and `statamic-discover` remain in the initial catalog; other
tools use `search_tools` / `execute_tools`. All authorization still applies.
The wrapper does not expose each invoked tool's read/write annotations, so
client auto-approval rules are less precise than with direct facets.

```env
STATAMIC_MCP_SEARCHABLE_CATALOG=true
```

## Extra Tools

Tools from other packages, served next to the built-in ones. See
[Extending: tools](../extending/tools.md).

```php
'extra_tools' => [
    \Vendor\Package\Mcp\SiteHealthRouter::class,                              // searchable when catalog.searchable is on
    ['class' => \Vendor\Package\Mcp\OtherRouter::class, 'searchable' => false], // always listed directly when permitted
],
```

## Tool Domains

Enable or disable individual tool domains. When a domain is disabled, its tools are not registered and calls return an error.

Each domain can be toggled via `STATAMIC_MCP_TOOL_{NAME}_ENABLED` environment variables.

```php
'tools' => [
    'blueprints' => ['enabled' => env('STATAMIC_MCP_TOOL_BLUEPRINTS_ENABLED', true)],
    'entries' => ['enabled' => env('STATAMIC_MCP_TOOL_ENTRIES_ENABLED', true)],
    'terms' => ['enabled' => env('STATAMIC_MCP_TOOL_TERMS_ENABLED', true)],
    'globals' => ['enabled' => env('STATAMIC_MCP_TOOL_GLOBALS_ENABLED', true)],
    'structures' => ['enabled' => env('STATAMIC_MCP_TOOL_STRUCTURES_ENABLED', true)],
    'assets' => ['enabled' => env('STATAMIC_MCP_TOOL_ASSETS_ENABLED', true)],
    'forms' => ['enabled' => env('STATAMIC_MCP_TOOL_FORMS_ENABLED', true)],
    'users' => ['enabled' => env('STATAMIC_MCP_TOOL_USERS_ENABLED', true)],
    'system' => ['enabled' => env('STATAMIC_MCP_TOOL_SYSTEM_ENABLED', true)],
    'content-facade' => ['enabled' => env('STATAMIC_MCP_TOOL_CONTENT_FACADE_ENABLED', true)],
],
```

To disable a domain, set its env var to `false`:

```env
STATAMIC_MCP_TOOL_USERS_ENABLED=false
STATAMIC_MCP_TOOL_SYSTEM_ENABLED=false
```

## OAuth

Configure the OAuth 2.1 authorization server for browser-based MCP client registration and token exchange using PKCE (RFC 7636).

| Key | Env Variable | Default | Description |
|-----|-------------|---------|-------------|
| `oauth.enabled` | `STATAMIC_MCP_OAUTH_ENABLED` | `true` | Enable the OAuth 2.1 authorization server |
| `oauth.driver` | `STATAMIC_MCP_OAUTH_DRIVER` | `BuiltInOAuthDriver::class` | OAuth driver implementation |
| `oauth.code_ttl` | `STATAMIC_MCP_OAUTH_CODE_TTL` | `600` | Authorization code TTL in seconds (10 min) |
| `oauth.client_ttl` | `STATAMIC_MCP_OAUTH_CLIENT_TTL` | `2592000` | Client registration TTL in seconds (30 days) |
| `oauth.token_ttl` | `STATAMIC_MCP_OAUTH_TOKEN_TTL` | `604800` | Access token TTL in seconds (7 days) |
| `oauth.lock_store` | `STATAMIC_MCP_OAUTH_LOCK_STORE` | application default | Shared, lock-capable cache store for issuance and revocation |
| `oauth.refresh_token_ttl` | `STATAMIC_MCP_OAUTH_REFRESH_TOKEN_TTL` | `2592000` | Maximum grant lifetime in seconds, including rotated successors (30 days) |
| `oauth.default_scopes` | `STATAMIC_MCP_OAUTH_DEFAULT_SCOPES` | reads listed in the example below | Comma-separated scopes offered when a client requests none; not all read scopes |
| `oauth.max_clients` | `STATAMIC_MCP_OAUTH_MAX_CLIENTS` | `50` | Maximum number of registered OAuth clients |
| `oauth.unused_client_ttl` | `STATAMIC_MCP_OAUTH_UNUSED_CLIENT_TTL` | `86400` | Seconds after which a registered client that was never authorized is removed and stops counting toward `max_clients` |
| `oauth.max_clients_per_ip` | `STATAMIC_MCP_OAUTH_MAX_CLIENTS_PER_IP` | `5` | Maximum client registrations per IP address |

```php
'oauth' => [
    'enabled' => env('STATAMIC_MCP_OAUTH_ENABLED', true),
    'driver' => env('STATAMIC_MCP_OAUTH_DRIVER', BuiltInOAuthDriver::class),
    'code_ttl' => (int) env('STATAMIC_MCP_OAUTH_CODE_TTL', 600),
    'client_ttl' => (int) env('STATAMIC_MCP_OAUTH_CLIENT_TTL', 2592000),
    'token_ttl' => (int) env('STATAMIC_MCP_OAUTH_TOKEN_TTL', 604800),
    'refresh_token_ttl' => (int) env('STATAMIC_MCP_OAUTH_REFRESH_TOKEN_TTL', 2592000),
    'default_scopes' => array_filter(explode(',', env('STATAMIC_MCP_OAUTH_DEFAULT_SCOPES', 'blueprints:read,structures:read,entries:read,terms:read,globals:read,forms:read,assets:read,system:read,content-facade:read'))),
    'max_clients' => (int) env('STATAMIC_MCP_OAUTH_MAX_CLIENTS', 50),
    'unused_client_ttl' => (int) env('STATAMIC_MCP_OAUTH_UNUSED_CLIENT_TTL', 86400),
    'max_clients_per_ip' => (int) env('STATAMIC_MCP_OAUTH_MAX_CLIENTS_PER_IP', 5),
],
```

## Storage Drivers

Configure which storage backends to use for tokens and audit logs. Swap to database drivers for multi-server or high-availability deployments.

| Key | Default | Description |
|-----|---------|-------------|
| `stores.tokens` | `FileTokenStore::class` | Token storage driver (`FileTokenStore` or `DatabaseTokenStore`) |
| `stores.audit` | `FileAuditStore::class` | Audit log storage driver (`FileAuditStore` or `DatabaseAuditStore`) |
| `stores.operations` | `FileOperationStore::class` | Idempotency and approval records (`FileOperationStore` or `DatabaseOperationStore`) |

```php
'stores' => [
    'tokens' => FileTokenStore::class,
    'audit' => FileAuditStore::class,
],
```

`FileTokenStore` keeps one YAML file per token in `storage.tokens_path`.
`last_used_at` writes are coalesced to at most once a minute per token, so the
displayed timestamp is approximate. Invalid credentials do not repeatedly parse
an unchanged token catalog, and an index hit is checked against the current
token hash. Writes replace a file whole (a temporary file renamed over it), so a
concurrent request never reads a partial one. Every mutation waits on the
store-wide `.store.lock`, so recording a use cannot undo a revoke, regenerate
or scope change. Leave that lock file in place.

Restore token backups during maintenance: stop MCP traffic and workers, restore
the YAML files, remove the derived `.index` and `.index.catalog` files from the
token directory, then resume. Do not replace the live lock file. The catalog
fingerprint uses file metadata, not a content hash: an in-place rewrite of the
same length within the same filesystem timestamp second can be invisible.
Use the token API for live changes; external writes do not acquire its lock.

Both guarantees rely on `rename()` and `flock()` behaving as they do on a local disk. On NFS and other network filesystems they are not reliable. Use `DatabaseTokenStore` there, and whenever more than one server shares the token directory.

## Activity and audit reads

**Tools → MCP → Activity** shows only the signed-in user's calls. Its actor
cannot be changed by a query parameter, even by an administrator. The separate
admin activity log requires `view mcp audit log` and can filter by actor, tool
and status. Filters apply before pagination and totals in both audit stores.

File audit queries read complete records newest first from one fixed-size file
snapshot without holding the writer lock, retaining only the requested page.
Exact totals still scan that snapshot; this is not a constant-time indexed query.
Reads cover the active log, capped at its last 50 MiB, not rotated archives.
An incomplete tail is omitted until complete. Purge replaces the file atomically
so an in-progress reader can finish its existing snapshot.

`security.audit_logging` controls tool-call logging. Durable admission for
registered writes is independent of that switch and lifecycle observers.
Arguments are sanitized, but audit history is not an anonymous metrics feed:
protect the store and configure retention for your site's requirements. See
[lifecycle events](../extending/lifecycle-events.md) for metadata-only observation.

## Storage Paths

File paths used by the file-based storage drivers.

| Key | Default | Description |
|-----|---------|-------------|
| `storage.tokens_path` | `storage_path('statamic-mcp/tokens')` | Token storage directory |
| `storage.audit_path` | `storage_path('statamic-mcp/audit.log')` | Audit log file path |
| `storage.oauth_clients_path` | `storage_path('statamic-mcp/oauth/clients')` | OAuth client registrations |
| `storage.oauth_codes_path` | `storage_path('statamic-mcp/oauth/codes')` | OAuth authorization codes |
| `storage.oauth_refresh_path` | `storage_path('statamic-mcp/oauth/refresh')` | OAuth refresh tokens |
| `storage.operations_path` | `storage_path('statamic-mcp/operations')` | File operation store |
| `storage.migrations_path` | `storage_path('statamic-mcp/migrations')` | `mcp:migrate-v4` journals |

```php
'storage' => [
    'tokens_path' => storage_path('statamic-mcp/tokens'),
    'audit_path' => storage_path('statamic-mcp/audit.log'),
    'oauth_clients_path' => storage_path('statamic-mcp/oauth/clients'),
    'oauth_codes_path' => storage_path('statamic-mcp/oauth/codes'),
    'oauth_refresh_path' => storage_path('statamic-mcp/oauth/refresh'),
],
```

## Environment Variables Summary

Quick reference for all `.env` variables:

```env
# Web endpoint
STATAMIC_MCP_WEB_ENABLED=true
STATAMIC_MCP_HTTP_PROFILE=read_only
STATAMIC_MCP_WEB_PATH="/mcp/statamic"
STATAMIC_MCP_WEB_REQUIRE_HTTPS=true

# Dashboard
STATAMIC_MCP_DASHBOARD_ENABLED=true

# Security
STATAMIC_MCP_FORCE_WEB_MODE=false
STATAMIC_MCP_AUDIT_LOGGING=true
STATAMIC_MCP_EXPOSE_VERSIONS=false
STATAMIC_MCP_MAX_UPLOAD_SIZE=10485760
STATAMIC_MCP_MAX_TOKEN_LIFETIME=365
STATAMIC_MCP_TOOL_TIMEOUT=30
STATAMIC_MCP_MAX_RESPONSE_SIZE=100000
STATAMIC_MCP_REJECT_UNKNOWN_FIELDS=true
STATAMIC_MCP_SCOPES_FOLLOW_PERMISSIONS=true
STATAMIC_MCP_URL_IMPORT_ENABLED=true
STATAMIC_MCP_URL_IMPORT_TIMEOUT=15
STATAMIC_MCP_URL_IMPORT_ALLOWED_HOSTS=
STATAMIC_MCP_URL_IMPORT_BLOCK_PRIVATE_IPS=true

# Approvals for gated actions (Tools → MCP → Approvals)
# Unset auto-detects: on in production, off in local/dev/testing
STATAMIC_MCP_CONFIRMATION_ENABLED=
STATAMIC_MCP_CONFIRMATION_TTL=900
# Where a waiting approval is announced: auto, none, or a list of
# mail, relay, cbox_id and your own classes (docs/extending/approval-channels.md)
STATAMIC_MCP_APPROVAL_CHANNELS=auto
STATAMIC_MCP_PROMOTE_CBOX=true
STATAMIC_MCP_APPROVAL_RELAY_MAIL=true
STATAMIC_MCP_APPROVAL_RELAY_PUSH=true
STATAMIC_MCP_APPROVAL_RELAY_WEBHOOK=true
STATAMIC_MCP_APPROVAL_CBOX_ID_FIELD=cbox_id
STATAMIC_MCP_APPROVAL_CBOX_ID_SCOPE=openid
STATAMIC_MCP_APPROVAL_CBOX_ID_RESOURCE=

# Rate limiting
STATAMIC_MCP_RATE_LIMIT_MAX=60

# Tool catalog
STATAMIC_MCP_SEARCHABLE_CATALOG=false

# Cache
STATAMIC_MCP_STACHE_AFTER_WRITE=repair
# Optional: full, statamic or refresh; unset keeps the legacy switch below
# STATAMIC_MCP_STATIC_AFTER_WRITE=full
STATAMIC_MCP_CLEAR_STATIC_AFTER_WRITE=true

# Resources
STATAMIC_MCP_RESOURCES_ENABLED=true
STATAMIC_MCP_RESOURCES_REQUIRE_PERMISSION=true

# OAuth 2.1
STATAMIC_MCP_OAUTH_ENABLED=true
# STATAMIC_MCP_OAUTH_DRIVER="Cboxdk\\StatamicMcp\\OAuth\\Drivers\\BuiltInOAuthDriver"
STATAMIC_MCP_OAUTH_CODE_TTL=600
STATAMIC_MCP_OAUTH_CLIENT_TTL=2592000
STATAMIC_MCP_OAUTH_TOKEN_TTL=604800
STATAMIC_MCP_OAUTH_REFRESH_TOKEN_TTL=2592000
STATAMIC_MCP_OAUTH_DEFAULT_SCOPES=blueprints:read,structures:read,entries:read,terms:read,globals:read,forms:read,assets:read,system:read,content-facade:read
STATAMIC_MCP_OAUTH_MAX_CLIENTS=50
STATAMIC_MCP_OAUTH_MAX_CLIENTS_PER_IP=5
STATAMIC_MCP_OAUTH_UNUSED_CLIENT_TTL=86400
# Required on multiple nodes: a shared lock-capable cache store
# STATAMIC_MCP_OAUTH_LOCK_STORE=redis

# Local stdio server
STATAMIC_MCP_STDIO_PROFILE=editor
# Needed only for registered integration actions over stdio
# STATAMIC_MCP_STDIO_TOKEN=

# OAuth: Client ID Metadata Documents
STATAMIC_MCP_OAUTH_CIMD_ENABLED=true
STATAMIC_MCP_OAUTH_CIMD_FETCH_TIMEOUT=5
STATAMIC_MCP_OAUTH_CIMD_MAX_RESPONSE_SIZE=5120
STATAMIC_MCP_OAUTH_CIMD_CACHE_TTL=3600
STATAMIC_MCP_OAUTH_CIMD_BLOCK_PRIVATE_IPS=true

# Tool toggles (set to false to disable)
STATAMIC_MCP_TOOL_BLUEPRINTS_ENABLED=true
STATAMIC_MCP_TOOL_ENTRIES_ENABLED=true
STATAMIC_MCP_TOOL_TERMS_ENABLED=true
STATAMIC_MCP_TOOL_GLOBALS_ENABLED=true
STATAMIC_MCP_TOOL_STRUCTURES_ENABLED=true
STATAMIC_MCP_TOOL_ASSETS_ENABLED=true
STATAMIC_MCP_TOOL_FORMS_ENABLED=true
STATAMIC_MCP_TOOL_USERS_ENABLED=true
STATAMIC_MCP_TOOL_SYSTEM_ENABLED=true
STATAMIC_MCP_TOOL_CONTENT_FACADE_ENABLED=true
```

## V4 installation profiles

Set `profiles.http` and `profiles.stdio` separately. Missing or unknown values
reject execution, including resource and prompt requests. An HTTP request cannot
inherit the local stdio profile. Environment variables are
`STATAMIC_MCP_HTTP_PROFILE` and `STATAMIC_MCP_STDIO_PROFILE`.

- `read_only`: content/model reads; users, system diagnostics and unknown extension
  domains are excluded. Existing scope, site and field restrictions still apply.
- `editor`: the same reads plus entry creation with `data.published: false` and draft
  updates. Omit the publication flag on updates; changing it to true is refused. Updates require an already unpublished localized entry. Live entries, publishing,
  deletion and tree moves are refused. Working-copy editing is not enabled yet.
- `operator`: permits the existing action surface, still subject to HTTP token,
  Statamic permission, resource and confirmation checks. Stdio runs with the local
  operator's authority; select this only for a trusted local client.

Example for local administration: `STATAMIC_MCP_STDIO_PROFILE=operator`.
Selecting a profile does not enable the HTTP endpoint by itself.

### v4 input budgets

`security.max_input_bytes` limits the complete JSON message on HTTP and stdio
(default 16 MiB). The HTTP guard runs before Laravel's global JSON input
transformations; stdio reads bounded chunks and assembles complete newline-delimited
messages. An oversized stdio frame ends that connection, so its remaining bytes
cannot be treated as another command. Reconnect before sending a smaller request.

`security.max_input_values` (default 20,000; supported range 1–1,000,000) and
`security.max_input_depth` (default 64; supported range 1–256) also bound decoded
tool arguments. The raw JSON guard allows envelope overhead: twice the configured
value count plus 32 lexical tokens, and eight extra nesting levels. Keys count
as lexical tokens; text inside strings does not. Invalid limits fail closed.
The byte budget includes the JSON envelope and base64 expansion. The defaults
accommodate the default 10 MiB asset upload; raising the upload limit alone does
not raise the input budget. Web-server and PHP limits can impose a lower ceiling.

### v4 operation storage

The registered-action executor uses `stores.operations`, defaulting to
`FileOperationStore` under `storage.operations_path`. Set `operations.multi_node`
to true on shared deployments and select `DatabaseOperationStore`; local files
are rejected in that configuration. The file backend requires a local POSIX
filesystem with working flock, atomic rename, file fsync and directory fsync.
Do not use it on NFS or mix old/new workers during an upgrade.

`operations.max_records` defaults to 256. Each serialized record is limited to
3,000,000 bytes; the file backend may also retain one temporary recovery candidate
per slot. Over HTTP one actor may have at most an eighth of `max_records` (at least
one) open (approvals awaiting a decision, keyed writes running) and hold at most half
in total, since a finished keyed write keeps its slot for `retry_seconds`; past that
only that actor gets `OPERATION_LIMIT`. The local stdio operator is not rationed. When the store is
full, expired records are pruned before admission fails. `operations.retry_seconds` defaults to 3600
and supports 60–86400 seconds. Retry an executed operation using its existing
prepared handle. Never prepare a replacement merely because a response was lost.

Schedule `php artisan mcp:prune-operations --limit=100` to remove expired records
in bounded batches. Executing and unknown outcomes remain for manual investigation.
After an interrupted file-store reservation, `php artisan mcp:repair-operation-capacity`
can recount occupied slots. It does not resolve uncertain writes or remove orphan
recovery candidates. The legacy MCP routers are not yet migrated to this executor.
