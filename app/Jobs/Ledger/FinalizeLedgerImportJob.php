<?php

namespace App\Jobs\Ledger;

use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportStatus;
use App\Imports\LedgerImport;
use App\Jobs\ProcessLedgerBatchForRagJob;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerArchiveService;
use App\Services\Ledger\LedgerImportNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;

/**
 * CSV 取り込みの締め（#498 §2.7）。
 *
 * すべてのチャンクのジョブが終わったあとに 1 回だけ走る。
 * - 入れ替えモードのアーカイブ（§2.6。CSV に無い ID の行だけを移す。途中では行わない）
 * - エクスポートのキャッシュの破棄（全モード、1 回）
 * - 版の無いまま残った行の検出（§2.8。新規行の作成とその版の書き込みの間で止まった痕跡）
 * - 取り込み 1 回の活動記録（#499 の imported を移す。個々の行の活動記録は作らない、§2.3）
 * - ledger_imports.status を completed にする
 *
 * RAG の索引は、書き込み中は App\Observers\LedgerObserver の投入を止め、締めで版を作った行を
 * 100 件ずつ専用キューへ積む（§11.2）。
 *
 * 専用キュー `ledger-import`（`redis-long-running` 接続）で動かす。接続を変えるだけでは
 * 既定の `queue:work redis --queue=default` が拾い、そのワーカーの `retry_after=90` と
 * `--timeout=60` が効いて再配送され、締めが重複した（#498 §11.1）。専用のキュー名にして、
 * `redis-long-running` のワーカーだけが消費するようにする。再配送に備え、`status` が
 * 進行中でなければ何もしない（冪等）。
 */
class FinalizeLedgerImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public $tries = 1;

    /**
     * RAG の索引を積む単位（#498 §11.2）。行ごとに積むと 1 万行で 1 万ジョブになる。
     */
    public const RAG_BATCH_SIZE = 100;

    public function __construct(public readonly int $ledgerImportId)
    {
        $this->onConnection('redis-long-running');
        $this->onQueue('ledger-import');
    }

    public function handle(ExportCacheService $exportCacheService, LedgerArchiveService $archiveService): void
    {
        $run = LedgerImportRun::find($this->ledgerImportId);
        if ($run === null) {
            return;
        }

        // 再配送による重複実行を止める（#498 §11.1）。最初の実行が completed にするため、
        // 2 回目以降はここで返り、活動記録も通知も増えない。
        if (! ($run->status?->isInProgress() ?? false)) {
            return;
        }

        // 活動記録の tenant_id を埋めるため、取り込み先のテナントの中で締める（LedgerImport::runInTenant()）。
        LedgerImport::runInTenant((string) $run->tenant_id, fn () => $this->finalize($run, $exportCacheService, $archiveService));
    }

    private function finalize(LedgerImportRun $run, ExportCacheService $exportCacheService, LedgerArchiveService $archiveService): void
    {
        // 実行者は取り込みを始めた利用者（ledger_imports.user_id）。キューのワーカーには
        // ログイン中の利用者（Auth::user()）が居ないため、これで解決する。
        $causer = User::find($run->user_id);
        $ledgerDefine = LedgerDefine::find($run->ledger_define_id);

        $countsKey = "ledger_import:{$this->ledgerImportId}:counts";
        $seenIdsKey = "ledger_import:{$this->ledgerImportId}:seen_ids";
        $createdIdsKey = "ledger_import:{$this->ledgerImportId}:created_ids";

        $counts = array_map('intval', Redis::hgetall($countsKey) ?: []);
        $seenIds = array_map('intval', Redis::smembers($seenIdsKey) ?: []);
        $createdIds = array_map('intval', Redis::smembers($createdIdsKey) ?: []);

        $archivedCount = 0;
        if ($run->mode?->toLegacyMode() === LedgerImport::MODE_DESTOROY) {
            $archivedCount = $this->archiveMissingIds((string) $run->tenant_id, $run->ledger_define_id, $seenIds, $archiveService);
        }

        // ファイル名は検索条件だけから作るため、上書き・新規のモードでも古い CSV を返しうる。全モードで 1 回だけ破棄する。
        $exportCacheService->clearByLedgerDefineId($run->ledger_define_id);

        // Mroonga のストレージモードでは NULL は 0 になるため、版の無い行は latest_diff_id = 0 で探す
        // （whereNull は常に 0 行になり、検出が働かない。内部の検査）。
        $orphanCount = $createdIds === [] ? 0 : Ledger::query()
            ->whereIn('id', $createdIds)
            ->where('latest_diff_id', 0)
            ->count();

        if ($orphanCount > 0) {
            activity()
                ->performedOn($ledgerDefine)
                ->causedBy($causer)
                ->event('import_orphan_rows')
                ->withProperties([
                    'severity' => 'warning',
                    'ledger_import_id' => $this->ledgerImportId,
                    'count' => $orphanCount,
                ])
                ->log(__('ledger.activity.event.ledger_import_orphan_rows'));
        }

        // #498 スプリント 4a（ADR 8 §7「付け直しの途中で止まる」）: 行と版を書いてから
        // AttachedFile を作るまでに止まると、控え（source_attached_file_id が 0 でない）が
        // pending のまま残る。4c のコマンドが控えの複製元から作り直せるよう、件数だけ warning に残す。
        $incompleteReuseCount = LedgerImportAttachment::query()
            ->where('ledger_import_id', $this->ledgerImportId)
            ->where('source_attached_file_id', '!=', 0)
            ->where('status', LedgerImportAttachmentStatus::PENDING)
            ->count();

        if ($incompleteReuseCount > 0) {
            activity()
                ->performedOn($ledgerDefine)
                ->causedBy($causer)
                ->event('import_attachment_reuse_incomplete')
                ->withProperties([
                    'severity' => 'warning',
                    'ledger_import_id' => $this->ledgerImportId,
                    'count' => $incompleteReuseCount,
                ])
                ->log(__('ledger.activity.event.ledger_import_attachment_reuse_incomplete'));
        }

        activity()
            ->performedOn($ledgerDefine)
            ->causedBy($causer)
            ->event('imported')
            ->withProperties(array_merge($counts, [
                'ledger_import_id' => $this->ledgerImportId,
                'mode' => $run->mode?->value,
                'archived' => $archivedCount,
                'orphan_rows' => $orphanCount,
                'attachment_reuse_incomplete' => $incompleteReuseCount,
            ]))
            ->log(__('ledger.activity.event.ledger_imported'));

        if (($counts['changed_approved'] ?? 0) > 0) {
            activity()
                ->performedOn($ledgerDefine)
                ->causedBy($causer)
                ->event('import_approved_value_changed')
                ->withProperties([
                    'severity' => 'warning',
                    'ledger_import_id' => $this->ledgerImportId,
                    'count' => $counts['changed_approved'],
                ])
                ->log(__('ledger.activity.event.ledger_import_approved_value_changed'));
        }

        if (($counts['owner_changed'] ?? 0) > 0) {
            activity()
                ->performedOn($ledgerDefine)
                ->causedBy($causer)
                ->event('import_owner_changed')
                ->withProperties([
                    'severity' => 'warning',
                    'ledger_import_id' => $this->ledgerImportId,
                    'count' => $counts['owner_changed'],
                ])
                ->log(__('ledger.activity.event.ledger_import_owner_changed'));
        }

        $run->update([
            'status' => LedgerImportStatus::COMPLETED,
            'result' => array_merge($counts, ['archived' => $archivedCount, 'orphan_rows' => $orphanCount]),
            'finished_at' => now(),
        ]);

        // 実行者へベルの通知を残す（#498 §3 スプリント 3b 設計 5）。常駐トーストは
        // 開いている画面でしか気づけないため、見逃した利用者が結果へ戻れる経路を別に持つ。
        app(LedgerImportNotifier::class)->notifyCompleted($run->fresh());

        // 版を作った行の RAG の索引を、100 件ずつ専用キューへ積む（#498 §11.2）。
        // 書き込み中は観測者の投入を止めているため、ここが唯一の投入口である。
        // 索引は行の書き込みより桁違いに長いため、バッチにして id を控え、画面が進みを読めるようにする。
        // RAG が無効なら積まない（テストは RAG_ENABLED=false。共有 Redis へジョブを漏らさない）。
        $versionedIdsKey = "ledger_import:{$this->ledgerImportId}:versioned_ids";
        if (config('rag.enabled', false)) {
            $versionedIds = array_map('intval', Redis::smembers($versionedIdsKey) ?: []);
            $jobs = [];
            foreach (array_chunk($versionedIds, self::RAG_BATCH_SIZE) as $batch) {
                $jobs[] = new ProcessLedgerBatchForRagJob((string) $run->tenant_id, $batch);
            }

            // レビュー F1: 複製（付け直し）は抽出をやり直さない。ProcessLedgerBatchForRagJob は
            // レコード本文しか索引しないため、複製元の抽出結果を写せた添付（processing_finalized_at
            // が非 null）を誰も索引しない。再抽出に回した複製（processing_finalized_at が null。
            // ProcessAttachedFile → VectorizeAttachedFile が完了後に自分で積む）は対象外にする。
            foreach ($this->reusedAttachmentRagTargets() as [$ledgerId, $attachedFileId]) {
                $jobs[] = new ProcessLedgerForRagJob($ledgerId, $attachedFileId);
            }

            if ($jobs !== []) {
                // Bus::batch はジョブ側の onQueue ではなくバッチ側の接続とキューを使う。
                // 指定しないと既定の default（ワーカーの timeout 60 秒）で走り、長い索引がタイムアウトする。
                $ragBatch = Bus::batch($jobs)
                    ->onConnection('redis-long-running')
                    ->onQueue('rag-index')
                    ->name('ledger-import-rag-'.$this->ledgerImportId)
                    ->dispatch();
                $run->update(['rag_batch_id' => $ragBatch->id]);
            }
        }

        Redis::del(
            $countsKey,
            $seenIdsKey,
            $createdIdsKey,
            $versionedIdsKey,
            "ledger_import:{$this->ledgerImportId}:row_seq",
            "ledger_import:{$this->ledgerImportId}:dedupe_ids",
        );
    }

    /**
     * 付け直し（複製）で抽出結果を写せた添付の (ledger_id, attached_file_id) を返す（レビュー F1）。
     *
     * 対象は、この取り込みの控え（ledger_import_attachments）のうち source_attached_file_id が
     * 0 でなく status が attached の行。そのうち、複製した AttachedFile の processing_finalized_at
     * が非 null のものだけを返す。null のものは再抽出に回した複製（LedgerImportAttachmentReuseService::
     * duplicate() が複製元を最終化前と判定した、またはファイルの複製に失敗した）で、
     * ProcessAttachedFile → VectorizeAttachedFile が完了後に自分で索引を積むため、ここでは対象外にする。
     *
     * @return list<array{0: int, 1: int}>
     */
    private function reusedAttachmentRagTargets(): array
    {
        $attachedFileIds = LedgerImportAttachment::query()
            ->where('ledger_import_id', $this->ledgerImportId)
            ->where('source_attached_file_id', '!=', 0)
            ->where('status', LedgerImportAttachmentStatus::ATTACHED)
            ->pluck('attached_file_id')
            ->all();

        if ($attachedFileIds === []) {
            return [];
        }

        return AttachedFile::query()
            ->whereIn('id', $attachedFileIds)
            ->whereNotNull('processing_finalized_at')
            ->get(['id', 'ledger_id'])
            ->map(fn (AttachedFile $file) => [(int) $file->ledger_id, (int) $file->id])
            ->all();
    }

    /**
     * 入れ替えモード: この定義に今ある行のうち、CSV に現れなかった ID をアーカイブへ移す（#498 §2.6）。
     * 締めでしか行わない。途中で失敗した取り込みでは、このジョブ自体が走らないため消えない。
     *
     * キューの中では tenancy が初期化されていないことがあるため、tenant_id を明示して絞る
     * （LedgerImportTargets::loadExistingRecords と同じ流儀）。
     *
     * @param  list<int>  $seenIds
     */
    private function archiveMissingIds(string $tenantId, int $ledgerDefineId, array $seenIds, LedgerArchiveService $archiveService): int
    {
        $archived = 0;

        Ledger::query()
            ->where('tenant_id', $tenantId)
            ->where('ledger_define_id', $ledgerDefineId)
            ->when($seenIds !== [], fn ($query) => $query->whereNotIn('id', $seenIds))
            ->chunkById(100, function ($ledgers) use ($archiveService, &$archived) {
                foreach ($ledgers as $ledger) {
                    $archiveService->archiveAndDelete($ledger, 'import_replace');
                    $archived++;
                }
            });

        return $archived;
    }
}
