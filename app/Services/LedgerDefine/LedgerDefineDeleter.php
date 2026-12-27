<?php

namespace App\Services\LedgerDefine;

use App\Jobs\Ledger\ArchiveLedgersForDefineJob;
use App\Models\LedgerDefine;
use App\Models\User;

/**
 * 台帳定義の削除（旧の画面の DELETE ルートと、定義の編集 v2 の「台帳を削除する」が共有する）。
 *
 * 定義の論理削除だけを同期で行い、台帳レコードのアーカイブと物理削除はキューへ渡す。
 * 1 定義あたり最大で数万件になり、1 件 7.16ms の実測から同期では応答時間に収まらないためである
 * （`内部の設計メモ` §2.7）。
 * 認可（Policy の delete）は呼ぶ側が通す。
 */
class LedgerDefineDeleter
{
    public function delete(LedgerDefine $ledgerDefine, User $actor): void
    {
        $ledgerDefineId = $ledgerDefine->id;
        $ledgerCount = $ledgerDefine->ledgers()->count();

        $ledgerDefine->delete();

        ArchiveLedgersForDefineJob::dispatch($ledgerDefineId);

        activity()
            ->performedOn($ledgerDefine)
            ->causedBy($actor)
            ->withProperties(['queued_ledger_count' => $ledgerCount])
            ->log('ledger_define_deleted_with_archive');
    }
}
