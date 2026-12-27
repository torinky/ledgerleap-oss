<?php

namespace App\Observers;

use App\Jobs\ProcessLedgerForRagJob;
use App\Models\Ledger;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\IdentityValueIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LedgerObserver
{
    /**
     * 呼び出し側が最後に 1 回だけエクスポートのキャッシュを破棄するとき、レコードごとの破棄を止める
     * （#498 スプリント 4c。clearByLedgerDefineId() は出力ディレクトリ全体を走査するため、
     * 複数レコードを書く処理が行ごとに呼ぶと遅くなる）。
     */
    private static bool $exportCacheClearSuppressed = false;

    /**
     * コールバックの間だけ、レコードごとのエクスポートのキャッシュ破棄を止める。
     * 止めた分は、呼び出し側が定義ごとに 1 回破棄すること。
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutExportCacheClear(callable $callback): mixed
    {
        $previous = self::$exportCacheClearSuppressed;
        self::$exportCacheClearSuppressed = true;

        try {
            return $callback();
        } finally {
            self::$exportCacheClearSuppressed = $previous;
        }
    }

    private function clearExportCache(Ledger $ledger): void
    {
        if (self::$exportCacheClearSuppressed) {
            return;
        }

        app(ExportCacheService::class)->clearByLedgerDefineId($ledger->ledger_define_id);
    }

    /**
     * 取り込みの書き込み中は RAG の投入を止める（#498 §2.7、§11.2）。
     *
     * 行ごとに 1 ジョブを積むと、1 万行の取り込みで 1 万ジョブが既定キューを埋め、
     * 締めのジョブがその後ろで待つ。取り込みは writer が版を作った行の ID を集め、
     * 締めが 100 件ずつ専用キューへ積み直す（ProcessLedgerBatchForRagJob）。
     */
    private static bool $ragDispatchSuppressed = false;

    /**
     * コールバックの間だけ、行ごとの RAG 投入を止める。
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutRagDispatch(callable $callback): mixed
    {
        $previous = self::$ragDispatchSuppressed;
        self::$ragDispatchSuppressed = true;

        try {
            return $callback();
        } finally {
            self::$ragDispatchSuppressed = $previous;
        }
    }

    /**
     * Handle the Ledger "saving" event.
     */
    public function saving(Ledger $ledger): void
    {
        $ledger->default_sort_value = $ledger->generateDefaultSortValue();
    }

    /**
     * Handle the Ledger "created" event.
     */
    public function created(Ledger $ledger): void
    {
        $this->syncIdentityValues($ledger);
        app(ExportCacheService::class)->clearByLedgerDefineId($ledger->ledger_define_id);

        if (config('rag.enabled', false)) {
            $this->dispatchRagJob($ledger);
        }
    }

    /**
     * Handle the Ledger "updated" event.
     */
    public function updated(Ledger $ledger): void
    {
        if ($ledger->wasChanged(['content', 'ledger_define_id'])) {
            $this->syncIdentityValues($ledger);
        }

        if ($ledger->wasChanged(['content', 'content_attached'])) {
            $this->clearExportCache($ledger);
        }

        if (config('rag.enabled', false)) {
            if ($ledger->wasChanged(['content', 'content_attached'])) {
                $this->dispatchRagJob($ledger);
            }
        }
    }

    private function dispatchRagJob(Ledger $ledger): void
    {
        // 取り込みの書き込み中は積まない。締めが版を作った行をまとめて積む（#498 §11.2）。
        if (self::$ragDispatchSuppressed) {
            return;
        }

        // sync/fake/async いずれの場合も dispatch() を使用する。
        // 旧実装では QUEUE_CONNECTION=sync 時に EmbeddingService を直接同期呼び出し
        // していたが、これはテスト環境でコンテナ不在の場合に60秒タイムアウトを引き起こす。
        // dispatch() を使えば:
        //   - QUEUE_CONNECTION=sync  → Laravel が同期実行（コンテナがあれば動作）
        //   - Queue::fake()          → ジョブはキューに積まれるだけで実行されない
        //   - 非同期キュー           → QueueTenancyBootstrapper がテナントを処理
        ProcessLedgerForRagJob::dispatch($ledger->id);
    }

    /**
     * Handle the Ledger "deleted" event.
     */
    public function deleted(Ledger $ledger): void
    {
        $this->forgetIdentityValues($ledger);
        app(ExportCacheService::class)->clearByLedgerDefineId($ledger->ledger_define_id);

        if (config('rag.enabled', false)) {
            DB::table('ledger_chunks')->where('ledger_id', $ledger->id)->delete();
        }
    }

    /**
     * Handle the Ledger "restored" event.
     */
    public function restored(Ledger $ledger): void
    {
        $this->syncIdentityValues($ledger);
    }

    /**
     * Handle the Ledger "force deleted" event.
     */
    public function forceDeleted(Ledger $ledger): void
    {
        $this->forgetIdentityValues($ledger);
    }

    /**
     * 名前の逆引きの控えは派生のデータである。入れ直しに失敗しても、記録の保存は止めない（作り直しのコマンドで直せる）。
     */
    private function syncIdentityValues(Ledger $ledger): void
    {
        try {
            app(IdentityValueIndex::class)->syncLedger($ledger);
        } catch (\Throwable $e) {
            Log::warning('名前の逆引きの控えの更新に失敗しました: ledger_id='.$ledger->id.' '.$e->getMessage());
        }
    }

    private function forgetIdentityValues(Ledger $ledger): void
    {
        try {
            app(IdentityValueIndex::class)->forgetLedger($ledger->id);
        } catch (\Throwable $e) {
            Log::warning('名前の逆引きの控えの削除に失敗しました: ledger_id='.$ledger->id.' '.$e->getMessage());
        }
    }
}
