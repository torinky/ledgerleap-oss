# MCP Architecture & Flow

**Purpose:** Developer-facing technical reference for LedgerLeap's Model Context Protocol (MCP) implementation — server architecture, tool contracts, authentication, data structures, and transport layer.

**Audience:** LedgerLeap developers and technical contributors.

---

## Scope

This document covers the MCP server (`LedgerLeapServer`), all registered MCP tools, the dual transport layer (STDIO + HTTP), authentication and authorization flow, response optimization conventions, content data structure alignment, and known constraints.

It does **not** cover roadmap items, planning artifacts, or work-in-progress notes. Those live in the private work notes directory.

---

## Architecture

### System Diagram

```
┌─────────────────┐    MCP Protocol    ┌─────────────────┐
│   LLM Client      │ ←─────────────────→ │ LedgerLeap      │
│  (Claude/GPT etc.)│                    │ MCP Server       │
│                   │                    │                   │
│  • Natural language│                    │  • Ledger tools   │
│  • Tool invocation │                    │  • Database       │
│  • Response gen    │                    │  • Auth / ACL     │
└─────────────────┘                    └─────────────────┘
       │                                        │
       │                                        │
    User dialogue                          Laravel application
```

### Components

| Component | Role |
|---|---|
| `LedgerLeapServer` (`app/Mcp/Servers/LedgerLeapServer.php`) | Registers tools, declares `instructions` (LLM system prompt), exports server metadata. |
| Tool classes (`app/Mcp/Tools/`) | Each tool implements one user-facing operation (search, create, update, etc.). |
| `AuthenticatedMcpTool` trait (`app/Mcp/Traits/`) | Shared authentication + folder-permission enforcement for all tools. |
| `ResponseHelper` / `TranslationHelper` | Shared response formatting and translation-key resolution. |
| Laravel MCP library | Protocol wire format, STDIO transport, tool routing. |

### `instructions` Property

`LedgerLeapServer::$instructions` is a Markdown string sent to the LLM at connection time as part of the `initialize` handshake. It provides:

- Semantic role definition for the assistant.
- Translation-key and `__summary__` / `__display_fields__` usage guidance.
- Natural-language query → tool parameter mapping examples (e.g., "昨日" → date filter).

The property is **not** evaluated per-request — it is fixed at server bootstrap.

---

## MCP Tools

### Tool Inventory

| Tool | Purpose |
|---|---|
| `GetClientBootstrapManifestTool` | Resolve bootstrap manifest (capabilities, resources, prompts) for an authenticated MCP client. |
| `GetFoldersTool` | List folders the authenticated user can read, with IDs and paths for scoping later calls. |
| `GetLedgerDefinesTool` | List accessible ledger definitions; supports title-fragment lookup and folder scoping. `permission=write` returns only the definitions `CreateLedgerTool` accepts (none without `create_ledgers`). |
| `GetLedgerDetailTool` | Fetch single-ledger detail with column definitions, workflow state, and editability. Accepts `ledger_ids` (max 20) to batch-fetch several records in one request. |
| `GetRelatedLedgersTool` | Return related ledger candidates by number, name, word, and semantic clues, plus identity rows and per-type counts for unreadable ledgers. |
| `GetSearchTermsTool` | Extract synonym and technical-term candidates from a search phrase before searching. |
| `GetTagsTool` | List tags, optionally filtered by a partial name. |
| `SuggestQueriesTool` | Suggest query candidates from a partial phrase by combining keyword matching and semantic similarity. |
| `SearchLedgersTool` | Full-text / date / creator / folder / tag search with synonym-aware query expansion. `format=list` returns a lightweight id/status/score-only shape (with `meta` included by default); `mode=count` returns only the total. |
| `CreateLedgerTool` | Create a new ledger under a given folder and ledger definition. Requires `create_ledgers` and write access to the definition's folder, the same as the web screens. |
| `UpdateLedgerTool` | Apply a partial content patch (column-ID keyed) to an existing ledger. Supports `dry_run` and an optional `expected_latest_diff_id` that rejects the write when the ledger moved since it was read. Both updates and `dry_run` require `LedgerPolicy::view` and `LedgerPolicy::update` (`view_ledgers`, `update_ledgers`, folder `READ` and `WRITE`). |
| `GetPendingApprovalsTool` | List pending inspection and approval tasks assigned to the authenticated user. |
| `GetWorkflowHistoryTool` | Fetch workflow history; supports two-version diff comparison (`base_diff_id` / `target_diff_id` or `compare_latest_vs_previous`). |
| `ExecuteApprovalTool` | Execute approval actions (approve, return to draft). |
| `ClaimWorkflowTaskTool` | Claim a workflow task (assign to self). |
| `GetActivityLogTool` | Return activity logs, filtered by period, user, folder, or ledger. |
| `GetLedgerStatsTool` | Aggregate ledger creation counts by period, ledger definition, status, and creator. |
| `GetUserActivityStatsTool` | Aggregate user activity by period, event type, user, and time of day. |
| `GetFolderStatsTool` | Return statistics for the folders the authenticated user can access. |
| `ReadMcpResourceTool` | Read an MCP resource by URI. |

