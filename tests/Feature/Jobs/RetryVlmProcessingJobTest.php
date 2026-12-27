<?php

namespace Tests\Feature\Jobs;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\ProcessVlmExtraction;
use App\Jobs\Ledger\RetryVlmProcessingJob;
use App\Models\AttachedFile;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class RetryVlmProcessingJobTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        Bus::fake();
    }

    #[Test]
    public function it_resets_vlm_fields_and_finalization_state(): void
    {
        // Issue #349: AttachedFile::retryProcessing()（全処理再実行）は Issue #119 で
        // processing_finalized_at/finalized_source をリセットするよう修正済みだったが、
        // VLM単体再処理はリセット漏れがあり、最終化済みのファイルを再処理すると
        // 古い processing_finalized_at が残ったままタイムライン不整合が再発していた。
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_processed_at' => now()->subHour(),
            'vlm_failed_at' => null,
            'vlm_confidence' => 0.9,
            'vlm_markdown' => '# Old result',
            'vlm_structured_data' => ['total' => 100],
            'processing_finalized_at' => now()->subHour(),
            'finalized_source' => 'vlm',
        ]);

        $job = new RetryVlmProcessingJob($attachedFile);
        $job->handle();

        $attachedFile->refresh();

        $this->assertNull($attachedFile->vlm_processed_at);
        $this->assertNull($attachedFile->vlm_failed_at);
        $this->assertNull($attachedFile->vlm_confidence);
        $this->assertNull($attachedFile->vlm_markdown);
        $this->assertNull($attachedFile->vlm_structured_data);
        $this->assertNull($attachedFile->processing_finalized_at);
        $this->assertNull($attachedFile->finalized_source);
        $this->assertEquals(AttachedFileStatus::VLM_PROCESSING, $attachedFile->status);

        Bus::assertDispatched(ProcessVlmExtraction::class, function ($job) use ($attachedFile) {
            return $job->attachedFile->id === $attachedFile->id;
        });
    }
}
