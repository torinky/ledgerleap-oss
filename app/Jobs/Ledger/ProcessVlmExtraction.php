<?php

namespace App\Jobs\Ledger;

use App\Console\Commands\Ledger\FinalizeAttachedFileProcessing;
use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Embedding\VectorizeAttachedFile;
use App\Models\AttachedFile;
use App\Services\VlmClientService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * VLM（PaddleOCR-VL）による画像/PDFのテキスト抽出を実行するジョブ。
 *
 * ProcessAttachedFile から並列ディスパッチされる。
 * - Markdown 形式のテキストを抽出し、vlm_markdown に保存する
 * - フォールバックチェーンにより複数バックエンドを試行する
 * - 失敗時は vlm_failed_at を記録する
 * - processing_finalized_at 設定済みの場合は status を上書きしない
 * - 同一ファイルへの重複ディスパッチを防ぐため ShouldBeUnique を実装する（Issue #349）
 * - vlm_processed_at / vlm_failed_at は初回完了時刻のみを保持する（後勝ちにしない、Issue #349）
 *
 * @see ProcessAttachedFile
 * @see OcrAndOptimizeFile
 * @see FinalizeAttachedFileProcessing
 */
class ProcessVlmExtraction implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public AttachedFile $attachedFile;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * ユニークロックの保持時間（秒）。PDFのVLMタイムアウト（既定3600秒）より
     * 長く取り、キュー待ち～処理完了まで同一ファイルの重複ディスパッチを防ぐ。
     */
    public int $uniqueFor = 3900;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public $backoff = 0;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout;

    /**
     * Create a new job instance.
     */
    public function __construct(AttachedFile $attachedFile)
    {
        $this->attachedFile = $attachedFile;

        // Issue #350: 長時間実行ジョブ専用のキュー接続（retry_after=3900）。
        // 共有 redis 接続の retry_after=90 では、PDF処理（最大3600秒）の間に
        // Redis が同一ペイロードを再配信しうるため、専用接続にルーティングする。
        $this->onConnection('redis-long-running');

        $ext = strtolower(pathinfo($attachedFile->filename, PATHINFO_EXTENSION));
        $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'], true);

        $this->onQueue($isImage ? 'vlm-image' : 'vlm-pdf');
        $this->timeout = $isImage
            ? (int) config('vlm.job_timeout.image', 120)
            : (int) config('vlm.job_timeout.pdf', 3600);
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
    public function handle(VlmClientService $vlmClient): void
    {
        tenancy()->initialize($this->attachedFile->tenant_id);

        Log::info('[VLM] Starting extraction', [
            'file_id' => $this->attachedFile->id,
            'filename' => $this->attachedFile->filename,
            'model' => config('vlm.default_model'),
            'attempt' => $this->attempts(),
        ]);

        // ステータス更新（最終化済みの場合は上書きしない）
        $guardStatusUpdate = function () {
            $this->attachedFile->refresh();
            if ($this->attachedFile->processing_finalized_at) {
                Log::info('[VLM] File already finalized, skipping status update', [
                    'file_id' => $this->attachedFile->id,
                ]);

                return false;
            }

            return true;
        };

        if ($guardStatusUpdate()) {
            $this->attachedFile->update(['status' => AttachedFileStatus::VLM_PROCESSING]);
        }

        try {
            $startTime = microtime(true);

            // VLM APIコール（フォールバックチェーンにより複数バックエンドを試行）
            $vlmOutput = $vlmClient->extractWithFallback($this->attachedFile);

            $processingTimeMs = (int) ((microtime(true) - $startTime) * 1000);

            // バリデーション
            if (empty($vlmOutput['markdown'])) {
                throw new \RuntimeException('VLM returned empty markdown');
            }

            // 品質チェック（第1層）: 繰り返し出力の場合は MinerU にフォールバック
            $outputMarkdown = $vlmOutput['markdown'];
            $isRepetitive = $this->attachedFile->isVlmOutputRepetitive($outputMarkdown);
            if ($isRepetitive) {
                Log::info('[VLM] Output is repetitive, falling back to MinerU', [
                    'file_id' => $this->attachedFile->id,
                    'primary_model' => $vlmOutput['model'] ?? 'unknown',
                    'primary_len' => strlen($outputMarkdown),
                ]);

                try {
                    $fallbackOutput = $vlmClient->extractWithBackend($this->attachedFile, 'pdf_fallback');
                    $fallbackTimeMs = (int) ((microtime(true) - $startTime) * 1000);

                    if (! empty($fallbackOutput['markdown'])) {
                        $vlmOutput = $fallbackOutput;
                        $processingTimeMs = $fallbackTimeMs;

                        Log::info('[VLM] MinerU fallback succeeded', [
                            'file_id' => $this->attachedFile->id,
                            'fallback_model' => $fallbackOutput['model'] ?? 'mineru',
                            'fallback_len' => strlen($fallbackOutput['markdown']),
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::warning('[VLM] MinerU fallback failed, keeping primary output', [
                        'file_id' => $this->attachedFile->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // ★ Phase5: タイムスタンプ設定（成功時）
            // データベース保存
            $this->attachedFile->refresh();
            $updateData = [
                'vlm_markdown' => $vlmOutput['markdown'],
                'vlm_structured_data' => $vlmOutput['structured_data'] ?? null,
                'vlm_model' => $vlmOutput['model'] ?? config('vlm.default_model'),
                'vlm_confidence' => $vlmOutput['confidence'] ?? null,
                'vlm_processing_time_ms' => $processingTimeMs,
                // ★ Phase5: ステータスは最終化処理で設定されるため、ここでは更新しない
            ];

            // Issue #349: vlm_processed_at は初回完了時刻のみを保持する（後勝ちにしない）。
            // 二重ディスパッチされたVLMジョブが後から完了しても、既に processing_finalized_at
            // が設定済みのタイムラインを vlm_processed_at の巻き戻しで壊さないようにするため。
            // なお成功パスは vlm_failed_at の有無を見ない: 過去に失敗記録があっても、
            // 今回の成功はより良い情報なので常に記録してよい（失敗パス側は逆に
            // vlm_processed_at/vlm_failed_at 両方を見て「成功済みを失敗で塗り替えない」）。
            if ($this->attachedFile->vlm_processed_at === null) {
                $updateData['vlm_processed_at'] = now();
            } else {
                Log::info('[VLM] vlm_processed_at already recorded, keeping original timestamp (likely duplicate dispatch)', [
                    'file_id' => $this->attachedFile->id,
                    'original_vlm_processed_at' => $this->attachedFile->vlm_processed_at,
                ]);
            }

            // 画像保存
            if (! empty($vlmOutput['images'])) {
                $this->saveVlmImages($vlmOutput['images']);
            }

            $this->attachedFile->update($updateData);

            Log::info('[VLM] Extraction successful', [
                'file_id' => $this->attachedFile->id,
                'processing_time_ms' => $processingTimeMs,
                'confidence' => $vlmOutput['confidence'] ?? null,
                'markdown_length' => strlen($vlmOutput['markdown']),
            ]);

            // ★ Phase2.6: VLM完了後、即座にベクトル化（最高品質で上書き）
            VectorizeAttachedFile::dispatch(
                $this->attachedFile->id,
                'vlm'
            );

            // 品質チェック（第2層）: 信頼度不明の結果をMinerUと突合する（Issue #435）。
            // プライマリ結果を保存したあとに別ジョブへ出すことで、突合の失敗や
            // タイムアウトが抽出結果を壊さないようにする（§2.8）。
            if ($this->shouldVerifyConsensus($vlmOutput, $isRepetitive)) {
                VerifyVlmConsensus::dispatch($this->attachedFile);
            }
        } catch (\Exception $e) {
            Log::error('[VLM] Extraction failed', [
                'file_id' => $this->attachedFile->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'attempt' => $this->attempts(),
            ]);

            // ★ Phase5: 最終試行失敗時に失敗タイムスタンプを設定（最終化済みの場合はステータス上書きしない）
            if ($this->attempts() >= $this->tries) {
                $this->attachedFile->refresh();

                // Issue #349: vlm_processed_at/vlm_failed_at がどちらも未設定＝このファイルにとって
                // 初めての結果である場合のみ記録する。二重ディスパッチされた側の遅延失敗は、
                // 既に成功記録済みの結果を VLM_FAILED で塗り替えてしまうため書き込まない。
                $isFirstOutcome = $this->attachedFile->vlm_processed_at === null
                    && $this->attachedFile->vlm_failed_at === null;

                if ($isFirstOutcome) {
                    $updateData = ['vlm_failed_at' => now()];
                    if (! $this->attachedFile->processing_finalized_at) {
                        $updateData['status'] = AttachedFileStatus::VLM_FAILED;
                    }
                    $this->attachedFile->update($updateData);
                } else {
                    Log::info('[VLM] Failure ignored: outcome already recorded for this file (likely duplicate dispatch)', [
                        'file_id' => $this->attachedFile->id,
                    ]);
                }
            }

            throw $e; // failed() へ委譲
        }
    }

    /**
     * Handle a job failure.
     */
    private function saveVlmImages(array $images): void
    {
        $hashedBasename = $this->attachedFile->hashedbasename;
        $tenantId = $this->attachedFile->tenant_id;

        foreach ($images as $img) {
            $name = basename((string) ($img['name'] ?? ''));
            $data = $img['data'] ?? null;
            if (! $name || ! $data) {
                continue;
            }
            if (! AttachedFilePathHelper::isValidVlmImageName($name)) {
                Log::warning('[VLM] Invalid image name, skip', ['name' => $name]);

                continue;
            }
            $path = AttachedFilePathHelper::getVlmImageStoragePath($hashedBasename, $name, $tenantId);
            if ($path === '') {
                Log::warning('[VLM] Tenant ID not resolved, skip image save', ['name' => $name]);

                continue;
            }
            $disk = Storage::disk('local');
            $dir = dirname($path);
            if (! $disk->exists($dir)) {
                $disk->makeDirectory($dir);
            }
            $decoded = base64_decode($data, true);
            if ($decoded === false) {
                continue;
            }
            $disk->put($path, $decoded);
        }
    }

    /**
     * MinerUとの突合ジョブを出すべきかを判定する（Issue #435、§2.9）。
     *
     * @param  array<string, mixed>  $vlmOutput
     */
    private function shouldVerifyConsensus(array $vlmOutput, bool $isRepetitive): bool
    {
        if (! (bool) config('vlm.quality.consensus_check_enabled', false)) {
            return false;
        }

        // 繰り返し検知で既にMinerU出力へ差し替わっている場合、MinerU同士の比較になるので出さない
        if ($isRepetitive) {
            return false;
        }

        if (($vlmOutput['confidence'] ?? null) !== null) {
            return false;
        }

        // 画像参照のみ（本文が実質空）の出力は正規化後に空文字列になり、
        // ngramAgreement() が常に0.0を返して誤警告になるため対象外にする。
        if (! $this->attachedFile->hasMeaningfulVlmMarkdown()) {
            return false;
        }

        $minChars = (int) config('vlm.quality.consensus_min_chars', 20);

        return mb_strlen((string) $vlmOutput['markdown']) >= $minChars;
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('[VLM] Job failed permanently', [
            'file_id' => $this->attachedFile->id,
            'error' => $exception->getMessage(),
        ]);

        if ($this->attachedFile) {
            $this->attachedFile->refresh();

            // Issue #349: catch ブロックと同じ「初回結果のみ記録する」ルール
            $isFirstOutcome = $this->attachedFile->vlm_processed_at === null
                && $this->attachedFile->vlm_failed_at === null;

            if ($isFirstOutcome) {
                $updateData = ['vlm_failed_at' => now()];
                if (! $this->attachedFile->processing_finalized_at) {
                    $updateData['status'] = AttachedFileStatus::VLM_FAILED;
                }
                $this->attachedFile->update($updateData);
            }
        }
    }
}
