# MCP Client Guide

## Summary
The Model Context Protocol (MCP) implementation in LedgerLeap enables LLM clients (such as Claude, ChatGPT, or local models via LM Studio/Ollama) to interact directly with the ledger management system. Through a set of standardized tools, prompts, and resources, an AI agent can perform complex business workflows using natural language: searching ledgers, retrieving detailed content, managing workflow statuses, and accessing attachment metadata.

## Prerequisites

- Network access to the LedgerLeap host.
- A Sanctum token with the `mcp:*` ability or the wildcard `*` ability. A `read:*` token works for read-only use.
- The tenant slug for the path-based route.

## Contract & Surface
The MCP server is exposed via an HTTP endpoint that follows the standard LedgerLeap tenant-aware routing pattern.

### Endpoint Structure
Clients connect to one of two routes:
- **Path-based (recommended):** `https://{domain}/{tenant}/mcp/ledgerleap`
- **Domain-based:** `https://{tenant-domain}/mcp/ledgerleap`

The path-based route resolves the tenant from the URL segment; the domain-based route resolves it from the request host.

The server implementation is defined in `app/Mcp/Servers/LedgerLeapServer.php`.

### Authentication
Access requires a Laravel Sanctum Bearer token. The token must carry the `mcp:*` ability or the wildcard `*` ability. A token with only `read:*` can call the tools marked `readOnlyHint` and read resources; tools that change data return an error. Users issue a token from **API キー** in their profile, where they choose its ability and expiry (30, 90 or 365 days). The value is shown once. A stopped or expired token fails from the next call. To generate a token with `mcp:*` for testing:
```bash
./vendor/bin/sail artisan demo:generate-mcp-token
```

**Headers:**
```http
Authorization: Bearer <MCP_TOKEN>
Accept: application/json
Content-Type: application/json
```

`Authorization` is required. The endpoint adds `Accept: application/json` when the header is missing, so authentication failures still return JSON.

## Parameters & Fields
The MCP server provides a bootstrap manifest to help clients discover available capabilities and optimize their context window. `GetClientBootstrapManifestTool` assembles it through `app/Services/Ai/BootstrapManifestService.php`; the `ledgerleap://bootstrap/{client}` resource returns a shorter bootstrap card.

### Bootstrap Manifest Structure
The `GetClientBootstrapManifestTool` returns a structured bundle containing:
- **`recommended_capabilities`**: A list of high-level tasks the agent can perform.
- **`resources`**: URI templates for accessing static or dynamic data (for example `ledgerleap://bootstrap/{client}`).
- **`prompts`**: Prompt templates and guidance for specific workflows.
- **`files`**: Client-facing files and instructions to load.
- **`placement_instructions`**: Guidance on how to present data within the UI or chat interface.
- **`warnings`**: Capabilities that are missing for the requested client and role profile.

The `ledgerleap://bootstrap/{client}` resource returns a Markdown bootstrap card; the tool returns the full manifest.

The manifest includes both resource capabilities and skill prompt templates that help the client decide which tools to surface for a given task.

### Verification
The integrity of the bootstrap manifest and its resource resolution is verified by:
- `tests/Feature/Mcp/BootstrapClientResourceTest.php` (Resource logic)
- `tests/Feature/Mcp/BootstrapClientSkillsPromptTest.php` (Prompt logic)

See also:
- `app/Mcp/Resources/BootstrapClientResource.php` — bootstrap card resource
- `app/Mcp/Prompts/BootstrapClientSkillsPrompt.php` — skill prompt
- `app/Services/Ai/BootstrapManifestService.php` — manifest assembly

## Responses & Effects
MCP tools return structured JSON responses designed for both machine parsing and human readability.

### Tool Output Patterns
- **Summary Field (`__summary__`)**: Tools often include a high-level summary. Agents should prioritize this text to provide immediate context in the chat interface.
- **Display Fields (`__display_fields__`)**: For list-based tools, the response includes metadata mapping raw keys to user-friendly Japanese labels. 
- **Error Shapes**: Tool failures use the MCP error result: `result.isError` is `true` and `result.content` carries a short text message. HTTP authentication failures return a JSON body with a `message` field (for example `{"message":"Unauthenticated."}`).
  For unexpected internal errors, the message is a classified, client-safe message
  (for example "search failed" or "operation failed") rather than the raw exception text. Internal
  details such as SQL fragments, file paths, and stack traces are never returned to the client. Validation
  errors, such as a missing required parameter, still return a descriptive message so the agent can
  correct its request.

