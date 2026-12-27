<?php

namespace Tests\Feature\Jobs;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\ProcessVlmExtraction;
use App\Models\AttachedFile;
use App\Services\VlmClientService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ProcessVlmExtractionFallbackTest extends TestCase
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
    public function job_uses_fallback_and_succeeds(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        $this->mock(VlmClientService::class, function ($mock) use ($attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andReturn([
                    'success' => true,
                    'markdown' => '# Fallback Content',
                    'structured_data' => ['total' => 100],
                    'model' => 'mineru',
                    'confidence' => 0.85,
                ]);
        });

        $job = new ProcessVlmExtraction($attachedFile);
        $job->handle($this->app->make(VlmClientService::class));

        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'vlm_markdown' => '# Fallback Content',
            'vlm_model' => 'mineru',
        ]);

        $attachedFile->refresh();
        $this->assertEquals(['total' => 100], $attachedFile->vlm_structured_data);
        $this->assertEquals(0.85, $attachedFile->vlm_confidence);
        $this->assertNotNull($attachedFile->vlm_processed_at);
    }

    #[Test]
    public function job_marks_failed_when_all_backends_exhausted(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
        ]);

        $this->mock(VlmClientService::class, function ($mock) use ($attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andThrow(new RuntimeException('All VLM backends exhausted'));
        });

        $job = new ProcessVlmExtraction($attachedFile);

        try {
            $job->handle($this->app->make(VlmClientService::class));
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('All VLM backends exhausted', $e->getMessage());

            $job->failed($e);

            $this->assertDatabaseHas('attached_files', [
                'id' => $attachedFile->id,
                'status' => AttachedFileStatus::VLM_FAILED->value,
            ]);

            $attachedFile->refresh();
            $this->assertNotNull($attachedFile->vlm_failed_at);
        }
    }

    #[Test]
    public function job_marks_failed_when_fallback_returns_empty_markdown(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
        ]);

        $this->mock(VlmClientService::class, function ($mock) use ($attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andReturn([
                    'success' => true,
                    'markdown' => '',
                    'structured_data' => [],
                    'model' => 'mineru',
                ]);
        });

        $job = new ProcessVlmExtraction($attachedFile);

        try {
            $job->handle($this->app->make(VlmClientService::class));
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('empty markdown', $e->getMessage());

            $job->failed($e);

            $this->assertDatabaseHas('attached_files', [
                'id' => $attachedFile->id,
                'status' => AttachedFileStatus::VLM_FAILED->value,
            ]);

            $attachedFile->refresh();
            $this->assertNotNull($attachedFile->vlm_failed_at);
        }
    }

    #[Test]
    public function job_assigns_correct_queue_for_pdf(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'filename' => 'invoice.pdf',
        ]);

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertEquals('vlm-pdf', $job->queue);
    }

    #[Test]
    public function job_assigns_correct_queue_for_image(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'filename' => 'receipt.jpg',
        ]);

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertEquals('vlm-image', $job->queue);
    }

    #[Test]
    public function job_has_correct_timeout_for_image(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'filename' => 'photo.png',
        ]);

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertSame(120, $job->timeout);
    }

    #[Test]
    public function job_has_correct_timeout_for_pdf(): void
    {
        $attachedFile = AttachedFile::factory()->create([
            'filename' => 'document.pdf',
        ]);

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertSame(3600, $job->timeout);
    }

    #[Test]
    public function job_tries_is_one(): void
    {
        $attachedFile = AttachedFile::factory()->create();

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertSame(1, $job->tries);
    }
}
