<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Search\OutsideSpaceHitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 読めない範囲（所属していないスペースの `data` と、所属するスペースの読めない台帳の `unreadable`）の、キーワード検索の件数と問い合わせ先を返す中央の口（#472、#689、ADR 3 決定 1、ADR 4、ADR 10）。
 *
 * 中身を返す口（`/api/v1/search`）とは分ける。返すのはスペースの名前、件数、情報オーナーの名前とメールと、
 * 識別の行（`identities`。検索語が列の印を付けた列の値と完全一致したときだけの、識別番号と題。#661）で、
 * 台帳名、記録の ID、リンクは返さない。Web の検索の結果と MCP の `GetOutsideSpaceHitsTool` は、同じ
 * `OutsideSpaceHitService` を通る。テナントを識別しないので、中央ドメインでも呼べる。
 *
 * @api
 */
class OutsideSpaceHitsController extends Controller
{
    #[OA\Get(
        path: '/api/v1/outside-spaces',
        description: 'Counts keyword matches in the spaces (tenants) the user does not belong to and returns each space\'s name, count and information owners (name and email). It never returns record IDs, links or content. The one exception is `identities`: when the query exactly equals the value of a column the space owner marked as disclosable, that identifier and title (values of the marked columns) are returned. When a space has more matches than the limit, hit_count is null and many is true. Semantic search is not counted. `unreadable` has the same shape for the spaces the user belongs to: it counts matches in the ledgers the user cannot view (view_ledgers and read access to the folder are both needed), so a record that search leaves out is still known to exist. An AI agent has a stricter rate limit than a person, and a separate limit for `identities` (meta.identity_limited is true when it is exceeded).',
        summary: 'Count keyword matches the user cannot view, and who to ask',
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
        tags: ['Search'],
        parameters: [
            new OA\Parameter(name: 'q', description: 'Keyword. Split on spaces and commas; any term may match.', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'identity_offset', description: 'Number of `identities` rows to skip in every space (paging). A value above 0 reads the result kept from the first call and does not use the identity rate limit.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 0, default: 0)),
            new OA\Parameter(name: 'identity_limit', description: 'Maximum number of `identities` rows per space. Default 20, max 50. Each space returns `identity_total` (all exact matches; `identity_capped` is true when the count stopped at the safety limit, read it as "N or more").', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50, default: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Counts and information owners per space. `data` is empty when the deployment treats spaces as separate organizations; `unreadable` is not affected.'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'The token ability does not allow reading'),
            new OA\Response(response: 422, description: 'Validation Error'),
            new OA\Response(response: 429, description: 'Too many requests'),
        ]
    )]
    public function index(Request $request, OutsideSpaceHitService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'max:200'],
            'identity_offset' => ['nullable', 'integer', 'min:0'],
            'identity_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $result = OutsideSpaceHitService::present(
            $service->forUser($request->user(), $validated['q'], OutsideSpaceHitService::CHANNEL_REST, (int) ($validated['identity_offset'] ?? 0), isset($validated['identity_limit']) ? (int) $validated['identity_limit'] : null)
        );

        return response()->json([
            'data' => $result['spaces'],
            'unreadable' => $result['unreadable'],
            'meta' => ['identity_limited' => $result['identity_limited']],
        ], $result['limited'] ? 429 : 200);
    }
}
