# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- Writing back the HTML of a Bard field with `save_html` no longer encodes it again. The string a read returns was taken as plain text, so every update of a page builder turned `&amp;` into `&amp;amp;` and `<em>` into visible text, also in nested fields and in items `merge_sets` was not sent. Such strings are now read as HTML; plain text still works, and an inline field refuses several blocks instead of keeping only the first.

## [4.0.3] - 2026-12-16

### Added

- French Control Panel translations for the dashboard, OAuth consent, approvals, tokens and permission labels. A French CP showed raw `statamic-mcp::cp.*` keys. Thanks @florianbouvot (#110).

### Fixed

- Editing an OAuth token's scopes in Tools > MCP no longer leaves it answering 401 `invalid_token`. Changing a token's scopes dropped its consent snapshot, which also held the endpoint the token is bound to. Removing scopes now narrows the snapshot and keeps the grant, so the token works with the scopes left; `mcp:migrate-v4` narrowing a v3 OAuth token gains the same. Adding a scope to an OAuth connection is refused with a message to connect the client again, since that needs the user's consent, and the edit form no longer sends an expiry for an OAuth token, which made every save of one fail. Refresh tokens are still revoked when scopes are removed, so a refresh cannot restore them. (#111)
- `merge_sets: true` refuses a Bard or Grid field instead of replacing it. Only replicator fields merge, and a partial Bard or Grid value silently wiped everything not sent. Nothing is saved when it refuses. (#112)
- Entry ids are strings on the wire with statamic/eloquent-driver's integer entries table, as user ids already were. Every entries read and write returned the integer, which failed the advertised output schema, so clients that validate `structuredContent` (Claude Code) rejected every list and get. `get` and single-entry writes also left out `version`, so `expected_version` could not be used. Collection tree moves compare ids by value, so moving an entry below itself or its descendant is refused there too. Thanks @kevinmeijer97 (#107, #108).
- Entry `get` by `uri` works in structured collections. `Entry::findByUri()` answers the tree's Page there, and reading it as an entry failed with `Call to a member function sites() on null`. Tree moves unwrap it the same way for their duplicate-URI checks.

### Changed

- Requires Statamic 6.44.3 or later. Earlier 6.x releases carry three security advisories (PKSA-kv8k-d3mm-75t4, PKSA-v1vr-p72f-gw6g, PKSA-qprb-cyvr-r8ds), and Composer refuses to install them by default.

## [4.0.2] - 2026-12-05

### Fixed

- OAuth clients can be granted write access. The 401 challenge and the protected-resource metadata named only `blueprints:read` and `entries:read`, clients request what those name, and consent offers only what was requested, so a client such as Amp could never get write, publish, delete or admin access. Both now name every grantable scope except `*`. Consent still preselects only `oauth.default_scopes`, and delete and admin always need an explicit choice.

## [4.0.1] - 2026-12-05

### Fixed

- Control Panel routes are registered once, under `mcp/`. Statamic also registered `routes/cp.php` by convention, so every dashboard, token, approval, config and audit route existed a second time without the prefix (for example `cp/admin` and `cp/tokens`), and `dashboard.enabled = false` did not remove those copies. They kept the Control Panel's authentication and the controllers' own checks.

## [4.0.0] - 2026-12-05

### Added

- PostgreSQL 17 CI coverage on Laravel 12 and 13, including independent-process operation claims, approvals, retention and crash recovery.
- Four native MCP Skills for writing entries, translating localizations, editing page builders and modeling content. `skills/list` and `skills/get` expose static manifests with SHA-256 digests and byte sizes; `resources/read` serves their files. Existing workflow prompts reuse those files and retain authorized live context. Disabled resources or installation profiles refuse skill access; skills never expand a token's grants. Client activation requires host support.
- Fieldset list/get/create/update/delete and installed fieldtype inspection through the blueprint facets. Blueprint edits retain native tabs, sections, imports, prefixes and field references; resolved fields report provenance. Fieldset updates/deletes accept `expected_version`, reject cyclic references and refuse deletion while a readable or hidden consumer still uses the fieldset.
- Entry `get` by exactly one of id, slug or URI within the requested collection/site. Localized reads separate local `data` from authorized inherited `merged_data`, with permission-filtered origin/localization links. Entry creation accepts an explicit collection blueprint; content writes warn about unrecognized top-level keys without disclosing their values.
- Resource catalogs for collections, sites and fieldtypes, and templates for entries, collections, taxonomies and forms alongside blueprints. Authorized handle completions and resource links from successful non-delete writes make records discoverable without granting read access to write-only tokens.
- Personal activity in Tools → MCP, restricted server-side to the current user. Site-wide activity remains separately permission-gated. Native OAuth consent shares scope labels, descriptions and groups with personal tokens; admin, delete and integration scopes need explicit selection. Control Panel, consent and scope copy use English and Danish translation files.
- Client setup for Claude Desktop/Code, Cursor, VS Code, Codex, ChatGPT and Windsurf uses each client's configuration format and supported token/OAuth/stdio modes. One-time filled token snippets are removed when dismissed; shared configuration should not contain secrets.
- Optional SEO Pro reference integration: versioned site/section defaults and redirects, recorded 404 reads/deletes, native report generation and sitemap reads. Native permissions, site binding and resource policies apply; creating redirects also requires deletion authority for matching errors. Site-wide reports require a separate grant and unrestricted policies. SEO field formats use the integration API; commercial addon code is not bundled.
- Permission-filtered local-index search in `statamic-system-read`, with content scopes, native record/site permissions and resource policies applied before paging. Missing indexes are not built by reads; hosted search is refused until complete provider pagination is supported. `reindex` in `statamic-system-admin` uses native drivers and requires approval by default.
- Static cache URL invalidation, queued page warming with inherited pagination queue routing, and Glide clearing. Post-write static modes are `full`, `statamic` and `refresh`; refresh clears before queuing, and unset configuration retains the legacy switch. Native `rules: all` avoids duplicate full clears without mistaking missing URL metadata for deleted HTML files.
- Optional Forms Pro reference integration: native page-path evaluation, versioned Automagic settings and Address format/sanitization, using package-owned scopes and the standard approval/idempotency pipeline. Page-rule writes validate destinations and conditions; rules on protected fields are hidden and cannot be evaluated through MCP. Forms Pro remains separately installed and licensed.
- Forms 2 actions in `statamic-forms-read` / `statamic-forms-write`: form definitions, write-only connector configuration, site-bound submission reads, status/date filters, paged JSON exports, status summaries, spam marking and approved deletion. Submission access has its own scopes, separate from form definitions; denied fields apply on both transports.
- `StatamicMcp::integration()` registers package-owned scopes, domain routers, approval defaults, fieldtype formats and sanitizers, and lifecycle observers. Integration actions use the normal read/write facets, approvals and idempotency over HTTP and stdio, with consent bound to the registered contract and authorization rechecked before persistence. Deferred `Effects` can invalidate static URLs, rebuild named search indexes, repair the Stache and clear Glide images. Legacy `registerTool()` registrations share the same registry without gaining new scopes.
- Project-local client permission migration in `mcp:migrate-v4` and the installer. Exact Claude Code and Cursor CLI rules for the `statamic` server are previewed, backed up and narrowed to read-only auto-approval; ask/deny rules retain both facets. Global rules, wildcard rules and renamed servers need manual review. The installer generates v4 workflow guidance.
- `get` can select result paths with `fields`, returning explicit path/value projections after authorization and denied-field filtering. Oversized list pages stop at record boundaries with `truncated` and a resumable cursor. Blueprint reads advertise Claude's `anthropic/maxResultSizeChars` hint. Saved-write receipts remain bounded even with oversized metadata, and replaying an oversized successful write remains a success.
- Optimistic concurrency for entries. Entry responses carry a `version`; `update`, `delete`, `publish`, `unpublish`, `restore_revision` and `publish_working_copy` accept `expected_version` and refuse with `VERSION_CONFLICT` (nothing saved) when the stored entry changed since, through MCP or not. Two MCP writers with the same version cannot both succeed. Omitting it writes unconditionally as before.
- The same for terms (`update`, `delete`) and global sets (`update`). A term's version covers all its sites, which share one file; a global set's version covers one site.
- Optional `idempotency_key` on every write action. A retry with the same key and arguments replays the first result without writing again; a retry after a call that never reported answers `OUTCOME_UNKNOWN` with the current version and does not write; the same key with other arguments is refused. Kept in the operation store (file or database).

- Approval channels. A waiting approval is announced by mail through the site's mailer, or with [Cbox Relay](https://cboxrelay.com) by mail, web push to the person's browsers and a `statamic_mcp.approval.requested` webhook event; with [Cbox ID](https://cboxid.com) the person can approve on their phone (OpenID CIBA). Notifications carry the description and a link to the Approvals page, never the call's arguments, and never approve anything. Add your own with the `ApprovalNotifier` and `ApprovalAuthority` contracts; see `approvals.channels`.

- `mcp:migrate-v4` plans the token changes for v4 as a dry run and carries them out with `--apply`: a v3 `*` token is revoked, a replaced admin `:write` scope is dropped from a personal token that holds other scopes (an OAuth grant, or a token with nothing else, is revoked). It never adds a scope, acts only on a token unchanged since planning, writes a `0600` journal of scopes before and after (no secrets) before changing anything, and finds nothing left on a second run. `--rollback` revokes before a downgrade the tokens v3 would let publish or delete. UPGRADE.md describes the upgrade and the rollback.
- `mcp:doctor` fails debug mode on an enabled non-local HTTP endpoint, warns when every proxy is trusted, and fails a log channel that writes to stdout when stdio is configured (stdout carries only protocol messages there). Local/testing loopback HTTP is allowed; disabled transports and token-free built-in stdio do not produce spurious warnings. Reports distinguish actionable checks from verification notes and do not probe writes, networks or locks.

- Lifecycle contract: terminal execution events finalize after response sizing and deferred cache work; `approval.consumed` precedes `execution.completed`. Execution metadata adds reason, error code, correlation id, encoded-envelope bytes, cache duration and validated W3C v00 `traceparent`, never arguments, content or actor identity. An expired approval retry emits `approval.expired` once; `request.rejected` covers HTTP 4xx observed by the MCP input middleware. Observer failures cannot veto a call, and delivery is best effort, not durable audit. See [lifecycle events](docs/extending/lifecycle-events.md).

### Changed

- Reduced repeated catalog descriptions while preserving every input/output validation constraint, action argument declaration and read/write annotation. All tools remain directly listed by default; searchable catalog remains opt-in.
- Repeated built-in output-schema fragments share local `$defs` only when doing so reduces their serialized size. Each tool remains self-contained; input schemas and integration-owned output schemas are unchanged.
- `mcp:statamic:install` asks for the HTTP profile when the HTTP endpoint is enabled (`--http-profile=` without a prompt) and saves `STATAMIC_MCP_HTTP_PROFILE`. Non-interactive runs without one fail before changing anything; previously an upgraded site kept an endpoint that refused every call.
- `mcp:doctor` applies the runtime defaults to private-network blocking and input budgets missing from a config published under v3, instead of failing them. Explicitly unsafe or empty values still fail.
- Entry and term list sorting accepts one readable blueprint field or supported property with `asc`/`desc`, rejecting unknown, denied or malformed sort keys before querying. Equal values use an id tie-breaker and cursors bind the sort. `cross_reference` refuses more than 5,000 readable entries and terms instead of returning an incomplete graph with false orphan findings; use paginated `content_validate` for larger validation sweeps.
- File audit pages read one fixed-size snapshot newest-first without the writer lock, retain only the requested page and omit incomplete tail records. Totals still scan the active snapshot, capped at the last 50 MiB; rotated archives are not included. Purge replaces the file rather than truncating an in-progress reader's inode.
- File-token last-used writes are coalesced to at most once a minute. Invalid credentials avoid repeated parsing of an unchanged token catalog; a catalog index remains only a hint and the stored hash is verified. Mutation locking and atomic token-file replacement remain in place.
- The installer merges project-local Claude Code and Cursor configurations, preserves unrelated Cursor rules and refuses malformed JSON. It does not register Claude twice or write unsupported Cline settings. Doctor failures now propagate as installation failures even when configuration was already written. Historical implementation plans move from public `docs/superpowers/` to `historical/superpowers/` without deleting their history.
- The Control Panel uses Statamic 6 UI components for token tables and forms, setup panels, activity filters, alerts and confirmations. Admin and personal tokens share one form. Failed requests remain visible, switching clients cannot show a late response from the previous client, and approval network failures are distinguished from cancelling re-authentication. The frontend builds with Statamic's official Vite and Tailwind integration.
- The scope picker offers collection configurators the entry scopes required by tree reads and moves, and reorderers the entry write scope. These additions follow whether structures are enabled; per-record, site and resource checks remain in force.
- Writes no longer clear the whole Stache by default. A write repairs the indexes it leaves stale outside its own store: term usage after deletion, sibling order, collection URIs and entry/term indexes, and user role/group membership. `cache.stache_after_write` (`repair`, `clear` or `none`) replaces `clear_stache_after_write`; `false` there is still read as `none`. Static caches are flushed after content writes by default; `static_after_write` can select native invalidation or clear-then-queue refresh instead.
- A write that carries an argument the tool does not declare is refused ("The create action does not take published. … Nothing was written. Field values and flags such as published go inside data."). A top-level `published` on entries `create` used to be ignored and the entry saved as a draft with success reported; a misspelled argument name used to read as a missing one.
- OAuth discovery no longer advertises the v3 admin `:write` scopes, which grant nothing in v4. `*` stays advertised; consent expands it to the scopes the user holds.

### Changed (breaking)

- Custom token stores accept an optional atomic `expectedScopes` precondition on `update()`. OAuth drivers expose pending grant metadata independently of access tokens and revoke codes and refresh tokens by owner/client. See UPGRADE for the contracts and downgrade maintenance procedure.
- Entry `get` and writes by id no longer fall back to the default site. Without `site`, `get`, `update`, `delete`, `publish`, `unpublish`, `restore_revision` and `publish_working_copy` act on exactly the entry the id names; with `site` they act on that localization, or answer `NOT_FOUND` if there is none. Before, `update` without `site` wrote the default-site copy and `publish`/`unpublish`/`delete` ignored `site`. The version check, the approval's expected version and the write now resolve the same record, so an approved `publish_working_copy` goes `APPROVAL_STALE` when that localization changes, and one localization's `expected_version` cannot authorize a write to another. An approval names the site of the entry it writes.
- Entry `create` without `data.published` follows the collection's default publish state, as the Control Panel's create form does, instead of always publishing. Without the right to publish it still saves a draft.
- Entry `localize` saves the new localization as a draft unless `data.published` is sent, as the Control Panel does. Before, it copied the origin's published state.
- OAuth grants issued by v3 have no resource binding and are refused by v4. `mcp:migrate-v4 --apply` revokes them and `mcp:doctor` counts them; a v3 refresh token answers `invalid_grant`, so clients start authorization again. A revoke is rechecked under the OAuth lock, so a client authorized again after planning keeps its new grant. A mismatched `resource` still answers `invalid_target`.
- A refused, malformed or missing resource read is a JSON-RPC error (`-32602`, HTTP 400, reason in `error.data.code`) instead of a successful read whose text was `{"success":false}`. Errors are never cached.
- The unauthenticated 401 challenge always names the initial scopes and no longer reads the request body; the exact scope a call needs comes with the 403 `insufficient_scope` step-up. A presented but invalid, expired or unbound bearer token is challenged with `error="invalid_token"`, and OAuth clients are told to authorize again.
- `statamic-system-read` `search` loads and authorizes only the hits a page needs. `total` is exact when `next_cursor` is null and otherwise a lower bound.
- With the searchable catalog on, each call in an `execute_tools` batch counts against `rate_limit.max_attempts`; a batch that would overrun the minute is refused whole.
- Require Statamic ^6.44 and Laravel MCP ^1.3. Form fields use Forms 2's stored sections/pages in `data.fields`. The `forms` blueprint namespace is no longer exposed: saving a Forms 2 form removes its legacy blueprint. Submission deletion returns a receipt, not the deleted field values.
- OAuth requires the endpoint's `resource` on authorization and code/refresh exchanges, binding that audience through access and refresh tokens. Unbound legacy OAuth grants require new consent; personal tokens are unchanged. Authorization responses include `iss`. HTTP challenges advertise required scopes, and missing scopes fail with 403 `insufficient_scope` before dispatch, including the full `execute_tools` batch. CORS exposes that challenge to browser clients. Protected-resource discovery advertises minimal initial reads; DCR accepts `web` and `native` application types with unchanged redirect safety.
- `statamic-discover` replaces the separate discovery and schema tools. Catalog entries, recommendations and action enums reflect the caller's scopes and installation profile; an optional system inventory uses authorized, paginated router reads. Server instructions describe the contracts without advertising unavailable tools.
- The generic `statamic_agent` and `statamic_contract` prompts are replaced by `write_entry`, `translate_entry`, `edit_page_builder` and `model_content`. They accept task arguments, embed authorized live blueprint formats and entry content, and offer permission-filtered collection, blueprint and site completions. Prompts never save content or promise a dry-run API.
- Record writes return the saved record and its opaque `version`; deletes return the last record snapshot. Collection moves return the saved tree and the settings the caller may see, without requiring a read scope after saving. Asset copies and configuration snapshots obey denied-field policy. User identifiers are strings for both file and Eloquent users. Every built-in tool advertises an output schema covering its result variants, error envelope and reduced successful write responses.
- Framework versions are reported only by `server/discover`, in `_meta["statamic-mcp/versions"]` when `security.expose_versions` is enabled. They no longer appear in tool metadata or system `info`; stored-record concurrency versions are unchanged.
- Lists use `items`, `next_cursor` and `total`, with deterministic ordering and an authenticated opaque cursor instead of `offset`. Configuration catalogs and entry revisions are paginated too. Cursors are tied to the query, permit changing `limit`, and never replace per-call authorization. `content_validate` pages its record stream with the same cursor contract while keeping `findings` and `summary`. Blueprint catalogs preserve identical handles in different namespaces, include taxonomy-specific blueprints and filter denied handles before counting or paging.
- Tool failures set MCP `isError` and return one `error` object with `code`, `message`, and optional `field`, `valid_values` and `hint`. Codes come from a closed enum; missing records, validation, permissions, missing scopes, approvals, version conflicts and uncertain writes remain distinguishable. Clients must read `error.code` instead of `data.code` or `errors`. Near-miss handles suggest up to three readable resources, never resources hidden by scope, permissions or policy. Unexpected exceptions are handled centrally and hide diagnostics in production, with a correlation id for server-side investigation.
- Structures `configure` is removed; `update` handles settings, including collection `structure` and `orderable`. Collection tree moves now use the explicit `move` action with `data.entry` and `data.parent`; `update` refuses tree mutations. Existing move permissions, scopes, resource policies and idempotency still apply. Navigation and global-set updates no longer re-check nonexistent Statamic permissions after the router has authorized the call.
- The 3.7 `statamic-forms` router is now `statamic-forms-read` / `statamic-forms-write` on Forms 2. Form settings are `title`, `store`, `honeypot`, `fields` and `connections`; email notifications are the `email` connection. Settings added with `Form::appendConfigFields()` are refused, and deleting a whole form is no longer an MCP action (delete it in the Control Panel). Tokens need `submissions:read`/`submissions:delete` for submission data.
- System `config_set` is removed. MCP cannot change its own tool configuration at runtime; edit the site's configuration files instead.
- Each tool is now two: `statamic-{area}-read`, which only reads, and `statamic-{area}-write` (entries, terms, globals, assets, forms) or `statamic-{area}-admin` (blueprints, structures, users, system), which changes the site. `statamic-content-facade-read` has no write tool. Every tool carries all four behaviour hints. A client rule (`mcp__statamic__*-read` in Claude Code, `Mcp(statamic:*-read)` in Cursor CLI) allows reads; approve `statamic-discover` separately. A read tool lists only read actions and no write arguments; a write action sent to it is refused with the name of the right tool. Client permission rules naming the v3 tools must be updated.
- One name per argument across every tool, and each action declares what it reads (`needs` and `optional` on `RouterAction`). A missing argument is refused with its name; an argument the action does not take is refused with the ones it does, for reads as well as writes, where v3 silently ignored it. Renamed: entries `version` → `revision_state`; globals `global_set` → `handle`; blueprints `collection_handle`/`taxonomy_handle` → `collection`/`taxonomy`; asset containers `handle` → `container`; asset `filters.folder` → `folder`; structures `config` → `data`. A create names the new resource in `handle` (`container` for assets), and `data.handle` may only repeat it, so the resource policy and the handler always read the same name. The unread `filters` on users, structures and content-facade is removed. See UPGRADE for the full table.
- `tools/list` shows only the tools the token's scopes and the installation profile let the caller use. A hidden tool can still be called and answers with the scope it needs.
- The searchable catalog (`search_tools`/`execute_tools`) is off by default: every tool is listed. Turn it on with `STATAMIC_MCP_SEARCHABLE_CATALOG=true` for a client without its own tool search.
- `resource_type` is required where a tool has several kinds of resource (assets, structures, users) and gone where it had none. `statamic-discover` describes the tools from their declarations: actions, resource types and arguments per tool.
- Tools from other packages declare their actions in `actions()` as `RouterAction::read()`, `edit()`, `publish()`, `delete()` or `admin()` instead of `getActions()`. The declared effect decides scopes, write mode and approvals; an action's name no longer does, so a `purge` or `send` action is no longer checked as a read. An undeclared action, or a `resource_type` the action does not apply to, is refused with the valid choices. A v3 router that still declares `protected function getActions()` is refused with this explanation when registered, instead of a PHP fatal error at boot; `BaseRouter`'s public action summary method is now `actionSummaries()`.
- `statamic-structures` no longer offers create, update, delete or configure for sites, which only ever answered "not supported"; `configure sites` alone no longer offers `structures:admin`.
- Retire `content:read` and `content:write`. No tool ever asked for them, so they granted nothing in v3 either; they are no longer offered, advertised or part of the presets and the default OAuth scopes. `mcp:migrate-v4 --apply` drops them from personal tokens; OAuth grants issued by v3 are revoked and authorize again (see below).
- A list `filters` key must be a field handle of the collection's or taxonomy's blueprints or a named property (`id`, `slug`, `title`, `published`, `status`, `date`, `uri`, `parent`, `origin` for entries; `id`, `slug`, `title`, `uri` for terms), with a scalar value. Anything else is refused with the valid keys. An unknown key used to answer an empty list and leave a permanent Stache index behind, which every later save kept up to date.
- Relationship fields take references that exist. A `terms` field takes term slugs (`taxonomy::slug` when it spans several taxonomies), an `entries` field takes ids of entries in its collections, a `users` field takes user ids; anything else is refused with the existing values. A UUID in a terms field used to create a junk term, also for a token without `terms:write`.
- Users `create`, `update`, `activate` and `assign_role` need a person's approval over HTTP by default, like `delete`. A config without a `users` key gets this too; `'users' => []` turns it off. Changing your own email or password over HTTP needs `data.current_password`. Approval records and the Approvals page show `[hidden]` for passwords and other secrets.
- Editing a token keeps it within `security.max_token_lifetime_days`: `clear_expiry` is refused while a cap is set and a later date is brought back to the cap. An OAuth token's expiry cannot be edited.
- Errors in OAuth authorize before the consent screen (unknown scope, missing PKCE, wrong response type) show an error page and are no longer redirected to the client's `redirect_uri`.
- `AuditStore::query()` takes an `$actor` filter (`user:{id}` or `cli`). A custom audit store must accept it.

- Split publishing and deleting out of the write scopes. `entries:write` now covers create and update; publishing needs `entries:publish`, including `data.published: true` on create/localize and any publication flag on update. Deleting needs `entries:delete`, `terms:delete` or `assets:delete`. Existing write tokens keep editing and answer a missing-scope refusal for the rest. Admin domains use `:admin` for delete.
- Stop treating `*` as a wildcard. Full access is expanded to the scopes the user holds when a token is issued, so it never grows to cover scopes added later. A v3 token carrying `*` is refused and must be approved again; its OAuth refresh token answers `invalid_grant`. `mcp:doctor` counts the tokens affected by both changes.
- Give the admin domains their own scope: `structures:admin`, `blueprints:admin`, `users:admin` and `system:admin` replace the `:write` scopes there. A token holding a replaced scope is refused with a message naming its replacement, and its OAuth refresh answers `invalid_grant`.
- `mcp:statamic:install` now guides an upgrade too: on an existing installation it keeps the config, asks for and saves the stdio profile, runs migrations, shows the `mcp:migrate-v4` plan for the tokens v4 affects with an offer to apply it, and ends with `mcp:doctor`.
- Route tool and resource authorization through one decision, `McpAuthorizer`. A resource refused for a missing Statamic permission now answers `Permission denied: Cannot get blueprints` like the matching tool call.
- Tools other packages register in a domain with no scope of their own are refused for every token; v3 let a `*` token reach them.
- Replace the confirmation token with approvals in the Control Panel. A gated action (by default every delete, blueprint writes, entry `restore_revision`/`publish_working_copy`, user account changes and system `reindex`) over HTTP answers `APPROVAL_REQUIRED` with an `approval_id`; the person the call acts as approves it under Tools → MCP → Approvals, confirming it is them with Statamic's elevated session, and the client repeats the call with `approval_id`. An approval covers that exact call once, expires after `confirmation.ttl` (now 900 seconds), and stops holding if the record changes. `confirmation_token` is no longer accepted. The model could answer the old token itself; a person now has to approve.

### Security

- Entry `create`, `update` and `localize` over HTTP keep the author as the Control Panel does for a caller without the collection's "edit other authors" permission: `create` makes the caller the author and `update` keeps the stored one, whatever `data.author` says.
- Reauthorize entry, term and global snapshots before approval/idempotency replay, including site and entry-author restrictions on deleted-record receipts. Navigation writes authorize every supplied site's tree before saving anything; reads and stored receipts omit inaccessible trees.
- Token migration inspects pending OAuth codes and refresh tokens independently of access tokens and revokes unsafe owner/client grants across rotation. Scope narrowing compares the planned scopes atomically with the store mutation, so a concurrent removal cannot be undone.
- Blueprint denied-field filtering covers full definitions, selected subtrees, lists and format specs, including configuration defaults embedded by prompts. Localization honors an explicit `data.published=false`, including when the source is published and the caller could publish.
- One caller can no longer fill the operation store and block everybody's approvals and keyed writes: over HTTP each actor may have an eighth of `operations.max_records` (32 by default) open and hold half of it in total (finished keyed writes keep a slot for the retry window), and gets `OPERATION_LIMIT` past that; stdio is not rationed; and a full store prunes expired records before refusing.
- Registered OAuth clients that are never authorized are removed after `oauth.unused_client_ttl` (default one day) and stop counting toward `oauth.max_clients`, so anonymous registration can no longer keep real clients out for 30 days.
- A client metadata document's `logo_uri` is shown only over https on the `client_id`'s own host. Why a metadata document could not be fetched is logged, not shown.
- Failed bearer attempts are limited per credential (5 a minute) and per address (30 a minute), and a valid token always gets through, so a stale client behind a shared address no longer locks out everyone there.
- The `mcp` auth guard refuses deactivated accounts and v3 `*` tokens, as the MCP endpoint does.
- An OAuth refresh issues only the scopes the user can still exercise.
- `mcp:doctor` counts tokens that outlive the lifetime cap and tokens carrying a retired content scope, and warns when approvals are on but Statamic elevated sessions are off.

- Keep term actions to the sites the user may access. Statamic's `TermPolicy` checks the site only on create and the Control Panel relies on its site selector, so an editor limited to one site could read and change terms in another through MCP.
- Require durable audit admission before registered writes, independently of telemetry and the legacy logging flag. Custom audit drivers must implement `DurableAuditStore`; SQL admission refuses uncommitted caller transactions.
- Serialize audit append, rotation and purge across processes. Flush durable writes, preserve interrupted tail evidence, and paginate without loading the complete history into memory.

- Persist encrypted recovery identity before preparing a write. Bind it to the handle and request, preserve it on unknown outcomes, and refuse missing or corrupted intent before execution. Raw input and credentials are not retained. Add `mcp:inspect-operation` for read-only local recovery inspection.

- Serialize complete file-token mutations, including usage timestamps and revocation. Atomically replace token files and refuse failed deletions; a concurrent last-used update cannot recreate a revoked credential.

- Expose explicitly consented registered read actions through HTTP, stdio and tool search. Stdio requires a configured v4 token; catalog visibility and invocation recheck native site permissions.
- Run registered actions under their verified native Statamic actor, restoring ambient authentication after success, failure and nested calls. Freeze registries after deferred addon boot registration.

- Require server-issued prepared handles for writes in the registered-action executor. Add bounded operation admission, safe expiry cleanup and capacity repair; unknown or pruned handles never recreate a write.
- Register the stdio server even when Laravel HTTP routes are cached; honor registered addon scopes in OAuth defaults.
- Reject expired refresh-token replays before grant revocation in both storage drivers.
- Add isolated, typed execution and grant lifecycle observations; credential rotation does not masquerade as grant revocation. Legacy Git listener failures cannot veto an already persisted token change.
- Bound HTTP/stdio JSON before decoding, preserve fragmented stdio frames, and apply configured tool input budgets.
- Bind OAuth consent to the displayed scope/capability definitions, authenticated user, session, client and PKCE. Reject missing, expired, tampered or reused consent; an empty selection never grants all scopes.
- Persist registered-action consent and a stable grant identity through file/SQL token stores, OAuth refresh, secret rotation and storage import. Adding or changing an integration does not expand old grants; changed scopes require renewed consent.
- Show registered integration scopes in the Control Panel and OAuth picker. Personal-token creation uses the displayed capability snapshot; scope updates discard old capability consent rather than silently expanding it.
- Require custom token and OAuth storage drivers to preserve the new optional capability snapshot arguments and fields.

- Refuse forced cascading deletion of nonempty collections and taxonomies. Delete entries/terms explicitly first; a rejected parent deletion preserves its blueprints.
- Keep runtime extension registrations within their application container instead of sharing them across the PHP process.

- Require an explicit HTTP/stdio installation profile. Read-only and editor profiles reject sensitive domains and unsupported actions; editor writes are limited to unpublished entries.

- Remove Basic Auth, including the legacy enable flag. Use scoped Bearer tokens or OAuth. The HTTP MCP endpoint now requires explicit activation.
- Require custom OAuth drivers to implement user-wide grant revocation, including orphan refresh tokens and pending authorization codes.
- Authorize global values against their concrete Statamic site policy.
- Enforce entry publish permissions on status updates and working copies, and authorize localized entries and revision actions against their actual site and author. Reject entry list reads from inaccessible sites.
- End OAuth refresh access when scopes or expiry change, revoke orphan grants on user deactivation, and detect replay across the refresh chain. Rotated tokens retain the original grant expiry. Multi-node deployments must use a shared, lock-capable `oauth.lock_store`.
- Restrict user data to profile/blueprint fields and omit authentication secrets. Reject disallowed browser origins before executing a request; require HTTPS even when older published configuration omits the setting.
- Limit outbound downloads while cURL receives bytes, preserving DNS pinning and SSRF checks.
- A global set `update` with a stale `expected_version` in a site the user may not access answered `VERSION_CONFLICT` with that site's current version before the site check. The site is now checked first, and an unfinished retry no longer reports the version either.
- Refuse a user `update` to an email another user already has, as Statamic's `UsersController` does. On the file driver users are stored by email, so the save overwrote that account (a super admin's included).
- Asset `upload` and `create` apply the container's validation rules (e.g. `image`, `max:2048`) to the new file, as a Control Panel upload does, on top of `AllowedFile`.

### Fixed

- The `read_only` installation profile refused blueprint `scan`, `types` and `validate`, which only read.
- Users who may edit roles or user groups are offered `users:read`, which the role and group reads need.
- `forms:read` is back in the default OAuth scopes (`oauth.default_scopes`), as in v3; it was lost in a merge.
- A resource read that failed on the server answered -32602 (invalid params) like a refusal. Only not-found, forbidden, missing-scope and validation refusals are -32602 now; any other failure is -32603.
- A write that landed but whose response was over `security.max_response_size` was reported as a failure, so a retry wrote it twice. It now answers success with the record's identifying fields and `response_truncated: true`.
- The MCP Admin page answered 500 when `STATAMIC_MCP_RATE_LIMIT_MAX` (or another number) came from `.env` as a string in a config published before v4.
- `content_validate` failed on a site without taxonomies, and on an unknown or denied taxonomy or collection; it now validates nothing there.
- The activity log's user filter never matched. It now filters on the server by user id (or CLI), so pages and totals are right, in both audit stores.
- The admin token list offered Regenerate on other users' tokens, which the server refused. Deleting or regenerating a token, loading the activity log and loading a client configuration now show the server's error instead of reporting success or nothing. "Never expire" is no longer offered when tokens must expire.

- OAuth on a non-default port. The authorize endpoint left the port out of the resource it expected and refused the one the protected-resource metadata advertised (`Invalid resource parameter`), so Claude Code and every other client failed on `php artisan serve`, Docker on 8080 and similar.
- Error responses are no longer discarded by MCP SDK clients. The output schema typed `data` as an object, while a failure carries `data: null`; the official SDKs validate failures against the schema too and replaced every error with `-32602`. `data` is now `object`, `array` or `null`.
- Store navigation trees on `statamic/eloquent-driver`. The driver saves a new tree as empty, so a navigation `create` or `update` with a tree reported success and stored no items; the items are now written onto the stored tree and read back, and a tree that does not read back as sent is an error.
- Notice a concurrent change to a collection tree on a database repository. The check hashed a tree file that only the Stache has, so on `statamic/eloquent-driver` it compared nothing and a move could overwrite another writer's tree. It now compares the stored tree, read before the move is planned and again before saving.
- Return the entry `version` a following write accepts on database repositories. It was taken from the instance just saved, which lacks the columns the database fills, so `expected_version` from a write answered `VERSION_CONFLICT`.
- Start every call from fresh state in all of Statamic's Blink stores, not only the default one. A long-lived (stdio) server kept a blueprint changed in the Control Panel, and a collection's old URIs, until it was restarted.
- Apply collection `route` on `create` and `update`. It reached Statamic's getter, so the route was never changed although the call reported success. Both actions apply supported settings and refuse unknown keys. `update` supports `sort_dir`, `structure` and `orderable`; the former `configure` action is removed.
- Refuse a top-level `slug` on entry `update` instead of ignoring it; the slug goes inside `data`, as the schema says.

- Report a blueprint write that a `BlueprintCreating`, `BlueprintSaving` or `BlueprintDeleting` listener refused as refused. `create`, `update`, `generate` and `delete` answered success although Statamic saved nothing, and a refused `update` left the changed blueprint in memory for the rest of the request.
- Report moves in the collection tree (an entry `update` or `create` with `parent`, a collection `move`) with `write_effects` and `retry_requires_reconciliation` when they fail, as other writes already did, and register their cache clear before the tree is touched. A failing move after a saved edit now reports the edit as `committed` instead of hiding it.

- Preserve committed operation effects when final output filtering fails. Audit/exporter/fallback logger failures after a write cannot turn its stored success into a retryable failure; legacy tool envelopes report unavailable outcome audit separately.

- Respect configured input budgets for registered actions, including 10 MiB asset uploads. Align encrypted result storage with output validation for deep and Unicode-heavy content.

- Verify asset file placement after native moves, and report an unknown outcome if the filesystem did not move the file.

- Respect Statamic save/delete vetoes on entry, term, global, user, role, group, asset and structure writes; isolate entry candidates from live repository objects.
- Register cache cleanup before content writes, report failed cache command exit codes, and preserve successful outcomes when completed calls exceed the duration budget.
- Allow editors to restore revisions as drafts or working copies without requiring publication rights, matching Statamic's control panel.
- Use Statamic's actual role and user-group permissions for all corresponding MCP operations, including non-super administrators.
- Asset `move` refuses a destination that already holds a file ("An asset already exists at …", as `copy` does) instead of overwriting it. v3 overwrote it silently.
- A write result too large to keep for replay (over 1 MiB) is replayed as `{response_truncated: true, note}`, which matches the write tools' output schema.
- Collections and taxonomies on Statamic's default blueprint (no saved blueprint file) work in `statamic-blueprints-read`, the blueprint resources, the workflow prompts and blueprint completion. Prompt errors are plain text.
- `/mcp/oauth/register`, `/token` and `/revoke` have separate rate-limit buckets; token exchange and refresh no longer use up the registration limit.
- Tool output schemas compile under strict Ajv (`strictRequired`). Prompts and resources have their own titles.
- `mcp:statamic:install` fails when `migrate` fails instead of reporting success. An upgrade passes `--force` to `migrate` without overwriting configuration or client files, and a database operation store counts as needing migrations.
- The installer merges into an existing `mcpServers.statamic` stdio entry (command, args and the stdio profile only; extra env such as `STATAMIC_MCP_STDIO_TOKEN` stays), leaves an HTTP (`url`) entry alone, saves a `.pre-mcp-v4` backup and writes atomically. Its summary reports only what the run did, and declined client-rule changes point to `mcp:migrate-v4 --apply`.
- `mcp:migrate-v4 --rollback` revokes tokens holding `forms:write`, which v3.7 lets delete forms with all their submissions. `mcp:migrate-v4` reports the applied steps when the journal cannot be updated after tokens changed. Migrating client permissions keeps the settings file's own mode (the backup stays 0600), and a narrow step names every scope it removes.
- Approval lists accept `assign-role` as an alias of `assign_role`; `mcp:doctor` warns when an explicitly listed `users`, `forms` or `system` list leaves a built-in floor action ungated, and applies the runtime's file-store defaults in the multi-node check.
- Control Panel: the Activity tool filter lists every tool and registered action by the name calls are recorded under, and a third-party tool that fails to build no longer takes the admin page down; and the status filter and badges cover every recorded status. The filters no longer show blank "All …" rows. The approvals badge shows the exact count. The Approvals page keeps offering notifications when the browser already holds a push subscription (it may belong to another CP user or have been dropped by the server) and reuses it when enabling, hides the notification offer without web push and confirms a reject. Delete is offered on other users' tokens only with both `revoke mcp tokens` and `revoke all mcp tokens`, as the token API requires. The System tab's tool count matches what clients are offered. The scope picker and consent page no longer rely on `Object.groupBy`.
- The Approvals page and dashboard badge no longer poll Cbox ID or decrypt other users' approvals; an answer given on the phone is recorded when the agent retries the call.
- Term `create` wrote into the default site whatever `site` named, after checking the user's access to the named site. It now writes the named site's localization and seeds the default site with the same values, as the Control Panel does, and refuses a site the taxonomy is not in.
- Term `update` stored `data.slug` as a data key and never renamed the term. The slug is now validated like the Control Panel (required, slug format, unique in the taxonomy and site) and set on the term; a localization takes its own slug only when the blueprint's slug field is localizable.
- A term created without a slug is slugged from its title in the language of its site (`Über` becomes `ueber` in a German site), as Statamic does.
- Global set `list` required `configure globals`, so an editor allowed on one set could get and update it but not list it. Like Statamic's `GlobalSetPolicy::index`, it now needs no fixed permission and lists only the sets the user may edit in the requested site.
- Global set `get`/`update` and navigation `get`/`update` refused users holding only `configure globals` or `configure navs`, which Statamic's policies admit to every set and navigation. A navigation `get` also accepts `edit {handle} nav`, like `NavPolicy::view`, and such editors are offered `structures:read`.
- A new user password (`create`, `update`) is checked against the site's `Password::default()` rule, as Statamic's Control Panel does, instead of only a length of 8. Laravel's default rule is still 8 characters.
- A user may `update` their own profile without `edit users`, as Statamic's `UserPolicy` allows; roles, groups and super stay out of reach, and their own email or password still needs `data.current_password` over HTTP. The token still needs `users:admin`.
- User `update` with `data.super: false` removes super admin status instead of ignoring it. As in the Control Panel only a super admin may, and never from themselves.
- Asset `create` and `update` validate `data` against the container's blueprint and store it processed by the fieldtypes, as the Control Panel does; an invalid value is refused with `VALIDATION` and nothing is saved. `create` checks only the fields it is given. Keys the blueprint does not define are stored as given.
- Asset `copy` leaves out fields marked `duplicate: false` and records `duplicated_from`, as Statamic's Duplicate action does.

## [3.7.0] - 2026-11-26

### Added

- **`statamic-forms`: create forms and change their settings** (#100, thanks @SteJW). Until now a form could only have its fields edited, through its blueprint. The new router lists, reads, creates, updates and deletes forms, covering the settings the Control Panel's *Configure Form* screen edits: title, honeypot, whether submissions are stored, email notifications, and any settings an addon registers with `Form::appendConfigFields()`. `update` changes only the keys it is sent; unknown keys are refused. It requires Statamic's `configure forms` permission and the new `forms:read`/`forms:write` token scopes; `delete`, which also removes the form's submissions, goes through the confirmation gate. Toggle it with `STATAMIC_MCP_TOOL_FORMS_ENABLED`, and restrict it per form with `tools.forms.resources`. It is reached through `search_tools`/`execute_tools`. Submissions are not exposed.

### Fixed

- **Updates no longer fail on a stored single-item `form`, `collections` or other relationship field** (#102, thanks @timluigjes). Every relationship fieldtype validates as a list, but with `max_items: 1` Statamic stores a bare handle, which the Control Panel wraps before it submits. The server only wrapped `entries`, `terms` and `users`, so an entry, term or global holding e.g. `form: contact` (at the top level or inside a replicator, bard, grid or group set) could not be updated at all: "The Form field must be an array". Every relationship fieldtype is now wrapped the same way, and stored values keep their shape. A sanitizer registered with `FieldtypeExtensions` for such a fieldtype still takes precedence.

## [3.6.3] - 2026-11-24

### Security

- **Term actions stay within the sites the user may access.** Statamic's `TermPolicy` checks the site only when a term is created; the Control Panel keeps every other term screen to the user's sites through its site selector, which MCP does not have. Over the web endpoint, an editor limited to one site could therefore list, read, create and update terms in another site through `statamic-terms`. Every term action now checks the site it reaches, and `delete` checks the site of the term it resolves. The local stdio server is unchanged.

## [3.6.2] - 2026-11-23

### Fixed

- **Conditionally hidden fields no longer block writes** (#93, #94, thanks @SteJW). Entry, term and global writes no longer enforce the rules of a field that its `if`/`unless` conditions hide. Statamic only evaluates conditions in the Control Panel's JavaScript, which leaves hidden fields out of what it submits, so the server-side validator enforced them for every MCP write: a conditionally required field (e.g. a `brochure` asset shown only when `template` equals `Brochure`) blocked every create whose condition was not met with "The Brochure field is required." Conditions are now evaluated server-side with the Control Panel's semantics, at the top level and inside replicator, bard, grid and group fields, and conditions may target non-blueprint data such as an entry's `template`. A hidden field that is sent a value is still validated, since it would still be stored. `custom` conditions and conditions on revealer fields cannot be evaluated server-side and keep validating as before. `content_validate` applies the same rule.
- **`statamic-assets` `list` can be limited to a folder** (#96, #97, thanks @timluigjes). `folder`, or `filters.folder`, lists that folder, and with `recursive` its subfolders too; pagination totals count only those assets. Both were ignored before. A plain `list` also returned no assets at all, because it looked for root assets under folder `''` while Statamic reports `'/'`; it now returns the container root. A folder with `.` or `..` segments is refused, as for `upload`.
- **Browser clients from an origin listed in `web.allowed_origins` can connect again** (#98). laravel/mcp 1.2 added its own Origin check to the web endpoint, which knew only `mcp.allowed_origins`, so those origins got 403 `Forbidden: The request origin is not allowed.` before CORS was reached. The endpoint now accepts both lists and still refuses every other origin.

## [3.6.1] - 2026-11-10

### Security

- The file token store serializes every token write behind one store-wide lock (#91). Each authenticated request rewrites its token to record `last_used_at`, and that read-modify-write raced every other change to the token: a request that read the record before a revoke, a regenerate or a scope change wrote the old record back afterwards, so a revoked token came back (and was re-indexed on the next lookup), a regenerated token accepted its old secret again, and narrowed scopes widened back. Usage writes now re-read the token under the lock and never recreate a deleted one. The database token store was not affected.

### Fixed

- OAuth authorization accepts a loopback redirect URI (`http://localhost` or `http://127.0.0.1`) on any port, as RFC 8252 §7.3 requires (#90, thanks @illia-sapryga). Native clients register `http://localhost/callback` and come back on the port the operating system gave them, which was refused with 400 `Invalid redirect_uri.` (Claude Code's client metadata is one example). Scheme, host, path and query must still match, and every other redirect URI still matches exactly.
- The file token store replaces a token file whole (a temporary file renamed over it) instead of truncating and rewriting it in place (#89, thanks @illia-sapryga). Every authenticated request rewrites its token to record `last_used_at`, and token files are read without a lock, so a request arriving alongside another could read an empty file and fail with a 500 (`arrayToTokenData(): Argument #1 ($data) must be of type array, null given`). A token file that cannot be read as a record (empty, or not valid YAML) now counts as missing, and `markAsUsed()` no longer writes back a record holding only `last_used_at`. When the new file can't be written whole (a full disk), the token file is left as it was: `markAsUsed()` skips recording the use, and `create()`/`update()`/`import()` throw instead of leaving a truncated file.

## [3.6.0] - 2026-11-05

### Security

- Structure `configure` actions apply `denied_fields` to the `config` argument before saving. This covers collections, taxonomies, navigations, and global sets, including nested fields. Authentication, token scopes, Statamic permissions, and resource allowlists still apply.

### Added

- **Collection trees and entry parents** (#85, thanks @eelko-sterk for the report and initial patch): editors can list collections they may view, read a site's tree with `include_tree`, and move a branch using entry `data.parent` or collection `data.entry`/`data.parent`. Moves retain descendants and enforce entry/site permissions, both domains' token scopes and resource policies, depth limits, cycles and URI uniqueness. Collection configuration remains administrator-only.

### Fixed

- Parent writes fail explicitly when unsupported instead of reporting success without moving the entry. Route collisions are checked against proposed field values before content is saved; an explicit null parent works when creating the collection root. Parent and tree responses respect field deny lists for every caller.
- The structures schema documents `config` for `configure`, while preserving navigation's `data` fallback.
- Global-set `configure` returns the saved configuration instead of failing after saving with a call to the nonexistent `GlobalSet::toArray()` method.
- **SEO Pro writes preserve existing metadata** (#84). Entries and terms accept stored SEO values and Control Panel input, preserve omitted handles on partial updates, and keep empty strings and lists through a read/write round trip. Disabling SEO requires explicit `seo: false` or `enabled: false`; creating a term without an SEO payload leaves it unset. Invalid payloads are rejected before saving, and blueprint reads include runtime SEO fields and their format guidance.

## [3.5.1] - 2026-11-04

### Security

- **Structure actions check the resource policy against the resource they actually use.** A conflicting or empty `data.handle` could make `get`, `update`, `delete` or `configure` check a different handle, or skip the policy, while acting on the top-level `handle`. Create checks the effective handle after denied-field filtering. This closes resource-allowlist bypasses; it does not bypass authentication, token scopes or Statamic permissions. Thanks to Eelko Sterk for privately reporting the collection-read case.
- **Structure lists honour the read allowlist**, including their totals and pagination. Collections, taxonomies, navigations, global sets and sites outside the policy are no longer disclosed through list results.

### Added

- **Entries report their `status`** (published, scheduled, expired or draft) on `list`, `get`, `create`, `update`, `localize`, `publish` and `unpublish`, so a client can tell a scheduled entry from a live one; `published` alone is true for both. `publish` also returns the entry's `date`.
- **`statamic-structures` `get` on a collection returns `past_date_behavior` and `future_date_behavior`**, which `update` could already set.
- The `publish` action's description says how scheduling works.

### Fixed

- **Collection entry viewers can read editing metadata through `statamic-structures`** without `configure collections`. Collection `get` accepts `view {handle} entries` and checks Statamic's collection/site policy; these viewers can request `structures:read`. Their response omits administrative configuration, configured sites and cross-site entry counts. Administrators and CLI callers retain the full response. Listing and collection writes remain restricted, and token scopes and resource allowlists still apply.
- **`filters: {"status": "..."}` on entry `list` works.** The tool's own example failed with "Filtering by status is not supported"; it now goes through `whereStatus()`, an unknown status is refused with the allowed values, and asking for a status isn't narrowed by `include_unpublished`.

## [3.5.0] - 2026-10-29

Non-super editors can work with assets again, string fields stop accepting values
that break a record, and tools from other packages can be recommended by discovery.

**Some writes that used to succeed are now refused:** a list, boolean or object sent to
a string field, an asset `copy` by a caller without `upload {container} assets`, and a
container `get`/`update`/`delete` whose `handle` the resource policy denies.

### Added

- **Extra tools can be recommended by `statamic-system-discover`** (#76, thanks @illia-sapryga) — a router another package registers can return `discoveryKeywords()`; discovery scores them like the built-in routers' keywords and recommends the tool with the first sentence of its description as the reason (`discoveryReason()` to change it) and the right access path (`listed_in_catalog` or `via_execute_tools`). Before, discovery only ever recommended the built-in routers, so an intent such as "change a page's SEO title" pointed at `statamic-entries` and `statamic-globals` even on a site whose SEO package registered its own tool. `discoveryKeywords()` returns none by default, so existing tools are unaffected. A switched-off tool is never recommended, a keyword counts once however often it is listed, and a tool whose keywords or reason throw is skipped rather than failing discovery. See [Extending: tools](docs/extending/tools.md#be-recommended-by-discovery).

### Security

- **Container `get`, `update` and `delete` check the resource policy on the container they act on** (#79) — the policy was checked on `data.handle` when present, while those handlers act on the top-level `handle`, so an allowed name in `data.handle` let a caller read, change or delete a container the policy denies. Only `create` names its container in `data.handle`.
- **Container `get` checks the permission on the container it returns** (#79) — the permission was keyed on `container` while the handler read `handle`, so a caller allowed to view one container could read another's configuration.
- **Asset `copy` requires `upload {container} assets`** (#79), as Statamic's own duplicate action does. It used to require `move`, so an editor who could move but not upload could create new assets.

### Fixed

- **Editors with per-container asset permissions can use `statamic-assets` again** (#78, #79) — every write handler re-checked a permission Statamic does not have (`create assets`, `edit assets`, `create asset_containers`, …) after the outer check had already enforced the real one (`upload {container} assets`, `configure asset containers`, …), so only super admins could upload, update, move, copy or delete assets, or manage containers. The redundant inner checks are gone; the per-container checks still apply.
- **`configure asset containers` covers every asset action** (#79), as it does in Statamic's `AssetPolicy`. A per-container action used to demand the per-container permission alone, so a container admin was refused uploads and edits.
- **Container `list` shows the containers the caller can view** (#78, #79) — it required `configure asset containers` and then returned every container, ignoring the resource policy. It now lists each container the resource policy allows reading and the caller can view.
- **String fields refuse values that are not strings** (#77, #80) — a `text`, `textarea`, `slug`, `markdown`, `color`, `link` or `video` field had no input check, and Statamic's own rules let a list through (`required` passes for a non-empty array). So `title: ["a", "b"]` was saved and the entry broke when it was rendered. These fields now take a string, cast a number to one, and refuse anything else with an error naming the field, at every level of a record. A value already stored does not block updates to other fields, and a sanitizer registered through `FieldtypeExtensions` replaces the built-in check.
- **Field errors inside sets name the full path** (#80) — a bad value in a replicator set, grid row, bard set or group was reported by its own handle alone (`[text]`); it is now reported as `[page_builder.0.text]`.

### Documentation

- `docs/tools/overview.md` lists the Statamic permission each asset action requires, and the `create`, `update` and `delete` asset rows that were missing from or outside its table.

## [3.4.1] - 2026-10-23

### Fixed

- **The OAuth `WWW-Authenticate` rewrite is kept to MCP routes** (#75, thanks @jasonbaciulis) — laravel/mcp 1.0 also registers the middleware globally, so it rewrote every 401 on the site and overwrote an app's own challenge, such as HTTP Basic Auth. It now only answers on routes that carry it.

## [3.4.0] - 2026-10-20

This release closes every item from the **Known follow-ups** of 3.3.0 — the
remainder of the internal source-and-sandbox security audit, plus the CI
hardening that depended on it.

### Security

- **MCP entry actions apply Statamic's own `EntryPolicy`** (#68) — `statamic-entries` resolved an entry by collection + id and then acted on it with only a token scope and the site-wide resource policy; the per-entry policy was never consulted. A delegated, non-super caller with `edit {collection} entries` but not the `edit other authors {collection} entries` variant could edit, publish or delete entries authored by someone else, and a caller barred from a site (`access {site} site`) could still write that site's entries. `get`, `update`, `delete`, `publish`, `unpublish` and `localize` now run the matching ability through the caller's `EntryPolicy` once the entry is resolved. It applies in web context only — CLI is the trusted operator and super admins pass via the policy's `before()`.

  **This refuses entry writes that previously succeeded** — a caller acting on another author's entry, or on a site it may not access, where the collection-level permission alone used to let it through.

- **Discovery and the content facade are scoped to the resource policy** (#69) — `statamic-system-discover` and `statamic-content-facade`'s sweeps listed collections, taxonomies and globals the per-domain resource-policy allowlist would hide from a direct call, disclosing the existence and handles of resources the caller cannot read. Both now filter every section through the same `ResourcePolicy` check the read tools apply.

- **Revoking an OAuth access token ends the whole grant** (#70) — revoking an access token left its refresh token intact, so a client could renew access immediately afterwards, defeating revocation as an incident-response control. `TokenService::revokeToken()` now also revokes the refresh tokens for that grant (user + OAuth client), via a new `OAuthDriver::revokeRefreshTokensFor()`; a registered client that has since been deleted or pruned can no longer refresh either.

- **The OAuth consent screen shows where approval sends the user** (#71) — the screen named the client but not the redirect destination, and set no frame-protection header, so a user could approve without seeing the callback host and the page could be framed. It now shows the parsed redirect host, labels a dynamically-registered (unverified) client as such, and sends `X-Frame-Options: DENY` and `Content-Security-Policy: frame-ancestors 'none'`.

- **Web-vs-CLI trust no longer derives from the process SAPI** (#72) — the trusted-operator decision keyed on `php_sapi_name()` plus an optional header, so under a console-SAPI HTTP runtime (such as Laravel Octane) an authenticated web call could be treated as the local CLI operator and skip the author/site and privilege guards. A new `McpContext` decides from an attribute the web middleware sets on the request, never from the SAPI; `AuthenticateForMcp` marks every web request, and all the guards read that marker.

### CI

- **The release and test workflows are hardened** (#73) — they ran with the repository's default (write) token, left the job token in `.git/config` through `actions/checkout`, and pinned third-party actions by mutable tag, so freshly resolved dependency code ran next to a write-scoped token. Every workflow now defaults to `permissions: contents: read`; `release.yml` splits the build/test work (read-only) from a minimal job that holds `contents: write` only to create the GitHub release; every checkout sets `persist-credentials: false`; and all actions are pinned to commit SHAs.

## [3.3.0] - 2026-10-20

**Upgrade promptly if any token or Control Panel user can upload assets.** The first
entry below is a code-execution hole on a typical PHP host.

### Security

- **Uploads go through Statamic's allowed-extensions check** — The Control Panel runs every upload through Statamic's `AllowedFile` rule. The `statamic-assets` `upload` and `create` actions did not, so a token with `assets:write`, or a Control Panel user over Basic Auth who may upload, could write `shell.php` into a container. With a container under `public/` and a stock PHP host, that is code execution. Both actions now store through one path that applies the rule; `statamic.assets.additional_uploadable_extensions` widens it as it does in the Control Panel. `move` and `copy` cannot change a file's extension.

  **This refuses uploads that previously succeeded** — any file whose extension Statamic would not accept from the Control Panel either.

- **Outbound fetches can no longer be pointed at the server's own network.** The OAuth Client ID Metadata Document fetch checked one IPv4 address with `gethostbyname()` and then let the HTTP client resolve the name again, so a host could answer public to the check and private to the request (DNS rebinding). The blocked list also missed CGNAT, multicast, reserved and documentation ranges, IPv6 link-local, and IPv6 forms that embed an IPv4 address such as `::ffff:127.0.0.1`. A new `OutboundFetcher` checks every A and AAAA answer, pins the connection to the checked address, re-checks each redirect, caps the body while reading, and never names the address it refused. CIMD and the new URL import both use it.

- **An extra tool that names no permission is for super admins only** — follow-up to #66 below. A router another package registers whose `getRequiredPermissions()` returns nothing would otherwise be open to every Control Panel user over Basic Auth.

The rest of this block comes from an internal source-and-sandbox security audit of the whole addon (see **Known follow-ups** for what it surfaced but this release does not yet fix):

- **Id-addressed actions are bound to the resource the caller named.** Authorization (the per-collection/taxonomy/global-set permission and the resource-policy allowlist) was keyed on the resource named in the arguments, while the handler acted on whatever the `id` resolved to. A caller allowed on one collection could read, change or delete entries in another by pairing its own collection's handle with a foreign id; terms had the same gap on update and delete. Entry get/update/delete/publish/unpublish/localize and the revision actions now resolve the entry only within the named collection, and term update/delete apply the taxonomy check `get` already had.

  **This refuses cross-collection id access that previously succeeded.**

- **The resource policy and the handler now name one resource.** `global_set` (a bare alias), and an unrelated allowed `collection`/`container` key sent alongside a denied `handle`/`data.handle`, could satisfy the policy for a resource the action did not touch. `GlobalsRouter`, `StructuresRouter` and `AssetsRouter` now resolve the policy handle the same way their handlers do.

- **`statamic-users` stays within the caller's own authority.** A non-super caller with `edit roles` could add `super` to a role (its own included) and become super; `create users`/`edit user groups` attached `data.roles` without `assign roles`; and `edit users` could set any user's password, including a super admin's. Granting `super` now requires a super admin, attaching roles requires `assign roles` on every path, and changing another user's password requires `change passwords` — matching Statamic's own policies. Term create/delete likewise require `create`/`delete {taxonomy} terms` rather than `edit`.

- **`manage all mcp tokens` is no longer impersonation.** A non-super admin could widen a super admin's token to `*` and regenerate it to receive the plaintext secret. Regenerate is restricted to the caller's own tokens, widening another user's token is capped by the editor too, and a non-super admin cannot modify a super admin's token.

- **`denied_fields` no longer leaks through list filters or revision snapshots.** A denied field used as a `list` filter key was an equality oracle; `get_revision` returned the field in full. Both are now filtered.

- **Blueprint handles are validated.** `create`/`generate` passed the handle and namespace straight into Statamic's path construction, which does not resolve `..`, so a handle like `../evil` wrote YAML outside its namespace. Handles must now match `^[A-Za-z0-9_-]+$` and the namespace must be a known one.

- **`file_path` uploads are CLI-only.** The documented-CLI-only `file_path` upload source had no context gate, so a remote caller could copy files out of `storage/app` into a container. It now requires CLI context.

- **Deactivated users lose MCP access.** The `deactivate` action set `status=inactive` but nothing on the auth path read it. Deactivation now revokes the user's MCP tokens and both auth paths refuse an inactive user.

### Known follow-ups

The audit surfaced issues this release does not yet address; they are either behavioural changes that need maintainer sign-off or depend on deployment facts:

- MCP entry/term/global writes do not apply Statamic's author-ownership and per-site policy (`EntryPolicy` "other authors" / "access {site} site").
- `statamic-system-discover` and `statamic-content-facade` sweeps list resources the per-domain resource policy would hide.
- Revoking an OAuth access token does not revoke the matching refresh token, so the grant can be renewed after revocation.
- The OAuth consent screen does not show the redirect destination and sets no frame-protection header.
- CLI-vs-web trust derives from the process SAPI plus an optional header; under a console-SAPI HTTP runtime (e.g. Octane) authenticated web calls could be treated as the trusted local operator. Needs validation against the supported runtimes.
- The release workflow runs freshly resolved dependency code next to a write-capable token; CI hardening (pinned actions, `persist-credentials: false`, narrowed `permissions`).

### Added

- **Import a file from a URL** (#67) — `statamic-assets` `upload` takes `source_url`; the server downloads the file and stores it like any other upload. A remote client such as Claude can name an image on the web but cannot reasonably send megabytes of base64 through a tool call, so until now it could not add one at all. The filename defaults to the last segment of the URL. Configured under `security.url_import`: `enabled` (on by default), `timeout`, `allowed_hosts` (exact hosts or wildcards, checked on every redirect) and `block_private_ips` for local development. Thanks to @Bennovdp for the detailed request.

- **Uploads can target a folder** — `upload` takes `folder`, e.g. `uploads/cases`. Every upload used to land in the container root.

- **Other packages can add their own tools** (#66, @illia-sapryga) — `StatamicMcpServer::registerTool(Router::class)` from a service provider, or the `statamic.mcp.extra_tools` config key. Extra tools must extend `BaseRouter`, so the web toggle, token scope, Statamic permissions, resource policy, confirmation gate and audit log all apply. They are reached through `search_tools` by default, and appear in the instructions, `statamic-system-discover` and `statamic-system-schema`. A router whose domain has no token scope in this package requires a full-access token. See [Extending: tools](docs/extending/tools.md).

### Fixed

- **Navigation trees can be written** (#65, @timluigjes) — `update` never read a tree, and `configure` read a `config` argument the tool schema does not declare, so every attempt reported success and saved nothing. `create`, `update` and `configure` now share one write that takes the tree in the shape `get` returns (`trees: [{site, items}]`), as a map of site to items, or as a single `tree` with an optional `site`. Items without an id get one, as in the Control Panel. The whole payload is validated before anything is saved: unknown keys, missing entries, duplicate ids, unknown sites and items deeper than `max_depth` are refused with the path that failed. A tree write now also clears the static cache, since it changes rendered menus.

  **Navigation writes now refuse keys they do not understand**, where they used to drop them silently.

- **`copy` works** — It called a method Statamic's `Asset` does not have, so it failed on every call. It now copies the file and its data, and refuses to overwrite.

- **`move` reads `destination` as a path** — The schema documents `destination` as the new path, but it was handed to Statamic as a folder: `archive/old-hero.jpg` ended up at `archive/old-hero.jpg/hero.jpg`. A trailing slash, or a destination without an extension, still names a folder and keeps the filename.

- **Discovery lists `localize`**, which `statamic-entries` has handled since 2.10.0. `statamic-system-schema` also caught up with the revision actions and `statamic-users` `search`.

### Dependencies

- **`symfony/http-foundation` 8.1.9** — earlier releases are affected by [CVE-2026-108082](https://symfony.com/cve-2026-108082), a ReDoS in `HeaderUtils::split()`. It reaches your site through Laravel, so this package does not pin it; run `composer update symfony/http-foundation`. The SBOM now records 8.1.9.

## [3.2.1] - 2026-10-13

### Fixed

- **Dates inside grids, replicators and groups no longer block every update** (#64, @alexmzk) — Statamic validates a date field in the format the Control Panel submits (ISO 8601 Zulu, or `Y-m-d` when the save format has no time), while the stored value uses the field's save format (`Y-m-d H:i` by default). The top level of a record was converted before validation; a date inside a grid row, replicator set or group was not, so an entry holding one failed "Not a valid date" on every update, whatever the update changed. Programme and room entries carrying a `prices` grid with a `valid_from` date could not be touched through the MCP at all. Dates are now converted at every level, in entries, terms and globals alike, and stored values round-trip unchanged.

- **Dates are no longer shifted on sites outside UTC.** The former top-level conversion formatted the app-timezone wall clock with a literal `Z`, so `2026-06-01 10:00` sent to a site on Europe/Copenhagen was stored as `12:00`. The test suite runs in UTC, where the two agree, which is how it went unnoticed. That pass is gone; the conversion that replaced it reads a wall-clock value in the app timezone and converts to UTC before formatting, so a value is stored as sent. An ISO 8601 Zulu value is an instant and lands on the site's clock, as it does from the Control Panel.

- **Top-level date fields in range mode can be written.** The same pass took a `{start, end}` value for a `{date, time}` object and replaced it with today's date, after which Statamic failed with "array_key_exists(): Argument #2 must be of type array". Every create or update carrying a top-level range failed.

- **Date fields with `format: U` validate.** Statamic stores a Unix-timestamp field as an integer, which the conversion skipped, so the stored value failed "Not a valid date" on every update of the record.

## [3.2.0] - 2026-10-07

Five pull requests from @JorisOrangeStudio, all found while giving a hotel's editors MCP
access on a production site. That is the setup this server had seen least: a user who
may write content but configures nothing.

### Added

- **Scopes follow permissions** (#63) — The dashboard, token creation and the OAuth consent screen offered all 21 scopes to every user, `*` included. Each call was already capped by the user's Statamic permissions, so the extra scopes granted nothing, but they misled. The first thing an editor asked on the consent screen was why Claude wanted to write users. Each of those surfaces now offers only the scopes the user can exercise, derived from the permissions the routers check. `*`, `system:write` and the content-facade scopes are for super admins. A domain the site has closed (tool switched off, or a `[]` resource allowlist) is offered to nobody.

  - Creating a token with a scope the user cannot hold returns a 422 naming it.
  - Editing a token is capped by the token's owner, and only added scopes are checked. Tokens minted before 3.2 keep the scopes they have and can still be renamed.
  - An OAuth client asking for `*` on behalf of an editor is offered the editor's own scopes rather than refused.

  Set `STATAMIC_MCP_SCOPES_FOLLOW_PERMISSIONS=false` to offer every scope again. Access is the same either way.

- **Editors can read the blueprints they write against** (#62) — `statamic-blueprints` required `configure fields` for every action, reads included, while the server's own instructions tell an agent to read the blueprint before writing an entry. A token minted for an editor could write entries but could not see their fields. The read actions (`list`, `get`, `scan`, `types`, `validate`) now follow the rule the `statamic://blueprints` resources got in 3.1.0: any `configure` permission, or none when `resources.require_statamic_permission` is off. Writes still require `configure fields`.

### Fixed

- **Updates no longer fail on stored nulls in fields they do not touch** (#59) — `update` validates the stored record merged with the incoming data, and counted a stored `null` as a value. Statamic only runs a field's non-required rules when the key is present, so a null in Advanced SEO's `seo_canonical_entry` (`required_if` plus `array`) failed an update that only changed the title, with "The Entry field must be an array". Records carry such nulls routinely: a Control Panel save leaves them in the Stache, localizations keep them on disk, and `create` wrote one per untouched field. Entries, terms and globals now leave stored nulls out of validation, and `create` stores only the fields it was given. A null the caller sends is still validated, and `required_if` still fires.

- **Entry writes name the user behind the token** (#61) — Statamic's revision methods take the user as an option and never fall back to the logged-in one, and `updateLastModified(null)` removes `updated_by`. So MCP revisions had no author, and an MCP publish erased the entry's last editor. Every entry write now passes the token's user, as the Control Panel does. The local stdio server has no user, so nothing is stamped or removed there.

- **Refused calls are logged as errors** (#60) — Routers report a validation failure, a missing record or a denied resource as an error response rather than an exception, and the audit log recorded every call that did not throw as `success`. Filtering the Activity tab on errors missed all of them. Existing log lines are not rewritten.

- **The configuration reference listed `*` as the OAuth default scope.** It has been every `:read` scope since 2.1.0.

### Dependencies

- **`league/commonmark` 2.10.3** — 2.10.0 through 2.10.1 are affected by [GHSA-3q6v-r5mr-hxv8](https://github.com/advisories/GHSA-3q6v-r5mr-hxv8) (high: quadratic-time table parsing) and [GHSA-97jj-33gv-5xf9](https://github.com/advisories/GHSA-97jj-33gv-5xf9). It reaches your site through `statamic/cms`, so this package's constraints do not pin it — run `composer update league/commonmark` to pick up the fix. The SBOM now records 2.10.3.

## [3.1.0] - 2026-09-19

Six issues reported against 3.0.0, all with root-cause analysis good enough to go
straight to the fix. Thanks to @JorisOrangeStudio and @revans-premier-education.

### Security

- **`generate` no longer bypasses the write gates** (#56) — `statamic-blueprints generate` calls `Blueprint::save()`, but the action appeared in neither write-action list, so it was gated as a *read*: a token holding only `blueprints:read` could create blueprints on disk, and a site with `resources.write => []` for blueprints could not stop it. It now requires `blueprints:write`, passes the resource policy in write mode, and sits behind the confirmation gate alongside `create`.

  **This will refuse calls that previously succeeded.** That is the point — but if you have automation generating blueprints with a read-scoped token, it needs `blueprints:write` now.

### Fixed

- **Cache clearing no longer runs in the middle of a tool call** (#53) — Every write ended in a full Stache and static wipe run through `Artisan::call` *inside the request*, which resets the in-memory stores while the call is still using them. On a live multisite with a structured collection the tree repository then returned nothing; `CollectionStructure::validateTree()` padded the empty tree with every entry at root, so nested URLs flattened and — with `root: true` — a random entry became the homepage. Twice in one day, each time minutes after a batch of MCP writes.

  The fix is **when**, not whether. Removing the clear looked right, and was tried: Statamic's `save()` does maintain its own stores. But it does not rebuild the indexes that *depend* on a write, and that list is long — a changed `max_items` leaves an index whose shape later throws a `TypeError`; a changed collection mount leaves every entry 404ing; a removed taxonomy leaves `whereTaxonomy()` returning entries; a group's roles leave its members' role indexes behind; an asset container's disk leaves its asset indexes stale. Nine review passes each turned up more, which is the argument against enumerating them by hand.

  So the clear stays and now runs once the tool call is finished — the response is built, nothing further reads Statamic, and the next call starts fresh. Same coverage as before, without the mechanism that did the damage. Both halves remain configurable (`STATAMIC_MCP_CLEAR_STACHE_AFTER_WRITE`, `STATAMIC_MCP_CLEAR_STATIC_AFTER_WRITE`) for sites that would rather trade index freshness for speed. The `statamic-system` `cache_clear` action still clears immediately, because it was asked for. Diagnosed in full by @JorisOrangeStudio, whose analysis named the mechanism this fix targets

- **Every tool call now starts from fresh request state** — Statamic's `Blink` cache is scoped to one web request and filled on that assumption; this server is long-lived, so each call inherited whatever the last one memoized. A structured collection's tree is blinked, so the second `create` in a session saw a tree predating the first entry and Statamic saved it with **`uri: null`** — the entry existed, `findByUri()` missed it, and the page 404'd. Deleting an entry left blinked term associations behind, so `entriesCount()` kept counting it. Both were masked by the blanket Stache clear, and surfaced only when it was removed. `BaseStatamicTool::execute()` now flushes Blink at the start of every call; nothing durable is lost, since Blink holds only what can be read again. The unsaved-entry blueprint collision fixed in 2.10.1 (#52) was the same cache one layer down

- **Blueprint resources are no longer switched off by the writable tool** (#54) — `statamic://blueprints` was gated on `tools.blueprints.enabled`, the switch that turns off a tool which can create, update and delete blueprints. Sites keeping their content model in Git turn it off for exactly that reason, and doing so removed the only read-only way for an agent to learn a blueprint's fields — while the server's own instructions tell it to read the blueprint before every write. Reads now have their own switch, `resources.enabled`.

  **If you were using `STATAMIC_MCP_TOOL_BLUEPRINTS_ENABLED=false` to deny blueprint access altogether, it no longer does that** — set `STATAMIC_MCP_RESOURCES_ENABLED=false` as well. The other gates are unchanged, so a reader still needs authentication, a `blueprints:read` token, the resource-policy allowlist and (unless you turn that off) a Statamic `configure` permission.

  The permission check was also inconsistent with the tool it mirrors: the resource required `configure collections` or `configure taxonomies` while `BlueprintsRouter` requires `configure fields`. It now accepts any of the three, and `resources.require_statamic_permission => false` lets a site authorize schema reads by token scope and resource policy alone, for editors who hold no `configure` permission

- **Resource refusals no longer arrive as HTTP 500** (#55) — laravel/mcp's `ReadResource` is not `Errable`, so anything a resource returned through `Response::error()` became JSON-RPC `-32603` and HTTP 500. Through a hosted client behind a proxy that surfaced as a bare 502 with the message gone, making "you lack permission" and "wrong URI" indistinguishable from an outage — and nothing reached Sentry either, since no exception was thrown. Expected conditions now travel as a normal result carrying `{success: false, error, code}`, the same way tool errors always have, so the reason survives the round trip

- **`content_validate` no longer fails every dated entry** (#57) — The entry sweep validated `['slug' => ..., ...data()]`. The slug is folded in because it lives outside `data()`; the entry date lives outside it in exactly the same way — a filename prefix on the file driver, a column on the Eloquent one — but was not, so the `date` field Statamic injects into a dated collection's blueprint was always missing and every entry reported a violation

- **`content_validate` no longer fails single-item relationship fields** (#58) — A relationship field with `max_items: 1` is stored as a bare string, not a one-element array, and the sweep ran the blueprint's rules against stored values without the fieldtype pre-processing the Control Panel does first. The generated `array` and `max:1` rules therefore both failed on every correctly stored row. A stored scalar on a relationship field is now wrapped before validation; Statamic's own `Validator` handles the rest, since `preProcessedFields()` already runs `preProcessValidatables()` for us. Deliberately narrow on both counts: putting the whole record through `preProcess()` also fixes the shape but launders the data with it — `Field::preProcess` substitutes `defaultValue()`, so a required field that is missing validates clean; `Integer::preProcess` casts `"not-a-number"` to `0`; a grid with `min_rows` invents a placeholder row. And pre-processing a second time ourselves double-unwrapped fieldtypes that are not idempotent, flattening a `code` field's nested array so malformed content passed. Every one of those is a false negative in the one check that exists to find drift.

  Together with #57 this had made `content_validate` unusable as a post-import check on an ordinary blog collection: every row failed on its date, and every row with an author failed twice more

### Added

- `cache.clear_stache_after_write`, `cache.clear_static_after_write` and the `resources.*` block, both documented in the [configuration reference](docs/configuration/reference.md)

### Internal

- **The test suite stopped leaking blueprints into `vendor/`** — `PreventsSavingStacheItemsToDisk` stops Stache writes, but a saved blueprint is a real file under Testbench's skeleton app, which survives every run. They had accumulated to 3,431 directories and 4,122 files that every `Blueprint::in()` listing had to scan. Worse than slow, it was misleading: a new test asserting that a refused write left no blueprint behind failed because an identically named file from an earlier run was still there — which looks exactly like the fix not working. `TestCase` now sweeps the directory once per process

## [3.0.0] - 2026-09-16

### Changed

- **`laravel/mcp` is now `^1.0` only** — 1.0 replaces the `initialize` handshake with `server/discover`, removes session tracking, and adds header validation on every POST, so supporting 0.x alongside it would mean carrying two protocol behaviours indefinitely. Nothing in this package needed rewriting for it: PKCE with S256 and Client ID Metadata Documents, which 1.0 makes mandatory, were already implemented and tested here. `src/Testing/FakeTransport.php` was updated to the new `Transport` contract — `send()` lost its `$sessionId` argument and `sessionId()` is gone.

  **Legacy clients still connect.** A client that sends `initialize` with protocol 2025-06-18 or 2025-11-25 negotiates as before and skips header validation entirely; there is a test pinning that, because it is the compatibility promise most likely to be broken by accident.

- **The tool catalog is partial by default** — Only `statamic-entries`, `statamic-blueprints` and `statamic-system-discover` are listed when a client connects. The other eight are exposed through `search_tools` and `execute_tools`, built into laravel/mcp.

  The reason is token cost, measured rather than assumed: `tools/list` was 31,077 bytes — roughly 7,800 tokens of JSON schema that every client loaded on every connection before it had asked anything, because eleven routers with action-based schemas are individually large. It is now 12,614 bytes, a 59% cut.

  **Nothing is restricted by this.** `ToolSearch` honours `shouldRegister()`, so a domain disabled in config stays invisible, and `execute_tools` invokes the tool's own `handle()` — token scope, resource policy, Statamic permissions and the confirmation gate all apply exactly as on a direct call. A searchable tool is hidden, never ungated.

  **This changes what a client sees, so it can regress a client that handles `search_tools` badly.** Set `STATAMIC_MCP_SEARCHABLE_CATALOG=false` to list every tool directly. The server's instructions describe whichever shape is active, so an agent is never told to use a route that is turned off.

  One consequence worth knowing: `execute_tools` emits progress notifications before its result, so those calls come back as an SSE stream rather than a single JSON body.

### Added

- **Cache hints on the read-only surfaces** — laravel/mcp 1.0 lets a response tell the client how long it may be reused. `server/discover`, `tools/list` and `prompts/list` are hinted at 5 minutes: they derive from config, so they change on deploy, not during a session. The two blueprint resources carry their own 1-minute hint. That is short on purpose — this addon can itself edit a blueprint, and an agent holding a stale schema across its own edit is the one failure the hint could cause. Everything else keeps the library default of "do not cache", and tool calls are never cacheable, which is what keeps content reads fresh.

  Scope is `private` throughout and must stay so: these responses are filtered by the caller's token scope, resource policy and Statamic permissions, so a shared cache could otherwise hand one caller's view to another.

- **`tests/Feature/WebEndpointProtocolTest.php`** — The web endpoint driven the way a real client drives it: over HTTP, through CORS, transport checks, bearer auth, throttling, the permission gate and 1.0's `ValidateMcpHeaders`. That layer had no coverage at all, which is how a protocol change of this size could have broken every client while the suite stayed green. Covers the 2026-07-28 handshake, the catalog split and its opt-out, cache hints, legacy `initialize` clients, and the `-32020` rejections for a missing or mismatched `Mcp-Method` / `Mcp-Name` header.

### Fixed

- **CORS preflight requests no longer 404, so browser-based clients can connect** — `Mcp::web()` registers GET, DELETE and POST but no OPTIONS route, so a preflight never reached `HandleMcpCors` and its entire preflight branch was dead code. Since `Authorization` alone is enough to trigger a preflight, no cross-origin browser client could connect to this endpoint at all — a pre-existing bug that 1.0 only makes more visible, since its mandatory `MCP-*` headers guarantee a preflight. The addon now registers its own OPTIONS route, deliberately outside the auth stack because a preflight carries no credentials and a 401 fails it exactly as surely as a 404 did. `Access-Control-Allow-Headers` also gained `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name`: a browser blocks a request carrying a header the preflight did not allow, while omitting them earns `-32020`, so a client without them is wedged either way. `HandleMcpCors` also moved to group middleware wrapping `Mcp::web()`: it used to be appended as route middleware, which runs *after* the `ValidateMcpHeaders` that `Mcp::web()` attaches itself, so a `-32020` rejection reached the browser with no `Access-Control-Allow-Origin` and was hidden behind a generic network error rather than showing why it was refused

- **Tools reached through `execute_tools` keep the configured response budget** — `ToolSearch` caps output at `mcp.tool_search.max_output_bytes` (65,536 by default), unrelated to this addon's `security.max_response_size` of 100,000, and it measures each result as `{content, structuredContent}` — both of which our tools fill with the same envelope, so the payload counts about twice. A response returned happily on a direct call would therefore come back as `OutputLimitExceeded` once its tool moved behind the searchable catalog, and raising `max_response_size` would not have helped because it is a different key. The library's budget is now derived from the addon's ceiling at three times its size — `structuredContent` holds the envelope and `content[0].text` holds the same envelope already serialized, so encoding escapes every quote and backslash a second time, and a quote-heavy 84 KB envelope measures 180 KB. Escaping can at most double the text copy, so tripling bounds one maximum-size response by construction. A value an operator set themselves is left untouched

- **`LargeDatasetTest` no longer fails at random, and now catches what it claims to** — The three scaling tests compared wall-clock timings, which say nothing about an algorithm on a machine running anything else: under load these operations were observed swinging from 6 ms to 710 ms for identical work, and a prune of 50 tokens timed *slower* than a prune of 500. Worse, the small runs were sub-millisecond, so the 0.01s floor turned the comparison into "the large run must finish within 200 ms" — an absolute performance assertion, not a scaling one. They now measure CPU time, which a competing process cannot inflate; across repeated runs at load average 112 it stayed within ~5% while wall-clock varied 100x.

  Fixing the flakiness exposed that the tests were also toothless: deliberately reintroducing the quadratic index rewrite moved the measured ratio only from 1.35x to 2.12x, well inside tolerance, because scanning and unlinking N token files is linear work in both implementations and dwarfs the index writes. The invariant is now asserted by **counting** index writes instead of timing them — pruning or deleting a batch must rewrite the index once, not once per token. The same reintroduced bug moves that count from 1 to 50, so the guard is exact and has no timing component at all

- **`FileTokenStore` scans with `scandir()` instead of `glob()`** — `glob()` bypasses stream wrappers entirely and silently returns nothing when the store is pointed at a wrapped path, which is what made the index-write counting above impossible to observe. Same ordering and same results; it simply no longer restricts the store to unwrapped local paths

- **The dashboard no longer breaks when a non-domain key is added under `tools`** — `StatsService::getToolCount()` type-hinted every value under `config('statamic.mcp.tools')` as an array, so the first key that was not a domain block threw a `TypeError` and took the whole Control Panel page down with it. Found by adding exactly such a key during this release. Non-domain entries are now skipped rather than assumed away; the offending setting also moved to its own `catalog` config block, where it belongs

## [2.10.1] - 2026-09-12

### Fixed
- **`create` no longer drops fields for every collection after the first** (#52) — `Entry::blueprint()` memoizes the resolved blueprint in Blink under `entry-{$this->id()}-blueprint`, and an unsaved entry has no id, so every new entry shared the key `entry--blueprint`. A web request creates at most one entry and never notices; this server is long-lived, so the second `create` in a different collection was handed the *first* collection's blueprint. `sanitizeIncomingFieldData()` then filtered the payload against it and every field the two blueprints did not share was silently discarded — from a write that returned `"success": true` and echoed back data already stripped, so a client could not detect it. The blueprint is now pinned to the collection before it is resolved, through Statamic's own fluent setter, which clears that key while leaving the normal resolution path — and any `EntryBlueprintFound` listener that injects fields — intact. `update` was never affected: it resolves from a saved entry, which has a real id. Terms are not affected either, since `Term::id()` is `{taxonomy}::{slug}` rather than null, and there is now a test holding that true. Reported by @idotter with a complete root-cause analysis
- **`template` and `layout` can be written on an entry** — Both are ordinary entry data — `Entry::template()` and `Entry::layout()` fall back to `$this->get(...)` — but neither has to be a blueprint field, and most blueprints do not declare one. The write pipeline runs values through `Fields::addValues()->process()->values()`, which only knows blueprint handles, so a caller setting a per-entry template got a successful response and an unchanged entry. Both keys are now carried through `create`, `update` and `localize`, and a non-string value is refused rather than stored. A blueprint that does declare the field is untouched and keeps going through the normal pipeline. The list is closed at these two: carrying every unrecognised key back would reintroduce exactly the silent junk writes `reject_unknown_fields` exists to stop, and `parent` is excluded on purpose because `Entry::parent()` derives from the structure tree rather than entry data, so storing it would be inert

## [2.10.0] - 2026-09-10

### Added
- **`localize` action on `statamic-entries`** (#48) — Creates an entry's localization in another site through Statamic's `makeLocalization()`, so the origin is set and untranslated fields keep falling back to it, and a structured collection places the new entry in the target site's tree. Only the fields actually sent are stored: taking everything `Fields::addValues()` populates would write an explicit null for each field a translator left alone, which both defeats the fallback and poisons later updates, since `update` validates stored data merged with incoming. It is a write action in every sense the authorization stack cares about — it carries `entries:write`, a write-mode resource policy check, and the `create {collection} entries` permission
- **`merge_sets` on `statamic-entries update`** (#47) — A top-level replicator field in `data` is merged into the stored array by item `id` instead of replacing it: an existing id is replaced in place, a new one appended, and stored items the caller did not send are left untouched. Changing one section of a page builder no longer means reading and resending every other section. Opt-in and off by default; removing and reordering still take a full-array write, where the intent is unambiguous
- **`field` path on `statamic-blueprints get`** (#51) — Scopes the response to one field or set via a dot path (`page_builder.ContentSection.media`). A page builder's format spec is proportional to every set it can hold, so the full response on a real blueprint runs to hundreds of kilobytes and cannot be returned at any useful depth; almost always the caller wants one component. An unresolvable path lists the valid segments at the level it failed, so a client can walk down without guessing
- **`FieldtypeExtensions` registry** (#46) — Statamic's fieldtype set is open but this package's is closed, so a fieldtype an addon provides got no wire-format guidance and no input coercion — the client guessed at the shape and the guess reached a `process()` written for Control Panel input. A site or addon can now register a spec resolver and an input sanitizer per fieldtype handle from a service provider. Without a registration nothing changes. See `docs/extending/fieldtypes.md`
- **Configurable response size limit** (#49) — `security.max_response_size` (`STATAMIC_MCP_MAX_RESPONSE_SIZE`), default unchanged at 100000 bytes, `0` to disable. The ceiling that matters is the client's context window, which differs per client and grows over time
- **Icon field format spec** (#43) — An icon field stores a bare name from a registered icon set, and those names live in the set's directory on disk rather than in the blueprint, so `icon` previously fell through to "this is a string". The spec now reports the resolved set and its names, listed once per response under `blueprint.icon_sets` rather than inlined on every field that uses the set — on a page builder with 24 icon fields sharing one 454-name set that is ~19KB instead of ~160KB. An unregistered set degrades to a named string spec rather than breaking the whole blueprint response
- **`reject_unknown_fields`** (#45) — Refuses a write carrying a key that is not a field handle inside a replicator set, grid row, bard set or group. `Replicator::processRow()` and `Grid::processRow()` merge the raw row back over the processed one, so such a key is written to the content file as inert data no template reads, and the write reports success — undiagnosable for a client that cannot read the blueprint from the repository. The error names the valid handles at that level. Not applied at the top level of a record, where non-blueprint keys such as `template`, `layout` and `parent` are legitimate.

  **This changes write behaviour and is on by default.** A caller that has been sending a stray key inside a set was silently writing junk and being told it succeeded; it now gets an error instead. That is the point of the change, but it will surface on upgrade rather than at the moment the junk was written. Set `STATAMIC_MCP_REJECT_UNKNOWN_FIELDS=false` to restore the old behaviour while you fix the caller

### Fixed
- **Select options are read in every shape Statamic accepts** (#50) — `selectSpec()` handled a flat list and a key => label map, but not the list of `['key' => ..., 'value' => ...]` maps that the Control Panel actually writes, which it dropped entirely: any `select`, `radio`, `button_group` or `checkboxes` field configured through the CP reported `allowed_values: []`, telling a client nothing about what it was allowed to send. All three shapes `Fieldtypes\HasSelectOptions::getOptions()` accepts are now read
- **The link fieldtype spec described references that do not resolve** (#44) — It advertised `statamic://entry/<uuid>`, which is Bard link-mark syntax. `ResolveRedirect`, which backs the link fieldtype, does not understand it and stores the value verbatim as a dead link. The spec now describes what actually resolves — plain URLs, `entry::<id>`, `asset::<container>::<path>` and `@child` — and warns against the scheme it used to recommend
- **`pruneExpired()` and `deleteForUser()` on the file token store were quadratic** — Both removed tokens from the hash index one at a time, and each removal re-read, re-decoded, re-encoded and rewrote the whole index under an exclusive lock. Pruning n tokens therefore wrote on the order of n² bytes; at 500 tokens that was ~12MB of index writes to delete a 50KB file's worth of entries. The removals are now batched into a single locked read-modify-write, which roughly halves prune time at 500 tokens and makes the cost genuinely linear. This is also what made `LargeDatasetTest` fail intermittently on CI: the quadratic term stayed invisible on a fast local disk and dominated on a contended runner

### Changed
- **Scaling stress tests take the fastest of several runs** — `LargeDatasetTest` timed a single run of each operation and compared 50 tokens against 500. A benchmark can only be made slower by interference, never faster, so the minimum of several runs is both the closest estimate of real cost and far steadier than one sample. Combined with the prune fix above, this ends a flakiness that had failed CI on three separate pushes

## [2.9.1] - 2026-09-04

### Fixed
- **Asset field values are round-trip safe** (#41) — `get` returns an assets field the way Statamic stores it, as a container-relative path (`icons/heart.svg`), but both the validation rules and the fieldtype pipeline expect the form the Control Panel submits, the asset ID (`assets::icons/heart.svg`). Sending a value straight back to `create`/`update` therefore failed file rules such as `mimes` — `MimesRule` does an `Asset::find()` on the value and a bare path finds nothing — and on rule-free fields it would have broken later in `Assets::process()`, which calls `Asset::findOrFail()`. Incoming asset paths are now resolved to canonical IDs before validation, in nested replicator, grid, group and bard set fields as well as top-level ones, and in the entry's stored data that an update merges in — so an unchanged asset field elsewhere in the blueprint no longer fails an update that never touched it. Values that resolve to no asset are left alone so validation still reports the real problem instead of silently dropping content
- **`content_validate` no longer flags every valid assets field** — The read-side sweep ran the blueprint's rules against stored values, which meant it reported up to three errors for a perfectly valid single-file assets field: "must be a file of type: svg" (the file rules resolve the value with `Asset::find()`, which a bare path misses), plus "must be an array" and "must not have more than 1 items" from the fieldtype's own rules, which expect a list. Asset references are now bridged to canonical IDs for the rule pass, through nested replicator, bard, grid and group fields as well as top-level ones. The structural pass still sees the stored values verbatim, so a `missing_asset` finding keeps quoting the reference as it appears on disk
- **`content_validate` resolves single-container asset fields** — An assets field that omits `container` where the site has exactly one was skipped by the missing-asset check; it now resolves the same way the fieldtype does

## [2.9.0] - 2026-08-27

### Added
- **`content_validate` action on `statamic-content-facade`** — Validates content that is *already stored* against its blueprints. Writes through this addon are validated on the way in; content that arrives another way (git merges, hand-edited YAML, blueprints changed after the content was written) was previously invisible. Each record gets two passes: the blueprint's own validation rules, evaluated the same way a Control Panel save evaluates them, plus structural checks the rule engine cannot express — replicator/bard blocks naming a set that no longer exists, sets and grid rows storing keys the blueprint dropped, `select`/`radio`/`button_group`/`checkboxes` values outside the declared options, assets fields pointing at missing files, and navigation items linking to deleted entries. All of these pass rule validation silently while breaking at render time. Supports `scope`, `collection`/`taxonomy` filters, `severity` filtering, offset/limit paging across the combined record stream, and a `max_findings` cap that keeps summary counts accurate when the list is truncated
- **`ValidatesContentRecords` concern** — The two-pass record validation above, extracted so other routers can reuse it. The rule pass is isolated per record: a malformed stored value that makes a fieldtype's rule builder throw is reported as a `rule_engine_error` warning rather than aborting the sweep, and the structural pass still runs to name the underlying shape problem
- **MCP resources for blueprints** — The server now exposes the `resources` capability, which it previously left unused. `statamic://blueprints` lists every readable blueprint with its URI; `statamic://blueprints/{namespace}/{handle}` returns one blueprint's fields, so a client can look up field structure to shape a write without spending a tool call. Because `RequireMcpPermission` defers scope checks to the primitive, resources run the same four gates a router read does — tool enablement, token scope (`blueprints:read`), resource policy, and Statamic permissions — via a new `AuthorizesResourceAccess` concern. Blueprints the resource policy hides are absent from the index, not merely refused on read
- **`#[Title]` on every tool** — `tools/list` has always carried a `title` field; without the attribute it fell back to `Str::headline(class_basename())`, so clients displayed "Entries Router". Tools now declare their own display titles

- **Typed validation model** — `Finding`, `RecordRef`, and the `Severity`/`FindingType`/`RecordType` enums replace the `array<string, mixed>` bags the validation sweep threaded through its call chain. Severity is derived from the finding type rather than passed alongside it, so a finding cannot be built with a severity that contradicts what it describes; findings become arrays only at the MCP response boundary
- **`Testing/InteractsWithMcp` and `Testing/FakeTransport`** — Shipped testing helpers for driving this addon's MCP server, dogfooded by the package's own suite. A `tests/Fixtures` composition site is included in the PHPStan paths so the traits are analysed where they are actually mixed in — which immediately caught a wrong `class-string` bound in the trait itself
- **Supply-chain gate** — `bin/check-licenses.php` fails the build on any non-permissive dependency (SPDX dual-licensing handled: a package passes if any arm is permissive), and `bin/generate-sbom.php` emits a deterministic CycloneDX 1.5 `sbom.json` with sorted components and a content-derived serial number, so it only changes when dependencies do. Wired into CI along with `composer audit --no-dev`, plus a new `composer qa` aggregate. CI validates the generated document rather than diffing it against the committed one: `composer.lock` is gitignored because this is a library, so a freshly resolved lock legitimately differs and a drift check would fail whenever any transitive dependency publishes. The license check found one real case: `statamic/cms` is proprietary, recorded as a justified exception because a Statamic addon cannot avoid depending on Statamic
- **`SECURITY.md`** — Private vulnerability reporting via GitHub, an explicit split between what this addon secures and what the operator does, and a limitations section stating plainly that the audit log is append-only by convention with no hash chain (neither tamper-proof nor tamper-evident), that confirmation tokens are replayable within their window, and that `require_https` falls back to off when the published config predates the key

### Fixed
- **The MIT license text actually ships** — `composer.json` has always declared MIT, but the repository never contained a `LICENSE` file, so the grant existed only as metadata. The standard MIT text is now included
- **Entry updates no longer fail on blueprints with a required slug** (#39) — The #27 fix removed the slug from the validated payload entirely, so Statamic's default slug field (`validate: [required, UniqueEntryValue…]`) could never be satisfied: every update failed with "The Slug field is required", whether the caller omitted the slug or resent the current one. The entry's effective slug is now injected back into the validation payload, and both `FieldsValidator` invocations (including the `TypeError` fallback) resolve the `UniqueEntryValue({collection}, {id}, {site})` placeholders via `withReplacements()`, so the rule excludes the entry being updated — the false positive #27 was about — while a slug owned by another entry is still rejected
- **`date` no longer has to be resent on every update of a dated collection** — Like the slug, the date is an entry property absent from the merged data payload, so a blueprint with a required date field failed any update that did not repeat a date the caller never meant to change. The entry's current date now satisfies the rule when the payload omits it
- **Explicit slug on create actually works** — `createEntry()` read `$arguments['slug']`, but the tool schema never declared the parameter, so no client could send it and the slug was always derived from the title. The schema now declares `slug`, and create also accepts it as `data.slug` — the shape update uses — storing it as an entry property in both cases, never as a data key
- **PHPStan level 9 is no longer partly disabled** — The config carried blanket `ignoreErrors` patterns (`#Method .* should return .* but returns mixed#`, `#Cannot call method .* on .*\|null#`, `#Parameter .* expects .*, mixed given#`, and four more) that suppressed whole error classes across `src/`, so "level 9 clean" meant considerably less than it sounded. Removing them surfaced 54 real errors — almost all method calls on `Blueprint|null`, `Entry|null`, or `GlobalSet|null` after a lookup, because `requireResource()` returned an error array without narrowing the variable. Every site now checks for null explicitly (identical messages, identical behaviour, and the analyser can see it), the untyped Statamic/Eloquent return values are narrowed rather than cast, and the four `@phpstan-ignore` annotations on `abort()` calls are gone. `requireResource()` itself is removed, having no callers left
- **CI verifies formatting instead of rewriting it** — The Tests workflow ran Pint in fix mode, committed the result, and pushed it back to the branch; it now runs `pint --test` and fails on violations, matching what the release workflow already does
- **CI exercises both Laravel majors** — `composer.json` claims Laravel 12 and 13 via `orchestra/testbench: ^10.0 || ^11.0`, but the matrix only varied PHP, so every job resolved testbench 11 and the Laravel 12 claim was never verified. The matrix now spans both. The suite passes on Laravel 12
- **Package classes are no longer `final`** — Nine classes were sealed, blocking consumers from extending or decorating what the package ships
- **Failed tool calls set the MCP `isError` flag** — Every response was returned via `Response::structured()`, which never marks an error, so a failed call arrived at the client indistinguishable from a successful one; only a model parsing the JSON body would notice `"success": false`. Failures are now assembled from `Response::error()` plus the same structured content, so both the protocol flag and the full envelope (including confirmation tokens) survive
- **Plaintext credentials no longer reach stack traces** — `TokenService::validateToken()`/`findByPlainText()`, `ConfirmationTokenManager`'s token methods, `AuthenticateForMcp::authenticateWithCredentials()`, and every `ClientConfigGenerator` method took secrets as plain parameters. In the stdio server, `setupErrorHandling()` writes `getTraceAsString()` to stderr, so a throw anywhere in those call chains logged the bearer token verbatim. All are now marked `#[\SensitiveParameter]`, matching the hardening laravel/mcp applied upstream in v0.9.0
- **Server version no longer hardcoded** — `StatamicMcpServer::$version` was the literal `'2.8.0'` and would have drifted at the next release. It is read from Composer's installed-package metadata, falling back to `0.0.0` only when that is unavailable
- **Release workflow no longer hangs** — The release job ran `pest --parallel`, which is not parallel-safe: `Statamic\Testing\AddonTestCase` points every Stache store, and `PreventsSavingStacheItemsToDisk`'s `dev-null` directory, at one shared `tests/__fixtures__` path, so ParaTest workers deleted each other's fixtures. This produced ~34 spurious failures or, when workers collided on the file-store `flock()` calls, a hang that burned the 6h job timeout (v2.6.1 and v2.8.0 both died this way, and both releases had to be published by hand). The release job now runs the same single-process `pest` that gates pull requests, and every job has an explicit `timeout-minutes` so a hang fails in minutes instead of hours
- **Release notes are no longer empty** — The changelog extraction matched `[v2.8.0]` against headings written as `[2.8.0]`, so it never selected anything. The tag's `v` prefix is now stripped, with a fallback message if the section is missing
- **Release workflow verifies formatting instead of rewriting it** — The `Fix code formatting` step ran Pint in fix mode and discarded the result; it now runs `pint --test` and fails on violations

### Changed
- **Docs follow the standard topic layout** — `introduction.md` became `index.md`, `quickstart.md` moved to the docs root, and a generated `requirements.md` states only what the resolver enforces. `docs/superpowers/` and its subfolders gained the `_index.md` landings and frontmatter they were missing, which had been downgrading the docs site's grading from `complete` to `partial`. All relative links repaired and verified
- **Pest constraint widened to `^4.1 || ^5.0`** — Pest 5 is stable; the package was a major behind
- **Tests now exercise the real MCP protocol** — Every test drove tools through `execute()` directly, so JSON-RPC argument delivery, response serialization, the `isError` flag, and outputSchema conformance had no coverage at all; `StatamicMcpServerTest` even read protected properties by reflection. A new `McpProtocolSurfaceTest` drives tools through `StatamicMcpServer::tool()`. This required registering `Laravel\Mcp\Server\McpServiceProvider` in `TestCase::getPackageProviders()` — Testbench does not run package auto-discovery, so without it `Laravel\Mcp\Request` never receives arguments and protocol-level tests pass while asserting nothing
- **`composer stan` passes `--memory-limit=2G`** — PHPStan crashed its parallel worker at PHP's default 128M; 1G proved marginal once `tests/Fixtures` joined the analysis paths
- **Removed the `composer test:parallel` script** — It could not work for the reason above; use `composer test`

## [2.8.0] - 2026-07-29

### Changed
- **laravel/mcp ^0.9 support** — Widens the dependency constraint to `^0.6 || ^0.7 || ^0.8 || ^0.9`. The 0.9 breaking changes are client-side only (the `Laravel\Mcp\Client\Contracts\Transport` contract gained `setProtocolVersion()`, and the MCP *client* now only negotiates `2025-11-25`/`2025-06-18`); this addon ships a server and does not implement either, so no code changes were needed. Server-side gains come for free: stricter JSON-RPC `params`/`arguments` validation (`-32602` on non-object payloads), a `CursorPaginator` fix for negative cursor offsets, and hardened OAuth dynamic client registration

## [2.7.0] - 2026-07-05

### Changed
- **laravel/mcp ^0.8 support** — Widens the dependency constraint to `^0.6 || ^0.7 || ^0.8`, allowing the latest laravel/mcp release (v0.8.x) with MCP client support, MCP UI Apps, `ResourceLink` content type, and OAuth improvements. All patterns used by this addon are unchanged across 0.6–0.8

### Fixed
- **Blueprint `types` action null handles** — Blueprints without a handle are now skipped during type analysis instead of triggering a type error
- **Output buffer cleanup type safety** — Shutdown output-buffer sweep in the MCP server no longer relies on an impossible `false` comparison flagged by stricter dependency types

## [2.6.1] - 2026-06-30

### Fixed
- **Confirmation token retry loop** — Router schemas now expose `confirmation_token` as an optional top-level argument, giving MCP clients a valid schema slot for the token returned by confirmation-required responses (#34)
- **Confirmation payload drift on retry** — Confirmation tokens now preserve the originally confirmed arguments, tolerate associative key reordering, and restore the confirmed payload before executing the gated action while still rejecting changed payloads and reordered lists (#34)

### Tests
- Added regression coverage for schema exposure, two-step confirmation retries, nested associative argument reordering, and confirmed payload restoration

## [2.6.0] - 2026-06-02

### Fixed
- **Eloquent user ID compatibility** — Normalizes Statamic user IDs before MCP token ownership checks so sites using the Eloquent users driver no longer hit strict type errors in the MCP dashboard or token flows (#31)
- **OAuth authorization user IDs** — Applies the same user ID normalization when creating OAuth authorization codes for Eloquent-backed users
- **Fresh install dependency compatibility** — Allows `laravel/mcp` `^0.7` alongside `^0.6` and updates installation docs/generated guidance to match (#31)

### Tests
- Added regression coverage for integer Eloquent user IDs, string user IDs, and missing current users in MCP dashboard user resolution

## [2.5.0] - 2026-05-06

### Added
- **Revision-aware entry workflows** — When a collection has revisions enabled, the MCP server now respects Statamic's editorial workflow instead of bypassing it with direct saves. Updates to published entries create a working copy (published content unchanged), creates use `store()` for draft + initial revision, and publish/unpublish delegate to Statamic's built-in revision-aware methods (#30)
- **New entry actions**: `list_revisions`, `get_revision`, `restore_revision`, `publish_working_copy` — full revision lifecycle management via the `statamic-entries` router
- **`version` parameter on entry get** — Retrieve `published`, `working_copy`, or `latest` version of an entry
- **`HandlesRevisions` trait** — Encapsulates revision-aware save, list, get, and restore operations matching the Statamic CP's exact editorial workflow
- **Confirmation gate defaults for revision actions** — `restore_revision` and `publish_working_copy` now require confirmation in production by default
- **31 new tests** covering the full revision lifecycle (create → working copy → list revisions → restore → publish)

### Fixed
- **Multi-site response in `publishWorkingCopyAction`** — Re-fetches entry with site context to return correct localized data
- **Stale revision metadata after restore** — `revision_status` and `restored_as_working_copy` now reflect actual state after `restoreRevisionAction`
- **`normalizeTableCell` unbounded recursion** — Table cell normalization now unwraps one level only, preventing stack overflow on deeply nested structures
- **`filterOutputFields` denied field stripping** — Denied fields are now correctly stripped from list responses and nested entry data, not just top-level get responses
- **`generateBlueprint` field array shape** — Blueprint generation now produces the correct indexed handle/field format
- **`revision_message` type safety** — `publishWorkingCopyAction` validates that revision message is a string before passing to Statamic
- **PHPStan L8 compliance** — Resolved mixed offset access in `filterOutputFields` recursive field filtering

## [2.4.0] - 2026-05-05

### Added
- **Per-field wire-format spec** — `BlueprintsRouter::get` now emits a `_format_spec` per field describing the exact wire format (shape, allowed node types, set handles, canonical examples). Covers bard (inline + full), replicator, grid, group, markdown, scalar, select/checkbox, relationship, asset, table, and date fields. Controllable via `include_format_spec` (default `true`) and `max_format_depth` (default 2, max 5) parameters (#29)
- **`FieldFormatException`** — new exception class for malformed bard/replicator/grid/table input, with precise field-path error messages that survive production sanitization
- **Client-safe exception allow-list** — `FieldFormatException`, `ValidationException`, `FieldtypeNotFoundException`, and `BlueprintNotFoundException` messages now reach the client in production instead of being replaced with a generic placeholder
- **Configurable confirmation actions** — new `confirmation.actions` config block allows per-domain control over which actions require confirmation tokens. Domains not listed fall back to `default`. `*` gates every action; `[]` disables the gate. Shipped defaults preserve existing behaviour (#26)
- **`ConfirmationActionGate`** — new helper that resolves `(domain, action)` → gated? from config, replacing the previous hardcoded logic in `RequiresConfirmation`

### Fixed
- **Entry slug self-collision on update** — `updateEntry()` no longer fails with "slug already taken" when updating an entry without changing its slug. The fix passes the current entry ID as exclusion to `UniqueEntryValue`, matching the pattern used in `createEntry()` (#28)
- **Table cell normalization** — `SanitizesFieldData` now correctly normalizes `{value: …}` objects in table cells to plain strings, preventing `[object Object]` rendering in the CP
- **Playwright login throttling in CI** — Browser tests now use a shared `globalSetup` + `storageState` pattern (single login per run) instead of per-test login, preventing Statamic's login throttle from failing the last test

## [2.2.4] - 2026-04-14

### Fixed
- **Critical:** Update action on entries, terms, and globals no longer crashes with `Cannot access offset of type string on string` when blueprints include third-party fieldtypes (e.g., SEO Pro) — validation now falls back to incoming-only fields when a `TypeError` occurs in the full-merge validation pipeline
- **OAuth CIMD discovery:** `cimd_enabled` config checks now use `(bool)` cast with `true` default — strict `=== true` comparison against env strings silently disabled CIMD, and published configs missing the key (due to `mergeConfigFrom` shallow merge) returned `null`
- **OAuth path-suffixed discovery:** Added `/.well-known/oauth-authorization-server/{path}` and `/.well-known/oauth-protected-resource/{path}` routes per RFC 8414 §3.1 — MCP clients discovering metadata for a server at e.g. `/mcp/statamic` use path insertion and previously got 403

### Added
- **OAuth 2.1 CIMD support:** Client ID Metadata Document (CIMD) resolution for OAuth authorization — MCP clients can now present verified application identity (name, logo, policy URLs) on the consent screen
- CIMD resolver with SSRF protection, JSON-LD validation, and configurable caching
- Consent screen shows verified client metadata when available (name, logo, redirect URIs)
- `/.well-known/oauth-authorization-server` now advertises `client_id_metadata_document_supported`
- 10 new update validation tests covering deep nested replicator/bard/grid/group blueprints, round-trip create→update, and simulated crashing third-party fieldtypes
- 24 discovery endpoint tests covering CIMD config edge cases, path-suffixed discovery, CP route changes, revocation endpoint, and full client discovery flow simulation (protected-resource → path-suffixed AS metadata → CIMD check)
- Comprehensive CIMD test suite (unit, feature, E2E)

## [2.1.0] - 2026-04-13

### Fixed
- **Critical:** Entry updates with `terms` field type no longer crash with "Cannot access offset of type string on string" (ENG-697)
- **Critical:** Data saved via MCP now matches CP format — all routers (entries, terms, globals) call `$fields->process()->values()` after validation, running fieldtype transformations (Terms prefix stripping, Bard node normalization, Relationship wrapping)
- **Critical:** OAuth auth code and refresh token double-spend prevented — added `fflush()` before lock release in `BuiltInOAuthDriver`
- **Security:** OAuth `client_name` is now sanitized with `strip_tags()` on registration to prevent stored XSS from unauthenticated clients
- **Security:** OAuth mutation endpoints (`/mcp/oauth/token`, `/register`, `/revoke`) now enforce HTTPS in production via `EnsureSecureTransport` middleware
- **Security:** Removed inconsistent hardcoded scope fallbacks in `AuthorizeController` — config file is now the single source of truth
- Collection `taxonomies` field now persists on create and update (previously silently ignored)
- Taxonomy `preview_targets` and `default_status` now persist on create and update
- Navigation `collections` now persists on create and update
- Removed broken `$taxonomy->collections()` setter call from `configureTaxonomy()` — the association is stored on the collection side
- File handle leak in `BlueprintsRouter` when `flock()` fails after `fopen()` succeeds
- Missing `fflush()` before lock release in `FileTokenStore::updateIndex()` and `removeFromIndex()`
- Relationship fields (`terms`, `entries`, `users`, `assets`) and `checkboxes` now normalize bare strings to arrays before validation

### Changed
- **OAuth default scopes** changed from `*` (all permissions) to read-only: `content:read`, `blueprints:read`, `structures:read`, `entries:read`, `terms:read`, `globals:read`, `assets:read`, `system:read`, `content-facade:read`. Override via `STATAMIC_MCP_OAUTH_DEFAULT_SCOPES` env var.
- `sanitizeStoredFieldDataForValidation()` marked as `@deprecated` — exists only for backward compatibility with content saved by MCP prior to v2.1 without the `process()` step. Safe to remove once all MCP-created content has been re-saved.

### Added
- `SanitizesFieldData` trait for pre-validation input normalization across all content routers
- 8 new integration tests for terms field updates (ENG-697 reproduction)
- 6 new structure router tests for taxonomy and navigation field persistence

## [2.0.4] - 2026-04-10

### Fixed
- **Critical:** Entry creation no longer crashes with "Cannot access offset of type string on string" when data contains complex nested fields (Bard, Replicator)
- Date fields now accept any common format (Y-m-d, Y-m-d H:i, ISO 8601, `{date, time}` objects) — values are normalized to the Zulu format Statamic expects before validation
- `date` and `published` in entry data are now correctly extracted as first-class entry properties instead of failing blueprint validation on dated collections

### Added
- `NormalizesDateFields` trait for consistent date handling across all routers (Entries, Terms, Globals)
- 13 new integration tests covering date normalization, published extraction, and error handling

## [2.0.3] - 2026-04-09

### Fixed
- **Critical:** Blueprint update action no longer destroys existing fields — fields are now merged by default instead of replaced
- Blueprint update preserves tab and section organization in multi-tab blueprints

### Added
- `replace_fields` parameter on blueprint update for explicit full-replacement when needed

## [2.0.2] - 2026-03-19

### Fixed
- Install command no longer crashes on sites without a database — migrations are now skipped automatically when file-based storage drivers are configured (the default)
- Config publish prompt: confirming "Overwrite? yes" now actually overwrites the file (previously `--force` stayed false, so `vendor:publish` silently skipped it)
- Migration failures are caught with actionable guidance instead of crashing the installer
- Completion message now reflects what actually happened during install

### Added
- `--skip-migrations` flag on `mcp:statamic:install` as an explicit escape hatch

## [2.0.1] - 2026-03-18

### Fixed
- Token expiry date validation no longer blocks submission — `max_token_lifetime_days` is now a default suggestion, not a hard server-side rejection
- Token form error feedback uses Statamic toast notifications and native `ui-error-message` components with red border highlighting

### Added
- Scope presets (Read Only, Content Editor, Full Access) in token create/edit form, matching documented common combinations
- Preset-aware badge display in admin token table — shows preset name instead of listing individual scopes
- Admin token form now uses Statamic-style grouped permission cards with per-group "Check All"

### Removed
- Internal development plans and specs (`docs/superpowers/`) accidentally included in v2.0.0

## [2.0.0] - 2026-03-18

### Breaking Changes

#### Statamic v5 Support Removed
- **Statamic v6.6+ only** — minimum requirement is now `statamic/cms:^6.6`
- **Laravel 12+ only** — supports `laravel/framework:^12.0` and `^13.0` (via Statamic v6)
- Removed `StatamicVersion` dual-version detection helper
- Removed v5 compatibility shims and feature flags

#### Laravel MCP Upgraded to v0.6
- **laravel/mcp** upgraded from `^0.2` to `^0.6`
- Tools now use `#[Name]` and `#[Description]` attributes instead of methods
- `BaseStatamicTool` now wraps `handle()` — tools implement `executeInternal()`
- Response format changed to `Response::structured()` / `Response::error()`
- `ToolResult` and `ToolInputSchema` classes removed

#### Architecture: Single-Purpose Tools → Router Pattern
- **11 MCP tools** replace 140+ individual tools
- Each router handles multiple actions via `action` parameter
- Tool names changed from dot notation (`statamic.blueprints.list`) to hyphenated routers (`statamic-blueprints` with `action: list`)
- `type` parameter renamed to `resource_type` (avoids JSON Schema keyword collision)

#### Config Restructured
- Per-tool config (`tools.statamic.content.web_enabled`) replaced with simple toggles (`tools.entries.enabled`)
- Per-tool rate limiting removed — single global `rate_limit.max_attempts`
- New sections: `stores`, `storage`, `oauth`, `security`, `dashboard`
- Re-publish required: `php artisan vendor:publish --tag=statamic-mcp-config --force`

### Added

#### Storage Driver Abstraction
- `TokenStore` and `AuditStore` contracts with config-based class binding
- File drivers (default): YAML tokens with hash index, JSONL audit with SplFileObject
- Database drivers: Eloquent with atomic operations
- `mcp:migrate-store` command for file↔database migration
- `mcp:prune-audit` and `mcp:prune-tokens` commands

#### OAuth 2.1 Authorization Server
- Discovery endpoints (`.well-known/oauth-protected-resource`, `.well-known/oauth-authorization-server`)
- Dynamic Client Registration (RFC 7591) with per-IP quotas
- Authorization Code + PKCE S256 with Blade consent screen
- Refresh token rotation (30-day TTL)
- Token revocation endpoint (RFC 7009)
- `OAuthDriver` interface with built-in file driver and database driver
- Live-tested with ChatGPT and Claude Desktop

#### Scoped API Token System
- 21 granular permission scopes via `TokenScope` backed string enum
- SHA-256 hashed token storage
- Custom `McpTokenGuard` registered as `mcp` auth guard
- `AuthenticateForMcp` middleware with Bearer + Basic Auth fallback
- `RequireMcpPermission` middleware for scope validation

#### CP Dashboard (Vue 3 + KITT UI)
- User page (`/cp/mcp`): Connect + My Tokens
- Admin page (`/cp/mcp/admin`): All Tokens, Activity log, System info
- Stateful tab URLs (`?tab=activity`)
- Connect panel with client config snippets for Claude/Cursor/ChatGPT/Windsurf

#### Domain Routers
- `statamic-blueprints` — list, get, create, update, delete, scan, generate, types, validate
- `statamic-entries` — list, get, create, update, delete, publish, unpublish
- `statamic-terms` — list, get, create, update, delete
- `statamic-globals` — list, get, update
- `statamic-structures` — list, get, create, update, delete, configure (collections, taxonomies, navigations, sites, global sets)
- `statamic-assets` — list, get, create, update, delete, move, copy, upload (containers + assets)
- `statamic-users` — list, get, search, create, update, delete, activate, deactivate, assign_role, remove_role
- `statamic-system` — info, health, cache_status, cache_clear, cache_warm, config_get, config_set
- `statamic-content-facade` — content_audit, cross_reference

#### Agent Education Tools
- `statamic-system-discover` — intent-based tool and action discovery
- `statamic-system-schema` — tool schema inspection

#### Security Hardening
- Centralized web context security guard in `BaseRouter`
- Path traversal protection on all file-based stores
- Recursive null-byte validation on tool arguments
- Atomic rate limiting per-IP and per-token
- OAuth scope injection prevention
- PKCE S256 strict enforcement with timing-safe comparison
- Constant-time Basic Auth to prevent user enumeration
- PII redaction in audit logs
- `config_set` restricted to CLI-only
- CORS wildcard rejected in production
- Directory permissions 0700 for token/OAuth storage
- Correlation ID validation (alphanumeric, max 128 chars)
- HTTPS error messages don't leak env variable names
- Per-IP OAuth client registration quota (default 5)

#### Audit Logging
- Single entry per tool call with user/token/IP context
- Mutation tracking (resource type, id, changed fields)
- Pluggable storage backends (file JSONL or database)
- Admin dashboard with filters and detail panel

#### Events
- `McpTokenSaved` and `McpTokenDeleted` for Statamic Git automation

#### Documentation
- Complete docs site: introduction, getting-started, authentication, configuration, tools
- UPGRADE.md migration guide from v1.x

### Changed
- `web.enabled` now defaults to `true` (was `false`)
- `symfony/yaml` constraint widened to `^7.0 || ^8.0`
- All error responses use standardized envelope format
- `parseBytes()` replaced with PHP 8.3 `ini_parse_quantity()`
- `DatabaseTokenStore` uses `fill()` instead of `forceFill()`

### Removed
- Statamic v5 compatibility layer and `StatamicVersion` helper
- 140+ individual single-purpose tool classes (replaced by 11 routers)
- Dot-notation tool names
- `getToolName()` / `getToolDescription()` method pattern
- `ToolResult` and `ToolInputSchema` imports
- `AuditService` (consolidated into `ToolLogger`)
- `McpRateLimiter` (dead code)
- `statamic-content` router (split into entries, terms, globals)
- `HandlesContainers` trait (dead code — shadowed by AssetsRouter)
- `decay_minutes` config key (was unused)
- `web.middleware` config key (never existed)
- Deprecated `ToolLogger` no-op methods
- Custom OAuth login page

---

## [1.4.0] - 2025-01-19

### Added

#### Statamic v6 Dual Version Support
- Full compatibility with both Statamic v5.65+ and v6.0+
- Automatic version detection — no code changes needed when upgrading
- Zero breaking changes — all tools work identically across versions
- Asset permission compatibility for both v5 and v6 models

#### Version Detection System
- `StatamicVersion` helper class for runtime version detection
- Methods: `isV6OrLater()`, `supportsV6OptIns()`, `hasV6AssetPermissions()`

#### Testing Infrastructure
- GitHub Actions test matrix for PHP 8.3 × Statamic 5.65/6.0
- Automated dual-version validation in CI/CD

### Changed
- **PHP**: Minimum version raised to `^8.3`
- **Statamic CMS**: Updated to `^5.65|^6.0`
- **Laravel**: Support for `^11.0|^12.0`
- **Pest**: Updated to `^4.1`
- PHPStan Level 8 compliance across all files
- Composer minimum-stability changed from `dev` to `stable`

---

## [1.3.0] - 2025-01-15

### Added
- Blueprint type analysis and generation tools
- Comprehensive global management (sets and values)
- Advanced template performance analysis
- Navigation structure management
- Enhanced cache management with selective clearing

---

## [1.2.0] - 2025-01-10

### Added
- Entry management tools (CRUD operations)
- Term management tools (taxonomy terms)
- Template validation and linting
- Development workflow tools

---

## [1.1.0] - 2025-01-05

### Added
- Collection and taxonomy management
- Blueprint scanning and validation
- System information and cache tools

---

## [1.0.0] - 2025-01-01

### Added
- Initial release
- Core MCP server functionality
- Basic blueprint and content management
- Laravel MCP v0.2.0 integration
- Comprehensive test suite

[4.0.2]: https://github.com/cboxdk/statamic-mcp/compare/v4.0.1...v4.0.2
[4.0.1]: https://github.com/cboxdk/statamic-mcp/compare/v4.0.0...v4.0.1
[4.0.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.7.0...v4.0.0
[3.7.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.6.3...v3.7.0
[3.6.3]: https://github.com/cboxdk/statamic-mcp/compare/v3.6.2...v3.6.3
[3.6.2]: https://github.com/cboxdk/statamic-mcp/compare/v3.6.1...v3.6.2
[3.6.1]: https://github.com/cboxdk/statamic-mcp/compare/v3.6.0...v3.6.1
[3.6.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.5.0...v3.6.0
[3.5.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.4.1...v3.5.0
[3.4.1]: https://github.com/cboxdk/statamic-mcp/compare/v3.4.0...v3.4.1
[3.4.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.3.0...v3.4.0
[3.3.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.2.1...v3.3.0
[3.2.1]: https://github.com/cboxdk/statamic-mcp/compare/v3.2.0...v3.2.1
[3.2.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.1.0...v3.2.0
[3.1.0]: https://github.com/cboxdk/statamic-mcp/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.10.1...v3.0.0
[2.10.1]: https://github.com/cboxdk/statamic-mcp/compare/v2.10.0...v2.10.1
[2.10.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.9.1...v2.10.0
[2.9.1]: https://github.com/cboxdk/statamic-mcp/compare/v2.9.0...v2.9.1
[2.9.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.8.0...v2.9.0
[2.8.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.7.0...v2.8.0
[2.7.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.6.1...v2.7.0
[2.6.1]: https://github.com/cboxdk/statamic-mcp/compare/v2.6.0...v2.6.1
[2.6.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.5.0...v2.6.0
[2.5.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/cboxdk/statamic-mcp/compare/v2.3.0...v2.4.0
[2.0.0]: https://github.com/cboxdk/statamic-mcp/compare/v1.4.0...v2.0.0
[1.4.0]: https://github.com/cboxdk/statamic-mcp/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/cboxdk/statamic-mcp/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/cboxdk/statamic-mcp/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/cboxdk/statamic-mcp/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/cboxdk/statamic-mcp/releases/tag/v1.0.0
