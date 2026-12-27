<?php

namespace App\Jobs\Ledger;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Embedding\VectorizeAttachedFile;
use App\Models\AttachedFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
// use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 同一ファイルへの重複ディスパッチを防ぐため ShouldBeUnique を実装する（Issue #349）。
 * ProcessVlmExtraction と同様、ocrmypdf の実行に時間がかかるファイルで
 * OCRトリガーの再実行（handle() 末尾の ProcessAttachedFile::dispatch()）と競合しうる。
 */
class OcrAndOptimizeFile implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * 透過を持つ画像を白背景へ合成して不透明化する Python スクリプト。
     *
     * ocrmypdf が内部で使う img2pdf は、PDF が 8bit のアルファ情報を可逆に保持できないため、
     * 透過を持つ入力を UnsupportedImageFormatError で拒否する。
     * macOS のスクリーンショットは既定で RGBA PNG になるため、事前の不透明化が必要である。
     * Issue #433。
     */
    private const FLATTEN_ALPHA_SCRIPT = <<<'PYTHON'
import sys
from PIL import Image
src, dst = sys.argv[1], sys.argv[2]
im = Image.open(src)
if im.mode in ("RGBA", "LA") or (im.mode == "P" and "transparency" in im.info):
    im = im.convert("RGBA")
    bg = Image.new("RGB", im.size, (255, 255, 255))
    bg.paste(im, mask=im.split()[-1])
    bg.save(dst)
    print("FLATTENED")
else:
    print("NO_ALPHA")