### Resources and Prompts

The server registers three resources and one prompt:

| Resource | Purpose |
|---|---|
| `BootstrapClientResource` | Static onboarding card (`text/markdown`). |
| `LedgerAttachmentResource` | Attachment metadata as JSON, read through `resources/read`. |
| `LedgerAttachmentBinaryResource` | Binary attachment payload for clients that read blobs. |

`BootstrapClientSkillsPrompt` provides the client-facing skills prompt through the `prompts` capability.

### Standard Update Workflow

The recommended MCP update flow enforces a read-before-write pattern:

```
SearchLedgersTool → GetLedgerDetailTool → GetLedgerDefinesTool
  → UpdateLedgerTool(dry_run=true) → UpdateLedgerTool
```

`dry_run` returns a minimal column-level diff (`changed_columns`) without persisting.

### Related Ledger Investigation

`GetRelatedLedgersTool` returns the clues taken from the source ledger (`clues`) and, for each readable candidate, the clues it matched (`hits`, `matched_kinds`: `num` / `name` / `word` / `sem`), a semantic `score`, and enough identifying information for follow-up detail queries.
Candidates matched by only one word come back in `weak_related_ledgers`.
`order` chooses `relevance` (Reciprocal Rank Fusion of the clue lists) or `recent`.
Unreadable ledgers never come back with IDs, links, or content: `disclosed_identities` holds only the marked identifier, title, and owners, and `unreadable_counts` holds per-type counts with the ledger type and folder owners.
The unreadable side uses one rate limit per call (channel `mcp`) and is skipped when the user does not belong to the source ledger's tenant.

### Workflow History Comparison

`GetWorkflowHistoryTool` returns:
- `changed_fields`, `changed_by`, `changed_at`
- Version identifiers for both sides of the comparison
- Minimal `next_actions` hints

The internal diff engine is not exposed in the response.

### Bootstrap Manifest Tool

`GetClientBootstrapManifestTool` accepts `client_type`, `role_profile`, `model_profile`, and `language`, and reuses `BootstrapManifestService::resolve()` to return a client-facing bundle: `recommended_capabilities`, `resources`, `prompts`, `files`, `placement_instructions`, `warnings`.

---

## Authentication

### Token-Based Auth

```
Request → auth:sanctum middleware → AuthenticatedMcpTool::authenticateUser()
```

Two paths are supported:

1. **HTTP transport**: `auth:sanctum` middleware resolves the user from the `Authorization: Bearer` header. The token's ability is checked on every tool call.
2. **Local CLI / token fallback**: when no user is authenticated, the tool reads `MCP_AUTH_TOKEN`, resolves a `PersonalAccessToken`, checks its expiry and ability, updates `last_used_at`, and calls `Auth::setUser()`. It repeats this on every tool call, so a token that expires or is revoked while the server runs stops working. The expiry rules are the same as HTTP (`App\Services\Mcp\StdioTokenGuard`).

A stopped key fails on both paths and on REST. The rule lives in one place, `App\Models\ApiKey::isUsable()`, which `AppServiceProvider` registers with `Sanctum::authenticateAccessTokensUsing()`.

Both paths use the same ability check (`App\Enums\TokenAbility::allowsMcp()`).
A tool with the `#[IsReadOnly]` attribute, and every resource, accepts `read:*`, `mcp:*` or `*`.
A tool without the attribute counts as a write tool and needs `mcp:*` or `*`.
Add the attribute to a new tool only when it changes nothing.

After the user is resolved, both paths require an initialized tenant.
HTTP gets it from the route middleware.
The local path reads `MCP_TENANT` (a tenant id), checks that the user has access to that tenant, and calls `tenancy()->initialize()` before the tool runs.
It skips this step when tenancy is already initialized, so a stdio server cannot switch to another tenant on a later call.
If `MCP_TENANT` is missing or names a tenant the user cannot access, the tool call fails and no tenant is initialized.

### Tenant Access Enforcement

