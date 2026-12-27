<?php

namespace App\Mcp\Tools;

use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Mcp\Traits\TruncatableResponse;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Services\Ledger\LedgerAttachmentResourceService;
use App\Services\LedgerService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Log;
use Throwable;

#[IsReadOnly]
class SearchLedgersTool extends Tool
{
    use AuthenticatedMcpTool;
    use TruncatableResponse;

    private LedgerAttachmentResourceService $attachmentResourceService;

    private const ATTACHMENT_MAX_DISPLAY_COUNT = 50;

    /**
     * The tool's description.
     */
    protected string $description = <<<'MARKDOWN'
        Search for ledgers by keyword, tags, date range, creator, folder, ledger type, or semantic relevance.
        Returns only records the user can view: the view_ledgers permission and read access to the folder, the same as the web screens.
        `q` is synonym-aware, so natural-language search terms can be expanded when synonym data is available.

        Important for Japanese / multi-byte keywords:
        - `q`, `tags`, `exclude_q`, and `exclude_tags` accept Japanese and other multi-byte characters
        - `q` can be expanded with synonyms for business terms when synonym data is available
        - tag / folder / ledger definition fragments should be resolved first with lookup tools
          before calling this search tool

        Response format:
        - `summary` (default): display-oriented records with `__display_fields__`, `__summary__`,
          normalized `meta`, and a detail `link` when available
        - summary records include `attachments[]` with per-attachment metadata:
          `attachment_id`, `filename`, `name`, `role`, `order`, `source`, `mime_type`, `size`,
          `size_formatted`, `mime`, `column_id`, `hash`, `total_attachments`
        - `is_hit` (boolean, always present): true when the attachment content matches search keywords
        - `matched_keywords` (string[], present when is_hit=true): which keywords matched
        - `delivery_mode` / `available_formats` / `resource_template` / `resource_uri` /
          `access_guide` / `routes` / `payloads` only when `include_attachment_payloads=true`
        - `payloads.text` contains the first 500 characters / 10 lines of extracted text
        - `payloads.structured` pages / text_blocks / key_value_pairs are capped at 50 items
          each; `*_truncated` and `*_total_count` flags indicate truncation
        - `payloads.visual` provides signed_url and auth_required for visual formats
        - `routes.download` / `routes.inspector` provide tenant-safe download and drawer-open
          links for every resolved attachment (payloads mode only)
        - `__display_fields__.attachment_truncated_count` appears when per-ledger attachment
          display exceeds 50 items (total count preserved in `attachment_count`)
        - `raw`: normalized `ledgers`, `meta`, `total`, and optionally `search_trace` for
          machine processing

        Attachment matching:
        - `is_hit` uses the same keyword-matching logic as the WebUI (SearchHelper::isFileDataHit).
          Keywords come from `search_trace.highlights` (original terms + synonyms + filter values).
          Use `is_hit: true` to identify which attachment matched the search query, then fetch
          full detail via `GetLedgerDetailTool` with `attachment_ids` or `ReadMcpResourceTool`.

        Key parameters:
        - `q`, `tags`, `exclude_q`, `exclude_tags`
        - `folder_id`, `ledger_define_id`, `creator_id`
        - `folder_id` / `ledger_define_id` accept lookup-first candidate ID arrays resolved by the
          folder / ledger lookup tools
        - `tags` remains exact in the search body; resolve tag fragments with the tag lookup tool first
        - `created_from`, `created_to`, `updated_from`, `updated_to`
        - `order_by`, including `semantic_score` for meaning-based ranking
        - `mode`, `limit`, `offset`, `include_content`, `content_preview_length`
        - `include_attachment_payloads` (default false): when true, adds payloads/routes/URIs
          to every attachment. Use sparingly; for large result sets prefer metadata-only then
          fetch selected attachments via `GetLedgerDetailTool` with `attachment_ids`

