<?php

namespace App\Http\Requests\Api\V1\Etl;

/**
 * 削除の伝達の口（GET /api/v1/etl/ledger-deletions）が受け付ける条件。
 *
 * 起点はアーカイブ表の主キーで決める。時刻を起点にすると、同一時刻の行と
 * コミットの順序がずれた行が境界で落ちる（設計書 §4.12）。
 */
class LedgerDeletionTransferRequest extends AllowListedEtlRequest
{
    public static function allowedParameters(): array
    {
        return ['last_id', 'limit'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'last_id' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('bi.ledger_transfer.max_limit', 1000)],
        ];
    }
}
