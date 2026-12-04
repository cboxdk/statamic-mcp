# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a Statamic addon that functions as an MCP (Model Context Protocol) server, built on top of Laravel's MCP server. The addon extends Statamic CMS v6.44+ and requires `laravel/mcp` ^1.3 as a runtime dependency. It includes scoped API token authentication, a Vue 3 CP dashboard, and web MCP endpoints.

## Key Dependencies

- **PHP**: ^8.3
- **Statamic CMS**: ^6.44 (Forms 2 storage; v6 only)
- **Laravel**: ^12.0 || ^13.0 (via Statamic v6)
- **Laravel MCP**: ^1.3 (required - must be in `require` section, not `require-dev`)
- **Orchestra Testbench**: ^10.0 || ^11.0 (dev dependency for testing)
- **Pest**: ^4.1 (stable release with PHP 8.3 requirement)
- **Symfony YAML**: ^7.0 || ^8.0 (for YAML processing)

## Authentication System

### Scoped API Tokens
The addon provides scoped API tokens for fine-grained MCP access control:

- **Token Management**: Via Statamic CP dashboard (Tools → MCP → Tokens)
- **Token Storage**: Eloquent model (`McpToken`) with SHA-256 hashed tokens
- **Guard**: Custom `McpTokenGuard` registered as the `mcp` auth guard
- **Scopes**: 29 scopes via `TokenScope` enum (e.g., `entries:read`, `entries:write`, `entries:publish`, `*`)
- **Publish and delete are their own grants** in the entries, terms and assets domains
  (an action declared `RouterAction::publish()`/`delete()`): the call needs them on top of `{domain}:write`,
  and `EntriesRouter::authorizeResolvedEntry()` requires `entries:publish` for a `published`
  flag on create/update too.
- **Admin domains use `{domain}:admin`** (structures, blueprints, users, system), resolved by
  `TokenScope::writeFor()`. Their v3 `:write` cases stay in the enum so old tokens load, but
  `replacedBy()` marks them and they grant nothing; `TokenScope::v3Changes()` is the single
  description of what v4 changed for a token (used by `mcp:doctor`, the installer's upgrade
  review and the OAuth refresh refusal).
- **Retired scopes** (`TokenScope::isRetired()`): the replaced admin `:write` cases and
  `content:read`/`content:write`, which no tool ever asked for. They load but grant nothing,
  `ScopeAvailability` never offers or advertises them, the migration drops them and an OAuth
  refresh drops them silently. Never put one in a preset, default or test token again.
- **`mcp:migrate-v4`** (`Auth\V4TokenMigration`) is the one place stored tokens are brought to
  v4 (and back with `--rollback`); the installer shows the same plan. It only narrows or
  revokes, never adds a scope, journals before changing anything and is safe to rerun.
- **`*` is not a wildcard** (`TokenService::hasScope()`). It is expanded to an explicit list at
  issuance (`ScopeAvailability::expandFullAccess()`, called by the CP and OAuth consent paths);
  `createToken()` refuses a raw `*`, and a v3 token or refresh grant carrying one is refused so the
  user approves again. Do not reintroduce a wildcard: it silently grants every scope a later
  release adds.

### Key Auth Classes
- `src/Auth/TokenScope.php` — Backed string enum with scope helpers
- `src/Auth/McpToken.php` — Eloquent model with UUID primary keys
- `src/Auth/TokenService.php` — Token CRUD, validation, and pruning
- `src/Auth/McpTokenGuard.php` — Laravel Guard implementation for Bearer tokens
- `src/Auth/AuthServiceProvider.php` — Registers singletons and auth guard

