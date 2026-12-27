<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UpdateLedgerRequest',
    title: 'Update Ledger Request Body',
    required: ['content_patch'],
    properties: [
        new OA\Property(
            property: 'content_patch',
            description: 'An object where keys are column definition IDs and values are only the fields to update.',
            type: 'object'
        ),
        new OA\Property(
            property: 'comment',
            description: 'Optional comment describing why the update was made.',
            type: 'string',
            nullable: true,
            example: '差し戻し指摘を反映'
        ),
        new OA\Property(
            property: 'expected_latest_diff_id',
            description: 'Optional version of the ledger when it was read (latest_diff_id from the detail response). When it no longer matches, the update is rejected with 409 and nothing is written. Omit it to keep the previous last-write-wins behavior.',
            type: 'integer',
            minimum: 0,
            nullable: true,
            example: 40
        ),
    ],
    type: 'object'
)]
class UpdateLedgerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'content_patch' => 'required|array|min:1',
            'comment' => 'nullable|string|max:2000',
            'expected_latest_diff_id' => 'nullable|integer|min:0',
            'tag_operation' => 'prohibited',
            'tag_values' => 'prohibited',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tag_operation.prohibited' => 'Tag updates are not supported by the REST update API yet.',
            'tag_values.prohibited' => 'Tag updates are not supported by the REST update API yet.',
        ];
    }
}
