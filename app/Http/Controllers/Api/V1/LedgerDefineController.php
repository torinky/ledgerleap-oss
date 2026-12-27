<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\FolderPermissionType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\LedgerDefineResource;
use App\Services\Search\SearchScopeCandidateService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class LedgerDefineController extends Controller
{
    public function __construct(
        private readonly SearchScopeCandidateService $candidateService,
    ) {}

    #[OA\Get(
        path: '/api/v1/ledger-defines',
        description: 'Returns the ledger definitions in folders the user can read. With permission=write, returns only the definitions that POST /api/v1/ledgers accepts for the user, which is empty without the create_ledgers permission. The token ability is not considered: a read-only token gets the same list but cannot create ledgers.',
        summary: 'Get a list of ledger definitions',
        security: [['sanctum' => []]],
        tags: ['Ledger Defines'],
        parameters: [
            new OA\Parameter(
                name: 'permission',
                description: 'Folder permission the user must have. read (default): definitions the user can read. write: definitions the user can create ledgers with (needs create_ledgers and write access to the folder).',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', default: 'read', enum: ['read', 'write'])
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/LedgerDefineResource')),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'The token ability does not allow reading, or not a member of the tenant'),
            new OA\Response(response: 422, description: 'Unknown permission value'),
        ]
    )]
    public function index(Request $request)
    {
        // テナントは api グループの InitializeTenancyByDomain が要求元ドメインから初期化する。
        // 定義を返すのはそのテナントの読める（permission=write なら作成できる）フォルダに限る。store は他テナントの定義を 404 に
        // するため、テナントを回して集めると一覧のテナントと store のテナントがずれる（Issue #468）。
        $validated = $request->validate(['permission' => ['nullable', 'string', 'in:read,write']]);
        $permission = FolderPermissionType::from($validated['permission'] ?? 'read');

        return LedgerDefineResource::collection(
            $this->candidateService->ledgerDefineQuery(
                $this->candidateService->folderIdsForDefines($request->user(), $permission)
            )->get()
        );
    }
}
