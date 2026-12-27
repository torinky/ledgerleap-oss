<?php

namespace App\Traits;

use App\Models\Ledger;
use App\Services\Search\MroongaQuery;
use Illuminate\Database\Eloquent\Collection;

trait MroongaSearchableColumn
{
    /**
     * Mroongaを使用して、重複の可能性があるLedgerレコードの候補を取得します。
     *
     * @param  mixed  $value  検索する値
     * @param  int  $columnId  対象のカラムID (content JSON内のキー)
     * @param  int  $ledgerDefineId  台帳定義ID
     * @param  int|null  $ignoreLedgerId  検証時に無視する台帳ID
     */
    private function getPotentialMatches(mixed $value, int $columnId, int $ledgerDefineId, ?int $ignoreLedgerId = null): Collection
    {
        // Mroongaの全文検索では、検索語が配列の場合はJSON文字列に変換する
        $searchValue = is_array($value) ? json_encode($value) : $value;

        // trim後に空になる値は MATCH を実行しない。
        // whereTermInSection() は「語が空なら条件を足さない」契約なので、
        // 空文字列をそのまま渡すと MATCH 条件が一切付かず、
        // 台帳定義配下の全件が「重複候補」として返ってしまう（#479 スプリント1レビュー指摘）。
        if (trim((string) $searchValue) === '') {
            return new Collection;
        }

        $query = Ledger::where('ledger_define_id', $ledgerDefineId);

        // 対象は本文（content）だけ。添付側は重複チェックの対象外。
        // MATCH の組み立ては MroongaQuery に集約する（#479 計画 §2.4）。
        // Ledger::FULLTEXT_INDEX_COLUMNS[0] が content の索引列（計画 §2.6）。
        MroongaQuery::whereTermInSection($query, (string) $searchValue, $columnId, [Ledger::FULLTEXT_INDEX_COLUMNS[0]]);

        // 更新時には自分自身のレコードを重複チェックの対象から除外する
        if ($ignoreLedgerId) {
            $query->where('id', '!=', $ignoreLedgerId);
        }

        // 厳密な比較のために 'id' と 'content' カラムを取得する
        return $query->get(['id', 'content']);
    }
}
