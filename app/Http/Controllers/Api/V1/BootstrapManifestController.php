<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResolveBootstrapManifestRequest;
use App\Http\Resources\Api\V1\BootstrapManifestResource;
use App\Services\Ai\BootstrapManifestService;
use OpenApi\Attributes as OA;

/**
 * REST bootstrap manifest endpoints.
 *
 * Provides GET and POST endpoints for AI clients to discover LedgerLeap
 * capabilities, resources, prompts, and placement instructions before
 * connecting to the MCP server. This is the HTTP REST surface only;
 * MCP resource–based bootstrap is handled separately.
 *
 * @api
 */
class BootstrapManifestController extends Controller
{
    #[OA\Get(
        path: '/api/v1/ai/bootstrap-manifest',
        description: 'Returns a minimal client-facing bootstrap bundle for the requested client and role.',
        summary: 'Resolve an initial bootstrap manifest',
        security: [['sanctum' => []]],
        servers: [
            new OA\Server(
                url: '{scheme}://{host}',
                description: 'Domain form only (no tenant in the path)',
                variables: [
                    new OA\ServerVariable(serverVariable: 'scheme', default: 'https', enum: ['https', 'http']),
                    new OA\ServerVariable(serverVariable: 'host', description: 'Domain of the LedgerLeap server', default: 'ledgerleap.example.com'),
                ]
            ),
        ],
        tags: ['AI Bootstrap'],
        parameters: [
            new OA\Parameter(name: 'client_type', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'role_profile', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'model_profile', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'language', in: 'query', required: false, schema: new OA\Schema(type: 'string', default: 'ja')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Bootstrap manifest resolved',
                content: new OA\JsonContent(ref: '#/components/schemas/BootstrapManifestResource')
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 422, description: 'Validation Error'),
        ]
    )]
    public function show(
        ResolveBootstrapManifestRequest $request,
        BootstrapManifestService $bootstrapManifestService,
    ): BootstrapManifestResource {
        return $this->resolveResource($request, $bootstrapManifestService);
    }

    #[OA\Post(
        path: '/api/v1/ai/bootstrap-manifest/resolve',
        description: 'POST variant of the bootstrap manifest resolution endpoint for structured clients.',
        summary: 'Resolve an initial bootstrap manifest',
        security: [['sanctum' => []]],
        servers: [
            new OA\Server(
                url: '{scheme}://{host}',
                description: 'Domain form only (no tenant in the path)',
                variables: [
                    new OA\ServerVariable(serverVariable: 'scheme', default: 'https', enum: ['https', 'http']),
                    new OA\ServerVariable(serverVariable: 'host', description: 'Domain of the LedgerLeap server', default: 'ledgerleap.example.com'),
                ]
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['client_type', 'role_profile'],
                properties: [
                    new OA\Property(property: 'client_type', type: 'string'),
                    new OA\Property(property: 'role_profile', type: 'string'),
                    new OA\Property(property: 'model_profile', type: 'string', default: 'general-local'),
                    new OA\Property(property: 'language', type: 'string', default: 'ja'),
                ]
            )
        ),
        tags: ['AI Bootstrap'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Bootstrap manifest resolved',
                content: new OA\JsonContent(ref: '#/components/schemas/BootstrapManifestResource')
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 422, description: 'Validation Error'),
        ]
    )]
    public function resolve(
        ResolveBootstrapManifestRequest $request,
        BootstrapManifestService $bootstrapManifestService,
    ): BootstrapManifestResource {
        return $this->resolveResource($request, $bootstrapManifestService);
    }

    private function resolveResource(
        ResolveBootstrapManifestRequest $request,
        BootstrapManifestService $bootstrapManifestService,
    ): BootstrapManifestResource {
        return new BootstrapManifestResource(
            $bootstrapManifestService->resolve($request->validated())
        );
    }
}
