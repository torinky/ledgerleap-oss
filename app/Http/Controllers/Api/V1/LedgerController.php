<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\LedgerEditConflictException;
use App\Exceptions\LedgerImportInProgressException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SearchRequest;
use App\Http\Requests\Api\V1\StoreLedgerRequest;
use App\Http\Requests\Api\V1\UpdateLedgerRequest;
use App\Http\Resources\Api\V1\LedgerDetailResource;
use App\Http\Resources\Api\V1\LedgerResource;
use App\Models\Folder;
use App\Models\Ledger;
use App\Services\Ledger\LedgerEditConflictService;
use App\Services\LedgerService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

/**
 * REST API endpoints for ledger CRUD operations.
 *
 * Provides list/search, create, single-read, and partial-update (PATCH)
 * endpoints at /api/v1/ledgers. All endpoints enforce folder-level access
 * control and respect workflow status locks (APPROVED ledger update returns 409).
 *
 * @api
 */
class LedgerController extends Controller
{
    protected LedgerService $ledgerService;

    protected UserService $userService;

    public function __construct(LedgerService $ledgerService, UserService $userService)
    {
        $this->ledgerService = $ledgerService;
        $this->userService = $userService;
    }

    #[OA\Get(
        path: '/api/v1/ledgers',
        description: 'Retrieve a list of ledgers with optional filtering and search capabilities. Returns records only when the user has the view_ledgers permission and read access to the folder, the same as the web screens. Without them the list is empty.',
        summary: 'List and search ledgers',
        security: [['sanctum' => []]],
        tags: ['Ledgers'],
        parameters: [
            new OA\Parameter(
                name: 'q',
                description: 'Full-text search keyword using Mroonga',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: '日報')
            ),
            new OA\Parameter(
                name: 'creator_id',
                description: 'Filter by creator user ID',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'created_from',
                description: 'Filter by creation date from (YYYY-MM-DD format)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', format: 'date', example: '2025-01-18')
            ),
            new OA\Parameter(
                name: 'created_to',
                description: 'Filter by creation date to (YYYY-MM-DD format)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', format: 'date', example: '2025-01-19')
            ),
            new OA\Parameter(
                name: 'created_between',
                description: 'Filter by creation date range (comma-separated: from,to)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: '2025-01-18,2025-01-19')
            ),
            new OA\Parameter(
                name: 'filter[creator_id]',
                description: 'Alternative filter syntax for creator ID',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'filter[created_between]',
                description: 'Alternative filter syntax for date range',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: '2025-01-18,2025-01-19')
            ),
            new OA\Parameter(
                name: 'tags',
                description: 'Comma-separated tag names to filter by',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', example: '日報,営業')
            ),
            new OA\Parameter(
                name: 'ledger_define_id',
                description: 'Filter by ledger definition ID',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', example: 15)
            ),
            new OA\Parameter(
                name: 'folder_id',
                description: 'Filter by folder ID (recursive search)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'ledgers',
                            type: 'array',
                            items: new OA\Items(ref: '#/components/schemas/LedgerResource')
                        ),
                        new OA\Property(property: 'total', type: 'integer', example: 5),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(SearchRequest $request)
    {
        $validated = $request->validated();

        // 'filter' パラメータがある場合は、フラット化して処理
        if (isset($validated['filter'])) {
            foreach ($validated['filter'] as $key => $value) {
                $validated[$key] = $value;
            }
            unset($validated['filter']);
        }

        // 'created_between' の特別処理
        if (isset($validated['created_between'])) {
            $dates = explode(',', $validated['created_between']);
            if (count($dates) === 2) {
                $validated['created_from'] = trim($dates[0]);
                $validated['created_to'] = trim($dates[1]);
            }
            unset($validated['created_between']);
        }

        $results = $this->ledgerService->searchLedgersForApi(
            user: $request->user(),
            params: $validated
        );

        return response()->json([
            'ledgers' => LedgerResource::collection($results['ledgers']),
            'total' => $results['total'],
        ]);
    }

    #[OA\Get(
        path: '/api/v1/ledgers/{ledger}',
        description: 'Retrieve a single ledger with status and column definition details before applying an update. Requires the view_ledgers permission and read access to the folder, the same as the web screens. Returns 403 otherwise.',
        summary: 'Get a single ledger for update confirmation',
        security: [['sanctum' => []]],
        tags: ['Ledgers'],
        parameters: [
            new OA\Parameter(
                name: 'ledger',
                description: 'Ledger ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\JsonContent(ref: '#/components/schemas/LedgerDetailResource')
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Request $request, Ledger $ledger)
    {
        $ledger = $this->ledgerService->getLedgerForApi($ledger);

        // 画面の詳細と同じ方針（LedgerPolicy::view）で、view_ledgers とフォルダーの READ を求める。
        if (Gate::forUser($request->user())->denies('view', $ledger)) {
            abort(403);
        }

        return new LedgerDetailResource($ledger);
    }

    #[OA\Post(
        path: '/api/v1/ledgers',
        description: 'Creates a new ledger record based on a ledger definition. Requires the create_ledgers permission and write access to the folder of the definition, the same as the web screens. Returns 403 otherwise.',
        summary: 'Create a new ledger',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            description: 'Ledger object that needs to be added to the store',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/StoreLedgerRequest')
        ),
        tags: ['Ledgers'],
        responses: [
            new OA\Response(
                response: 201,
                description: 'Successfully created',
                content: new OA\JsonContent(ref: '#/components/schemas/LedgerResource')
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreLedgerRequest $request)
    {
        // フォルダの存在確認と取得
        /** @var Folder $folder */
        $folder = Folder::query()->findOrFail($request->validated('folder_id'));

        // 認可チェック: 指定のフォルダに書けるか。create_ledgers と定義のフォルダは createLedger() が見る
        if (! $this->userService->isWritableFolderForUser($request->user(), $folder)) {
            abort(403);
        }

        // サービスの呼び出し
        $ledger = $this->ledgerService->createLedger($request->validated());

        // レスポンスの返却
        return (new LedgerResource(
            $ledger->load(['define', 'define.folder', 'define.folder.ancestors', 'define.tags'])
        ))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Patch(
        path: '/api/v1/ledgers/{ledger}',
        description: 'Apply a partial update to a ledger after confirming its latest status and current content. Requires both view_ledgers and update_ledgers permissions and read and write access to the ledger folder, the same as the web screens. Returns 403 otherwise.',
        summary: 'Partially update a ledger',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            description: 'Ledger patch payload',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateLedgerRequest')
        ),
        tags: ['Ledgers'],
        parameters: [
            new OA\Parameter(
                name: 'ledger',
                description: 'Ledger ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successfully updated',
                content: new OA\JsonContent(ref: '#/components/schemas/LedgerDetailResource')
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 409, description: 'Locked by workflow status, a CSV import is in progress for the ledger definition (response includes ledger_import_id), or the ledger moved past expected_latest_diff_id (response includes expected_latest_diff_id, current_latest_diff_id, changed_by, changed_columns)'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdateLedgerRequest $request, Ledger $ledger)
    {
        $ledger = $this->ledgerService->getLedgerForApi($ledger);

        $gate = Gate::forUser($request->user());
        if ($gate->denies('view', $ledger) || $gate->denies('update', $ledger)) {
            abort(403);
        }

        if ($ledger->isLocked()) {
            return response()->json([
                'message' => 'This ledger is approved and cannot be updated via the initial REST update contract.',
            ], 409);
        }

        $previousStatus = $ledger->status?->value;
        $validated = $request->validated();
        $contentPatch = (array) ($validated['content_patch'] ?? []);
        $expectedLatestDiffId = isset($validated['expected_latest_diff_id'])
            ? (int) $validated['expected_latest_diff_id']
            : null;

        try {
            $updatedLedger = $this->ledgerService->updateLedgerForApi(
                user: $request->user(),
                ledger: $ledger,
                data: $validated,
                expectedLatestDiffId: $expectedLatestDiffId,
            );
        } catch (LedgerImportInProgressException $e) {
            return response()->json([
                'message' => trans('ledger.mcp.import_in_progress', ['id' => $e->ledgerImportId]),
                'ledger_import_id' => $e->ledgerImportId,
            ], 409);
        } catch (LedgerEditConflictException $e) {
            return response()->json([
                'message' => trans('ledger.edit_conflict.api_message'),
                'error' => 'ledger_edit_conflict',
            ] + app(LedgerEditConflictService::class)->describeForApi($e, $contentPatch), 409);
        }

        return (new LedgerDetailResource($updatedLedger))
            ->additional([
                'meta' => [
                    'previous_status' => $previousStatus,
                    'current_status' => $updatedLedger->status?->value,
                    'status_changed' => $previousStatus !== $updatedLedger->status?->value,
                    'returned_to_draft' => in_array($previousStatus, ['pending_inspection', 'pending_approval'], true)
                        && $updatedLedger->status?->value === 'draft',
                ],
            ]);
    }
}
