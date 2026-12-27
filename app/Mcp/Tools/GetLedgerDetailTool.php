<?php

namespace App\Mcp\Tools;

use App\Http\Resources\Api\V1\LedgerDetailMcpResource;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Log;
use Throwable;

#[IsReadOnly]
class GetLedgerDetailTool extends Tool
{
    use AuthenticatedMcpTool;

    private const LEDGER_IDS_MAX_COUNT = 20;

    protected string $description = <<<'MARKDOWN'
        Get the latest single-record detail for a ledger before reviewing or editing it.

        Use this when the target record is already identified and you need the latest content,
        column definitions, workflow state, editability, and formatted attachment metadata in
        one response.
        Requires the view_ledgers permission and read access to the folder of the record, the same as the web screens.
        `workflow.editable` is true only when the record is not approved and the user can update it.

        Supports `summary` for compact review and `raw` for machine-readable detail.

        Batch mode:
        - Use `ledger_ids` (integer array, max 20) instead of `ledger_id` to fetch details for
          several records in a single request. `ledger_id` is ignored when `ledger_ids` is set.
        - The response returns one entry per ID under `ledgers[]`, each with `ledger_id` and
          either `ledger`/`summary` (found) or `error` (not found / no permission).
        - Prefer this over multiple individual calls when you already have several candidate IDs
          (for example from `SearchLedgersTool` with `format='list'`).

        Attachment handling:
        - `attachments[]` is always included with metadata (attachment_id, filename, mime_type,
          size, column_id, hash, role, order, source, total_attachments)
        - Raw `content_attached` is excluded from the response
        - Use `include_attachment_payloads=true` to add payloads (text/structured/visual),
          routes, resource URIs, and access guides to every attachment
        - Use `attachment_ids` (integer array) to selectively expand payloads for specific
          attachments only; others remain metadata-only. This is more efficient than
          `include_attachment_payloads=true` when inspecting a subset of attachments
        - Structured payloads (pages, text_blocks, key_value_pairs) are capped at 50 items
          per section with `*_truncated` and `*_total_count` flags
        - For single-attachment full detail, also consider `ReadMcpResourceTool`
    MARKDOWN;