        Contract notes:
        - `semantic_score` works best when `q` is a natural language sentence or question
        - `meta` includes related users, folders, and ledger definitions for interpreting search results
        - Use `include_content=false` or `mode='count'` when you need a lighter response
        - Raw `content_attached` is excluded from MCP responses; use `attachments[]` instead
        - Raw `content` is excluded by default; use `include_content=true` to include it
        - Every record carries `latest_diff_id`. Pass it as `expected_latest_diff_id` when updating;
          `version` does not advance on workflow transitions, so it is not a safe basis for that check.
MARKDOWN;

    protected LedgerService $ledgerService;

    public function __construct(
        LedgerService $ledgerService,
        ?LedgerAttachmentResourceService $attachmentResourceService = null,
    ) {
        $this->ledgerService = $ledgerService;
        $this->attachmentResourceService = $attachmentResourceService ?? app(LedgerAttachmentResourceService::class);
    }

    public function handle(Request $request): Response
    {
        // 認証チェック
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user; // エラーレスポンスをそのまま返す
        }

        $parameters = $request->toArray();

        // created_from と created_to を結合して created_between を作成
        if (isset($parameters['created_from']) || isset($parameters['created_to'])) {
            $parameters['created_between'] = ($parameters['created_from'] ?? '').','.($parameters['created_to'] ?? '');
            unset($parameters['created_from'], $parameters['created_to']);
        }

        // updated_from と updated_to を結合して updated_between を作成
        if (isset($parameters['updated_from']) || isset($parameters['updated_to'])) {
            $parameters['updated_between'] = ($parameters['updated_from'] ?? '').','.($parameters['updated_to'] ?? '');
            unset($parameters['updated_from'], $parameters['updated_to']);
        }

