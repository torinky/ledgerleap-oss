<?php

namespace Tests\Feature\Jobs;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\ProcessVlmExtraction;
use App\Jobs\Ledger\VerifyVlmConsensus;
use App\Models\AttachedFile;
use App\Services\VlmClientService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ProcessVlmExtractionConsensusDispatchTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        Bus::fake();
        Config::set('rag.auto_update_chunks', false);
    }

    #[Test]
    public function consensus_job_is_dispatched_when_confidence_is_null(): void
    {
        Config::set('vlm.quality.consensus_check_enabled', true);
        Config::set('vlm.quality.consensus_min_chars', 5);

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithFallback')->once()->andReturn([
                'success' => true,
                'markdown' => '請求書 件名システム開発費用 合計金額1234500円',
                'structured_data' => null,
                'model' => 'paddleocr-vl-mlx',
                'confidence' => null,
            ]);
        });

        (new ProcessVlmExtraction($attachedFile))->handle($this->app->make(VlmClientService::class));

        Bus::assertDispatched(VerifyVlmConsensus::class);
    }

    #[Test]
    public function consensus_job_is_not_dispatched_when_confidence_is_present(): void
    {
        Config::set('vlm.quality.consensus_check_enabled', true);

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithFallback')->once()->andReturn([
                'success' => true,
                'markdown' => '請求書 件名システム開発費用 合計金額1234500円',
                'structured_data' => null,
                'model' => 'paddleocr',
                'confidence' => 0.91,
            ]);
        });

        (new ProcessVlmExtraction($attachedFile))->handle($this->app->make(VlmClientService::class));

        Bus::assertNotDispatched(VerifyVlmConsensus::class);
    }

    #[Test]
    public function consensus_job_is_not_dispatched_when_first_layer_repetition_fallback_already_ran(): void
    {
        Config::set('vlm.quality.consensus_check_enabled', true);
        Config::set('vlm.quality.consensus_min_chars', 5);

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        // 第1層（繰り返し検知）が真になる出力
        $lines = array_fill(0, 100, '検討書 | 償収書');
        $lines[] = '項目 | 値';
        $repetitiveMarkdown = implode("\n", $lines);

        $this->mock(VlmClientService::class, function ($mock) use ($repetitiveMarkdown) {
            $mock->shouldReceive('extractWithFallback')->once()->andReturn([
                'success' => true,
                'markdown' => $repetitiveMarkdown,
                'structured_data' => null,
                'model' => 'paddleocr-vl-mlx',
                'confidence' => null,
            ]);
            // 第1層が既にMinerUへフォールバック済み。confidenceはnullのままなので、
            // 第2層（突合）の条件だけを見ると発火しうるが、isRepetitiveガードで止まるべき。
            $mock->shouldReceive('extractWithBackend')->once()->with(\Mockery::any(), 'pdf_fallback')->andReturn([
                'success' => true,
                'markdown' => '請求書 件名システム開発費用 合計金額1234500円',
                'structured_data' => null,
                'model' => 'mineru',
                'confidence' => null,
            ]);
        });

        (new ProcessVlmExtraction($attachedFile))->handle($this->app->make(VlmClientService::class));

        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'vlm_model' => 'mineru',
        ]);
        Bus::assertNotDispatched(VerifyVlmConsensus::class);
    }

    #[Test]
    public function consensus_job_is_not_dispatched_for_image_reference_only_markdown(): void
    {
        Config::set('vlm.quality.consensus_check_enabled', true);
        Config::set('vlm.quality.consensus_min_chars', 5);

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithFallback')->once()->andReturn([
                'success' => true,
                // 文字数はconsensus_min_charsを超えるが、実体は画像参照のみで本文が空
                'markdown' => '![](images/abcdef0123456789abcdef0123456789.jpg)',
                'structured_data' => null,
                'model' => 'paddleocr-vl-mlx',
                'confidence' => null,
            ]);
        });

        (new ProcessVlmExtraction($attachedFile))->handle($this->app->make(VlmClientService::class));

        Bus::assertNotDispatched(VerifyVlmConsensus::class);
    }
}
