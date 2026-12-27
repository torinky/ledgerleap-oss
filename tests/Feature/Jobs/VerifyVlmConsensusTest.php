<?php

namespace Tests\Feature\Jobs;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\VerifyVlmConsensus;
use App\Models\AttachedFile;
use App\Services\Vlm\OutputConsensusChecker;
use App\Services\VlmClientService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VerifyVlmConsensusTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        Bus::fake();
        Config::set('rag.enabled', false);
        Config::set('rag.auto_update_chunks', false);
        Config::set('vlm.quality.consensus_check_enabled', true);
        Config::set('vlm.quality.consensus_agreement_threshold', 0.6);
        Config::set('vlm.quality.consensus_min_chars', 5);
    }

    private function runJob(AttachedFile $file): void
    {
        (new VerifyVlmConsensus($file))->handle(
            $this->app->make(VlmClientService::class),
            $this->app->make(OutputConsensusChecker::class)
        );
    }

    #[Test]
    public function high_agreement_is_recorded_without_touching_markdown(): void
    {
        $file = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::FINALIZED_BY_VLM,
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_model' => 'paddleocr-vl-mlx',
            'vlm_confidence' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithBackend')->once()
                ->with(\Mockery::any(), 'pdf_fallback')
                ->andReturn([
                    'success' => true,
                    'markdown' => "# 請求書\n\n| 件名 | システム開発費用 |\n|---|---|\n\n合計金額1234500円",
                    'model' => 'mineru',
                    'confidence' => null,
                ]);
        });

        $this->runJob($file);

        $file->refresh();
        $this->assertSame('請求書 件名システム開発費用 合計金額1234500円', $file->vlm_markdown);
        $this->assertSame('paddleocr-vl-mlx', $file->vlm_model);
        $this->assertGreaterThan(0.6, (float) $file->vlm_consensus_score);
    }

    #[Test]
    public function low_agreement_is_recorded_and_primary_output_is_kept(): void
    {
        $file = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::FINALIZED_BY_VLM,
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_model' => 'paddleocr-vl-mlx',
            'vlm_confidence' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithBackend')->once()->andReturn([
                'success' => true,
                'markdown' => '今日は良い天気ですね散歩に行きましょう公園まで三十分かかります',
                'model' => 'mineru',
                'confidence' => null,
            ]);
        });

        $this->runJob($file);

        $file->refresh();
        // 不一致でも差し替えない（§2.10）
        $this->assertSame('請求書 件名システム開発費用 合計金額1234500円', $file->vlm_markdown);
        $this->assertSame('paddleocr-vl-mlx', $file->vlm_model);
        $this->assertLessThan(0.6, (float) $file->vlm_consensus_score);
    }

    #[Test]
    public function job_does_nothing_when_disabled(): void
    {
        Config::set('vlm.quality.consensus_check_enabled', false);

        $file = AttachedFile::factory()->create([
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_confidence' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldNotReceive('extractWithBackend');
        });

        $this->runJob($file);

        $this->assertNull($file->fresh()->vlm_consensus_score);
    }

    #[Test]
    public function job_skips_when_confidence_is_already_known(): void
    {
        $file = AttachedFile::factory()->create([
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_confidence' => 0.85,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldNotReceive('extractWithBackend');
        });

        $this->runJob($file);

        $this->assertNull($file->fresh()->vlm_consensus_score);
    }

    #[Test]
    public function job_is_idempotent_when_score_already_recorded(): void
    {
        $file = AttachedFile::factory()->create([
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_confidence' => null,
            'vlm_consensus_score' => 0.9,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldNotReceive('extractWithBackend');
        });

        $this->runJob($file);

        $this->assertSame(0.9, (float) $file->fresh()->vlm_consensus_score);
    }

    #[Test]
    public function job_skips_for_image_reference_only_markdown(): void
    {
        $file = AttachedFile::factory()->create([
            // 文字数はconsensus_min_charsを超えるが、実体は画像参照のみで本文が空
            'vlm_markdown' => '![](images/abcdef0123456789abcdef0123456789.jpg)',
            'vlm_confidence' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldNotReceive('extractWithBackend');
        });

        $this->runJob($file);

        $this->assertNull($file->fresh()->vlm_consensus_score);
    }

    #[Test]
    public function mineru_failure_leaves_score_unset_and_does_not_throw(): void
    {
        $file = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::FINALIZED_BY_VLM,
            'vlm_markdown' => '請求書 件名システム開発費用 合計金額1234500円',
            'vlm_model' => 'paddleocr-vl-mlx',
            'vlm_confidence' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithBackend')->once()
                ->andThrow(new \RuntimeException('backend down'));
        });

        $this->runJob($file);

        $file->refresh();
        $this->assertNull($file->vlm_consensus_score);
        $this->assertSame('paddleocr-vl-mlx', $file->vlm_model);
        $this->assertSame(AttachedFileStatus::FINALIZED_BY_VLM, $file->status);
    }
}
