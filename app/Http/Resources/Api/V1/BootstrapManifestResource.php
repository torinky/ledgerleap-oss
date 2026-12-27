<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BootstrapManifestResource',
    title: 'Bootstrap Manifest Resource',
    properties: [
        new OA\Property(property: 'client_type', type: 'string', example: 'copilot'),
        new OA\Property(property: 'language', type: 'string', example: 'ja'),
        new OA\Property(
            property: 'role_profile',
            properties: [
                new OA\Property(property: 'id', type: 'string', example: 'operator'),
                new OA\Property(property: 'label', type: 'string', example: '実務担当者'),
            ],
            type: 'object'
        ),
        new OA\Property(
            property: 'model_profile',
            properties: [
                new OA\Property(property: 'id', type: 'string', example: 'small-local'),
                new OA\Property(property: 'label', type: 'string', example: 'small-local'),
                new OA\Property(property: 'text_budget', type: 'string', example: 'compact'),
                new OA\Property(property: 'schema_budget', type: 'string', example: 'minimal'),
                new OA\Property(property: 'guidance', type: 'array', items: new OA\Items(type: 'string')),
            ],
            type: 'object'
        ),
        new OA\Property(
            property: 'recommended_capabilities',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'id', type: 'string', example: 'ledger-search'),
                    new OA\Property(property: 'summary', type: 'string'),
                    new OA\Property(property: 'primary_user_goals', type: 'array', items: new OA\Items(type: 'string')),
                    new OA\Property(property: 'required_guides', type: 'array', items: new OA\Items(type: 'string')),
                ],
                type: 'object'
            )
        ),
        new OA\Property(property: 'resources', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'prompts', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'files', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'placement_instructions', type: 'object'),
        new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string')),
    ],
    type: 'object'
)]
class BootstrapManifestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'client_type' => $this['client_type'],
            'language' => $this['language'],
            'role_profile' => $this['role_profile'],
            'model_profile' => $this['model_profile'],
            'recommended_capabilities' => $this['recommended_capabilities'],
            'resources' => $this['resources'],
            'prompts' => $this['prompts'],
            'files' => $this['files'],
            'placement_instructions' => $this['placement_instructions'],
            'warnings' => $this['warnings'],
        ];
    }
}
