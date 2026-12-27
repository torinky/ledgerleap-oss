<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'LedgerDefineResource',
    title: 'Ledger Define Resource',
    properties: [
        new OA\Property(property: 'id', description: 'Ledger Define ID', type: 'integer', example: 1),
        new OA\Property(property: 'name', description: 'Name of the ledger definition', type: 'string', example: 'Meeting Minutes'),
        new OA\Property(property: 'description', description: 'Description of the ledger definition', type: 'string', example: 'Record meeting minutes.'),
        new OA\Property(
            property: 'columns',
            description: 'Columns of the ledger definition',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'id', description: 'Column ID', type: 'integer', example: 1),
                    new OA\Property(property: 'name', description: 'Column name', type: 'string', example: 'Meeting Name'),
                    new OA\Property(property: 'type', description: 'Column type (e.g., text, date, select)', type: 'string', example: 'text'),
                    new OA\Property(property: 'options', description: 'Type-specific settings. Select and checkbox columns: the choice labels. Files columns: {accept: "image"|"pdf"|null, max_size_mb: int|null, max_files: int|null}.', nullable: true, oneOf: [new OA\Schema(type: 'array', items: new OA\Items(type: 'string')), new OA\Schema(type: 'object')], example: ['Regular', 'Extraordinary']),
                    new OA\Property(property: 'choices', description: 'Choices of select and checkbox columns, in display order: {label, description, retired}. Write the label. Retired choices are listed for reading existing records and are rejected on write. null for other column types.', type: 'array', items: new OA\Items(type: 'object'), nullable: true, example: [['label' => 'Regular', 'description' => 'Every morning', 'retired' => false]]),
                    new OA\Property(property: 'placeholder', description: 'Example text shown in the empty input. Empty string when not set.', type: 'string', example: 'e.g. Press No.3'),
                ],
                type: 'object'
            )
        ),
    ],
    type: 'object'
)]
class LedgerDefineResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->title,
            'description' => $this->create_description,
            'columns' => collect($this->column_define)->map(function ($column) {
                return [
                    'id' => $column->id,
                    'name' => $column->name,
                    'type' => $column->type,
                    'options' => $column->contractOptions(),
                    'placeholder' => $column->placeholder,
                    'choices' => $column->contractChoices(),
                ];
            })->values(),
        ];
    }
}