        try {
            $results = $this->ledgerService->searchLedgersForApi(
                user: $user, // 認証済みユーザーを直接渡す
                params: $parameters,
                attachRecordRelations: false,
            );
            Log::channel('mcp')->info('[MCP Search] searchLedgersForApi completed', [
                'total' => $results['total'],
                'format' => $parameters['format'] ?? 'summary',
                'mode' => $parameters['mode'] ?? 'search',
            ]);
        } catch (InvalidArgumentException $e) {
            // パラメータ由来のバリデーションエラーは原因が分かる文言のままクライアントへ返す
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            // 想定外の内部エラーは詳細をログファイル（mcp チャンネル）にのみ残し、
            // クライアントへは分類済みの安全なメッセージのみ返す
            Log::channel('mcp')->error('[MCP Search] Search failed', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            return Response::error(trans('ledger.error.search_failed', [], 'ja'));
        }

        // mode=count: 添付整形・truncateIfNeeded 等の後処理を行わず件数のみ返す
        if (($parameters['mode'] ?? 'search') === 'count') {
            return Response::json([
                'total' => $results['total'],
                '__summary__' => trans_choice('messages.found_ledgers', $results['total'], ['count' => $results['total']], 'ja'),
            ]);
        }

        $format = $parameters['format'] ?? 'summary';

        // rawフォーマットの場合は加工せずに返す
        if ($format === 'raw') {
            return Response::json($results);
        }

        // listフォーマット: id・ステータス・スコア等の最小限フィールドのみの軽量レスポンス。
        // 添付ファイルのロードやリレーション埋め込みを一切行わない。
        // meta は既定で同梱する（AI エージェントが候補一覧のタイトル・フォルダ名を
        // 追加往復なしで解決できるようにするため。詳細:
        // 内部の設計メモ §2.2）
        if ($format === 'list') {
            return $this->buildListResponse($results, $parameters);
        }

        $ledgers = $results['ledgers'];
        if ($ledgers instanceof Collection) {
            foreach ($ledgers as $ledger) {
                if ($ledger instanceof Model) {
                    $ledger->loadMissing([
                        'attachedFiles' => fn ($query) => $query->orderBy('column_id')->orderBy('id'),
                    ]);
                }
            }
        }

        // summary フォーマットの場合、表示用の加工を行う
        $includeContent = $parameters['include_content'] ?? false;
        $includeMeta = $parameters['include_meta'] ?? false;
        $includeAttachmentPayloads = $parameters['include_attachment_payloads'] ?? false;
        $includeTrace = $parameters['include_trace'] ?? false;
        $contentPreviewLength = $parameters['content_preview_length'] ?? 0;

        $highlights = $results['search_trace']['highlights'] ?? [];

        $ledgers = collect($results['ledgers'])
            ->map(function ($ledger) use ($results, $includeContent, $contentPreviewLength, $includeAttachmentPayloads, $highlights) {
                $meta = $results['meta'];
                $attachedFiles = $ledger instanceof Model ? ($ledger->getRelation('attachedFiles') ?? []) : [];
                $ledgerModel = $ledger instanceof Ledger ? $ledger : null;
                $ledger = (object) $ledger;

                $define = $meta['ledger_defines'][$ledger->ledger_define_id] ?? null;

                $folderPath = ($define && isset($meta['folders'][$define['folder_id']]))
                    ? $meta['folders'][$define['folder_id']]['path']
                    : trans('common.root_folder', [], 'ja');

                $statusValue = is_object($ledger->status) ? $ledger->status->value : $ledger->status;
                $statusDisplay = trans('ledger.workflow.status.'.$statusValue, [], 'ja');

                $updatedAtFormatted = Carbon::parse($ledger->updated_at)->format('Y-m-d H:i');

                $displayFields = [
                    'title' => $define['name'] ?? trans('common.unknown', [], 'ja'),
                    'folder' => $folderPath,
                    'creator' => $meta['users'][$ledger->creator_id]['name'] ?? trans('common.unknown', [], 'ja'),
                    'workflow_status' => $statusDisplay,
                    'updated_at' => $updatedAtFormatted,
                ];

                if (isset($ledger->tenant_id) && isset($ledger->id)) {
                    $baseUrl = rtrim(config('ledgerleap.auto_links.base_url'), '/');
                    $displayFields['link'] = "{$baseUrl}/{$ledger->tenant_id}/ledger/{$ledger->id}";
                }

                if (! $includeContent) {
                    $displayFields['content_preview'] = $this->generateContentPreview(
                        $ledger->content ?? [],
                        $define['column_define'] ?? [],
                        $contentPreviewLength
                    );
                    unset($ledger->content);
                }

                $ledger->__display_fields__ = $displayFields;

                $contentAttached = $ledger->content_attached ?? [];
                $ledger->attachments = $this->attachmentResourceService->formatAttachments($contentAttached, $attachedFiles, $ledgerModel, $includeAttachmentPayloads, $highlights);
                unset($ledger->content_attached);
                $displayFields['attachment_count'] = count($ledger->attachments);
                $displayFields['attachment_summary'] = $this->describeAttachmentCount(
                    $displayFields['attachment_count']
                );

                $totalAttachments = count($ledger->attachments);
                if ($totalAttachments > self::ATTACHMENT_MAX_DISPLAY_COUNT) {
                    $ledger->attachments = array_slice($ledger->attachments, 0, self::ATTACHMENT_MAX_DISPLAY_COUNT);
                    $displayFields['attachment_truncated_count'] = $totalAttachments - self::ATTACHMENT_MAX_DISPLAY_COUNT;
                }

                $ledger->__display_fields__ = $displayFields;

                return $ledger;
            });

        $summary = trans_choice('messages.found_ledgers', $results['total'], ['count' => $results['total']], 'ja');

        $responseData = [
            'ledgers' => $ledgers,
            'total' => $results['total'],
            '__summary__' => $summary,
        ];

        if ($includeMeta) {
            $responseData['meta'] = $results['meta'];
        }

        if ($includeTrace) {
            $responseData['search_trace'] = $results['search_trace'] ?? [];
        }

        $responseData = $this->truncateIfNeeded($responseData);

        return Response::json($responseData);
    }

