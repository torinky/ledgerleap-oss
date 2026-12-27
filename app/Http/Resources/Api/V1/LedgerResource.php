<?php

namespace App\Http\Resources\Api\V1;

use App\Support\CheckboxValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'LedgerResource',
    title: 'Ledger Resource',
    properties: [
        new OA\Property(property: 'id', description: 'Ledger ID', type: 'integer', example: 1),
        new OA\Property(
            property: 'define',
            description: 'The definition of this ledger',
            properties: [
                new OA\Property(property: 'id', type: 'integer', example: 1),
                new OA\Property(property: 'name', type: 'string', example: 'Sample Ledger Title'),
                new OA\Property(property: 'description', type: 'string', example: 'This is a sample ledger.'),
            ],
            type: 'object'
        ),
        new OA\Property(property: 'content', description: 'Content of the ledger, with column names as keys. A checkbox column is a list of the selected labels.', type: 'object'),
        new OA\Property(property: 'content_attached', description: 'Attached file metadata per column. The array index is the column ID. Omitted when the ledger has no attachments.', type: 'array', items: new OA\Items),
        new OA\Property(
            property: 'folder',
            nullable: true,
            properties: [
                new OA\Property(property: 'id', type: 'integer', example: 5),
                new OA\Property(property: 'name', type: 'string', example: 'Project A'),
                new OA\Property(property: 'path', type: 'string', example: '/Root/Project A'),
            ],
            type: 'object'
        ),
        new OA\Property(
            property: 'tags',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 1),
                    new OA\Property(property: 'name', type: 'string', example: 'tag1'),
                ],
                type: 'object'
            )
        ),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
    type: 'object'
)]
class LedgerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // whenLoaded を使わずに、リレーションがロードされていることを前提とする
        $folder = $this->define->folder;
        $folderPath = null;
        if ($folder && $folder->relationLoaded('ancestors')) {
            $path = $folder->ancestors->pluck('name')->push($folder->name)->implode('/');
            $folderPath = '/'.$path;
        }

        $parsedContent = [];
        // column_defineは属性なので、defineがロードされていれば利用可能
        if ($this->define && $this->define->column_define) {
            $columns = $this->define->column_define->keyBy('id');
            if (is_array($this->content)) {
                foreach ($this->content as $columnId => $value) {
                    $column = $columns->get($columnId);
                    $columnName = $column->name ?? 'unknown_column_'.$columnId;
                    // チェックボックスは保存された形（並び／対応表）ではなく、選ばれた表示名の並びで返す（#564、#594）
                    $parsedContent[$columnName] = $column?->type === 'chk' ? CheckboxValue::labels($value) : $value;
                }
            }
        }

        return [
            'id' => $this->id,
            'define' => [
                'id' => $this->define->id,
                'name' => $this->define->title,
                'description' => $this->define->create_description,
            ],
            'content' => $parsedContent,
            'content_attached' => $this->when(! empty($this->content_attached), $this->content_attached),
            'folder' => $folder ? [
                'id' => $folder->id,
                'name' => $folder->name,
                'path' => $folderPath,
            ] : null,
            'tags' => $this->define->relationLoaded('tags') ? $this->define->tags->map(fn ($tag) => [
                'id' => $tag->id,
                'name' => $tag->name,
            ]) : [],
            'updated_at' => $this->updated_at,
        ];
    }
}
