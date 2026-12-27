<?php

namespace App\Http\Requests\Api\V1\Etl;

/**
 * 台帳レコードの転送の口（GET /api/v1/etl/ledgers）が受け付ける条件。
 *
 * 絞り込みは台帳定義、フォルダ、タグの三つ。取得の制御は updated_after、updated_before、
 * last_id、limit。添付の抽出テキストは既定で含めない（設計書 §4.11）。
 * 転送の対象かどうかは条件にしない。口の性質として、対象に選ばれた定義のレコードしか返さない。
 */
class LedgerTransferRequest extends AllowListedEtlRequest
{
    public static function allowedParameters(): array
    {
        return [
            'ledger_define_id',
            'folder_id',
            'tags',
            'updated_after',
            'updated_before',
            'last_id',
            'limit',
            'include_attachment_text',
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['ledger_define_id', 'tags'] as $key) {
            $list = $this->listInput($key);
            if ($list !== null) {
                $merge[$key] = $list;
            }
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ledger_define_id' => ['sometimes', 'array', 'max:500'],
            'ledger_define_id.*' => ['integer', 'min:1'],
            'folder_id' => ['sometimes', 'integer', 'min:1'],
            'tags' => ['sometimes', 'array', 'max:50'],
            'tags.*' => ['string', 'max:500'],
            'updated_after' => ['sometimes', 'date'],
            'updated_before' => ['sometimes', 'date'],
            'last_id' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('bi.ledger_transfer.max_limit', 1000)],
            'include_attachment_text' => ['sometimes', 'boolean'],
        ];
    }
}
