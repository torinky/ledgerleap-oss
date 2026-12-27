<?php

namespace App\Services\Ledger;

use App\Enums\LedgerImportStatus;
use App\Models\LedgerImportRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * CSV 取り込みが台帳定義ごとに実行中かどうかを判定する（#501 §2.5）。
 *
 * 数えるのは QUEUED と、RUNNING のうち started_at が NULL か retry_after 以内のものである。
 * retry_after を過ぎた RUNNING は、キューが再配送する前に止まったものとみなす。
 * retry_after は取り込みのジョブが使う接続（redis-long-running）の設定から読む。
 * `ledger-import:attach-files` コマンドは数えない（1 行ずつ DB の最新を読むため、版の照合で捕まる）。
 */
class LedgerImportActivityService
{
    /** 取り込みのジョブが乗るキュー接続（FinalizeLedgerImportJob など）。 */
    public const QUEUE_CONNECTION = 'redis-long-running';

    /**
     * RUNNING を実行中とみなす秒数（キューの retry_after と同じ）。
     */
    public function staleAfterSeconds(): int
    {
        return (int) config('queue.connections.'.self::QUEUE_CONNECTION.'.retry_after', 90);
    }

    public function activeRunFor(int $ledgerDefineId): ?LedgerImportRun
    {
        return $this->activeRunsFor([$ledgerDefineId])->get($ledgerDefineId);
    }

    /**
     * 台帳定義 ID をキーにした、実行中の取り込み（定義ごとに最も古い 1 件）。1 回のクエリで引く。
     *
     * @param  array<int, int>  $ledgerDefineIds
     * @return Collection<int, LedgerImportRun>
     */
    public function activeRunsFor(array $ledgerDefineIds): Collection
    {
        if ($ledgerDefineIds === []) {
            return collect();
        }

        $threshold = now()->subSeconds($this->staleAfterSeconds());

        return LedgerImportRun::query()
            ->whereIn('ledger_define_id', $ledgerDefineIds)
            ->where(function (Builder $q) use ($threshold) {
                $q->where('status', LedgerImportStatus::QUEUED)
                    ->orWhere(function (Builder $q) use ($threshold) {
                        $q->where('status', LedgerImportStatus::RUNNING)
                            // ledger_imports は InnoDB で、started_at の NULL はそのまま NULL で返る
                            ->where(fn (Builder $q) => $q->whereNull('started_at')->orWhere('started_at', '>=', $threshold));
                    });
            })
            ->orderBy('id')
            ->get()
            ->unique('ledger_define_id')
            ->keyBy('ledger_define_id');
    }
}
