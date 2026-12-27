<?php

namespace Tests\Unit\Jobs\Embedding;

use App\Enums\AttachedFileStatus;
use App\Jobs\Embedding\VectorizeAttachedFile;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\Ledger;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VectorizeAttachedFileTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Bus::fake();
    }

    private function makeFile(array $attributes = []): AttachedFile
    {
        $ledger = Ledger::factory()->create();

        return AttachedFile::factory()->create(array_merge([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'status' => AttachedFileStatus::PARALLEL_PROCESSING,
            'processing_finalized_at' => null,
            'finalized_source' => null,
        ], $attributes));
    }

    #[Test]
    public function it_upgrades_from_tika_to_ocr()
    {
        // Arrange
        $file = $this->makeFile([
            'tika_processed_at' => now(),
            'ocr_processed_at' => now(),
        ]);

        // Act
        $job = new VectorizeAttachedFile($file->id, 'ocr');
        $job->handle();

        // Assert - 索引は更新されるが最終化列は書かない（Issue #433）
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        $this->assertNull($file->finalized_source);
        $this->assertEquals(AttachedFileStatus::PARALLEL_PROCESSING, $file->status);
        Bus::assertDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_upgrades_from_ocr_to_vlm()
    {
        // Arrange
        $file = $this->makeFile([
            'ocr_processed_at' => now(),
            'vlm_processed_at' => now(),
            'vlm_markdown' => "# 見出し\n\n本文です",
        ]);

        // Act
        $job = new VectorizeAttachedFile($file->id, 'vlm');
        $job->handle();

        // Assert
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        $this->assertNull($file->finalized_source);
        Bus::assertDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_skips_vlm_upgrade_when_markdown_is_image_reference_only()
    {
        // Arrange - VLM の本文が画像参照のみの場合は意味のあるテキストではない
        $file = $this->makeFile([
            'ocr_processed_at' => now(),
            'vlm_processed_at' => now(),
            'vlm_markdown' => '![](images/abc.jpg)',
        ]);

        // Act
        $job = new VectorizeAttachedFile($file->id, 'vlm');
        $job->handle();

        // Assert - 索引を上書きしない
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        Bus::assertNotDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_skips_downgrade_from_vlm_to_ocr()
    {
        // Arrange - VLM が既に意味のある本文を出している
        $file = $this->makeFile([
            'vlm_processed_at' => now(),
            'vlm_markdown' => '# vlm-text',
        ]);

        // Act
        $job = new VectorizeAttachedFile($file->id, 'ocr');
        $job->handle();

        // Assert - より良いソース(VLM)が既にあるため索引を上書きしない
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        Bus::assertNotDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_upgrades_image_files_progressively()
    {
        // Arrange - 画像ファイル
        $file = $this->makeFile([
            'mime' => 'image/jpeg',
            'tika_processed_at' => now(),
        ]);

        // Act & Assert - Tika → OCR → VLM の段階的に索引を更新（status は書かない）
        //
        // 各段で assertDispatched を使うと、段階1で 1 回積まれた時点で以降の段が
        // 何もディスパッチしなくても通ってしまう。累積回数で段ごとの前進を検証する。
        // Issue #433。

        // Step 1: Tika
        $job1 = new VectorizeAttachedFile($file->id, 'tika');
        $job1->handle();
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        Bus::assertDispatchedTimes(ProcessLedgerForRagJob::class, 1);

        // Step 2: OCR (アップグレード)
        $file->update(['ocr_processed_at' => now()]);
        $job2 = new VectorizeAttachedFile($file->id, 'ocr');
        $job2->handle();
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        Bus::assertDispatchedTimes(ProcessLedgerForRagJob::class, 2);

        // Step 3: VLM (最終アップグレード)
        $file->update(['vlm_processed_at' => now(), 'vlm_markdown' => '# VLM extracted text']);
        $job3 = new VectorizeAttachedFile($file->id, 'vlm');
        $job3->handle();
        $file->refresh();
        $this->assertNull($file->processing_finalized_at);
        Bus::assertDispatchedTimes(ProcessLedgerForRagJob::class, 3);
    }

    #[Test]
    public function it_handles_missing_file_gracefully()
    {
        // Arrange
        $nonExistentId = 99999;

        // Act
        $job = new VectorizeAttachedFile($nonExistentId, 'tika');
        $job->handle();

        // Assert - エラーにならず、何もディスパッチされない
        Bus::assertNotDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_does_not_write_the_finalization_columns(): void
    {
        // Arrange
        $file = $this->makeFile(['tika_processed_at' => now()]);

        // Act
        (new VectorizeAttachedFile($file->id, 'tika'))->handle();

        // Assert - 最終化は FinalizeAttachedFileProcessing だけの責務（Issue #433）
        $fresh = $file->fresh();
        $this->assertNull($fresh->processing_finalized_at);
        $this->assertNull($fresh->finalized_source);
        $this->assertSame(AttachedFileStatus::PARALLEL_PROCESSING, $fresh->status);
    }

    #[Test]
    public function it_still_dispatches_rag_indexing(): void
    {
        // Arrange
        $file = $this->makeFile(['tika_processed_at' => now()]);

        // Act
        (new VectorizeAttachedFile($file->id, 'tika'))->handle();

        // Assert
        Bus::assertDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_skips_when_a_better_source_already_completed(): void
    {
        // Arrange - VLM が既に本文を出した後に、遅れて Tika のベクトル化が走る
        $file = $this->makeFile([
            'tika_processed_at' => now(),
            'vlm_markdown' => '# vlm-text',
        ]);

        // Act
        (new VectorizeAttachedFile($file->id, 'tika'))->handle();

        // Assert
        Bus::assertNotDispatched(ProcessLedgerForRagJob::class);
    }

    #[Test]
    public function it_proceeds_when_it_is_the_best_source_so_far(): void
    {
        // Arrange
        $file = $this->makeFile([
            'tika_processed_at' => now(),
            'ocr_processed_at' => now(),
        ]);

        // Act
        (new VectorizeAttachedFile($file->id, 'ocr'))->handle();

        // Assert
        Bus::assertDispatched(ProcessLedgerForRagJob::class);
    }
}