### Attachment Resources
The MCP server provides three layers of attachment access:

1. **Search-level metadata** — `SearchLedgersTool` returns `attachments[]` with per-attachment metadata:
   `attachment_id`, `filename`, `mime_type`, `size`, `column_id`, `hash`, `role`, `order`, `source`
   - `is_hit` (boolean) marks attachments whose content matches search keywords
   - `matched_keywords` lists which keywords matched (WebUI-compatible logic)
   - `__display_fields__.attachment_truncated_count` appears when per-ledger display exceeds 50 items

2. **Detail-level payloads** — `GetLedgerDetailTool` returns `attachments[]` with the same metadata,
   plus `include_attachment_payloads=true` adds `payloads` (text/structured/visual),
   `routes` (download/inspector), `resource_uri`, and `access_guide` to every attachment.
   - `attachment_ids` parameter selectively expands payloads for specific attachments
   - Structured payloads are capped at 50 items per section with `*_truncated` flags

3. **Single-attachment full envelope** — `ReadMcpResourceTool` provides complete per-attachment
   detail via URI `ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}`.

Resources are implemented via `app/Mcp/Resources/LedgerAttachmentResource.php` and
`app/Mcp/Resources/LedgerAttachmentBinaryResource.php`.

Raw `content_attached` (DB column with Tika-extracted full text) is excluded from all MCP responses.

### Verification
The correctness of tool execution and response shapes is validated by:
- `tests/Feature/Mcp/RemoteMcpHttpRouteTest.php` (HTTP routing and error handling)
- `tests/Feature/Mcp/SearchLedgersToolKeywordSearchTest.php`, `SearchLedgersToolSemanticSearchTest.php`, and `SearchLedgersToolSortingTest.php` (specific tool logic)

See also:
- `app/Mcp/Servers/LedgerLeapServer.php` — server registration and tool definitions
- `app/Mcp/Tools/SearchLedgersTool.php` — search tool implementation

## Constraints

### Authentication & Authorization
- **Token Scope**: Tools that change data need the `mcp:*` ability or the wildcard `*` ability. Read tools and resources also accept `read:*`.
- **Tenant Isolation**: Every request is scoped to the tenant identified in the URL path or host. A token is not bound to a tenant. `EnsureAuthenticatedUserHasCurrentTenantAccess` checks that the authenticated user can access the tenant in the request, so the same token works in every tenant the user can enter.

### Performance & Context Management
To prevent context window overflow (especially for local models), clients should adhere to these constraints:
- **Search Optimization**: When using `SearchLedgersTool`, prefer `include_content=false` and `include_meta=false` for initial discovery.
- **Lightweight List Format**: `SearchLedgersTool` supports `format=list` for the smallest response shape (id, ledger_define_id, status, version, timestamps, scores only). Unlike `summary`/`raw`, the `meta` dictionary (`ledger_defines`/`folders`/`users`) is included by default in this format so an agent can still resolve titles and folder names for the candidate list without an extra round trip; pass `include_meta=false` explicitly to omit it.
- **Count Mode**: `mode=count` skips relationship loading and attachment formatting and returns only `total` — use it whenever you only need to know how many records match, before deciding whether to fetch the full result set.
- **Pagination**: Use `limit` and `offset` parameters to manage large result sets.
- **On-Demand Detail**: Use `GetLedgerDetailTool` only after identifying the specific record(s) of interest via a search tool.
- **Batch Detail Fetch**: `GetLedgerDetailTool` accepts `ledger_ids` (up to 20) to fetch several records' details in a single request instead of calling the tool once per record. Each entry in the response is keyed by `ledger_id` and contains either the resolved `ledger`/`summary` or an `error` (not found / no permission) — a record that fails does not block the others.
- **Selective Attachment Payloads**: Use `include_attachment_payloads=true` sparingly. Prefer identifying hit attachments via `is_hit`, then fetch their payloads with `GetLedgerDetailTool` and `attachment_ids` for specific attachments.
- **Attachment Metadata Only**: Default search responses include attachment metadata only (no payloads), keeping responses compact even for records with many attachments. Per-ledger attachment display is capped at 50 items.

## Related Sources
- [API Overview](../README.md)
- [MCP Architecture & Flow](../development/MCP_Architecture_and_Flow.md)
