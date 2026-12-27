<?php

namespace App\Jobs\Ledger;

use App\Models\AttachedFile;
use App\Services\Vlm\OutputConsensusChecker;
use App\Services\VlmClientService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * 保存済みのVLM出力をMinerUと突き合わせ、一致度を vlm_consensus_score に記録する（Issue #435）。
 *
 * ProcessVlmExtraction がプライマリ結果を保存したあとにディスパッチされる。
 * このジョブは vlm_consensus_score 以外の列を書き換えない。
 * 失敗しても抽出結果は既に保存済みであり、Issue #349 の failed() ガードにより
 * VLM_FAILED へ塗り替えられることもない（§2.8）。
 *
 * @see ProcessVlmExtraction
 * @see OutputConsensusChecker
 */
class VerifyVlmConsensus implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * 突合は品質メタデータの記録であり、失敗しても抽出結果に影響しないため再試行しない。
     *
     * @var int
     */
    public $tries = 1;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout;

    public int $uniqueFor = 3900;

    public function __construct(public AttachedFile $attachedFile)
    {
        // ProcessVlmExtraction と同じ長時間実行用の接続に載せる（Issue #350）。
        $this->onConnection('redis-long-running');
        $this->onQueue('vlm-pdf');
        $this->timeout = (int) config('vlm.quality.consensus_job_timeout', 900);
    }

    public function uniqueId(): string
    {
        return (string) $this->attachedFile->id;
    }

    public function handle(VlmClientService $vlmClient, OutputConsensusChecker $consensusChecker): void
    {
        tenancy()->initialize($this->attachedFile->tenant_id);

        $this->attachedFile->refresh();

        if (! $this->shouldRun()) {
            return;
        }

        $primary = (string) $this->attachedFile->vlm_markdown;

        try {
            $fallbackOutput = $vlmClient->extractWithBackend($this->attachedFile, 'pdf_fallback');
        } catch (\Throwable $e) {
            Log::warning('[VLM] Consensus cross-check failed, leaving score unset', [
                'file_id' => $this->attachedFile->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if (empty($fallbackOutput['markdown'])) {
            Log::info('[VLM] Consensus cross-check returned empty markdown, leaving score unset', [
                'file_id' => $this->attachedFile->id,
            ]);

            return;
        }

        $result = $consensusChecker->compare($primary, $fallbackOutput['markdown']);

        Log::info('[VLM] Consensus check completed', [
            'file_id' => $this->attachedFile->id,
            'primary_model' => $this->attachedFile->vlm_model,
            'agreement' => $result['agreement'],
            'char_agreement' => $result['char_agreement'],
            'semantic_agreement' => $result['semantic_agreement'],
            'low_quality' => $result['low_quality'],
        ]);

        // 記録するのは一致度のみ。出力の差し替えはしない（§2.10）。
        $this->attachedFile->update(['vlm_consensus_score' => $result['agreement']]);
    }

    /**
     * MinerU呼び出し自体の失敗は handle() 内でfail-openに処理する。
     * ここに来るのは想定外の例外（DB更新失敗等）のみで、抽出結果には影響しない。
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('[VLM] Consensus verification job failed permanently', [
            'file_id' => $this->attachedFile->id,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * ディスパッチからの時間差で状態が変わっている可能性があるため、実行時に条件を再確認する。
     */
    private function shouldRun(): bool
    {
        if (! (bool) config('vlm.quality.consensus_check_enabled', false)) {
            return false;
        }

        // 既に突合済みなら何もしない（冪等）
        if ($this->attachedFile->vlm_consensus_score !== null) {
            return false;
        }

        // 実信頼度を返すバックエンドの結果には突合しない
        if ($this->attachedFile->vlm_confidence !== null) {
            return false;
        }

        // 画像参照のみ（本文が実質空）の出力は正規化後に空文字列になり、
        // ngramAgreement() が常に0.0を返して誤警告になるため対象外にする。
        if (! $this->attachedFile->hasMeaningfulVlmMarkdown()) {
            return false;
        }

        $markdown = (string) $this->attachedFile->vlm_markdown;
        $minChars = (int) config('vlm.quality.consensus_min_chars', 20);

        return mb_strlen($markdown) >= $minChars;
    }
}
