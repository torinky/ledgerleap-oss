<?php

namespace App\Jobs\Embedding;

use App\Console\Commands\Ledger\FinalizeAttachedFileProcessing;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Phase 2.6: ファイルの抽出結果をベクトル化して RAG 索引を更新する。
 *
 * 各ソース（Tika / OCR / VLM）の完了時に呼ばれ、より良いソースの結果で索引を更新する。
 *
 * このジョブは status と最終化列（processing_finalized_at / finalized_source）を書かない。
 * ベクトル化は検索索引の更新であって抽出の終了ではなく、ソースが1つ終わるたびに
 * 最終化列を書くと「抽出が終わった」という意味が壊れる。
 * 最終化は FinalizeAttachedFileProcessing が唯一の書き手である（Issue #433）。
 *
 * @see FinalizeAttachedFileProcessing
 */
class VectorizeAttachedFile implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int $attachedFileId,
        public string $source  // 'tika', 'ocr', 'vlm'
    ) {}

    public function handle(): void
    {
        $file = AttachedFile::find($this->attachedFileId);

        if (! $file) {
            return;
        }

        $logChannel = config('rag.log_channel', 'stack');

        // より良いソースが既に完了していれば索引を上書きしない
        if ($this->isSupersededByBetterSource($file)) {
            Log::channel($logChannel)->info('[Vectorization] Skip, a better source already completed', [
                'file_id' => $file->id,
                'new_source' => $this->source,
            ]);

            return;
        }

        // ベクトル化実行
        $this->vectorize($file, $logChannel);
    }

    /**
     * ソースの品質順位。FinalizeAttachedFileProcessing::selectBestContent() と一致させる。
     */
    private const SOURCE_RANK = [
        'tika' => 1,
        'ocr' => 2,
        'vlm' => 3,
    ];

    /**
     * 自分より良いソースが既に結果を出しているかを判定する。
     *
     * 判定を status ではなくソース別タイムスタンプで行うのは、このジョブが status を
     * 書かなくなったためである。順位の情報はもともとタイムスタンプ側に存在する。
     * Issue #433。
     */
    private function isSupersededByBetterSource(AttachedFile $file): bool
    {
        $mine = self::SOURCE_RANK[$this->source] ?? 0;

        $best = 0;
        if ($file->tika_processed_at) {
            $best = max($best, self::SOURCE_RANK['tika']);
        }
        if ($file->ocr_processed_at) {
            $best = max($best, self::SOURCE_RANK['ocr']);
        }
        if (! empty($file->vlm_markdown)) {
            $best = max($best, self::SOURCE_RANK['vlm']);
        }

        return $best > $mine;
    }

    /**
     * ベクトル化を実行
     */
    private function vectorize(AttachedFile $file, string $logChannel): void
    {
        try {
            if ($this->source === 'vlm' && ! $file->hasMeaningfulVlmMarkdown()) {
                Log::channel($logChannel)->info('[Vectorization] Skip VLM upgrade — no meaningful text', [
                    'file_id' => $file->id,
                    'vlm_markdown_length' => strlen($file->vlm_markdown ?? ''),
                ]);

                return;
            }

            // ProcessLedgerForRagJob をトリガー
            // 部分更新のために attached_file_id を渡す
            ProcessLedgerForRagJob::dispatch($file->ledger_id, $file->id);

            // status と最終化列はここでは書かない（Issue #433 の 2.1 / 2.2）。
            // 索引更新の完了は抽出の終了を意味しないため、
            // FinalizeAttachedFileProcessing が全ソースの完了を見て確定させる。
            Log::channel($logChannel)->info('[Vectorization] Completed', [
                'file_id' => $file->id,
                'source' => $this->source,
            ]);
        } catch (\Exception $e) {
            Log::channel($logChannel)->error('[Vectorization] Failed', [
                'file_id' => $file->id,
                'source' => $this->source,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