Remote HTTP routes include `EnsureAuthenticatedUserHasCurrentTenantAccess` middleware — the authenticated user must have active access to the current tenant, regardless of token abilities.

The local stdio transport has no per-request middleware, so `AuthenticatedMcpTool::authenticateUser()` pins the tenant from `MCP_TENANT` on every tool call.
A stdio server therefore serves one tenant; register one server per tenant to use more than one.

### Folder Permission Checks

Tools that reference a `folder_id` call `AuthenticatedMcpTool::checkFolderPermissionOrError()` which gates on the user's `READ`/`WRITE` permission for that folder via `WritableFolderRepository`.

Tools that return or act on a ledger (detail, related, workflow history, approve, return to draft, claim) check `LedgerPolicy::view`, the same policy as the web screens: `view_ledgers` plus `READ` on the folder.
Search, counts, and period statistics for ledger records use the same range through `UserService::readableFolderIdsForLedgers()`.
Semantic search checks the current folder of the ledger definition, even if the index still lists the previous folder.
For activities without a subject, such as searches, `GetUserActivityStatsTool` counts only the caller's own activity unless the caller has `view_activity_logs`, which includes everyone in the tenant.
`GetFolderStatsTool` counts by folder `READ` only, because record counts are structure information that the web list also shows.
`GetPendingApprovalsTool` uses `RecordDisplayName` with display level 1 columns only, falling back to the definition name and record ID.
It returns a null `deadline` when the user cannot view the ledger.
`workflow.editable` is true only when the ledger is not locked and `LedgerPolicy::update` allows the user.

---

## Data Flow

### Request → Response

```
LLM Client                    MCP Server
    │                              │
    │ ─── initialize ──────────→   │  sends server name, version, instructions, tool list
    │ ←── server_info ──────────   │
    │                              │
    │ ─── tools/call ──────────→   │  Tool::handle() → Service → DB
    │ ←── result ───────────────   │  JSON-RPC response with structured payload
```

### Response Conventions

Every tool response that targets LLM consumption uses two underscore-prefixed keys:

| Key | Purpose |
|---|---|
| `__summary__` | Natural-language summary the LLM should present first. |
| `__display_fields__` | Map of Japanese display label → value, for LLM-driven table/bullet rendering. |

#### Example (SearchLedgersTool, `format=summary`)

```json
{
  "ledgers": [
    {
      "id": 112,
      "__display_fields__": {
        "件名": "2025年1月18日営業日報",
        "ステータス": "承認待ち",
        "更新日時": "2025年1月18日 18:30"
      }
    }
  ],
  "total": 2,
  "__summary__": "あなたが昨日作成した台帳は2件です。"
}
```

The raw machine-readable fields remain in the response alongside `__display_fields__` and `__summary__`.

### Translation Keys

All user-visible strings in MCP responses must use `trans()` / `__()` with keys from `lang/ja/ledger.php`. Hardcoded Japanese strings are not permitted. The existing translation system already covers workflow states, activity log columns, mail bodies, and common UI labels — reuse them before adding new keys.

---

## Data Structures

### Ledger `content` Array

`Ledger::$content` is a **numeric-indexed array**, not an associative array. Each index corresponds to a `column_define` entry ID.

```php
// Column definition (from LedgerDefine)
$columnDefine = [
    ['id' => 0, 'name' => 'title',  'type' => 'text'],
    ['id' => 1, 'name' => 'amount', 'type' => 'number'],
    ['id' => 2, 'name' => 'memo',   'type' => 'textarea'],
];

// Corresponding content
$content = [0 => 'タイトル', 1 => 1000, 2 => '備考'];

// Access
$title  = $content[0];
$amount = $content[1];
$memo   = $content[2];
```

**Rules:**
- Never use `data_get()` on content — use direct array access.
- Never `json_encode()` cast-array columns (`files`, `chk`, etc.).
- `content_attached` requires the `[0 => []]` sentinel at index 0. Note: raw `content_attached` is excluded from all MCP tool responses; MCP clients receive formatted `attachments[]` instead (see Tool Inventory for `SearchLedgersTool` and `GetLedgerDetailTool`).
- `latest_diff_id` must be set explicitly; the factory does not cascade it.

### Column-Define → Display Mapping

The `RecordsTable` Blade component and summary-formatted MCP responses both derive display logic from `column_define`. Title extraction uses column ID 0 or the first column whose name matches a title heuristic.

---

## Configuration

### Routes (HTTP Transport)