    /**
     * @param  array<string, mixed>  $results
     * @param  array<string, mixed>  $parameters
     */
    private function buildListResponse(array $results, array $parameters): Response
    {
        $ledgers = collect($results['ledgers'])->map(function ($ledger) {
            $ledger = (object) $ledger;

            return [
                'id' => $ledger->id,
                'ledger_define_id' => $ledger->ledger_define_id,
                'status' => is_object($ledger->status) ? $ledger->status->value : $ledger->status,
                'version' => $ledger->version,
                'latest_diff_id' => (int) ($ledger->latest_diff_id ?? 0),
                'created_at' => $ledger->created_at,
                'updated_at' => $ledger->updated_at,
                'default_sort_value' => $ledger->default_sort_value ?? null,
                'composite_score' => $ledger->composite_score ?? null,
                'activity_score' => $ledger->activity_score ?? null,
            ];
        });

        $responseData = [
            'ledgers' => $ledgers,
            'total' => $results['total'],
            '__summary__' => trans_choice('messages.found_ledgers', $results['total'], ['count' => $results['total']], 'ja'),
        ];

        // list フォーマットは meta を既定で同梱する（include_meta=false を明示した場合のみ省略）
        $includeMeta = array_key_exists('include_meta', $parameters) ? (bool) $parameters['include_meta'] : true;
        if ($includeMeta) {
            $responseData['meta'] = $results['meta'];
        }

        if ($parameters['include_trace'] ?? false) {
            $responseData['search_trace'] = $results['search_trace'] ?? [];
        }

        $responseData = $this->truncateIfNeeded($responseData);

        return Response::json($responseData);
    }

    private function generateContentPreview(array $content, array|Collection $columnDefine, int $maxLength = 200): string
    {
        $preview = [];
        $totalLength = 0;

        foreach ($columnDefine as $column) {
            if ($totalLength >= $maxLength) {
                break;
            }

            // ColumnDefineオブジェクトまたは配列に対応
            if ($column instanceof ColumnDefine) {
                $columnId = $column->id;
                $columnName = $column->name;
            } else {
                $columnId = $column['id'] ?? null;
                $columnName = $column['name'] ?? null;
            }

            if ($columnId === null || ! isset($content[$columnId])) {
                continue;
            }

            $value = $content[$columnId];

            // 値が空の場合はスキップ
            if (empty($value)) {
                continue;
            }

            // 値を文字列に変換
            if (is_array($value)) {
                $value = implode(', ', $value);
            } else {
                $value = (string) $value;
            }

            $remainingLength = $maxLength - $totalLength;
            $truncated = mb_substr($value, 0, $remainingLength);
            $preview[] = ($columnName ?? 'フィールド'.$columnId).': '.$truncated;
            $totalLength += mb_strlen($truncated);
        }

        return implode(' / ', $preview);
    }