### Scope Availability
`src/Auth/ScopeAvailability.php` decides which scopes a user is *offered* (dashboard picker,
token create/edit, OAuth consent). It mirrors every router's `getRequiredPermissions()` by
hand — **a router that changes its permissions must change the matching line there too**, or
editors get offered dead scopes or lose live ones. `ScopeAvailabilityTest` ("offers exactly the
scopes the routers let a permission set use") checks the mirror against the routers themselves
in both directions; it found `configure sites` offering `structures:admin` and role/group
editors missing `users:read`. It never grants access; the per-call
check in `checkWebPermissions()` still runs. `getRequiredPermissions()` may return a nested
list, meaning "any one of these" (used by the blueprint read actions).

### Extra tools
- New package domains use `StatamicMcp::integration()` and `BaseRouter`; see `docs/extending/tools.md`. Use the router's existing approvals/idempotency pipeline rather than adding another executor. Every integration action declares owned scopes and an output schema, and the router implements `authorizeAction()` for exact-record and site authorization. Persist through `persistStatamic()` so the grant and actor are rechecked before saving.
- `IntegrationRegistry` owns both integrations and legacy `ExtraTools` registrations. `registerTool()`/`extra_tools` remain compatibility paths: a domain with no core scope is refused, and an empty `getRequiredPermissions()` requires super. Integration calls instead require a current capability snapshot on both HTTP and stdio. Increment the integration version when semantics change without changing declarations; never retrofit existing consent.
- Keep callback and tool registration state application-local. Two Testbench applications share a PHP process; process-static registrations leak ownership and consent between them. `guidance` is reserved because the installation profile exempts it; an integration must never inherit that exemption.
- `statamic-discover` derives extra tools from `BaseRouter::catalogEntry()` and recommends them only with `discoveryKeywords()`. Third-party discovery runs inside a `try/catch` so a faulty tool cannot break discovery for every client.

### Middleware
- `HandleMcpCors` — Origin validation against app.url and allowed_origins, plus CORS response headers
- `EnsureSecureTransport` — Rejects plain HTTP in production (when `require_https` enabled)
- `AuthenticateForMcp` — Bearer token authentication (Basic Auth removed in v4)
- `RequireMcpPermission` — Validates token scopes and expiry
- `ThrottleMcpCalls` — the `mcp` rate limit, counted per tool call: an `execute_tools` batch costs its call count (Laravel renames duplicate limit keys, so repeating a `Limit` does not weight a request)

### Approvals (V05)
Gated actions over HTTP wait for a person's approval in the Control Panel. The v3
stateless confirmation token is gone; a v3 `confirmation_token` is ignored.
- **ConfirmationActionGate** (`src/Auth/ConfirmationActionGate.php`) — `(domain, action)` → gated? from `confirmation.actions`; `enabled()` is on in production unless configured
- **Approvals** (`src/Approvals/Approvals.php`) — an approval *is* an operation in the OperationStore: `awaiting_approval` = pending, `ready` = approved, `cancelled` = rejected, `executing` onwards = claimed/consumed. Claiming the approval and the write is one atomic transition, so a crash leaves it spent.
- **BaseRouter::executeWithApproval()** — without `approval_id` it records the call (random opaque id, binding over actor, grant, action, site, profile and canonical input; preview with the record's `expected_version`) and answers `APPROVAL_REQUIRED`. With it, the call is authorized again in full *before* the claim; a different call, a changed record (`APPROVAL_STALE`), expiry or rejection runs nothing.
- **CP** (`ApprovalController`, `McpApprovalsPage.vue`, Tools → MCP → Approvals) — only the user the call acts as sees and decides it; decisions are POST with CSRF; **approve needs Statamic's elevated session**, which is what stops a browser agent driving the same CP tab. It proves a fresh re-authentication, not that a human clicked.
- **Users floor:** `ConfirmationActionGate::FLOOR` gates users create/update/activate/assign_role
  even when the config has no `users` key (`'users' => []` is the explicit opt-out). Changing your
  own email or password over HTTP also needs `data.current_password`. The stored preview goes
  through `BaseRouter::withoutSecrets()`; the binding hash still covers the full input.
- **Defaults:** `delete` on every domain, blueprint writes, entry `restore_revision`/`publish_working_copy`. `[]` disables a domain, `*` gates every action. Stdio is never gated (the local operator is the person).
- Tests: `tests/Feature/Approvals/ApprovalFlowTest.php` (binding, CSRF/elevation, expiry, stale, no grant) and `ApprovalConcurrencyTest.php` (process races and crash on file, SQLite, MySQL).
- **Channels** (`ApprovalChannels`, config `approvals.channels`, default `auto`). **Notifiers** (`Contracts\ApprovalNotifier`) only tell: they get a `PendingApproval` (description + CP link, *never the arguments*) and must not offer anything that decides. **Authorities** (`Contracts\ApprovalAuthority`, e.g. Cbox ID CIBA) answer `settle()`, and `Approvals` records the answer through `approve()`/`reject()` — never let an authority transition the operation itself, or the owner binding and single use stop holding. A throwing channel is reported and skipped. Built in: `mail` (site mailer), `relay` (Cbox Relay: mail, web push, webhook event `statamic_mcp.approval.requested`), `cbox_id` (CIBA). The Cbox clients need PHP 8.4, so they are `suggest`, referenced only from `src/Approvals/Cbox/` behind `CboxRelay::available()`/`CboxId::available()`; CI's Code Quality and `cbox-integrations` jobs install them. `approvals.promote_cbox` mentions Cbox Relay/ID in mails and on the page (Sylvester's call: built in, with a little promotion).

### Lifecycle events (V06)
`src/Actions/Events/` + `LifecycleEvents::dispatch()` → `LifecycleObservers` (from the frozen `ObserverRegistry`).
- Built-in routers: `BaseRouter::observedAction()` wraps the handler. `execution.started` is emitted **only there**, after
  authorization and after any approval/idempotency claim, so a refused call (`execution.denied`, from the
  `McpAuthorizer` denial) never looks like an execution. Terminal event is `completed`, or `failed` when the
  envelope says `success: false` or the handler throws; `effects` comes from `writeEffectsSoFar()`. A stored
  result handed back is `execution.replayed`, never a second `started`/`completed`.
- Approvals (`Approvals::emit()`): `requested`, `approved`/`rejected` (`via` control_panel|authority, `reason`
  person|stale), `consumed` after the approved call ran. Emitted after the state change is durable.
- Events carry metadata only (`metadata()`), never arguments, results, descriptions or actor ids. Observers
  cannot veto; a throwing observer is logged and skipped. `BuiltInLifecycleEventsTest` pins order, no content
  and observer failure after a write.

### Resource Policy
Granular resource-level access control configured in `config/statamic/mcp.php`:
- **ResourcePolicy** (`src/Auth/ResourcePolicy.php`) — Glob-based resource allowlists + field deny lists
- **EnforcesResourcePolicy trait** (`src/Mcp/Tools/Concerns/EnforcesResourcePolicy.php`) — Integrated into BaseRouter
- **Per-domain config:** `resources.read`/`resources.write` (glob patterns) + `denied_fields` (field names to strip)
- **Applies everywhere:** Resource policy is enforced in both CLI and web contexts (site-wide admin policy)
- **Field filtering:** Denied fields silently stripped from both input and output

### Authorization Evaluation Order (Web Context)
Steps 2–4 are one decision, `Authorization\McpAuthorizer::denial(McpCall)`, asked by both tools
(`BaseRouter` via `RouterHelpers::describeCall()`) and resources (`AuthorizesResourceAccess`).
Add a gate there, not in one surface, or tools and resources drift apart again.

1. Tool enabled? → `config: tools.{domain}.enabled`
2. Token scope? → `TokenScope: {domain}:{read|write}`
3. Resource allowed? → `ResourcePolicy::canAccess(domain, handle, mode)`
4. Statamic permissions? → `User::hasPermission()`
5. Approval required? → `ConfirmationActionGate` (configurable per domain; defaults: deletes + blueprint writes) → `Approvals` (CP approval, one exact call, once)
6. Field filtering → `ResourcePolicy::filterFields()` on input + output

### Authorization invariants (don't regress these)

A 3.3.0 security audit hardened the tool layer. Keep these when touching routers:

- **An id-addressed action must act on the resource the caller named**, because
  the permission check and the resource policy are keyed on that name. Entry
  actions resolve through `EntriesRouter::resolveEntryInCollection()` (and the
  revision path checks `collectionHandle()`); term update/delete check
  `taxonomyHandle()` like `get` does. A new id-addressed action needs the same
  binding, or a caller allowed on one collection/taxonomy reaches another's
  records.
- **Every content action checks the site it reaches** over HTTP: entries
  (`authorizeEntrySite`/`authorizeResolvedEntry`), terms (`authorizeTermSite`, because
  Statamic's `TermPolicy` only checks the site on create) and globals (Gate on the
  localized variables). `tests/Feature/Authorization/SiteAndFieldPolicyMatrixTest.php`
  is the matrix; a new content domain gets a row there.
- **`resolveResourceHandle()` must name the same resource the handler acts on.**
  In v4 every router names its target with one argument: `handle` (globals,
  structures, blueprints, roles, groups) or `container` (assets, containers
  included). A create takes the new name there too and refuses a `data.handle`
  that differs. `GlobalsRouter`, `StructuresRouter`, `BlueprintsRouter` and
  `AssetsRouter` override it to pin that argument; the default priority list
  would otherwise let an unrelated allowed argument satisfy the policy for a
  denied target.
- **Every built-in action declares its arguments** (`RouterAction` `needs`/`optional`,
  `a|b` for alternatives). That declaration builds the tool's schema (the union of its
  actions' arguments), the action description, the missing-argument error and the
  refusal of any argument the action does not take, reads included. A router must not
  re-check a need itself. `ArgumentNamesTest` holds the vocabulary; a new name is added
  there deliberately, never a synonym.
- **A router's permission check is `getRequiredPermissions()`, and it names
  real Statamic permissions.** `AssetsRouter`'s handlers once re-checked
  invented ones (`create assets`, `edit asset_containers`) and locked every
  non-super editor out (#78). Mirror Statamic's own policy instead —
  `configure asset containers` satisfies every asset action, as in
  `AssetPolicy::before()`, and `copy` needs `upload` like `DuplicateAsset`.
  An unscoped `list` has no handle to check, so it filters per item.
- **Every action is declared once, in the router's `actions()`** as a `RouterAction`
  (`read`, `edit`, `publish`, `delete`, `admin`, optionally limited to resource types). The
  effect decides write mode, token scopes, idempotency, unknown-argument refusal and the
  operation record; the schema's action enum is derived from it. An undeclared action or a
  `resource_type` the declaration does not list is refused before authorization. A declared
  action must reach a real handler (`ActionCoverageInventoryTest`), so no placeholder action
  can sit in a schema.
- **Every built-in action is in the coverage inventory**
  (`tests/Feature/Authorization/ActionCoverageInventoryTest.php`): mode, token
  scopes and a Statamic permission per action and resource type. Its read
  actions are listed by hand, so a new action is treated as a write until it is
  listed there, a second opinion on each declaration.
- **The built-in writes are tested on `statamic/eloquent-driver`**
  (`tests/Integration/EloquentDriverTest.php`, its own CI job; skips locally without
  the driver). Every repository MCP touches runs on the driver there (entries, trees,
  terms, globals, navs, collections, blueprints, assets, revisions, forms). Read back from the tables, not from Statamic's objects. What it found:
  a new `NavTree`'s first save is stored as `[]` by the driver (the router now writes
  the items onto the stored tree and verifies the read-back); the collection tree's
  version hashed a file that does not exist there, so concurrent tree changes were
  never noticed (now the stored tree's `fileData()`, read before planning — not
  `tree()`, which drops ids it cannot find); and an entry's returned `version` came
  from the Blink copy just saved, not the stored row.
- **Every Statamic write goes through `persistStatamic()`**, tree moves
  included. It registers the cache clear before the write, turns Statamic's
  `false` veto into an error and records `write_effects`; a `save()` outside it
  answers success for a write a listener refused (blueprints did, until V08).
- **`statamic-users` must not exceed the caller's own authority:** only a super
  admin grants `super` (in a role or via the flag); attaching `data.roles`
  (user create, group create/update) requires `assign roles`; changing another
  user's password requires `change passwords`. Each write action maps to its own
  Statamic permission (create/edit/delete), and `ScopeAvailability` mirrors that.
- **`manage all mcp tokens` never yields a working credential for another user:**
  `TokenController::regenerate` is own-tokens-only, and widening another user's
  token is capped by the editor as well as the owner.
- **`denied_fields` apply everywhere a value can surface** — output, `list`
  filter keys, and revision snapshots (`HandlesRevisions` filters revision data).
- **Only trusted-local surfaces take server-local input:** `file_path` uploads
  require `isCliContext()`; client-supplied URLs go through `OutboundFetcher`.
- Blueprint `handle`/`namespace` are validated before Statamic builds a path
  (`BlueprintsRouter::validateBlueprintLocation`): no `..`, known namespaces only.
- `ExtraTools` keys the registry by canonical class name so the fail-closed
  rules in `checkWebPermissions()` match `static::class` whatever the spelling.
- `deactivate` revokes the user's tokens and `AuthenticateForMcp` refuses an
  `status=inactive` user on both the bearer and Basic paths.
- **Every `FileTokenStore` mutation runs inside `withMutationLock()`**, and
  `markAsUsed()` reads the record under that lock. Every authenticated request
  rewrites its token to record `last_used_at`; outside the lock that write
  restored the record it had read, undoing a revoke (the token came back and was
  re-indexed), a regenerate or a scope change made meanwhile (#91). A new write
  path needs the same lock. Token files are replaced via `writeYamlFile()` (temp
  file + `rename()`), never rewritten in place, so lock-free readers never see a
  partial file (#89).

### OAuth 2.1 Authorization Server
The addon includes a full OAuth 2.1 authorization server with PKCE for browser-based MCP clients:

- **Dynamic Client Registration**: POST `/mcp/oauth/register` (RFC 7591)
- **Authorization Code Flow**: GET/POST `/{cp}/mcp/oauth/authorize` with PKCE (S256)
- **Token Exchange**: POST `/mcp/oauth/token` with authorization_code and refresh_token grants
- **Token Revocation**: POST `/mcp/oauth/revoke` (RFC 7009)
- **Discovery**: `/.well-known/oauth-authorization-server` and `/.well-known/oauth-protected-resource`

OAuth tokens store `oauth_client_id` and `oauth_client_name` for integration tracking. The dashboard shows an "OAuth" badge and hides the regenerate button for OAuth-created tokens.

### Key OAuth Classes
- `src/Http/Controllers/OAuth/AuthorizeController.php` — Consent screen and approval
- `src/Http/Controllers/OAuth/OAuthTokenController.php` — Token exchange (auth code + refresh)
- `src/Http/Controllers/OAuth/DiscoveryController.php` — OAuth metadata endpoints
- `src/Http/Controllers/OAuth/RegistrationController.php` — Dynamic client registration
- `src/OAuth/Contracts/OAuthDriver.php` — Driver interface (BuiltIn or Database)
- `src/Events/McpTokenSaved.php` — Git automation event for token changes
- `src/Events/McpTokenDeleted.php` — Git automation event for token deletion
- `src/OAuth/Concerns/ValidatesRedirectUris.php` — Shared redirect URI validation

### Storage Drivers
Tokens and audit logs support pluggable storage backends:
- `src/Storage/Tokens/FileTokenStore.php` — YAML flat-file storage (default)
- `src/Storage/Tokens/DatabaseTokenStore.php` — Eloquent/database storage
- `src/Storage/Audit/FileAuditStore.php` — JSONL flat-file audit log (default)
- `src/Storage/Audit/DatabaseAuditStore.php` — Database audit log
- `src/Storage/Tokens/McpTokenData.php` — Immutable DTO for token data

### Git Integration
Token operations dispatch events for Statamic's Git automation:
- `src/Events/McpTokenSaved.php` — Dispatched on create, update, regenerate
- `src/Events/McpTokenDeleted.php` — Dispatched on revoke

## Web MCP Endpoint

This addon supports web-accessible MCP endpoints for browser-based integrations. The web endpoint requires explicit activation. See the configuration reference for customization options.

### Quick Setup

```env
# Enable the web MCP endpoint explicitly
STATAMIC_MCP_WEB_ENABLED=true
STATAMIC_MCP_WEB_PATH="/mcp/statamic"
```

The endpoint will be available at `https://your-site.test/mcp/statamic` with Bearer token authentication, including OAuth-issued tokens.

### MCP Client Configuration

```json
{
    "mcpServers": {
        "statamic": {
            "url": "https://your-site.test/mcp/statamic",
            "headers": {
                "Authorization": "Bearer <your-mcp-token>"
            }
        }
    }
}
```

Tokens are created via the CP dashboard (Tools → MCP → Tokens) with specific scopes.

## Development Commands

### Testing
```bash
# Run all tests with Pest
./vendor/bin/pest
composer test

# Run a specific test file
./vendor/bin/pest tests/BlueprintsScanToolTest.php

# Run tests with coverage
./vendor/bin/pest --coverage
composer test:coverage

# Run tests in watch mode
./vendor/bin/pest --watch
```

**Do not run the suite with `--parallel`.** It is not parallel-safe and there is no
`test:parallel` script for that reason. `Statamic\Testing\AddonTestCase` hardcodes every
Stache store directory — and `PreventsSavingStacheItemsToDisk`'s `dev-null` directory — to
a single shared `tests/__fixtures__/…` path, so ParaTest workers delete and recreate each
other's fixture directories mid-test. The result is ~34 spurious failures (`mkdir(): File
exists`, missing collection YAML) and, when workers collide on the file-store `flock()`
calls, a hang that never terminates. Always use the single-process `./vendor/bin/pest`.

### Code Quality
```bash
# Format code with Laravel Pint
./vendor/bin/pint
composer pint

# Check code formatting without fixing
./vendor/bin/pint --test
composer pint:test

# Run static analysis with PHPStan/Larastan
# The memory limit is required — the default 128M crashes the parallel worker
./vendor/bin/phpstan analyse --memory-limit=2G
composer stan

# Supply chain: licenses must be permissive, SBOM must be current
composer license-check
composer sbom && git diff --exit-code sbom.json
composer audit --no-dev

# Run all quality checks (format + analysis + tests)
composer quality
```

**IMPORTANT**: All code files MUST pass PHPStan Level 9 analysis with zero errors —
and with no `@phpstan-ignore`, no baseline entries, and no blanket `ignoreErrors`
patterns. The config keeps only Statamic-facade-specific suppressions; blanket
patterns like `#Method .* should return .* but returns mixed#` were removed
because they silently disabled level 9 across the whole codebase. Fix the
underlying cause instead. This project maintains the highest code quality standards:

- **Type Safety**: All methods must have proper type annotations (`@param`, `@return`)
- **Strict Types**: All PHP files must declare `strict_types=1`
- **No Mixed Types**: Avoid `mixed` types - use specific array shapes like `array<string, mixed>`
- **Method Signatures**: All method parameters and return types must be explicitly typed

New tool files must include proper PHPDoc annotations:
```php
/**
 * @param  array<string, mixed>  $arguments
 *
 * @return array<string, mixed>
 */
protected function executeInternal(array $arguments): array
```

### Composer
```bash
# Install dependencies
composer install

# Update dependencies
composer update

# Dump autoload files
composer dump-autoload
```

## Architecture

### Service Provider
The main entry point is `src/ServiceProvider.php` which extends `Statamic\Providers\AddonServiceProvider`. The `bootAddon()` method is where MCP server functionality and Statamic integrations should be implemented.

### Testing Structure
- Tests extend `Cboxdk\StatamicMcp\Tests\TestCase` which extends `Statamic\Testing\AddonTestCase`
- Test configuration is defined in `phpunit.xml` with environment variables for Laravel/Statamic testing
- The TestCase base class automatically registers the addon's ServiceProvider

### Addon Registration
The addon is registered through Laravel's service provider discovery mechanism via the `extra.laravel.providers` configuration in `composer.json`.

## Laravel MCP v1.0 Tool Development Guide

**CRITICAL**: This project uses Laravel MCP v1.0 which has specific patterns that MUST be followed exactly.

### Required Tool Structure

All tools MUST extend `BaseStatamicTool` which provides standardized error handling and MCP compliance. Tools use `#[Name]` and `#[Description]` attributes (not methods):

```php
<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Domain;

use Cboxdk\StatamicMcp\Mcp\Tools\BaseStatamicTool;
use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly; // Optional

#[Name('statamic-domain-action')]
#[Description('Clear description of what this tool does')]
#[IsReadOnly] // Optional annotation
class ExampleTool extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'required_field' => JsonSchema::string()
                ->description('Field description')
                ->required(),
            'optional_field' => JsonSchema::boolean()
                ->description('Optional field description'),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function executeInternal(array $arguments): array
    {
        // Tool implementation
        return ['result' => 'data'];
    }
}
```

### Key Differences from the pre-1.0 API

- **Attributes instead of methods**: Use `#[Name('...')]` and `#[Description('...')]` instead of `getToolName()`/`getToolDescription()`
- **Tool extends Primitive**: `Tool` base class provides `name()` and `description()` via attributes or string properties
- **Response objects**: `handle()` returns `Response|ResponseFactory`. Use `Response::structured(array)` for success and `Response::error(string)` for errors
- **BaseStatamicTool wraps this**: `executeInternal()` is the abstract method tools implement; `handle()` and `schema()` are handled by BaseStatamicTool

### Schema Definition

```php
protected function defineSchema(JsonSchema $schema): array
{
    return [
        'field' => JsonSchema::string()
            ->description('Field description')
            ->required(),
        'optional' => JsonSchema::boolean()
            ->description('Optional field'),
    ];
}
```

### Schema Field Types

Available JsonSchema field types:
- `JsonSchema::string()` - Text input
- `JsonSchema::boolean()` - True/false
- `JsonSchema::integer()` - Whole numbers
- `JsonSchema::number()` - Decimal numbers
- `JsonSchema::array()` - Arrays
- `JsonSchema::object()` - Objects

### Required Method Signatures

```php
// Provided via #[Name] and #[Description] attributes — no methods needed
abstract protected function defineSchema(JsonSchema $schema): array;
abstract protected function executeInternal(array $arguments): array;
```

### Error Handling

Use BaseStatamicTool's standardized error methods:

```php
// Success response
return $this->createSuccessResponse($data);

// Error response
return $this->createErrorResponse('Error message')->toArray();

// Not found response
return $this->createNotFoundResponse('Blueprint', $handle)->toArray();
```

### Tool Annotations

Available annotations/attributes:
- `#[Name('tool-name')]` - Tool name (required)
- `#[Description('...')]` - Tool description (required)
- `#[IsReadOnly]` - Tool only reads data
- `#[IsIdempotent]` - Tool can be called multiple times safely

### Important Implementation Notes

1. MCP server configurations and handlers are registered in the ServiceProvider
2. **NEVER override the `handle()` method** — BaseStatamicTool handles execution
3. Tool names use hyphens: `statamic-blueprints`, `statamic-entries` (not dots)
4. All tools must validate token scopes when accessed via web endpoint

### Validation Rules

✅ **DO:**
- Use `#[Name]` and `#[Description]` attributes on tool classes
- Return arrays from `defineSchema()`
- Implement `executeInternal()` (not `execute()` or `handle()`)
- Use `BaseStatamicTool` error response methods
- Include proper PHPDoc type annotations
- Use tool annotations for behavior (`#[IsReadOnly]`)

❌ **DON'T:**
- Define `getToolName()` or `getToolDescription()` methods
- Override the `handle()` method
- Use dot-separated tool names (use hyphens)
- Import or use `ToolResult` or `ToolInputSchema` classes

## CRITICAL: No Hardcoded Templates

**NEVER HARDCODE BLUEPRINT TEMPLATES OR FIELD STRUCTURES** - This is a fundamental architectural principle.

### What This Means
- **NO hardcoded blueprint definitions** in PHP methods like `getBlogFields()`, `getEcommerceFields()`, etc.
- **NO predefined field structures** in any tool that generates blueprints
- **NO template methods** that return fixed field arrays

### Why This Matters
- **MCP Architecture**: Tools provide deterministic data access, LLM provides reasoning
- **User Control**: The LLM (based on user input) defines what fields/structures are needed
- **Flexibility**: Every project has different requirements - no assumptions should be made
- **Separation of Concerns**: Tools validate and create based on input, they don't define content

### Correct Approach
- Tools should **accept** field definitions from user/LLM input
- Tools should **validate** field structures against Statamic schema
- Tools should **create/update** blueprints based on provided definitions
- All field structures come from **dynamic user input**, never hardcoded arrays

### Example - WRONG:
```php
private function getBlogFields(): array {
    return [
        'title' => ['type' => 'text'],
        'content' => ['type' => 'markdown'],
        // ... hardcoded fields
    ];
}
```

### Example - CORRECT:
```php
private function createBlueprint(array $userDefinedFields): array {
    // Validate user input and create blueprint
    return $this->processFieldDefinitions($userDefinedFields);
}
```

**Remember**: The LLM defines WHAT to create, tools handle HOW to create it safely.

## Project Goals

This MCP server aims to improve developer experience for both Antlers and Blade templates in Statamic by:
- Providing autocomplete, validation, and type generation based on blueprints/fieldsets
- Enforcing best practices in Blade templates (avoiding inline PHP, facades, and direct DB calls)
- Promoting use of Statamic tags and components over raw PHP
- Generating fixtures and validating references for testing

## MCP Architecture Principles

This project follows strict separation of concerns between MCP tools, LLM, and prompts:

### MCP Tools (Deterministic Capabilities)
**Responsibility**: Deterministic, reproducible access to data and actions.

**Must Do**:
- Read/validate/serialize Statamic artifacts (blueprints, fields, collections, taxonomies, navigations, forms, globals, users)
- Execute safe operations: list, get, diff, validate, search, resolve-reference, generate-scaffold (copy-safe)
- Return structured responses (JSON/YAML) with schema/types – **never free text**
- Enforce domain rules: "no inline PHP in Blade", "use Statamic tags/components", "antlers/blade tags whitelist"
- Idempotent and side-effect control: only "write" when explicit tool called (e.g., applyBlueprintPatch)
- Include observability: version info, checksum, paths, warnings

**Must Not Do**:
- Generate free-text explanations, guess, prioritize ideas, or conclude without data
- Write to disk without explicit write tool calls
- Make assumptions about project structure
- Return unstructured text responses

### LLM (Reasoning and Advisory)
**Responsibility**: Reasoning, advisory, summarization, suggestions.

**Must Do**:
- Interpret developer intent and convert to safe tool calls
- Compile multiple tool results (e.g., compare blueprints across folders)
- Give recommendations ("use {{ collection:... }} here, avoid facade calls")
- Generate code/markup only with domain rules from tools (e.g., component skeletons)
- Explain validation errors and suggest patches

**Must Not Do**:
- Read files, "find" paths, guess schemas without tools
- Be source of truth for data without tool verification
- Bypass tool validation or security policies

### Prompts (Instructions/Policies)
**Responsibility**: Control and guardrails.

**Must Define**:
- Policy: "In Blade you may only use Statamic tags/components, no PHP or facades"
- Format: "Always call getBlueprints before suggesting field usage"
- Order: discovery → validate → (optional) patch → confirm
- Constraints: "Must not write to disk without explicit confirmation"
- Output contracts: "Suggestions returned as JSON Patch + human summary"

### Security & Quality Standards
- **Least privilege**: Tools limited to /resources/blueprints, /resources/views
- **Dry-run**: All write-tools support dryRun: true with diff/patch
- **Backups**: Automatic .bak/git-stash before write
- **Version awareness**: Report Statamic/Laravel version in every response
- **Rate limiting**: Protect against chat-loops
- **Determinism**: Same input → same output

### Required Output Contract for All Tools

Success response:
```json
{
  "success": true,
  "data": {...},
  "meta": {
    "statamic_version": "6.0.0",
    "laravel_version": "12.0",
    "timestamp": "2025-01-01T12:00:00Z",
    "tool": "tool_name"
  }
}
```

Error response:
```json
{
  "success": false,
  "error": "Human-readable error message",
  "code": "MACHINE_READABLE_CODE"
}
```

### Development Flow
1. **Discovery**: LLM calls read/list tools
2. **Validation**: LLM calls validate tools
3. **Suggestion**: LLM generates patch/changes using tool data
4. **Confirmation**: User explicitly approves
5. **Execution**: LLM calls write tools
6. **Verification**: LLM calls validate tools again

## MCP Tools Architecture

The MCP server is organized around **domain router tools** following the Router Pattern. Each router handles all operations for its domain via an `action` parameter.

### Tool Naming Convention
**Format**: `statamic-{domain}`

Where:
- `domain` = The Statamic concept (blueprints, entries, terms, globals, etc.)
- Actions are passed as a parameter, not encoded in the tool name

### Modern Tool Architecture: Router Pattern

**EVOLUTION**: This project has evolved from 140+ single-purpose tools to a **router-based architecture** for better scalability and maintainability.

#### 🎯 Router Pattern Benefits:
- **Reduced Tool Count**: Group related operations into domain routers
- **Better Organization**: Clear domain boundaries and action routing
- **Simplified LLM Selection**: Fewer tools to choose from, clearer purposes
- **Easier Maintenance**: Single file per domain instead of scattered files
- **Performance**: Reduced overhead and faster tool loading

### Router Tool Structure

Each domain has a **single router tool** that handles all operations within that domain:

```php
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('statamic-blueprints')]
#[Description('Manage Statamic blueprints: list, get, create, update, delete, scan, generate, and analyze')]
class BlueprintsRouter extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'action' => JsonSchema::string()
                ->description('Action to perform')
                ->enum(['list', 'get', 'create', 'update', 'delete', 'scan', 'generate', 'types'])
                ->required(),
            'handle' => JsonSchema::string()
                ->description('Blueprint handle (required for get, update, delete)'),
            'namespace' => JsonSchema::string()
                ->description('Blueprint namespace (collections, taxonomies, globals)'),
            'fields' => JsonSchema::array()
                ->description('Field definitions for create/update operations'),
            'include_details' => JsonSchema::boolean()
                ->description('Include detailed field information'),
            'output_format' => JsonSchema::string()
                ->description('Output format for types action (typescript, php, json-schema)')
                ->enum(['typescript', 'php', 'json-schema', 'all']),
        ];
    }

    protected function executeInternal(array $arguments): array
    {
        $action = $arguments['action'];

        return match ($action) {
            'list' => $this->listBlueprints($arguments),
            'get' => $this->getBlueprint($arguments),
            'create' => $this->createBlueprint($arguments),
            'update' => $this->updateBlueprint($arguments),
            'delete' => $this->deleteBlueprint($arguments),
            'scan' => $this->scanBlueprints($arguments),
            'generate' => $this->generateBlueprint($arguments),
            'types' => $this->analyzeTypes($arguments),
            default => $this->createErrorResponse("Unknown action: {$action}")->toArray(),
        };
    }

    private function listBlueprints(array $arguments): array
    {
        // Implementation for listing blueprints
    }

    private function getBlueprint(array $arguments): array
    {
        // Implementation for getting a specific blueprint
    }

    // ... other action methods
}
```

### Architectural Patterns

#### 1. 🏗️ **Facade Pattern** (for commonly used combinations)

```php
// Uses #[Name('statamic-content-facade')] and #[Description('...')] attributes
class ContentFacadeRouter extends BaseRouter
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'action' => JsonSchema::string()
                ->description('Action to perform')
                ->enum(['content_audit', 'cross_reference'])
                ->required(),
            'filters' => JsonSchema::object()
                ->description('Optional filter conditions to narrow the workflow scope'),
        ];
    }

    protected function executeInternal(array $arguments): array
    {
        return match ($arguments['action']) {
            'content_audit' => $this->contentAudit($arguments),
            'cross_reference' => $this->crossReference($arguments),
        };
    }

    private function contentAudit(array $arguments): array
    {
        // Scans all content for issues across collections, taxonomies, and globals
        // Returns validation issues, missing references, orphaned content
    }

    private function crossReference(array $arguments): array
    {
        // Analyzes relationships and dependencies between content types
        // Returns relationship maps, dependency graphs, integrity checks
    }
}
```

#### 2. 🔗 **Chain of Responsibility** (for prioritized operations)

```php
// Uses #[Name('statamic-validation-chain')] and #[Description('...')] attributes
class StatamicValidationChain extends BaseStatamicTool
{
    protected function executeInternal(array $arguments): array
    {
        $validators = [
            new BlueprintValidator(),
            new FieldValidator(),
            new RelationshipValidator(),
            new SecurityValidator(),
        ];

        $results = ['passed' => [], 'failed' => [], 'warnings' => []];

        foreach ($validators as $validator) {
            $result = $validator->validate($arguments['data']);

            if ($result['critical_failure']) {
                // Stop chain on critical failure
                return $this->createErrorResponse($result['message'])->toArray();
            }

            $results['passed'][] = $validator->getName();
            $results['warnings'] = array_merge($results['warnings'], $result['warnings']);
        }

        return $results;
    }
}
```

#### 3. 🎯 **Strategy Pattern** (for different implementations)

```php
// Uses #[Name('statamic-export-strategy')] and #[Description('...')] attributes
class StatamicExportStrategy extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'strategy' => JsonSchema::string()
                ->enum(['json', 'yaml', 'csv', 'xml'])
                ->required(),
            'collection' => JsonSchema::string()->required(),
            'format_options' => JsonSchema::object()
                ->description('Strategy-specific formatting options'),
        ];
    }

    protected function executeInternal(array $arguments): array
    {
        $strategy = $this->getExportStrategy($arguments['strategy']);

        return $strategy->export(
            $arguments['collection'],
            $arguments['format_options'] ?? []
        );
    }

    private function getExportStrategy(string $type): ExportStrategyInterface
    {
        return match ($type) {
            'json' => new JsonExportStrategy(),
            'yaml' => new YamlExportStrategy(),
            'csv' => new CsvExportStrategy(),
            'xml' => new XmlExportStrategy(),
        };
    }
}
```

### Tool Organization (v2.0)

#### Domain Routers (Core Tools — MCP tool names use hyphens)
- `statamic-blueprints` - Blueprint management router
- `statamic-entries` - Entry CRUD with filtering and publishing workflows
- `statamic-terms` - Taxonomy term management router
- `statamic-globals` - Global set structure and values router
- `statamic-structures` - Structural elements router (collections, taxonomies, navigations)
- `statamic-assets` - Asset management router
- `statamic-users` - User management router
- `statamic-system` - System operations router

#### Agent Education Tools
- `statamic-system-discover` - Intent-based tool discovery
- `statamic-system-schema` - Tool schema inspection

Clients see each router as a `-read` and a `-write`/`-admin` tool. See "Each router is
two tools" below.

#### Workflow Facades
- `statamic-content-facade` - Common content workflows

### Each router is two tools: `-read` and `-write`/`-admin`

A router mixing reads and writes reads as a destructive tool to every client (no
`readOnlyHint` means destructive), so clients ask about every read and nobody can allow
reading alone. `StatamicMcpServer::presented()` therefore serves each router as two
facets of the same class (`BaseRouter::facet('read'|'write')`):

- **Name**: `statamic-{domain}-read`, and `-admin` when any action is `RouterAction::admin()`,
  else `-write`. A router with no write action has no write tool (content-facade).
- **Annotations**: all four hints explicit. Read: read-only, not destructive, idempotent,
  closed world. Write: destructive, not idempotent; `openWorldHint` from
  `writesReachOutside()` (assets, because upload fetches `source_url`).
- **Schema**: only that side's actions in the `action` enum (the description is built from
  the declarations), only resource types an action of that side applies to, and only the
  arguments that side's actions declare. `approval_id`/`idempotency_key` are write-only.
- **Calls**: a read tool given a write action (or the reverse) is refused, naming the
  other tool. The unfaceted router (`$router->execute()`) still runs every action; tests
  use it, `InteractsWithMcp::mcpTool()` picks the facet from the action.

`tools/list` goes through `Mcp\Methods\ListPermittedTools`: a router facet is listed
only when the installation profile allows its kind of action
(`InstallationProfile::allowsAny()`) and, over HTTP, the token holds `{domain}:read` or
the domain's write scope. A hidden tool can still be called and is refused with the
missing scope, never "tool not found".

The profile reads whether an action writes from the declaration (`denial(..., writes:)`).
It used to keep its own read list and refused blueprint `scan`/`types`/`validate` under
`read_only`.

### The searchable catalog is opt-in

`catalog.searchable` (default **false**) moves every tool but `CORE_TOOLS`
(`statamic-system-discover` and the entries and blueprints pairs) behind
`Laravel\Mcp\Server\Tools\ToolSearch` (`search_tools`/`execute_tools`). Off by default
because a client then sees one `execute_tools` tool with no annotations, so it cannot tell
reads from writes, and `Mcp-Name` names `execute_tools` instead of the tool. Claude Code,
Cursor and claude.ai search large catalogs themselves.

It is still fully gated: ToolSearch honours `shouldRegister()`, and `execute_tools`
invokes the tool's own `handle()`. When it is on:

- `execute_tools` yields progress notifications before its result, so the endpoint
  answers as an **SSE stream**. Tests read `streamedContent()` and parse `data:` frames.
- `createContext()` resolves the catalog and the instructions describing it together.
  **If you change the split, the instructions must change with it.**

`DiscoveryTool` derives `listed_in_catalog`/`via_execute_tools` and each router's `tool`
and `write_tool` names from `StatamicMcpServer::presented()`. Do not restate them there.

### CORS and the preflight route

`Mcp::web()` registers GET, DELETE and POST — **not OPTIONS**. The addon therefore
registers its own OPTIONS route alongside it in `registerWebMcp()`. Without it a
preflight 404s before reaching `HandleMcpCors`, so its preflight branch never runs and
no cross-origin browser client can connect — `Authorization` alone already triggers a
preflight, so this was broken for every browser client, not only 1.0 ones.

That route sits **outside** the auth stack on purpose: a preflight carries no
credentials, and answering 401 fails it exactly as surely as 404 did.

`HandleMcpCors` is attached as **group** middleware wrapping `Mcp::web()`, not as route
middleware on it. `Mcp::web()` attaches `ValidateMcpHeaders` to the route itself, and
route middleware appended afterwards runs *after* it — a `-32020` rejection would then
carry no `Access-Control-Allow-Origin`, and the browser would hide both the 400 and its
explanation behind a generic network error. Group middleware runs first, which puts CORS
outermost. **Keep it there.**

Since laravel/mcp 1.2, `Mcp::web()` also attaches `ValidateOrigin`, which answers 403 to
any `Origin` that is not localhost, `app.url` or in `mcp.allowed_origins` — so the
addon's own `statamic.mcp.web.allowed_origins` locked out exactly the browser clients it
was meant to admit. `registerWebMcp()` swaps it **in place** for `ValidateMcpOrigin`,
which also accepts what `HandleMcpCors::allowsOrigin()` accepts, on this endpoint's
routes only. Keep the two lists agreeing.

`HandleMcpCors::ALLOWED_HEADERS` must list every header a client is required to send.
Since protocol 2026-07-28 that includes `MCP-Protocol-Version`, `Mcp-Method` and
`Mcp-Name` — a browser is blocked if it sends a header the preflight did not allow, and
`ValidateMcpHeaders` answers `-32020` if it omits one. **Any new required header must be
added here too.**

### The execute_tools response budget

`ToolSearch` enforces its own output cap from `mcp.tool_search.max_output_bytes`
(library default 65,536), unrelated to this addon's `security.max_response_size`
(default 100,000). It also measures each result as `{content, structuredContent}`, and
our tools populate both with the same envelope, so a payload counts roughly twice.

Left alone, a response the addon returns happily on a direct call comes back as
`OutputLimitExceeded` the moment its tool moves behind the searchable catalog — and
raising `max_response_size` does not help, because it is a different key.

`ServiceProvider::alignToolSearchOutputBudget()` therefore derives the library's value
from ours: `ceiling * 3 + 4096`, or `PHP_INT_MAX` when the ceiling is disabled. A value
an operator set themselves is left alone; only the library's untouched default is
replaced. The decision lives in the pure `toolSearchOutputBudget()` so it can be tested
without re-registering the provider.

**Three, not two** — this is the part that is easy to get wrong. `structuredContent`
holds the envelope and `content[0].text` holds the *same envelope already serialized*,
so encoding the entry escapes every quote and backslash in it a second time. A
quote-heavy 84 KB envelope measures 180 KB: a ratio of 2.14, and worse the more
structured the content. Escaping can at most double the text copy, so `ceiling +
2 * ceiling` bounds one maximum-size response by construction rather than by
measurement.

### Cache hints

laravel/mcp 1.0 lets a response tell the client how long it may be reused
(`Cacheable` attribute, `cacheHints()`). What this server hints:

- `server/discover`, `tools/list`, `prompts/list` — 5 min. Derived from config, so they
  change on deploy, not during a session.
- The blueprint resources — 1 min, via `#[Cacheable]` on the resource class. Short on
  purpose: this addon can edit a blueprint, and an agent holding a stale schema across
  its own edit is the one failure the hint could cause.
- Everything else is left at the library default of "do not cache". **Tool calls are
  never cacheable** — that is what keeps content reads fresh.

**Scope is `private` everywhere, and must stay that way.** These responses are filtered
by the caller's token scope, resource policy and Statamic permissions, so a shared cache
could otherwise hand one caller's view to another.

### Benefits of Router Architecture:
1. **Scalability**: Easy to add new actions without new tools
2. **Maintainability**: Single file per domain reduces fragmentation
3. **Performance**: Fewer tools to load and choose from
4. **Clarity**: Clear domain boundaries and action routing
5. **Testing**: Easier to test complete domain functionality
6. **Documentation**: Single place for all domain operations

### Router Actions Reference

**`statamic-blueprints`** — list, get, create, update, delete, scan, generate, types, validate

`get` accepts a `field` dot path (`page_builder.ContentSection.media`) that scopes the
response to one field or set. A page builder's format spec is proportional to every set
it can hold, so the full response on a real blueprint can exceed the response size limit
at any useful depth; scoping is how a client reaches a deep spec at all. An unresolvable
path lists the valid segments at the level it failed.

**`statamic-entries`** — list, get, create, update, localize, delete, publish, unpublish,
list_revisions, get_revision, restore_revision, publish_working_copy

Entry responses carry a `version` (`EntriesRouter::entryVersion()`: file data, slug, date and working
copy, canonicalized), and single-entry writes accept `expected_version`, checked under a per-entry
cache lock right before the action runs (`withExpectedVersion()`). The lock only serializes MCP
writers; a CP save is caught when it landed before the check. Tree position is not in the version.
Terms and globals do the same through the shared `ChecksResourceVersions` concern: a term's version
is its whole file (all sites), a global set's is one site's variables. A new versioned record type
uses that concern rather than its own lock.

Every write action accepts an optional `idempotency_key` (`BaseRouter::executeIdempotently()`, after
authorization and confirmation). `Actions\Operations\IdempotentWrite` creates the operation record
*before* the write, so a retry always finds it: succeeded replays, failed-no-effect is spent, anything
started but unfinished is `OUTCOME_UNKNOWN` and never runs again. The operation id is derived from actor
+ key only, so a reused key with other input is found and refused. Routers that version a record
override `currentResourceVersion()` so the unknown answer carries it.
`tests/Feature/Actions/IdempotentWriteConcurrencyTest.php` races and kills real processes against both
stores; keep it when touching the flow. Its `mysql` cases (and those of the admission and claim
races) only run when the suite runs on MySQL, as the MySQL CI job does; worker processes open
their store through `tests/Support/operation-store.php`. Locally: a `mysql:8.0` container and
`DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=testing DB_USERNAME=root DB_PASSWORD=password`.

`update` accepts `merge_sets`: when true, a top-level replicator field in `data` is merged
into the stored array by item `id` rather than replacing it, so one section of a page
builder can change without resending the rest. Every item sent must carry an `id`;
removing and reordering still require a full-array write.

**Resolving a blueprint from an unsaved object.** Statamic memoizes resolved
blueprints in Blink, keyed by the object's identity — `entry-{$id}-blueprint`,
`term-{$id}-blueprint`, `globals-blueprint-{$handle}-{$locale}`,
`nav-blueprint-{$handle}`. An **unsaved entry has no id**, so every new entry
shares the key `entry--blueprint`. A web request creates at most one entry and
never notices; this server is long-lived, so a second `create` in a different
collection was handed the first collection's blueprint and silently dropped every
field the two did not share (#52).

`createEntry()` therefore pins the handle — `$entry->blueprint($handle)` — before
reading it. Go through the fluent setter, which calls `Blink::forget($key)`;
resolving straight from the collection would skip the getter and with it the
`EntryBlueprintFound` event, so addon-injected fields would be filtered out
instead — the same bug one layer down. **Any new code path that resolves a
blueprint from an object that is not yet saved needs the same treatment.** Terms,
globals and navs are safe today only because their keys carry a handle that is
already set.

`template` and `layout` are entry **data**, not entry properties: `Entry::template()`
and `Entry::layout()` fall back to `$this->get(...)`, and `fileData()` persists only
`data()`. They need not be blueprint fields, so `EntriesRouter::PASSTHROUGH_DATA_KEYS`
carries them through the `process()->values()` step, which would otherwise drop them.
Keep that list closed — carrying every unrecognised key back would reintroduce the
silent junk writes `reject_unknown_fields` prevents. `parent` is deliberately excluded:
`Entry::parent()` derives from the structure tree, so storing it as data is inert.

`localize` creates an entry's localization in another site via Statamic's
`makeLocalization()`, so the origin is set and untranslated fields keep falling back. It
is a **write** action — declared `RouterAction::edit()`, which is what makes it require
`entries:write` and a write-mode resource policy check.

Date fields are converted once, in `SanitizesFieldData::sanitizeDateValue()`, at every
level of a record. Statamic validates a date in the Control Panel's wire format (ISO 8601
Zulu, or `Y-m-d` when the save format has no time) and `process()` writes the save format as
app-timezone wall clock, so the sanitizer reads a wall-clock value in the app timezone and
converts to UTC before formatting. **Do not add a second pass on top of it.** The one that
used to run on the top level formatted the wall clock with a literal `Z`, which shifted
every time on a non-UTC site, and took a `{start, end}` range for a `{date, time}` object
(3.2.1). The suite runs in UTC, where the shift is invisible, which is why
`tests/Integration/DateFieldRoundTripTest.php` switches to Europe/Copenhagen.

**Field conditions are evaluated server-side.** Statamic evaluates `if`/`unless` only in
the CP's JavaScript, which omits hidden fields from the payload; its PHP `Fields\Validator`
enforces every rule. Content writes therefore validate through
`Mcp\Support\ConditionalFieldsValidator` (with `withConditionValues()` given the record's
full data, so conditions on `template` etc. resolve), which drops the rules of an
**empty** hidden field. A hidden field that carries a value is still validated, because
this server stores it. **Never use `new Statamic\Fields\Validator` or `$fields->validator()`
in a write path** — a conditionally required field would block every write again.

**`statamic-terms`** — list, get, create, update, delete

List `filters` go through `RouterHelpers::validateListFilters()`: blueprint field handles plus
the router's `FILTER_PROPERTIES`, scalar values only. **Never pass a client's filter key to
`where()` unchecked** — an unknown key makes the Stache build a permanent index on that key,
which every later save of the store keeps up to date.

**`statamic-globals`** — list, get, update (global set values with multi-site support)

**`statamic-structures`** — list/get/create for collections, taxonomies, navigations, and sites (via `resource_type` param)

Navigation `create` and `update` share `HandlesNavigations::applyNavigationData()`.
It takes trees in the shape `get` returns (`trees: [{site, items}]`), validates the whole
payload, then writes — and **refuses unknown keys**. Both actions used to drop what they did
not understand and report success, which is how a tree write saved nothing for months (#65).
`configure` is removed in v4; settings go in `update.data`. Collection `move` alone takes
`data.entry` and `data.parent`; collection `update` only changes settings. Navigation and
global-set updates rely on the router's real Statamic permissions, not invented inner checks
such as `edit navigation` or `edit globals`.

**`statamic-assets`** — list/get/create/update/delete/upload/move/copy for containers and assets (via `resource_type` param)

**Every new file goes through `AssetsRouter::storeFile()`**, because that is where Statamic's
`AllowedFile` rule runs. The Control Panel applies it to every upload; the MCP `upload` and
`create` actions once did not, so `shell.php` could be written into a public container. A new
way of adding a file must call `storeFile()`/`storeContent()`, not `makeAsset()->upload()`
directly. `move`/`copy` keep the extension for the same reason.

`upload` with `source_url` fetches through `OutboundFetcher` (below).

### Outbound fetches

`src/Support/Http/OutboundFetcher.php` is the only way this package fetches a URL a client
supplied — CIMD documents and asset imports today. It refuses non-public addresses (both
families, embedded IPv4 included), pins the connection with `CURLOPT_RESOLVE` to the address
it checked, re-checks every redirect and caps the body while reading. **Never call `Http::get()`
on a client-supplied URL**: checking a hostname and then letting the client resolve it again
is the DNS-rebinding hole the CIMD fetch had. Tests inject a resolver or use public IP literals,
so they never depend on DNS; `Http::fake()` bypasses curl, so the pinning itself is only
exercised against a live host.

**`statamic-users`** — list, get, create, update, delete, assign-role for users, roles, and groups (via `type` param)

**`statamic-system`** — system info, health checks, cache management, config access (via `type` param)

**`statamic-content-facade`** — high-level analysis workflows: content_audit, content_validate, cross_reference

`content_validate` is the read-side counterpart to the write-time validation in the
content routers. Routers validate on the way in; `content_validate` sweeps content
that is already stored and reports drift from its blueprint. The two-pass logic lives
in the `ValidatesContentRecords` concern (`src/Mcp/Tools/Concerns/ValidatesContentRecords.php`)
so other routers can reuse it: pass one runs the blueprint's own validation rules,
pass two covers the structural breakage rules cannot express (unknown set types,
keys the blueprint dropped, undeclared option values, missing assets). Navigation
trees are additionally checked for menu items pointing at deleted entries.

**`statamic-system-discover`** — intent-based tool and action discovery

**`statamic-system-schema`** — inspect full JSON schema of any registered tool

## Extending fieldtypes

`src/Mcp/Support/FieldtypeExtensions.php` is an application-local registry with a static API letting a site or addon
teach the server about a fieldtype this package does not ship support for. An unknown
fieldtype otherwise gets no wire-format guidance and no input coercion, so a client
guesses at the shape and the guess reaches a `process()` written for Control Panel input.

- `FieldtypeExtensions::spec($handle, fn (Field $field) => [...])` supplies the
  `_format_spec` a blueprint `get` reports for that fieldtype.
- `FieldtypeExtensions::sanitizer($handle, fn (mixed $v, Field $f, string $path) => ...)`
  coerces or rejects an incoming value before validation and before the fieldtype's own
  `process()`. Throw `FieldFormatException` to reject, and include `$path` in the message.

Both are keyed by fieldtype handle; a later registration replaces an earlier one. The
integration builder additionally enforces unique ownership and freezes it at boot. Register
from a service provider's `boot()`. Documented for users in `docs/extending/fieldtypes.md`.

## MCP Resources

Beyond tools, the server exposes read-only resources (`src/Mcp/Resources/`):

- `statamic://blueprints` — index of every readable blueprint and its URI
- `statamic://blueprints/{namespace}/{handle}` — one blueprint's fields

Resources are a second read surface. `RequireMcpPermission` only authenticates and
defers scope checks "to the tool level", so every resource must run its own gates via
the `AuthorizesResourceAccess` concern: tool enablement, token scope, resource policy,
and Statamic permissions. **Any new resource must use that concern** — without it the
resource hands out data the equivalent tool call would refuse.

A refused, malformed or missing read is **never contents**: the resource calls `refuse()` (or
`readThroughRouter()` sees `success: false`) and throws `ResourceReadRefused`, which
`Mcp\Methods\ReadPermittedResource` answers as JSON-RPC `-32602` with `data.code`
(HTTP 400). A `{"success":false}` body was a successful, cacheable read; `Response::error()` is
-32603/HTTP 500 (#55).

Note: `ResourceLink` content is rejected inside a resource body (it is only valid in
tool results), so resources that reference other resources emit plain URI strings.

## Testing the MCP protocol surface

`tests/Feature/McpProtocolSurfaceTest.php` drives tools through
`StatamicMcpServer::tool()` rather than `execute()`, covering JSON-RPC argument
delivery, response serialization, and the `isError` flag. This works only because
`TestCase::getPackageProviders()` registers `Laravel\Mcp\Server\McpServiceProvider` —
Testbench does not run package auto-discovery, and without that provider
`Laravel\Mcp\Request` receives no arguments, so protocol tests pass while asserting
nothing. Do not remove it.

`tests/Feature/WebEndpointProtocolTest.php` covers the other half: the endpoint driven
the way a real client drives it, over HTTP, through the full middleware stack (CORS,
transport check, bearer auth, throttle, permission gate) and through laravel/mcp 1.0's
`ValidateMcpHeaders`.

That layer had no coverage before 1.0, which is how an entire protocol change could have
broken every client while the suite stayed green. A 1.0 request body carries its protocol
version and client capabilities in `params._meta`, and POSTs must send `MCP-Protocol-Version`
and `Mcp-Method` headers matching the body — plus `Mcp-Name` for `tools/call`, `prompts/get`
and `resources/read`. A mismatch is HTTP 400 with JSON-RPC error `-32020`. The test's `rpc()`
helper builds all of that; use it rather than hand-rolling a request.

Legacy `initialize` clients (2025-06-18, 2025-11-25) still connect and skip header
validation entirely. There is a test pinning that, because it is the compatibility
promise most likely to be broken by accident.

## The Stache is repaired after a write, late

A write asks for its caches to be brought up to date; `BaseStatamicTool::execute()` does
it in a `finally`, once the call is over.

**Repaired, not cleared** (v4, `cache.stache_after_write = repair`). Statamic keeps the
store of the item it saves current, but not indexes elsewhere that depend on the write.
`Mcp\Support\StacheRepair` records Statamic's own events during the call (entry deleted,
collection tree saved, collection/taxonomy/group/role/container saved or deleted) and
fixes exactly those indexes afterwards. The full clear it replaces cost every write ~1 ms
per entry on the site (1.5 s per update at 1,500 entries).

**Do not decide by reading code what a write leaves stale.** That was tried in 3.x and
abandoned after nine review passes each found more. The oracle is
`tests/Feature/Cache/StacheConsistencyTest`: each write runs with no clear, then every index
of every store, as the next request reads it, must equal a rebuild from disk. A new kind
of write gets a row there; a failing row gets a repair in `StacheRepair`. With the repair
off, 13 of its 33 rows fail — that is the control.

Two things it found that reading code would not: `CollectionSaved` fires after the
collection stops reporting itself dirty, so Statamic's own `isDirty('route')` URI update
never runs (every collection save repairs its entries); and a group's deleted index must
be cleared, not rebuilt.

A repair that throws falls back to the full clear. `clear` and `none` remain as modes.

**It runs late**, because clearing mid-call is what broke a live site (#53).
`statamic:stache:clear` goes through Artisan and resets the in-memory stores immediately,
so the rest of the call reads emptied stores — a structured collection's tree came back
empty, Statamic padded it with every entry at root, and a random entry became the
homepage. By the time the `finally` runs, the response is built and nothing further reads
Statamic.

So: **queue with `clearCachesAfterWrite()`, never call `clearStatamicCaches()` from a
write path.** The immediate version exists for the system router's `cache_clear` action,
where the caller asked for it. There is a test asserting no clear lands while a call is
in progress; it fails the moment anything clears inline.

## Blink is per-request; this server is not

Statamic's `Blink` cache is scoped to one web request and filled freely on that
assumption — the request ends, the cache goes away. This server is long-lived, so
without intervention every tool call inherits whatever the last one memoized and
answers with state that was true several calls ago.

`BaseStatamicTool::execute()` therefore resets Blink at the start of every call. That
is the single seam every tool goes through, and it makes each call begin the way a fresh
request would. Nothing durable is lost: Blink holds only what can be read again.

**Reset every store, not just the default.** `Blink::flush()` reaches only the default
store, while Statamic also memoizes in named ones (`entry-uris`, `structure-uris`,
`collection-mounts`, the blueprint repository's `found`/`from-file`). With only a flush,
a long-lived stdio server kept serving a blueprint the Control Panel had changed, and a
collection's old URIs after a route change, until it restarted. The call start swaps in
a fresh `Statamic\Support\Blink` (`StatamicWriteContractTest`:
`each_call_reads_what_another_process_changed_since_the_last`).

This is not hygiene, it is correctness. Three separate bugs were this cache:

- A structured collection's tree is blinked, so the second `create` in a session saw a
  tree predating the first entry and Statamic saved it with **`uri: null`** — the entry
  existed, `findByUri()` missed it, the page 404'd.
- Deleting an entry left blinked term associations behind, so `entriesCount()` kept
  counting it and orphaned terms stayed in listings.
- The unsaved-entry blueprint collision in #52, one layer down, documented above.

Clearing the Stache also masked all of these, which is why they only surfaced when that
clear was removed for #53. **Do not reach for a Stache clear to fix a stale read** — it
resets durable stores mid-request, which is what emptied a live site's collection tree.
Ask first whether the stale value came from Blink.

## Measuring performance invariants in tests

`tests/Stress/LargeDatasetTest.php` guards the token store against going quadratic.
Two rules came out of it failing at random for months:

**Never assert on wall-clock.** It measures the machine, not the algorithm. The same
operations were seen swinging from 6 ms to 710 ms for identical work under load, with a
50-token prune timing *slower* than a 500-token one. Use CPU time (`getrusage()`, user +
system) — a competing process cannot inflate it. Under load average 112 it held within
~5% where wall-clock varied 100x. And watch the floor: a `max($small, 0.01)` guard turns
a scaling comparison into an absolute deadline the moment the small run drops below it,
which is exactly how these tests started failing on busy machines.

**Timing cannot see a small term inside a large one.** Reintroducing the quadratic index
rewrite moved the measured ratio only from 1.35x to 2.12x, because scanning and unlinking
N token files is linear work in both implementations and dwarfs the index writes. A test
that cannot fail is worse than one that fails at random — it reports safety it does not
provide.

Where an invariant is countable, **count it**. `CountingStreamWrapper`
(`tests/Support/CountingStreamWrapper.php`) proxies filesystem calls and tallies writes
per file, so "pruning a batch rewrites the index once, not once per token" is asserted
exactly: the reintroduced bug takes that count from 1 to 50, with no timing involved.
Note this is why `FileTokenStore` scans with `scandir()` rather than `glob()` — `glob()`
bypasses stream wrappers and silently returns nothing under a wrapped path.

## Production-Ready Features

### Advanced Template Analysis & Optimization
**OptimizedTemplateAnalyzer** - Comprehensive template performance and security analysis:

**Performance Detection**:
- **N+1 Query Problems**: Detects collection queries inside loops
- **Nested Loop Analysis**: Identifies deeply nested loops with complexity scoring
- **Excessive Partials**: Warns about performance impact of too many partial includes
- **Missing Pagination**: Detects large collections without pagination
- **Complex Conditionals**: Identifies overly complex template logic
- **Uncached Dynamic Content**: Finds content that prevents full-page caching

**Edge Case Detection**:
- **Recursive Partials**: Prevents infinite loops from self-referencing partials
- **Memory-Intensive Operations**: Detects potentially memory-exhausting operations
- **XSS Vulnerabilities**: Identifies unescaped HTML output risks
- **Infinite Loop Risks**: Detects while loops and unbounded iterations
- **Large Dataset Issues**: Warns about operations that may cause timeouts

**Integration Features**:
- **Integrated into all template tools**: AntlersValidateTool, BladeLintTool, TemplatesDevelopmentTool
- **Severity-based prioritization**: Critical, High, Medium, Low issue categorization
- **Actionable optimization suggestions**: Specific recommendations with code examples
- **Performance metrics**: Complexity scoring and estimated render time impact

### Comprehensive Global Management
**Global Sets vs Global Values** - Clear architectural separation:

**Structure Management (Global Sets)**:
- Blueprint-based field definitions and validation
- Multi-site configuration and localization setup
- Creation, deletion, and structural modifications
- Sample data generation based on field types

**Content Management (Global Values)**:
- Site-specific content editing and updates
- Field-level filtering and partial updates
- Change tracking with before/after comparisons
- Merge vs replace update strategies
- Validation against blueprint field definitions

### Automatic Cache Purging
Writes queue an update of what their change invalidates (the Stache is repaired, the
static cache cleared). Content and structure writes that
can change a rendered page — entries, terms, collections, taxonomies, navigations, global
sets, revisions — queue **stache + static**. Writes that cannot — blueprints, assets,
users, roles, groups — queue **stache** only, since Statamic's own invalidator already
subscribes to `BlueprintSaved` and `AssetSaved`. Collection writes additionally invalidate
their own static URLs directly, because `CollectionSaved` is not in that subscriber list.

**The clear is deferred**, and that matters more than the list above: see
"The Stache is repaired after a write, late". It runs once the response is built, never
mid-call. Queue it with `clearCachesAfterWrite()`; `clearStatamicCaches()` is the
immediate version and belongs only to the system router's `cache_clear` action.

The result is not reported in the response — it is not known until after the envelope is
assembled, and a cache rebuild is not something the caller acts on.

**The matrix is measured on rendered pages** (`tests/Feature/Cache/RenderedCacheMatrixTest.php`):
a site with a layout showing a global and a navigation, a home page listing the blog, posts
showing their tags, and the REST API. Each write is followed by reading every affected URL
with the half-measure static cache warm, then again with the Stache and static cache cold.
With MCP's clear switched off, Statamic's own invalidator refreshes only the written
entry's URL: listing pages, a post showing a renamed tag, globals and navigation on every
page, and old URLs after a slug or route change all stay stale. **The full static clear
is load-bearing; do not narrow it to the record's own URL.** A spy on `Artisan::call`
cannot show this, which is why the matrix renders pages. GraphQL is in the matrix too; its response cache is
invalidated by Statamic's own events, so there MCP's clear is not what makes it fresh.
Mount changes and a renamed mount page are not covered by Statamic's invalidator.

### Performance Optimizations
- **Pagination support** in all content extraction tools
- **Field filtering** in blueprint scanning (`include_fields: false`)
- **Response size limits** to prevent token overflow (`security.max_response_size`, 100,000 bytes by default)
- **Intelligent defaults** for large datasets
- **Optimized Site validation** using `Site::all()->map->handle()->contains()`
- **Collection handle caching** with `Collection::handles()->all()`

## Code Quality Standards

This project maintains high code quality through automated tools:

### Laravel Pint
- **Configuration**: `pint.json` (Laravel preset with custom rules)
- **Purpose**: Automatic code formatting and style consistency
- **Run**: `composer pint` to format code, `composer pint:test` to check without fixing

### Larastan (PHPStan for Laravel)
- **Configuration**: `phpstan.neon` (Level 9 analysis)
- **Purpose**: Static analysis for type safety and bug detection
- **Features**: Statamic-specific stubs and Laravel integration
- **Run**: `composer stan` to analyze code
- **Status**: Zero errors — all files pass Level 9 analysis

### Quality Assurance Workflow
```bash
# Complete quality check pipeline
composer quality  # Runs: pint (fix) + stan + test
composer qa       # The full gate: pint --test + stan + test + license-check + audit
```

### Pre-commit Recommendations
1. Run `composer pint` before committing
2. Ensure `composer stan` passes with no errors
3. Verify all tests pass with `composer test`
4. Use `composer quality` for complete validation

## Quick Reference: Router Pattern Templates

### Domain Router Template

Use this template when creating domain router tools:

```php
<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Routers;

use Cboxdk\StatamicMcp\Mcp\Tools\BaseStatamicTool;
use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('statamic-domain')]
#[Description('Manage domain resources: list, get, create, update, delete operations')]
class DomainRouter extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'action' => JsonSchema::string()
                ->description('Action to perform')
                ->enum(['list', 'get', 'create', 'update', 'delete'])
                ->required(),
            'handle' => JsonSchema::string()
                ->description('Resource handle (required for get, update, delete)'),
            'data' => JsonSchema::array()
                ->description('Resource data for create/update operations'),
            'filters' => JsonSchema::object()
                ->description('Filtering options for list operations'),
        ];
    }

    /**
     * Route actions to appropriate handlers.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function executeInternal(array $arguments): array
    {
        $action = $arguments['action'];

        // Validate action-specific requirements
        if (in_array($action, ['get', 'update', 'delete']) && empty($arguments['handle'])) {
            return $this->createErrorResponse("Handle is required for {$action} action")->toArray();
        }

        return match ($action) {
            'list' => $this->list($arguments),
            'get' => $this->get($arguments),
            'create' => $this->create($arguments),
            'update' => $this->update($arguments),
            'delete' => $this->delete($arguments),
            default => $this->createErrorResponse("Unknown action: {$action}")->toArray(),
        };
    }

    private function list(array $arguments): array
    {
        // Implementation for listing resources
        return ['resources' => []];
    }

    private function get(array $arguments): array
    {
        // Implementation for getting a specific resource
        return ['resource' => []];
    }

    private function create(array $arguments): array
    {
        // Implementation for creating a resource
        return ['created' => true];
    }

    private function update(array $arguments): array
    {
        // Implementation for updating a resource
        return ['updated' => true];
    }

    private function delete(array $arguments): array
    {
        // Implementation for deleting a resource
        return ['deleted' => true];
    }
}
```

### Workflow Facade Template

Use this template for common workflow combinations:

```php
<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Workflows;

use Cboxdk\StatamicMcp\Mcp\Tools\BaseStatamicTool;
use Illuminate\JsonSchema\JsonSchema;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('statamic-domain-workflow')]
#[Description('Execute common domain workflows: setup, import, export, audit')]
class WorkflowFacade extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'workflow' => JsonSchema::string()
                ->description('Workflow to execute')
                ->enum(['setup', 'import', 'export', 'audit'])
                ->required(),
            'config' => JsonSchema::object()
                ->description('Workflow-specific configuration'),
            'data' => JsonSchema::array()
                ->description('Data for the workflow'),
        ];
    }

    protected function executeInternal(array $arguments): array
    {
        return match ($arguments['workflow']) {
            'setup' => $this->executeSetup($arguments),
            'import' => $this->executeImport($arguments),
            'export' => $this->executeExport($arguments),
            'audit' => $this->executeAudit($arguments),
            default => $this->createErrorResponse("Unknown workflow: {$arguments['workflow']}")->toArray(),
        };
    }

    private function executeSetup(array $arguments): array
    {
        // Orchestrate multiple operations for setup
        $results = [];

        // Step 1: Create structure
        $results['structure'] = $this->createStructure($arguments['config']);

        // Step 2: Setup content
        $results['content'] = $this->setupContent($arguments['data']);

        // Step 3: Configure settings
        $results['settings'] = $this->configureSettings($arguments['config']);

        return $results;
    }

    // ... other workflow methods
}
```

### Strategy Pattern Template

Use this template for configurable implementations:

```php
<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Strategies;

use Cboxdk\StatamicMcp\Mcp\Tools\BaseStatamicTool;
use Illuminate\JsonSchema\JsonSchema;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('statamic-domain-strategy')]
#[Description('Process data using configurable strategies')]
class StrategyTool extends BaseStatamicTool
{
    protected function defineSchema(JsonSchema $schema): array
    {
        return [
            'strategy' => JsonSchema::string()
                ->description('Strategy to use')
                ->enum(['strategy_a', 'strategy_b', 'strategy_c'])
                ->required(),
            'input' => JsonSchema::array()
                ->description('Input data for processing')
                ->required(),
            'options' => JsonSchema::object()
                ->description('Strategy-specific options'),
        ];
    }

    protected function executeInternal(array $arguments): array
    {
        $strategy = $this->getStrategy($arguments['strategy']);

        return $strategy->process(
            $arguments['input'],
            $arguments['options'] ?? []
        );
    }

    private function getStrategy(string $type): StrategyInterface
    {
        return match ($type) {
            'strategy_a' => new ConcreteStrategyA(),
            'strategy_b' => new ConcreteStrategyB(),
            'strategy_c' => new ConcreteStrategyC(),
            default => throw new \InvalidArgumentException("Unknown strategy: {$type}"),
        };
    }
}
```

## Configuration

The addon supports configuration via `config/statamic/mcp.php` for:
- Primary templating language (Antlers/Blade preference)
- Blade policy rules (forbidden patterns, preferred approaches)
- Web MCP endpoint settings
- API token configuration
- Rate limiting and audit logging
- Per-domain tool enablement
- OAuth 2.1 settings (driver, TTLs, default scopes, max clients)
- Storage drivers (FileTokenStore/DatabaseTokenStore, FileAuditStore/DatabaseAuditStore)
- Storage paths for tokens, audit, and OAuth data
- Tool env toggles (`STATAMIC_MCP_TOOL_{NAME}_ENABLED`)
- Git automation events for token operations
- `security.max_response_size` — response ceiling in bytes (default 100000, `0` disables).
  Guards the client's context window, not the server; the response is already built when
  it is measured.
- `security.reject_unknown_fields` — refuse writes carrying keys that are not field
  handles **inside a replicator set, grid row, bard set or group** (default true).
  Deliberately not applied at the top level of a record: an entry legitimately carries
  keys that are not blueprint fields (`template` and `layout` are read back by
  `Entry::template()`/`Entry::layout()`, `parent` backs structures), and no allowlist can
  enumerate what every addon adds. `ValidatesContentRecords` scopes its equivalent check
  the same way, for the same reason.