```php
// Path-based (recommended)
Mcp::web('/{tenant}/mcp/ledgerleap', LedgerLeapServer::class)
    ->middleware([
        InitializeTenancyByPath::class,
        'auth:sanctum',
        EnsureAuthenticatedUserHasCurrentTenantAccess::class,
    ]);

// Subdomain-based (compatibility)
Mcp::web('/mcp/ledgerleap', LedgerLeapServer::class)
    ->middleware([
        InitializeTenancyByDomain::class,
        'auth:sanctum',
        EnsureAuthenticatedUserHasCurrentTenantAccess::class,
    ]);
```

### Commands

```bash
php artisan mcp:start ledgerleap:mcp      # Start STDIO server
php artisan mcp:inspector ledgerleap:mcp  # Browser-based debugger at localhost:6274
```

### Token Generation

```php
// Tinker
$user = User::find(1);
$token = $user->createToken('MCP Access');
echo $token->plainTextToken;
```

---

## Constraints & Edge Cases

### Mroonga Full-Text Search

Mroonga does **not** support composite `MATCH() AGAINST()` across multiple columns. For multi-column searches, combine with `OR`:

```sql

-- ❌ Does not work
SELECT * FROM ledgers WHERE MATCH(content, content_attached) AGAINST('keyword');

-- ✅ Works
SELECT * FROM ledgers WHERE
  MATCH(content) AGAINST('keyword') OR
  MATCH(content_attached) AGAINST('keyword');
```

### N+1 Prevention

Eager-load relations before iterating search results:

```php
$ledgers = Ledger::query()
    ->withNeededRelations()
    ->with(['define.folder'])
    ->get();
```

`LedgerService::searchLedgersForApi()` builds its `meta` dictionary
(`ledger_defines`/`folders`/`users`, deduplicated by ID) from independent queries against the
distinct IDs present in the result set, rather than from relations eager-loaded onto each
`Ledger` record. Whether those per-record relations are also attached is controlled by the
`attachRecordRelations` parameter (default `true`):

- REST API callers (`SearchController`, `LedgerController`) rely on the default `true` so that
  `LedgerResource` — which assumes `define`/`folder`/`tags` are already loaded — keeps working
  unchanged.
- `SearchLedgersTool` (MCP) calls with `attachRecordRelations: false`, since its response is built
  entirely from the normalized `meta` dictionary and never needs the relations attached to
  individual records. This avoids serializing the same definition/folder/tag data once per
  record in addition to once in `meta`.

`GetLedgerDetailTool`'s batch mode (`ledger_ids`) applies the same principle at the batch level:
relations for the whole batch are eager-loaded in a single query
(`Ledger::whereIn('id', $ids)->with([...])`) rather than once per requested ID.

### Error Handling

Tools return typed error responses:

```php
// Auth
Response::error('Authentication token not provided.', 401);
Response::error('Invalid authentication token.', 401);

// Permission
Response::error('Insufficient permissions.', 403);

// Server
Response::error('Internal server error.', 500);
```

Exceptions that reach the MCP library layer are logged via `Log::error()` before the error response is emitted.

Search-related tools (`SearchLedgersTool`, `GetLedgerDetailTool`) catch `Throwable` rather than
`Exception`, so that PHP `Error`/`TypeError` cases are also handled instead of bubbling up to the
framework's default handler (which could otherwise leak a stack trace into the JSON response when
`APP_DEBUG` is enabled). Validation-style exceptions (e.g. a missing required parameter) still
return a descriptive message to the client; unexpected internal exceptions are logged with full
detail and return a generic, classified message instead.

### Debugging

API/MCP search debug logs are written to a dedicated `mcp` log channel
(`config/logging.php`, `storage/logs/mcp.log`) instead of the default channel, so this traffic
stays isolated from the general application log and never gets forwarded to `stderr`/Slack even if
those are added to the default stack later:

```php
Log::channel('mcp')->info('MCP SearchLedgers called', [
    'user_id' => $user->id,
    'total' => $results['total'],
]);
```

Only metadata (counts, timings, parameter names) is logged — ledger content, attachment extracted
text, and full response payloads are never written to this channel.

Use `php artisan mcp:inspector ledgerleap:mcp` for interactive protocol inspection.

### Transport

| Transport | Use Case |
|---|---|
| STDIO | Local CLI / IDE integration |
| HTTP | Remote AI client (Claude, ChatGPT, etc.) |

HTTP transport requires a valid Sanctum token. Path-based tenant URLs are preferred over subdomain-based.

---

## Evidence

- Public API contract: `docs/api/README.md`, `docs/api/openapi.json`
- Translation keys: `lang/ja/ledger.php`
- Scoring system: `docs/development/scoring-system.md`
- Bootstrap manifest: `app/Services/Ai/BootstrapManifestService.php`
