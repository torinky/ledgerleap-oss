<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\TenantAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 利用者が入れるテナントの一覧を返す中央の口（ADR 3 決定 2）。
 *
 * 中身と書き込みの口は 1 リクエスト 1 テナントで処理し、テナントをまたぐ処理は
 * 呼び出し側がテナントごとに呼ぶ（ADR 3 決定 1）。この口は、呼び出し側（ETL など）が
 * 回すテナントを知るためにある。テナント初期化を通らないため、中央ドメインでも呼べる。
 *
 * 返すのは所属するテナントの ID と名前だけで、テナントの中身は返さない。
 * 所属の判定は TenantAccessService::getAccessibleTenants() であり、画面のテナント切替と
 * EnsureAuthenticatedUserHasCurrentTenantAccess と同じ基準である。
 *
 * @api
 */
class TenantController extends Controller
{
    public function __construct(
        private readonly TenantAccessService $tenantAccessService,
    ) {}

    #[OA\Get(
        path: '/api/v1/tenants',
        description: 'Returns the ID and name of each tenant (department) the authenticated user can enter. Call the content endpoints once per tenant. Works on the central domain.',
        summary: 'List the tenants the user belongs to',
        security: [['sanctum' => []]],
        servers: [
            new OA\Server(
                url: '{scheme}://{host}',
                description: 'Central domain or tenant domain (no tenant in the path)',
                variables: [
                    new OA\ServerVariable(serverVariable: 'scheme', default: 'https', enum: ['https', 'http']),
                    new OA\ServerVariable(serverVariable: 'host', description: 'Domain of the LedgerLeap server', default: 'ledgerleap.example.com'),
                ]
            ),
        ],
        tags: ['Tenants'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Tenants the user belongs to',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'id', type: 'string', example: 'demo-tenant'),
                                    new OA\Property(property: 'name', description: 'Display name. Falls back to the ID when the tenant has no name.', type: 'string', example: '営業部'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $tenants = $this->tenantAccessService
            ->getAccessibleTenants($request->user())
            ->sortBy(fn (Tenant $tenant): string => (string) $tenant->getTenantKey())
            ->map(fn (Tenant $tenant): array => [
                'id' => (string) $tenant->getTenantKey(),
                'name' => (string) ($tenant->name ?? $tenant->getTenantKey()),
            ])
            ->values();

        return response()->json(['data' => $tenants]);
    }
}