PYTHON;

    protected AttachedFile $attachedFile;

    /**
     * ユニークロックの保持時間（秒）。Process::timeout(3600) より長く取る。
     */
    public int $uniqueFor = 3900;

    /**
     * Create a new job instance.
     */
    public function __construct(AttachedFile $attachedFile)
    {
        $this->attachedFile = $attachedFile;

        // Issue #350: 長時間実行ジョブ専用のキュー接続（retry_after=3900）。
        // 共有 redis 接続の retry_after=90 では、ocrmypdf 実行（最大3600秒）の間に
        // Redis が同一ペイロードを再配信しうるため、専用接続にルーティングする。
        $this->onConnection('redis-long-running');
    }

    /**
     * ユニークロックのキー。同一 AttachedFile への重複ディスパッチを防ぐ。
     */
    public function uniqueId(): string
    {
        return (string) $this->attachedFile->id;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        tenancy()->initialize($this->attachedFile->tenant_id);

        // Log::info('OcrAndOptimizeFile job started for file: ' . $this->attachedFile->id);

        // 1. status を OCR_PROCESSING に更新（最終化済みの場合は上書きしない）
        // Issue #349: 成功/失敗パスの status 更新は 36a0e1aa で最終化済みガードが入っていたが、
        // この初回更新だけガード対象から漏れていた。
        $this->attachedFile->refresh();
        if (! $this->attachedFile->processing_finalized_at) {
            $this->attachedFile->update(['status' => AttachedFileStatus::OCR_PROCESSING->value]);
        }

        // Determine the input file path for OCR
        $inputFilePathForOcr = $this->attachedFile->original_file_path ?: $this->attachedFile->path;

        // Log::info('Input file path for OCR: ' . $inputFilePathForOcr);
        if (! Storage::disk('public')->exists($inputFilePathForOcr)) {
            Log::error('Original file does not exist at path for OCR: '.$inputFilePathForOcr);
            $this->attachedFile->update(['status' => AttachedFileStatus::OCR_FAILED->value]);

            return;
        }

        $originalFilePath = Storage::disk('public')->path($inputFilePathForOcr);
        $originalMimeType = $this->attachedFile->mime; // mime_typeではなくmimeを使用

        // The original file should have been moved by ProcessAttachedFile.
        // This block is a fallback/safety check.
        if (empty($this->attachedFile->original_file_path)) {
            // 2. オリジナルファイルの退避
            $originalHashedBasename = basename($this->attachedFile->path);
            $newOriginalPath = AttachedFilePathHelper::getOriginalAttachmentPath($this->attachedFile->ledger_define_id, $originalHashedBasename);

            try {
                Storage::disk('public')->move($this->attachedFile->path, $newOriginalPath);
                // if (Storage::disk('public')->exists($newOriginalPath)) {
                //     Log::info('File successfully moved and exists at new path: ' . $newOriginalPath);
                // } else {
                //     Log::error('File moved but not found at new path: ' . $newOriginalPath);
                // }
                $this->attachedFile->update([
                    'original_file_path' => $newOriginalPath,
                    'original_mime_type' => $originalMimeType,
                    'path' => $newOriginalPath, // Update path to point to the original location
                ]);
                $this->attachedFile->refresh(); // モデルをリロードして最新の状態を反映
                // Log::info('Original file moved to: ' . $newOriginalPath);
                // Log::info('AttachedFile original_file_path after update: ' . $this->attachedFile->original_file_path);
                $originalFilePath = Storage::disk('public')->path($newOriginalPath); // Update physical path
            } catch (\Exception $e) {
                Log::error('Failed to move original file: '.$e->getMessage());
                $this->attachedFile->update(['status' => AttachedFileStatus::OCR_FAILED->value]);

                return;
            }
        } else {
            // 既に退避済みであれば、そのパスを使用
            $originalFilePath = Storage::disk('public')->path($this->attachedFile->original_file_path);
            $originalMimeType = $this->attachedFile->original_mime_type;
            // Log::info('Original file already exists at: ' . $this->attachedFile->original_file_path);
        }

        // Log::info('AttachedFile path before output path calculation: ' . $this->attachedFile->path);
        // Log::info('Dirname of attachedFile path: ' . dirname($this->attachedFile->path));

        // Determine the new path for the OCR\'d PDF within the storage system
        $outputFileName = pathinfo($this->attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($this->attachedFile->ledger_define_id, $outputFileName);

        // Log::info('Calculated outputStoragePath: ' . $outputStoragePath);

        // Log::info('AttachedFile path before Storage::path($outputStoragePath): ' . $this->attachedFile->path);
        // Log::info('outputStoragePath before Storage::path($outputStoragePath): ' . $outputStoragePath);

        // Get the physical path for the OCR\'d PDF output
        $outputPhysicalPath = Storage::disk('public')->path($outputStoragePath);

        // コンテナ内のパスに変換
        //        $containerOriginalFilePath = '/var/www/html/storage/app/public/' . str_replace('public/', '', $inputFilePathForOcr);
        //        $containerOutputFilePath = '/var/www/html/storage/app/public/' . str_replace('public/', '', $outputStoragePath);
        $containerOriginalFilePath = '/var/www/html/storage/app/public/'.str_replace(Storage::disk('public')->path(''), '', $originalFilePath);
        $containerOutputFilePath = '/var/www/html/storage/app/public/'.str_replace(Storage::disk('public')->path(''), '', $outputPhysicalPath);

        // 透過を持つ画像は ocrmypdf が拒否するため、事前に不透明化する（Issue #433）
        [$ocrInputPath, $flattenedTempPath] = $this->resolveOcrInputPath($containerOriginalFilePath, $originalMimeType);

        // ocrmypdf コマンドの構築
        $command = [
            'docker',
            'exec',
            config('ledgerleap.ocr.container'),
            '/app/.venv/bin/ocrmypdf',
            '-l',
            'jpn',
            '--image-dpi',
            '300',
            '--skip-text',
            $ocrInputPath,
            $containerOutputFilePath,
        ];

        try {
            // ★ Process ファサードを使ってコマンドを実行
            $result = Process::timeout(3600)->run($command);

            // ★ 失敗した場合に例外をスローさせる
            $result->throw();

            // 4. レコード情報の更新
            // --- 成功時の処理 ---
            $this->attachedFile->refresh();
            $updateData = [
                'path' => $outputStoragePath,
                'filename' => $outputFileName,
                'mime' => 'application/pdf',
                'optimized' => true,
                'size' => Storage::disk('public')->size($outputStoragePath),
            ];
            // Issue #349: ocr_processed_at は初回完了時刻のみを保持する（vlm_processed_at と同様の理由）
            if ($this->attachedFile->ocr_processed_at === null) {
                $updateData['ocr_processed_at'] = now();
            }
            if (! $this->attachedFile->processing_finalized_at) {
                $updateData['status'] = AttachedFileStatus::PENDING_INITIAL_PROCESSING->value;
            }
            $this->attachedFile->update($updateData);

            Log::info('[OCR] Processing successful', [
                'file_id' => $this->attachedFile->id,
                'output_file' => $outputFileName,
            ]);

            // ★ Phase2.6: OCR完了後、即座にベクトル化（Tikaより高品質で上書き）
            VectorizeAttachedFile::dispatch(
                $this->attachedFile->id,
                'ocr'
            );

            // 5. Tikaによる再処理
            ProcessAttachedFile::dispatch($this->attachedFile);
            Log::info('[OCR] Dispatched Tika re-processing for file: '.$this->attachedFile->id);
        } catch (ProcessFailedException $e) {
            // --- 失敗時の処理 ---
            Log::error('[OCR] Processing failed', [
                'file_id' => $this->attachedFile->id,
                'error' => $e->getMessage(),
                'output' => $e->result->output(),
                'errorOutput' => $e->result->errorOutput(),
            ]);

            // ★ Phase5: OCR失敗時のタイムスタンプを設定
            $this->attachedFile->refresh();

            // Issue #349: ocr_processed_at/ocr_failed_at がどちらも未設定＝初回結果の場合のみ記録する。
            // 重複実行側の遅延失敗が、既に成功記録済みの結果を OCR_FAILED で塗り替えるのを防ぐ。
            $isFirstOutcome = $this->attachedFile->ocr_processed_at === null
                && $this->attachedFile->ocr_failed_at === null;

            if ($isFirstOutcome) {
                $updateData = ['ocr_failed_at' => now()];
                if (! $this->attachedFile->processing_finalized_at) {
                    $updateData['status'] = AttachedFileStatus::OCR_FAILED->value;
                }
                $this->attachedFile->update($updateData);
            }

            // ★ Phase5: VLMフォールバック削除（並列処理なので不要）
            // OCR失敗はOCR失敗として記録し、最終化処理がVLM結果を選択する
        } finally {
            // 不透明化済みの一時ファイルを後始末する（Issue #433）
            $this->cleanUpFlattenedImage($flattenedTempPath);
        }
    }

    /**
     * OCR へ渡す入力パスを決める。
     *
     * 画像かつ透過を持つ場合は、コンテナ内 /tmp に不透明化した一時ファイルを作りそのパスを返す。
     * 透過がない場合と、不透明化に失敗した場合は元のパスをそのまま返す。
     * 失敗時に元へ落とすのは、この前処理が原因で従来成功していた OCR を止めないためである。
     *
     * @return array{0: string, 1: string|null} [OCR へ渡すパス, 後始末する一時ファイルのパス]
     */
    private function resolveOcrInputPath(string $containerOriginalFilePath, ?string $mimeType): array
    {
        if (! is_string($mimeType) || ! str_starts_with($mimeType, 'image/')) {
            return [$containerOriginalFilePath, null];
        }

        $tempPath = sprintf('/tmp/ocr-noalpha-%d-%s.png', $this->attachedFile->id, Str::random(8));

        try {
            $result = Process::timeout(120)->run([
                'docker',
                'exec',
                config('ledgerleap.ocr.container'),
                '/app/.venv/bin/python',
                '-c',
                self::FLATTEN_ALPHA_SCRIPT,
                $containerOriginalFilePath,
                $tempPath,
            ]);
        } catch (\Throwable $e) {
            // タイムアウト等でここが例外を投げると、handle() の try の外なので
            // status が OCR_PROCESSING のまま停止し、一時ファイルも残る。
            // 前処理は改善であって前提条件ではないため、元画像へ落として OCR を続ける。
            Log::warning('[OCR] Alpha flattening threw, falling back to the original image', [
                'file_id' => $this->attachedFile->id,
                'exception' => $e->getMessage(),
            ]);

            return [$containerOriginalFilePath, null];
        }

        if (! $result->successful()) {
            Log::warning('[OCR] Alpha flattening failed, falling back to the original image', [
                'file_id' => $this->attachedFile->id,
                'errorOutput' => $result->errorOutput(),
            ]);

            return [$containerOriginalFilePath, null];
        }

        if (trim($result->output()) !== 'FLATTENED') {
            return [$containerOriginalFilePath, null];
        }

        Log::info('[OCR] Removed alpha channel before OCR', [
            'file_id' => $this->attachedFile->id,
            'temp_path' => $tempPath,
        ]);

        return [$tempPath, $tempPath];
    }

    /**
     * 不透明化のために作った一時ファイルを削除する。
     */
    private function cleanUpFlattenedImage(?string $tempPath): void
    {
        if ($tempPath === null) {
            return;
        }

        try {
            Process::timeout(30)->run([
                'docker',
                'exec',
                config('ledgerleap.ocr.container'),
                'rm',
                '-f',
                $tempPath,
            ]);
        } catch (\Throwable $e) {
            // finally から呼ばれるため、ここで例外を投げると本来の例外を覆い隠す。
            // 一時ファイルは /tmp なのでコンテナ再起動で消える。記録だけ残す。
            Log::warning('[OCR] Failed to remove the flattened temp file', [
                'file_id' => $this->attachedFile->id,
                'temp_path' => $tempPath,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    // ★ Phase5: shouldProcessWithVlmメソッドは不要（並列処理で削除）
}
