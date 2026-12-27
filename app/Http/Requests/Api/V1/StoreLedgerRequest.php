<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'StoreLedgerRequest',
    title: 'Store Ledger Request Body',
    required: ['ledger_define_id', 'folder_id', 'content'],
    properties: [
        new OA\Property(property: 'ledger_define_id', description: 'The ID of the ledger definition.', type: 'integer', example: 1),
        new OA\Property(property: 'folder_id', description: 'The ID of the folder to store the ledger in.', type: 'integer', example: 5),
        new OA\Property(
            property: 'content',
            description: 'An object where keys are column definition IDs and values are the content.',
            type: 'object'
        ),
        new OA\Property(
            property: 'tags',
            description: 'An array of tag names.',
            type: 'array',
            items: new OA\Items(type: 'string'),
            example: ['New Project', 'Important']
        ),
    ],
    type: 'object'
)]
class StoreLedgerRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // Controller側でFolderPolicyを使って認可するため、ここではtrueを返す
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'ledger_define_id' => 'required|integer|exists:ledger_defines,id',
            'folder_id' => 'required|integer|exists:folders,id',
            'content' => 'required|array',
            'tags' => 'nullable|array',
            'tags.*' => 'string|max:255',
        ];
    }
}
