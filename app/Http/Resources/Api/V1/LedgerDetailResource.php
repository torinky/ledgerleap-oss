<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\WorkflowStatus;
use App\Models\User;
use App\Support\CheckboxValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'LedgerDetailResource',
    title: 'Ledger Detail Resource',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(
            property: 'define',
            properties: [
                new OA\Property(property: 'id', type: 'integer', example: 1),
                new OA\Property(property: 'name', type: 'string', example: '日報'),
                new OA\Property(property: 'description', type: 'string', example: '日報入力用の台帳です'),
                new OA\Property(property: 'workflow_enabled', type: 'boolean', example: true),
            ],
            type: 'object'
        ),
        new OA\Property(property: 'content', description: 'Content of the ledger, with column names as keys. A checkbox column is a list of the selected labels.', type: 'object'),
        new OA\Property(property: 'content_by_column_id', description: 'The same content keyed by column ID. A checkbox column is a list of the selected labels.', type: 'array', items: new OA\Items),
        new OA\Property(
            property: 'column_definitions',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 0),
                    new OA\Property(property: 'name', type: 'string', example: '件名'),
                    new OA\Property(property: 'type', type: 'string', example: 'text'),
                    new OA\Property(property: 'required', type: 'boolean', example: true),
                    new OA\Property(property: 'order', type: 'integer', example: 1),
                ],
                type: 'object'
            )
        ),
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
        new OA\Property(
            property: 'workflow',
            properties: [
                new OA\Property(property: 'status', type: 'string', example: 'draft'),
                new OA\Property(property: 'status_label', type: 'string', example: '作成中'),
                new OA\Property(property: 'editable', description: 'True when the record is not approved and the user can update it (update_ledgers and write access to the folder).', type: 'boolean', example: true),
                new OA\Property(property: 'returns_to_draft_on_save', type: 'boolean', example: false),
                new OA\Property(property: 'latest_comment', type: 'string', nullable: true),
            ],
            type: 'object'
        ),
        new OA\Property(property: 'version', type: 'integer', example: 2),
        new OA\Property(
            property: 'latest_diff_id',
            description: 'Version of the ledger to pass as expected_latest_diff_id when updating. 0 means the ledger has no version row yet.',
            type: 'integer',
            example: 40
        ),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
    type: 'object'
)]
class LedgerDetailResource extends JsonResource
{
    /**
     * 編集できるかを判定する利用者。null なら要求の利用者で判定する。
     * MCP は要求の利用者が入らないことがあるので、認証した利用者を {@see self::forUser()} で渡す。
     */
    private ?User $viewer = null;

    public function forUser(User $user): static
    {
        $this->viewer = $user;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $folder = $this->define->folder;
        $folderPath = null;
        if ($folder && $folder->relationLoaded('ancestors')) {
            $path = $folder->ancestors->pluck('name')->push($folder->name)->implode('/');
            $folderPath = '/'.$path;
        }

        $rawContent = is_array($this->content) ? $this->content : [];
        $parsedContent = [];
        $contentByColumnId = $rawContent;
        $columnDefinitions = [];

        if ($this->define && $this->define->column_define) {
            $columns = collect($this->define->column_define)->keyBy('id');

            foreach ($rawContent as $columnId => $value) {
                $column = $columns->get($columnId);
                $columnName = $column?->name ?? 'unknown_column_'.$columnId;
                // チェックボックスは保存された形（並び／対応表）ではなく、選ばれた表示名の並びで返す（#564、#594）
                $displayValue = $column?->type === 'chk' ? CheckboxValue::labels($value) : $value;
                $contentByColumnId[$columnId] = $displayValue;
                $parsedContent[$columnName] = $displayValue;
            }

            $columnDefinitions = collect($this->define->column_define)
                ->map(fn ($column) => [
                    'id' => $column->id,
                    'name' => $column->name,
                    'type' => $column->type,
                    'required' => (bool) ($column->required ?? false),
                    'order' => $column->order,
                ])
                ->values()
                ->all();
        }

        $viewer = $this->viewer ?? $request->user();
        $editable = ! $this->isLocked()
            && $viewer instanceof User
            && Gate::forUser($viewer)->allows('update', $this->resource);

        $status = $this->status;
        $returnsToDraftOnSave = in_array($status, [
            WorkflowStatus::PENDING_INSPECTION,
            WorkflowStatus::PENDING_APPROVAL,
        ], true);

        return [
            'id' => $this->id,
            'define' => [
                'id' => $this->define->id,
                'name' => $this->define->title,
                'description' => $this->define->create_description,
                'workflow_enabled' => (bool) $this->define->workflow_enabled,
            ],
            'content' => $parsedContent,
            'content_by_column_id' => $contentByColumnId,
            'column_definitions' => $columnDefinitions,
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
            'workflow' => [
                'status' => $status?->value,
                'status_label' => $status?->label(),
                'editable' => $editable,
                'returns_to_draft_on_save' => $returnsToDraftOnSave,
                'latest_comment' => $this->latestDiff?->comments,
            ],
            'version' => $this->version,
            // Larastan は JsonResource の委譲を解決しないため、版だけは resource から直接読む
            'latest_diff_id' => (int) $this->resource->latest_diff_id,
            'updated_at' => $this->updated_at,
        ];
    }
}
