<?php

namespace App\Jobs\Ledger;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use App\Services\AttachedFile\StuckAttachedFileFinder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class GenerateThumbnail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $attachedFileId;

    // Issue #283 第 3 版（レビュー第 3 巡）: uniqueFor は「キュー待ち + 実行」を覆う。
    // 本ジョブは $timeout を持たず default キュー（ワーカー既定 60 秒）で動き、
    // $tries=3 でも実行は最大 180 秒。ただしロックは dispatch 時に取得されるため、
    // default キューの滞留（numprocs=2 を通知やベクトル化と共有）も覆う必要がある。
    // 実行 180 秒の 5 倍を取り 900 秒とする。
    // 上限はハング監視の閾値（ledgerleap.hang_monitor.threshold_minutes、既定 70 分 = 4200 秒）で、
    // これを上回ると自動リカバリのサムネイル再投入が黙って捨てられる（#283）。
    public int $uniqueFor = 900;

    // ジョブの最大試行回数を設定
    public $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(int $attachedFileId)
    {
        $this->attachedFileId = $attachedFileId;
    }

    public function uniqueId(): string
    {
        return (string) $this->attachedFileId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $attachedFile = tenancy()->central(function () {
            return AttachedFile::find($this->attachedFileId);
        });

        if (! $attachedFile) {
            Log::warning("[GenerateThumbnail] AttachedFile not found for ID: {$this->attachedFileId}. Aborting job.");

            return;
        }

        // ここでテナントを初期化
        tenancy()->initialize($attachedFile->tenant_id);

        $tenantId = tenancy()?->tenant->id ?? 'No Tenant';
        Log::info("[GenerateThumbnail] Current Tenant ID: {$tenantId}");
        Log::info("[GenerateThumbnail] Job started for AttachedFile ID: {$this->attachedFileId}");

        // ▼▼▼ ソースファイルのパスではなく、コンテンツを取得するように変更 ▼▼▼
        $sourcePath = $attachedFile->path; // デフォルトは現在のパス
        $sourcePathForLog = $attachedFile->path; // ログ出力用にパスを保持
        $thumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath(
            $attachedFile->hashedbasename,
            $attachedFile->tenant_id,
        );

        // サムネイルが既に存在する場合はスキップ
        if (Storage::disk('public')->exists($thumbnailPath)) {
            Log::info("[GenerateThumbnail] Thumbnail already exists for AttachedFile ID: {$this->attachedFileId}. Skipping generation.");
            // ステータス更新ガード: 処理中扱いの状態一覧は StuckAttachedFileFinder と共有する（Issue #415 と同じ二重定義防止）
            if (
                ! in_array($attachedFile->status->value, StuckAttachedFileFinder::processingStatuses(), true)
            ) {
                $attachedFile->update(['status' => AttachedFileStatus::COMPLETED->value]);
            } else {
                Log::info("[GenerateThumbnail] Status update skipped due to processing status: {$attachedFile->status->value}");
            }

            return;
        }

        // 画像ファイルかどうか判定（フォールバックロジック含む）
        $isImage = Str::startsWith($attachedFile->mime, 'image/');

        // 現在のファイルが画像でなく、かつ元画像が存在する場合はそちらを使用
        if (! $isImage && $attachedFile->original_file_path && Str::startsWith($attachedFile->original_mime_type, 'image/')) {
            $sourcePath = $attachedFile->original_file_path;
            $isImage = true;
            Log::info("[GenerateThumbnail] Using original file as source: {$sourcePath}");
        }

        // 画像ファイル以外はスキップ
        if (! $isImage) {
            Log::info("[GenerateThumbnail] File is not an image (MIME: {$attachedFile->mime}). Skipping thumbnail generation for ID: {$this->attachedFileId}.");
            // ステータス更新ガード: 処理中扱いの状態一覧は StuckAttachedFileFinder と共有する（Issue #415 と同じ二重定義防止）
            if (
                ! in_array($attachedFile->status->value, StuckAttachedFileFinder::processingStatuses(), true)
            ) {
                $attachedFile->update(['status' => AttachedFileStatus::COMPLETED->value]);
            } else {
                Log::info("[GenerateThumbnail] Status update skipped due to processing status: {$attachedFile->status->value}");
            }

            return;
        }

        try {
            // ▼▼▼ ファイルパスではなく、ファイルコンテンツを Storage から取得 ▼▼▼
            if (! Storage::disk('public')->exists($sourcePath)) {
                Log::error("[GenerateThumbnail] Source file not found at path: {$sourcePath}");
                $attachedFile->update(['status' => AttachedFileStatus::THUMBNAIL_FAILED->value]);

                return;
            }
            $sourceContent = Storage::disk('public')->get($sourcePath);

            Image::fromBytes($sourceContent)
                ->scale(200, null)
                ->storeAs(dirname($thumbnailPath), basename($thumbnailPath), 'public');

            // サムネイル生成成功
            // ステータス更新ガード: 処理中扱いの状態一覧は StuckAttachedFileFinder と共有する（Issue #415 と同じ二重定義防止）
            if (
                ! in_array($attachedFile->status->value, StuckAttachedFileFinder::processingStatuses(), true)
            ) {
                $attachedFile->update(['status' => AttachedFileStatus::COMPLETED->value]);
            } else {
                Log::info("[GenerateThumbnail] Status update skipped due to processing status: {$attachedFile->status->value}");
            }
            Log::info("[GenerateThumbnail] Thumbnail successfully generated for AttachedFile ID: {$this->attachedFileId}. Path: {$thumbnailPath}");
        } catch (Throwable $e) {
            // ... (失敗時の処理は変更なし)
            $attachedFile->update(['status' => AttachedFileStatus::THUMBNAIL_FAILED->value]);
            Log::error("[GenerateThumbnail] Failed to generate thumbnail for AttachedFile ID: {$this->attachedFileId}. Error: {$e->getMessage()}", ['exception' => $e]);
            throw $e;
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        Log::error(
            "[GenerateThumbnail] Failed to generate thumbnail for AttachedFile ID: {$this->attachedFileId}. Max attempts reached or unhandled exception. Error: {$exception->getMessage()}",
            ['exception' => $exception]
        );
        $attachedFile = AttachedFile::find($this->attachedFileId);
        if ($attachedFile) {
            $attachedFile->update(['status' => AttachedFileStatus::THUMBNAIL_FAILED->value]);
        }
    }
}