    private function describeAttachmentCount(int $count): string
    {
        return match (true) {
            $count <= 0 => '添付なし',
            $count === 1 => '1件の添付',
            default => $count.'件の添付',
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Full-text search keyword. Supports Japanese and multi-byte characters. Examples: "株式会社A商事", "営業日報", "検索機能". Use quotes for exact match: "株式会社A商事". Space-separated for AND: "商事 提案".'),
            'tags' => $schema->string()->description('Comma-separated exact tag names to filter by (AND condition). Resolve tag fragments with the tag lookup tool first. Example: "重要,新規" will find ledgers with BOTH tags.'),
            'folder_id' => $schema->array()->description(
                'One or more folder candidate IDs resolved from folder-name fragments. Array-preserving lookup-first input is supported.'
            )->items($schema->integer()),
            'ledger_define_id' => $schema->array()->description(
                'One or more ledger definition candidate IDs resolved from title fragments. Array-preserving lookup-first input is supported.'
            )->items($schema->integer()),
            'exclude_q' => $schema->string()->description('Keywords to exclude from the results. Supports Japanese. Example: "見送り" will exclude ledgers containing this word.'),
            'exclude_tags' => $schema->string()->description('Comma-separated tag names to exclude. Supports Japanese. Example: "完了,見送り" will exclude ledgers with these tags.'),
            'mode' => $schema->string()->description('The search mode. "search" (default) returns full ledger data. "count" returns only the total number of matching ledgers (much faster for existence checks or statistics).')
                ->enum(['search', 'count'])
                ->default('search'),
            'limit' => $schema->integer()->description('The maximum number of items to return. Use smaller values (10-20) for quick checks, larger values (50-100) for comprehensive searches.'),
            'offset' => $schema->integer()->description('The number of items to skip for pagination. Use with limit to implement pagination (e.g., offset=20, limit=20 for page 2).'),
            'creator_id' => $schema->integer()->description('The ID of the user who created the ledger. Use this to find all work by a specific person. You can get user IDs from meta.users in previous search results.'),
            'mine' => $schema->boolean()->description('When true, returns only records that the caller created or last modified ("自分の"). Combine with q, folder_id, or ledger_define_id. Cannot be combined with order_by=semantic_score. Default: false.')->default(false),
            'created_from' => $schema->string()->description('The start date for filtering ledgers by creation date (YYYY-MM-DD). Example: "2025-10-01" for records from October 1st onwards.'),
            'created_to' => $schema->string()->description('The end date for filtering ledgers by creation date (YYYY-MM-DD). Example: "2025-10-07" for records up to October 7th. Use with created_from for date range filtering.'),
            'updated_from' => $schema->string()->description('The start date for filtering ledgers by last update date (YYYY-MM-DD). Use with updated_to for incremental sync. Example: "2025-11-01" for records updated on or after November 1st.'),
            'updated_to' => $schema->string()->description('The end date for filtering ledgers by last update date (YYYY-MM-DD). Example: "2025-11-30" for records updated on or before November 30th. Use with updated_from for date range filtering.'),
            'order_by' => $schema->string()->description('The field to sort results by. "composite_score" (default) sorts by overall importance (activity + freshness + workflow status). "activity_score" shows recently active items. "created_at" shows newest first. "updated_at" shows recently modified (uses id as secondary sort key for stable paging). "id" sorts by record ID.')
                ->enum(LedgerService::SEARCH_SORT_FIELDS)
                ->default('composite_score'),
            'order_direction' => $schema->string()->description('The sort direction. "desc" (default) shows highest/newest first. "asc" shows lowest/oldest first. Useful with composite_score asc to find neglected items.')->enum(['asc', 'desc'])->default('desc'),
            'format' => $schema->string()->description('The format of the response. "summary" (default) includes display-friendly fields like __display_fields__ and __summary__ with translations. "list" returns only minimal fields (id, ledger_define_id, status, version, latest_diff_id, timestamps, scores) plus the meta dictionary — use this first to identify candidates before fetching detail. "raw" returns only the normalized data without formatting (faster, use for machine processing). Every format returns latest_diff_id, which is the version to pass as expected_latest_diff_id when updating; version is not a safe basis for that check because workflow transitions do not advance it.')->enum(['raw', 'summary', 'list'])->default('summary'),
            'include_content' => $schema->boolean()->description('Whether to include full ledger content in summary format. Set to true for detailed data. Default: false (only content preview shown). For local/limited-context models, always keep this false and use GetLedgerDetailTool for full content.')->default(false),
            'include_meta' => $schema->boolean()->description('Whether to include the meta dictionary (ledger_defines, folders, users) in the response. Default: false for "summary"/"raw". Default: true for "list" (needed to resolve titles/folder names from a lightweight response) — set explicitly to false to omit it.')->default(false),
            'include_attachment_payloads' => $schema->boolean()->description('Whether to include attachment payloads (text/structured/visual content, routes, resource URIs, access guides) in the response. Default: false. Set to true when you need to inspect attachment contents or generate download links.')->default(false),
            'include_trace' => $schema->boolean()->description('Whether to include the search_trace (synonym expansion log) in the response. Default: false. Set to true for debugging search term expansion.')->default(false),
            'content_preview_length' => $schema->integer()->description('The maximum length of content preview when include_content is false. Default: 0 (no preview generated). Increase to include a content preview.')->default(0),
        ];
    }
}
