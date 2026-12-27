<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SearchRequest;
use App\Http\Resources\Api\V1\LedgerResource;
use App\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenApi\Attributes as OA;

/**
 * REST search endpoint for `GET` / `POST` `/api/v1/search`.
 *
 * Keeps the HTTP search contract separate from the MCP search tool while
 * applying the authenticated user's readable-folder scope.
 */
class SearchController extends Controller
{
    /**
     * Search ledgers for API consumers.
     *
     * @param  SearchRequest  $request  Validated search parameters
     * @param  LedgerService  $ledgerService  Service that performs ledger search logic
     * @return AnonymousResourceCollection|JsonResponse
     */
    #[OA\Get(
        path: '/api/v1/search',
        description: 'Advanced search for ledgers based on various criteria. For Japanese or multi-byte characters, consider using POST /api/v1/search or ensure proper URL encoding. Returns only ledgers the user can view: the view_ledgers permission and read access to the folder. Without them the result is empty.',
        summary: 'Search ledgers (GET)',
        security: [['sanctum' => []]],
        tags: ['Search'],
        parameters: [
            new OA\Parameter(name: 'q', description: 'Full-text search keyword. For Japanese text, use POST method or ensure URL encoding.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'tags', description: 'Comma-separated tag names to filter by (AND condition).', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'folder_id', description: 'Search recursively within the specified folder ID.', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'ledger_define_id', description: 'Filter by a specific ledger definition ID.', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'exclude_q', description: 'Keyword to exclude from results.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'exclude_tags', description: 'Comma-separated tag names to exclude.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'mode', description: 'Response mode (\'search\' or \'count\').', in: 'query', required: false, schema: new OA\Schema(type: 'string', default: 'search', enum: ['search', 'count'])),
            new OA\Parameter(name: 'limit', description: 'Maximum number of items to return.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 10)),
            new OA\Parameter(name: 'offset', description: 'Number of items to skip for pagination.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 0)),
            new OA\Parameter(name: 'created_from', description: 'Filter by creation date from (YYYY-MM-DD).', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'created_to', description: 'Filter by creation date to (YYYY-MM-DD).', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'updated_from', description: 'Filter by last update date from (YYYY-MM-DD). Use with updated_to for incremental sync.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'updated_to', description: 'Filter by last update date to (YYYY-MM-DD).', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'order_by', description: 'Sort field. updated_at uses id as secondary sort key for stable ETL paging.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'order_direction', description: 'Sort direction (asc or desc).', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/LedgerResource')),
                        new OA\Property(
                            property: 'meta',
                            properties: [
                                new OA\Property(property: 'total', type: 'integer'),
                                new OA\Property(property: 'limit', type: 'integer'),
                                new OA\Property(property: 'offset', type: 'integer'),
                            ],
                            type: 'object'
                        ),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'The token ability does not allow reading, or not a member of the tenant'),
            new OA\Response(response: 422, description: 'Validation Error'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/search',
        description: 'Advanced search for ledgers based on various criteria. Recommended for Japanese or multi-byte character queries as it avoids URL encoding issues.',
        summary: 'Search ledgers (POST)',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'q', description: 'Full-text search keyword. Supports Japanese without URL encoding (e.g., \'株式会社\').', type: 'string'),
                    new OA\Property(property: 'tags', description: 'Comma-separated tag names to filter by (AND condition).', type: 'string'),
                    new OA\Property(property: 'folder_id', description: 'Search recursively within the specified folder ID.', type: 'integer'),
                    new OA\Property(property: 'ledger_define_id', description: 'Filter by a specific ledger definition ID.', type: 'integer'),
                    new OA\Property(property: 'exclude_q', description: 'Keyword to exclude from results.', type: 'string'),
                    new OA\Property(property: 'exclude_tags', description: 'Comma-separated tag names to exclude.', type: 'string'),
                    new OA\Property(property: 'mode', description: 'Response mode.', type: 'string', default: 'search', enum: ['search', 'count']),
                    new OA\Property(property: 'limit', description: 'Maximum number of items to return.', type: 'integer', default: 10),
                    new OA\Property(property: 'offset', description: 'Number of items to skip for pagination.', type: 'integer', default: 0),
                    new OA\Property(property: 'created_from', description: 'Filter by creation date from (YYYY-MM-DD).', type: 'string', format: 'date'),
                    new OA\Property(property: 'created_to', description: 'Filter by creation date to (YYYY-MM-DD).', type: 'string', format: 'date'),
                    new OA\Property(property: 'updated_from', description: 'Filter by last update date from (YYYY-MM-DD). Use with updated_to for incremental sync.', type: 'string', format: 'date'),
                    new OA\Property(property: 'updated_to', description: 'Filter by last update date to (YYYY-MM-DD).', type: 'string', format: 'date'),
                    new OA\Property(property: 'order_by', description: 'Sort field. updated_at uses id as secondary sort key for stable ETL paging.', type: 'string'),
                    new OA\Property(property: 'order_direction', description: 'Sort direction (asc or desc).', type: 'string', enum: ['asc', 'desc']),
                ],
                type: 'object'
            )
        ),
        tags: ['Search'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/LedgerResource')),
                        new OA\Property(
                            property: 'meta',
                            properties: [
                                new OA\Property(property: 'total', type: 'integer'),
                                new OA\Property(property: 'limit', type: 'integer'),
                                new OA\Property(property: 'offset', type: 'integer'),
                            ],
                            type: 'object'
                        ),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'The token ability does not allow reading, or not a member of the tenant'),
            new OA\Response(response: 422, description: 'Validation Error'),
        ]
    )]
    public function search(SearchRequest $request, LedgerService $ledgerService)
    {
        if (config('app.debug')) {
            \Log::channel('mcp')->info('[MCP Search Debug] === SearchController::search called ===');
            \Log::channel('mcp')->info('[MCP Search Debug] Request URL: '.$request->fullUrl());
            \Log::channel('mcp')->info('[MCP Search Debug] Request method: '.$request->method());
            \Log::channel('mcp')->info('[MCP Search Debug] Request Headers: '.json_encode($request->headers->all()));
        }

        $validatedParams = $request->validated();

        if (config('app.debug')) {
            \Log::channel('mcp')->info('[MCP Search Debug] Validated params: '.json_encode($validatedParams, JSON_UNESCAPED_UNICODE));
        }

        try {
            $startTime = microtime(true);
            $result = $ledgerService->searchLedgersForApi($request->user(), $validatedParams);
            $totalTime = microtime(true) - $startTime;

            if (config('app.debug')) {
                \Log::channel('mcp')->info('[MCP Search Debug] Total service time: '.round($totalTime * 1000, 2).'ms');
            }
        } catch (\Exception $e) {
            \Log::channel('mcp')->error('[MCP Search Debug] Exception occurred: '.$e->getMessage());
            \Log::channel('mcp')->error('[MCP Search Debug] Stack trace: '.$e->getTraceAsString());
            throw $e;
        }

        if (($validatedParams['mode'] ?? 'search') === 'count') {
            if (config('app.debug')) {
                \Log::channel('mcp')->info('[MCP Search Debug] Returning count mode response');
            }

            return response()->json([
                'meta' => [
                    'total' => $result['total'],
                ],
            ]);
        }

        if (config('app.debug')) {
            \Log::channel('mcp')->info('[MCP Search Debug] Building resource collection...');
        }
        $resourceStartTime = microtime(true);
        $response = LedgerResource::collection($result['ledgers'])->additional([
            'meta' => [
                'total' => $result['total'],
                'limit' => (int) ($validatedParams['limit'] ?? 10),
                'offset' => (int) ($validatedParams['offset'] ?? 0),
            ],
        ]);
        $resourceTime = microtime(true) - $resourceStartTime;

        if (config('app.debug')) {
            \Log::channel('mcp')->info('[MCP Search Debug] Resource collection built in: '.round($resourceTime * 1000, 2).'ms');
            \Log::channel('mcp')->info('[MCP Search Debug] === SearchController::search completed ===');
        }

        return $response;
    }
}
