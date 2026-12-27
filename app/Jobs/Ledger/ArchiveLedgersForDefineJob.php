<?php

namespace App\Jobs\Ledger;

use App\Models\LedgerDefine;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * 台帳定義に紐づく台帳レコードを 1 件ずつアーカイブして物理削除する。
 *
 * 中断しても安全である。
 * chunkById は毎回 ledgers を引き直すため、既に消えた行は次の実行の対象に入らない。
 * 再実行は残りから続く。
 *
 * テナントの文脈は QueueTenancyBootstrapper が復元する。
 * dispatch した側のテナントがジョブ実行時にも初期化される。
 */
class ArchiveLedgersForDefineJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** 10 万件 × 7.16ms の下限に PHP の実行コストを見込んだ余裕を取る。 */
    public int $timeout = 3600;

    public int $tries = 3;

    public function __construct(public int $ledgerDefineId)
    {
        // 共有 redis 接続の retry_after（config/queue.php）は timeout=3600 より短い。
        // ワーカーが timeout 前に処理を終えないと Redis が同一ペイロードを再配信し、
        // archiveAndDelete() が二重に走ってアーカイブ行が重複しうる（Issue #349/#350 と同型）。
        $this->onConnection('redis-long-running');
    }

    public function handle(LedgerArchiveService $archiveService, ExportCacheService $exportCacheService): void
    {
        // 定義は既に論理削除されているため onlyTrashed で引く。
        $ledgerDefine = LedgerDefine::onlyTrashed()->find($this->ledgerDefineId);

        if (! $ledgerDefine) {
            return;
        }

        $ledgerDefine->ledgers()->chunkById(100, function ($ledgers) use ($archiveService) {
            foreach ($ledgers as $ledger) {
                $archiveService->archiveAndDelete($ledger, 'define_cascade');
            }
        });

        // エクスポートキャッシュの破棄はここで 1 回だけ行う。
        // ExportCacheService::clearByLedgerDefineId() は出力ディレクトリ全体を走査するため、
        // archiveAndDelete() の内側（chunkById ループ、最大 10 万回）から呼ぶと
        // 7.16ms/件の見積もりを大きく超え、timeout 超過のリスクを高める。
        $exportCacheService->clearByLedgerDefineId($this->ledgerDefineId);
    }
}
