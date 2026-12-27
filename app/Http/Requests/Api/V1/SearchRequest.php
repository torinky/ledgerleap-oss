<?php

namespace App\Http\Requests\Api\V1;

use App\Services\LedgerService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation rules shared by the REST search endpoints.
 *
 * The same parameter set is accepted for query-string and JSON-body search
 * requests so `/api/v1/search` stays aligned across `GET` and `POST`.
 */
class SearchRequest extends FormRequest
{
    /** `from,to` 形式。どちらか一方は空でよい（`2024-01-01,` / `,2024-12-31`）。カンマの無い値は 422 にする（#496） */
    private const DATE_RANGE_PATTERN = '/^\s*(\d{4}-\d{2}-\d{2})?\s*,\s*(\d{4}-\d{2}-\d{2})?\s*$/';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:255'],
            'tags' => ['nullable', 'string', 'max:255'],
            'folder_id' => ['nullable', 'integer', 'exists:folders,id'],
            'ledger_define_id' => ['nullable', 'integer', 'exists:ledger_defines,id'],
            'creator_id' => ['nullable', 'integer', 'exists:users,id'], // 追加
            'exclude_q' => ['nullable', 'string', 'max:255'],
            'exclude_tags' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', 'string', Rule::in(['search', 'count'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['nullable', 'integer', 'min:0'],
            // 日付フィルタの追加
            'created_from' => ['nullable', 'date'],
            'created_to' => ['nullable', 'date', 'after_or_equal:created_from'],
            // `from,to` 形式。GET /api/v1/ledgers で展開する（`filter.created_between` と同じ形）
            'created_between' => ['nullable', 'string', 'regex:'.self::DATE_RANGE_PATTERN],
            'updated_from' => ['nullable', 'date'],
            'updated_to' => ['nullable', 'date'],
            // ソートパラメータの追加。許可した列だけを受け付け、未知の列名で SQL エラーにしない（#627）
            'order_by' => ['nullable', 'string', Rule::in(LedgerService::SEARCH_SORT_FIELDS)],
            'order_direction' => ['nullable', 'string', 'in:asc,desc'],
            // フィルタパラメータの追加
            'filter.creator_id' => ['nullable', 'integer', 'exists:users,id'],
            'filter.created_from' => ['nullable', 'date'],
            'filter.created_to' => ['nullable', 'date', 'after_or_equal:filter.created_from'],
            'filter.created_between' => ['nullable', 'string', 'regex:'.self::DATE_RANGE_PATTERN],
            'filter.q' => ['nullable', 'string', 'max:255'],
        ];
    }
}
