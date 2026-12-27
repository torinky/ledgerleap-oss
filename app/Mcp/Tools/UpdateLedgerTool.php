<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerEditConflictException;
use App\Exceptions\LedgerImportInProgressException;
use App\Http\Resources\Api\V1\LedgerDetailResource;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\User;
use App\Services\Ledger\LedgerEditConflictService;
use App\Services\LedgerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class UpdateLedgerTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Update an existing ledger by applying a partial `content_patch`.

        Contract notes:
        - Requires both view_ledgers and update_ledgers permissions and read and write access to the ledger folder, the same as the web screens. `dry_run` requires them too
        - Updates only the column IDs present in `content_patch`
        - Supports an optional `comment` and `dry_run=true` preview
        - `tag_operation` / `tag_values` are currently rejected as unsupported
        - Approved ledgers cannot be updated by this initial MCP contract
        - While a CSV import is queued or running for the ledger's definition, updates and `dry_run` are rejected with the import number; retry after the import finishes
        - Pass `expected_latest_diff_id` (the `latest_diff_id` read before the change) to refuse a write when another save or workflow transition arrived in between. The argument is optional; omitting it keeps the previous last-write-wins behavior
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

        $ledgerId = (int) $request->get('ledger_id');
        if (! $ledgerId) {
            return Response::error(trans('ledger.error.ledger_id_required'));
        }

        $ledger = Ledger::query()->find($ledgerId);
        if (! $ledger) {
            return Response::error(trans('ledger.error.ledger_not_found'));
        }

        $ledger = $this->ledgerService->getLedgerForApi($ledger);

        $gate = Gate::forUser($user);
        if ($gate->denies('view', $ledger) || $gate->denies('update', $ledger)) {
            return $this->permissionError(trans('ledger.access_and_permissions.no_permission'));
        }

        if ($ledger->isLocked()) {
            return Response::error(trans('ledger.mcp.approved_locked'));
        }

        if ($this->hasTagUpdateInput($request->toArray())) {
            return Response::error(trans('ledger.mcp.tag_updates_not_supported'));
        }

        $expectedLatestDiffId = $this->parseExpectedLatestDiffId($request->get('expected_latest_diff_id'));
        if ($expectedLatestDiffId instanceof Response) {
            return $expectedLatestDiffId;
        }

        $contentPatch = [];

        try {
            $contentPatch = $this->parseContentPatch($request->get('content_patch'));
            $data = [
                'content_patch' => $contentPatch,
                'comment' => $request->get('comment'),
            ];

            $preview = $this->ledgerService->previewLedgerUpdateForApi($ledger, $data, $expectedLatestDiffId);
            $format = $request->get('format', 'summary');
            $dryRun = filter_var($request->get('dry_run', false), FILTER_VALIDATE_BOOL);

            if ($dryRun) {
                return Response::json($this->buildPreviewResponse($user, $preview, $format));
            }

            $updatedLedger = $this->ledgerService->updateLedgerForApi($user, $ledger, $data, $expectedLatestDiffId);

            return Response::json($this->buildUpdatedResponse($user, $updatedLedger, $preview, $format));
        } catch (LedgerImportInProgressException $e) {
            return Response::error(trans('ledger.mcp.import_in_progress', ['id' => $e->ledgerImportId]));
        } catch (LedgerEditConflictException $e) {
            return Response::error($this->buildEditConflictMessage($e, $contentPatch));
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return Response::error($message);
        } catch (\JsonException) {
            return Response::error(trans('ledger.mcp.invalid_content_patch_json'));
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        } catch (\Throwable $e) {
            return Response::error(trans('ledger.error.occurred_with_message', ['message' => $e->getMessage()]));
        }
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ledger_id' => $schema->integer()->description('The ID of the ledger to update.')->required(),
            'content_patch' => $schema->string()->description(
                'A JSON object with column definition IDs as keys. Example: {"0":"会議室B"}.'
            )->required(),
            'comment' => $schema->string()->description('Optional comment describing the reason for the update.'),
            'tag_operation' => $schema->string()->description(
                'Optional tag update operation. Accepted for forward-compatible requests, '
                .'but the initial MCP update contract rejects tag updates.'
            )->enum(['add', 'remove', 'replace']),
            'tag_values' => $schema->array()->description(
                'Optional tag names for tag updates. Accepted for forward-compatible requests, '
                .'but the initial MCP update contract rejects tag updates.'
            )->items($schema->string()),
            'dry_run' => $schema->boolean()->description(
                'When true, preview changed columns and workflow impact without saving.'
            )->default(false),
            'expected_latest_diff_id' => $schema->integer()->description(
                'Optional version of the ledger when it was read (the `latest_diff_id` returned by GetLedgerDetailTool or SearchLedgersTool). '
                .'When it no longer matches, the update and `dry_run` are rejected with the expected and current versions, and nothing is written. '
                .'Re-read the ledger, rebuild `content_patch`, then retry. Omit it to keep the previous last-write-wins behavior.'
            )->min(0),
            'format' => $schema->string()->description('Response format: "summary" (default) or "raw".')
                ->enum(['raw', 'summary'])
                ->default('summary'),
        ];
    }

    /**
     * 読んだ時点の版。省略（null か空文字）なら照合しない（#502 §2.2）。
     *
     * @return int|Response|null 数値でない入力は、照合を 0 として誤って通さないようエラーにする
     */
    private function parseExpectedLatestDiffId(mixed $value): int|Response|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($parsed === false) {
            return Response::error(trans('ledger.mcp.expected_latest_diff_id_invalid'));
        }

        return (int) $parsed;
    }

    /**
     * 版の衝突を、MCP が運べる 1 つの文にする（#502 §2.4）。
     * 期待値と今の値、更新者と経路、変わった列を入れ、次にすることを書く。
     *
     * @param  array<int|string, mixed>  $contentPatch
     */
    private function buildEditConflictMessage(LedgerEditConflictException $e, array $contentPatch): string
    {
        $details = app(LedgerEditConflictService::class)->describeForApi($e, $contentPatch);
        $changedBy = $details['changed_by'];
        $columns = array_map(fn (array $column): string => (string) $column['name'], $details['changed_columns']);

        $key = $columns === [] ? 'ledger.edit_conflict.mcp_without_columns' : 'ledger.edit_conflict.mcp';

        return trans($key, [
            'id' => $e->ledgerId,
            'expected' => $e->expectedDiffId,
            'actual' => $e->actualDiffId,
            'source' => $changedBy['source_label'],
            'at' => $changedBy['at'] !== '' ? $changedBy['at'] : trans('ledger.edit_conflict.unknown_time'),
            'columns' => implode('、', $columns),
        ]);
    }

    /**
     * @return array<string|int, mixed>
     *
     * @throws \JsonException
     */
    private function parseContentPatch(mixed $contentPatch): array
    {
        if (is_array($contentPatch)) {
            return $contentPatch;
        }

        if (! is_string($contentPatch) || trim($contentPatch) === '') {
            throw new \InvalidArgumentException(trans('ledger.mcp.content_patch_required'));
        }

        $decoded = json_decode($contentPatch, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \InvalidArgumentException(trans('ledger.mcp.invalid_content_patch_json'));
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function hasTagUpdateInput(array $parameters): bool
    {
        return array_key_exists('tag_operation', $parameters)
            || array_key_exists('tag_values', $parameters);
    }

    /**
     * @param  array{
     *     ledger: Ledger,
     *     changed_columns: array<int, array{column_id:int, column_name:string, before:mixed, after:mixed}>,
     *     previous_status: string|null,
     *     returns_to_draft_on_save: bool,
     *     comment: mixed,
     *     new_content: array<string|int, mixed>
     * }  $preview
     * @return array<string, mixed>
     */
    private function buildPreviewResponse(User $user, array $preview, string $format): array
    {
        $ledger = $preview['ledger'];
        $resource = (new LedgerDetailResource($ledger))->forUser($user)->resolve();
        $payload = [
            'dry_run' => true,
            'ledger' => $resource,
            'content_after_patch' => $preview['new_content'],
            'changed_columns' => $preview['changed_columns'],
            'meta' => [
                'previous_status' => $preview['previous_status'],
                'current_status' => $preview['previous_status'],
                'status_changed' => false,
                'returns_to_draft_on_save' => $preview['returns_to_draft_on_save'],
                'comment' => $preview['comment'],
            ],
        ];

        if ($format === 'raw') {
            return $payload;
        }

        $title = $this->extractLedgerTitle($ledger);
        $changeCount = count($preview['changed_columns']);

        return $payload + [
            '__summary__' => trans('ledger.mcp.preview_summary', [
                'title' => $title,
                'count' => $changeCount,
                'status' => $ledger->status?->label() ?? trans('ledger.empty'),
            ]),
            '__display_fields__' => $this->summaryDisplayFields(),
            'summary' => [
                'title' => $title,
                'ledger_type' => $ledger->define?->title,
                'status' => $ledger->status?->label(),
                'change_count' => $changeCount,
            ],
        ];
    }

    /**
     * @param  array{
     *     ledger: Ledger,
     *     changed_columns: array<int, array{column_id:int, column_name:string, before:mixed, after:mixed}>,
     *     previous_status: string|null,
     *     returns_to_draft_on_save: bool
     * }  $preview
     * @return array<string, mixed>
     */
    private function buildUpdatedResponse(User $user, Ledger $updatedLedger, array $preview, string $format): array
    {
        $resource = (new LedgerDetailResource($updatedLedger))->forUser($user)->resolve();
        $currentStatus = $updatedLedger->status?->value;
        $meta = [
            'previous_status' => $preview['previous_status'],
            'current_status' => $currentStatus,
            'status_changed' => $preview['previous_status'] !== $currentStatus,
            'returned_to_draft' => $preview['returns_to_draft_on_save'] && $currentStatus === 'draft',
            'change_count' => count($preview['changed_columns']),
        ];

        $payload = [
            'dry_run' => false,
            'ledger' => $resource,
            'changed_columns' => $preview['changed_columns'],
            'meta' => $meta,
        ];

        if ($format === 'raw') {
            return $payload;
        }

        $title = $this->extractLedgerTitle($updatedLedger);

        return $payload + [
            '__summary__' => trans('ledger.mcp.updated_summary', [
                'title' => $title,
                'count' => count($preview['changed_columns']),
                'status' => $updatedLedger->status?->label() ?? trans('ledger.empty'),
            ]),
            '__display_fields__' => $this->summaryDisplayFields(),
            'summary' => [
                'title' => $title,
                'ledger_type' => $updatedLedger->define?->title,
                'status' => $updatedLedger->status?->label(),
                'updated_at' => $updatedLedger->updated_at,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function summaryDisplayFields(): array
    {
        return [
            'title' => trans('ledger.field.title'),
            'ledger_type' => trans('ledger.ledger_define'),
            'status' => trans('ledger.field.status'),
            'updated_at' => trans('ledger.field.updated_at'),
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