    public function __construct(
        protected LedgerService $ledgerService,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $ledgerIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->get('ledger_ids', []))
        )));

        if (! empty($ledgerIds)) {
            return $this->handleBatch($user, $ledgerIds, $request);
        }

        $ledgerId = (int) $request->get('ledger_id');
        if (! $ledgerId) {
            return Response::error(trans('ledger.error.ledger_id_required'));
        }

        $ledger = Ledger::query()->find($ledgerId);
        if (! $ledger) {
            return Response::error(trans('ledger.error.ledger_not_found'));
        }

        try {
            $ledger = $this->ledgerService->getLedgerForApi($ledger);

            // 画面の詳細と同じ方針で、view_ledgers とフォルダーの READ を求める。
            if (Gate::forUser($user)->denies('view', $ledger)) {
                return $this->permissionError(trans('ledger.access_and_permissions.no_permission'));
            }

            $resource = (new LedgerDetailMcpResource($ledger))->forUser($user);
            $resource->includeAttachmentPayloads = (bool) $request->get('include_attachment_payloads', false);
            $resource->attachmentIds = array_map('intval', (array) $request->get('attachment_ids', []));

            $resolved = $resource->resolve();
        } catch (Throwable $e) {
            // 想定外の内部エラーは詳細をログファイル（mcp チャンネル）にのみ残し、
            // クライアントへは分類済みの安全なメッセージのみ返す
            Log::channel('mcp')->error('[MCP GetLedgerDetail] Failed to build ledger detail', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'ledger_id' => $ledgerId,
            ]);

            return Response::error(trans('ledger.error.operation_failed'));
        }

        $format = $request->get('format', 'summary');

        if ($format === 'raw') {
            return Response::json([
                'ledger' => $resolved,
            ]);
        }

        return Response::json([
            'ledger' => $resolved,
            '__summary__' => trans('ledger.mcp.detail_summary', [
                'title' => $this->extractLedgerTitle($ledger),
                'status' => $ledger->status?->label() ?? trans('ledger.empty'),
            ]),
            '__display_fields__' => [
                'title' => trans('ledger.field.title'),
                'ledger_type' => trans('ledger.ledger_define'),
                'folder' => trans('ledger.field.folder'),
                'status' => trans('ledger.field.status'),
                'updated_at' => trans('ledger.field.updated_at'),
            ],
            'summary' => [
                'title' => $this->extractLedgerTitle($ledger),
                'ledger_type' => $ledger->define?->title,
                'folder' => $resolved['folder']['path'] ?? $resolved['folder']['name'] ?? null,
                'status' => $ledger->status?->label(),
                'updated_at' => $ledger->updated_at,
            ],
        ]);
    }

    /**
     * バッチ詳細取得（ledger_ids）。フェーズ1と同じ原則を適用し、リレーションは
     * バッチ全体で1回だけ eager load する（N+1 回避）。
     *
     * @param  int[]  $ledgerIds
     */
    private function handleBatch(User $user, array $ledgerIds, Request $request): Response
    {
        if (count($ledgerIds) > self::LEDGER_IDS_MAX_COUNT) {
            return Response::error(trans('ledger.error.ledger_ids_limit_exceeded', ['limit' => self::LEDGER_IDS_MAX_COUNT]));
        }

        $format = $request->get('format', 'summary');
        $includeAttachmentPayloads = (bool) $request->get('include_attachment_payloads', false);
        $attachmentIds = array_map('intval', (array) $request->get('attachment_ids', []));

        try {
            $ledgers = Ledger::query()
                ->whereIn('id', $ledgerIds)
                ->with([
                    'define',
                    'define.folder',
                    'define.folder.ancestors',
                    'define.tags',
                    'creator:id,name',
                    'modifier:id,name',
                    'latestDiff',
                ])
                ->get()
                ->keyBy('id');
        } catch (Throwable $e) {
            Log::channel('mcp')->error('[MCP GetLedgerDetail] Failed to batch-fetch ledgers', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'ledger_ids' => $ledgerIds,
            ]);

            return Response::error(trans('ledger.error.operation_failed'));
        }

        $items = [];
        foreach ($ledgerIds as $ledgerId) {
            $ledger = $ledgers->get($ledgerId);

            if (! $ledger) {
                $items[] = ['ledger_id' => $ledgerId, 'error' => trans('ledger.error.ledger_not_found')];

                continue;
            }

            if (Gate::forUser($user)->denies('view', $ledger)) {
                $items[] = ['ledger_id' => $ledgerId, 'error' => trans('ledger.access_and_permissions.no_permission')];

                continue;
            }

            try {
                $resource = (new LedgerDetailMcpResource($ledger))->forUser($user);
                $resource->includeAttachmentPayloads = $includeAttachmentPayloads;
                $resource->attachmentIds = $attachmentIds;
                $resolved = $resource->resolve();
            } catch (Throwable $e) {
                Log::channel('mcp')->error('[MCP GetLedgerDetail] Failed to build ledger detail (batch)', [
                    'message' => $e->getMessage(),
                    'exception' => get_class($e),
                    'ledger_id' => $ledgerId,
                ]);
                $items[] = ['ledger_id' => $ledgerId, 'error' => trans('ledger.error.operation_failed')];

                continue;
            }

            if ($format === 'raw') {
                $items[] = ['ledger_id' => $ledgerId, 'ledger' => $resolved];

                continue;
            }

            $items[] = [
                'ledger_id' => $ledgerId,
                'ledger' => $resolved,
                'summary' => [
                    'title' => $this->extractLedgerTitle($ledger),
                    'ledger_type' => $ledger->define?->title,
                    'folder' => $resolved['folder']['path'] ?? $resolved['folder']['name'] ?? null,
                    'status' => $ledger->status?->label(),
                    'updated_at' => $ledger->updated_at,
                ],
            ];
        }

        return Response::json([
            'ledgers' => $items,
            'total_requested' => count($ledgerIds),
            'total_found' => $ledgers->count(),
            '__summary__' => trans_choice('messages.found_ledgers', $ledgers->count(), ['count' => $ledgers->count()], 'ja'),
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ledger_id' => $schema->integer()->description('The ID of the ledger to inspect before updating. Ignored when ledger_ids is provided.'),
            'ledger_ids' => $schema->array()->description('Array of ledger IDs to fetch details for in a single request (max 20). Takes precedence over ledger_id. Returns one entry per ID under ledgers[], each with ledger_id and either ledger/summary (found) or error (not found / no permission).')
                ->items($schema->integer()),
            'format' => $schema->string()->description('Response format: "summary" (default) or "raw".')
                ->enum(['raw', 'summary'])
                ->default('summary'),
            'include_attachment_payloads' => $schema->boolean()->description('Whether to include attachment payloads (text/structured/visual content, routes, resource URIs, access guides) in the response. Default: false. Set to true when you need to inspect attachment contents.')->default(false),
            'attachment_ids' => $schema->array()->description('Array of attachment IDs to selectively expand payloads for. When specified, only these attachments get full payloads; others get metadata only. Takes precedence over include_attachment_payloads.')
                ->items($schema->integer()),
        ];
    }

    private function extractLedgerTitle(Ledger $ledger): string
    {
        $fallbackTitle = $ledger->define?->title ?? trans('ledger.field.title');
        $firstColumnId = $this->extractFirstColumnId($ledger);
        $titleValue = $firstColumnId !== null ? ($ledger->content[$firstColumnId] ?? null) : null;

        if (is_string($titleValue)) {
            $title = trim($titleValue);
            if ($title !== '') {
                return $title;
            }
        }

        return $fallbackTitle;
    }

    private function extractFirstColumnId(Ledger $ledger): ?int
    {
        $firstColumn = $ledger->define->column_define[0] ?? null;

        if (is_object($firstColumn) && isset($firstColumn->id)) {
            return (int) $firstColumn->id;
        }

        if (is_array($firstColumn) && isset($firstColumn['id'])) {
            return (int) $firstColumn['id'];
        }

        return null;
    }
}
