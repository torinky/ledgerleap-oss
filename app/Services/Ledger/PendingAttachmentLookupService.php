<?php

namespace App\Services\Ledger;

use App\Enums\LedgerImportAttachmentStatus;
use App\Models\LedgerImportAttachment;
use Illuminate\Support\Collection;

/**
 * 表示中のレコードの添付待ち（#498 スプリント 4b）を、レコード ID の配列から 1 回のクエリで引く。
 *
 * `attached` と `cancelled` は対象外にする（画面には出さない）。
 * 呼び出し側は返却された Collection を ledger_id でグルーピングされたまま保持し、
 * 列ごとの絞り込みは `ColumnHtmlService::setPendingAttachments()` 側に任せる
 * （契約: 「一覧は表示中の行の ID で 1 回だけ引く。行ごとに問い合わせない」）。
 */
class PendingAttachmentLookupService
{
    /**
     * @param  array<int, int>  $ledgerIds
     * @return Collection<int, Collection<int, LedgerImportAttachment>> ledger_id => Collection<LedgerImportAttachment>
     */
    public function forLedgerIds(array $ledgerIds): Collection
    {
        $ledgerIds = array_values(array_unique(array_filter($ledgerIds, fn ($id) => $id !== null && $id !== 0)));

        if (empty($ledgerIds)) {
            return collect();
        }

        return LedgerImportAttachment::query()
            ->whereIn('ledger_id', $ledgerIds)
            ->whereNotIn('status', [
                LedgerImportAttachmentStatus::ATTACHED->value,
                LedgerImportAttachmentStatus::CANCELLED->value,
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('ledger_id');
    }

    /**
     * 1 レコード分だけ引く（詳細画面など、その場で対象レコードが 1 件に決まる場面向け）。
     *
     * @return Collection<int, LedgerImportAttachment>
     */
    public function forLedgerId(int $ledgerId): Collection
    {
        return $this->forLedgerIds([$ledgerId])->get($ledgerId, collect());
    }
}
