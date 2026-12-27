<?php

namespace App\Jobs\Ledger;

use App\Enums\AttachedFileStatus;
use App\Models\AttachedFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * 管理者向け「VLM再処理」ジョブ。VLM関連フィールドに加え、最終化状態もリセットする。
 *
 * finalized_source/processing_finalized_at をリセットしないまま再ディスパッチすると、
 * ProcessVlmExtraction 側の「最終化済みなら上書きしない」ガードが古い最終化情報に対して
 * 効いてしまい、タイムライン不整合が再発する（Issue #349）。
 * AttachedFile::retryProcessing()（全処理再実行）と同じ AttachedFile::clearFinalization() を
 * 使うことで、2つの再処理経路が個別にフィールドリストを持たないようにする。
 *
 * @see AttachedFile::retryProcessing()
 * @see AttachedFile::clearFinalization()
 */
class RetryVlmProcessingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public AttachedFile $attachedFile;

    /**
     * Create a new job instance.
     */
    public function __construct(AttachedFile $attachedFile)
    {
        $this->attachedFile = $attachedFile;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        tenancy()->initialize($this->attachedFile->tenant_id);

        Log::info('[VLM-RETRY] Resetting VLM status for file: '.$this->attachedFile->id);

        // VLM関連フィールドと最終化状態をリセット（Issue #349）
        $this->attachedFile->vlm_processed_at = null;
        $this->attachedFile->vlm_failed_at = null;
        $this->attachedFile->vlm_confidence = null;
        $this->attachedFile->vlm_markdown = null;
        $this->attachedFile->vlm_structured_data = null;
        $this->attachedFile->clearFinalization();
        $this->attachedFile->status = AttachedFileStatus::VLM_PROCESSING;
        $this->attachedFile->save();

        // VLM処理ジョブをディスパッチ
        ProcessVlmExtraction::dispatch($this->attachedFile)
            ->onQueue('vlm');

        Log::info('[VLM-RETRY] Dispatched ProcessVlmExtraction for file: '.$this->attachedFile->id);
    }
}
