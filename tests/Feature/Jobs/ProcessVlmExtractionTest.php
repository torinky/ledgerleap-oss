<?php

namespace Tests\Feature\Jobs;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\ProcessVlmExtraction;
use App\Models\AttachedFile;
use App\Services\VlmClientService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ProcessVlmExtractionTest extends TestCase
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
    public function job_updates_database_on_successful_extraction(): void
    {
        // Arrange
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
            'vlm_markdown' => null,
        ]);

        $mockVlmData = [
            'success' => true,
            'markdown' => '# Invoice\n\nTotal: $500',
            'structured_data' => ['total' => 500],
            'model' => 'test-model-v1',
            'processing_time_s' => 2.5,
            'confidence' => 0.95,
        ];

        $this->mock(VlmClientService::class, function ($mock) use ($mockVlmData, $attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andReturn($mockVlmData);
        });

        $job = new ProcessVlmExtraction($attachedFile);

        // Act
        $job->handle($this->app->make(VlmClientService::class));

        // Assert
        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            // ★ Phase5: VLM成功時はステータスを更新しない（最終化処理で設定される）
            // 'status' => AttachedFileStatus::COMPLETED->value,
            'vlm_markdown' => '# Invoice\n\nTotal: $500',
            'vlm_model' => 'test-model-v1',
        ]);

        $attachedFile->refresh();
        $this->assertNotNull($attachedFile->vlm_structured_data);
        $this->assertEquals(['total' => 500], $attachedFile->vlm_structured_data);
        $this->assertEquals(0.95, $attachedFile->vlm_confidence);
        $this->assertNotNull($attachedFile->vlm_processed_at);
        // ★ Phase5: VLM成功後はVLM_PROCESSINGのまま（最終化処理でCOMPLETEDになる）
        $this->assertEquals(AttachedFileStatus::VLM_PROCESSING, $attachedFile->status);
    }

    #[Test]
    public function job_marks_as_failed_when_vlm_returns_empty_markdown(): void
    {
        // Arrange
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
                    'model' => 'test-model',
                ]);
        });

        $job = new ProcessVlmExtraction($attachedFile);

        // Act & Assert
        try {
            $job->handle($this->app->make(VlmClientService::class));
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('empty markdown', $e->getMessage());

            $job->failed($e);

            // Phase5: Check vlm_failed_at is set
            $this->assertDatabaseHas('attached_files', [
                'id' => $attachedFile->id,
                'status' => AttachedFileStatus::VLM_FAILED->value,
            ]);

            $attachedFile->refresh();
            $this->assertNotNull($attachedFile->vlm_failed_at);
        }
    }

    #[Test]
    public function job_handles_vlm_service_exception(): void
    {
        // Arrange
        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
        ]);

        $this->mock(VlmClientService::class, function ($mock) use ($attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andThrow(new RuntimeException('VLM service returned status 500'));
        });

        $job = new ProcessVlmExtraction($attachedFile);

        // Act & Assert
        try {
            $job->handle($this->app->make(VlmClientService::class));
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('500', $e->getMessage());

            $job->failed($e);

            // Phase5: Check vlm_failed_at is set
            $this->assertDatabaseHas('attached_files', [
                'id' => $attachedFile->id,
                'status' => AttachedFileStatus::VLM_FAILED->value,
            ]);

            $attachedFile->refresh();
            $this->assertNotNull($attachedFile->vlm_failed_at);
        }
    }

    #[Test]
    public function job_implements_should_be_unique_keyed_by_attached_file_id(): void
    {
        // Issue #349: OcrAndOptimizeFile がトリガーする再ディスパッチと、VLM直列キューの
        // 処理待ちが競合すると同一ファイルにVLMジョブが二重発行される。ShouldBeUnique で防止する。
        $attachedFile = AttachedFile::factory()->create();

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame((string) $attachedFile->id, $job->uniqueId());
        $this->assertGreaterThan(
            (int) config('vlm.job_timeout.pdf', 3600),
            $job->uniqueFor,
            'uniqueFor must outlast the longest VLM job timeout so the lock cannot expire mid-processing.'
        );
    }

    #[Test]
    public function job_routes_to_the_long_running_redis_connection(): void
    {
        // Issue #350: 共有 redis 接続の retry_after=90 では PDF 処理（最大3600秒）の実行中に
        // Redis が同一ペイロードを再配信しうるため、専用接続（retry_after=3900）にルーティングする。
        $attachedFile = AttachedFile::factory()->create();

        $job = new ProcessVlmExtraction($attachedFile);

        $this->assertSame('redis-long-running', $job->connection);
        $this->assertGreaterThan(
            config('queue.connections.redis.retry_after'),
            config('queue.connections.redis-long-running.retry_after'),
            'redis-long-running retry_after must exceed the shared redis connection.'
        );
        $this->assertGreaterThan(
            (int) config('vlm.job_timeout.pdf', 3600),
            config('queue.connections.redis-long-running.retry_after'),
            'redis-long-running retry_after must outlast the longest VLM job timeout.'
        );
    }

    #[Test]
    public function job_does_not_move_vlm_processed_at_forward_when_already_recorded(): void
    {
        // Issue #349: 二重発行された2件目のVLMジョブが遅れて完了した場合の再現。
        // 1件目は既に完了・最終化済み（processing_finalized_at 設定済み）とする。
        // datetime カラムは秒精度のため、比較用タイムスタンプも秒精度に丸める
        $originalVlmProcessedAt = now()->subMinutes(10)->startOfSecond();
        $finalizedAt = now()->subMinutes(9)->startOfSecond();

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => '# First run',
            'vlm_processed_at' => $originalVlmProcessedAt,
            'processing_finalized_at' => $finalizedAt,
            'finalized_source' => 'vlm',
        ]);

        $mockVlmData = [
            'success' => true,
            'markdown' => '# Duplicate run (should not move the timestamp)',
            'structured_data' => ['total' => 999],
            'model' => 'test-model-v1',
            'confidence' => 0.5,
        ];

        $this->mock(VlmClientService::class, function ($mock) use ($mockVlmData) {
            $mock->shouldReceive('extractWithFallback')->once()->andReturn($mockVlmData);
        });

        $job = new ProcessVlmExtraction($attachedFile);
        $job->handle($this->app->make(VlmClientService::class));

        $attachedFile->refresh();

        // vlm_processed_at は最初の完了時刻のまま（後から完了した2件目に巻き戻されない）
        $this->assertTrue($attachedFile->vlm_processed_at->equalTo($originalVlmProcessedAt));
        // タイムライン不変量: processing_finalized_at より前であり続ける
        $this->assertTrue($attachedFile->vlm_processed_at->lessThan($attachedFile->processing_finalized_at));
        // status/processing_finalized_at は最終化済みガードにより変化しない
        $this->assertEquals(AttachedFileStatus::COMPLETED, $attachedFile->status);
        $this->assertTrue($attachedFile->processing_finalized_at->equalTo($finalizedAt));
    }

    #[Test]
    public function job_does_not_record_failure_when_a_successful_outcome_is_already_recorded(): void
    {
        // Issue #349: 二重発行された2件目が「先に成功記録され、最終化も完了した後」に失敗しても、
        // 成功結果を VLM_FAILED で塗り替えてはならない。
        $originalVlmProcessedAt = now()->subMinutes(5)->startOfSecond();

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => '# Already succeeded',
            'vlm_processed_at' => $originalVlmProcessedAt,
            'processing_finalized_at' => now()->subMinutes(4)->startOfSecond(),
            'finalized_source' => 'vlm',
        ]);

        $this->mock(VlmClientService::class, function ($mock) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->andThrow(new RuntimeException('VLM service returned status 500'));
        });

        $job = new ProcessVlmExtraction($attachedFile);

        try {
            $job->handle($this->app->make(VlmClientService::class));
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $attachedFile->refresh();

        $this->assertNull($attachedFile->vlm_failed_at);
        $this->assertEquals(AttachedFileStatus::COMPLETED, $attachedFile->status);
        $this->assertTrue($attachedFile->vlm_processed_at->equalTo($originalVlmProcessedAt));
    }

    #[Test]
    public function job_saves_vlm_images_to_local_disk(): void
    {
        // 段階3: 抽出結果に images が含まれる場合、テナント境界を明示した保存パスに
        // base64 デコードした内容を書き出す。
        Storage::fake('local');

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
        ]);

        $mockVlmData = [
            'success' => true,
            'markdown' => '# Invoice\n\n![](images/63f3.jpg)',
            'images' => [
                [
                    'name' => '63f3.jpg',
                    'mime' => 'image/jpeg',
                    'data' => base64_encode('fake-jpeg-bytes'),
                ],
            ],
            'model' => 'mineru',
            'processing_time_s' => 3.0,
        ];

        $this->mock(VlmClientService::class, function ($mock) use ($mockVlmData, $attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andReturn($mockVlmData);
        });

        $job = new ProcessVlmExtraction($attachedFile);
        $job->handle($this->app->make(VlmClientService::class));

        $expectedPath = 'tenants/'.$attachedFile->tenant_id
            .'/Ledger/vlm-images/'.$attachedFile->hashedbasename.'/63f3.jpg';

        Storage::disk('local')->assertExists($expectedPath);
        $this->assertSame('fake-jpeg-bytes', Storage::disk('local')->get($expectedPath));
    }

    #[Test]
    public function job_skips_invalid_image_names_when_saving(): void
    {
        // 正規表現 [A-Za-z0-9._-]+ に一致しない名前は保存しない。
        // basename() により ../ のディレクトリ部分は剥がれるため、横断は起きない。
        Storage::fake('local');
        $this->withoutExceptionHandling();

        $attachedFile = AttachedFile::factory()->create([
            'status' => AttachedFileStatus::PENDING_VLM,
        ]);

        $attachedFile->refresh();

        $mockVlmData = [
            'success' => true,
            'markdown' => '# Invoice',
            'images' => [
                [
                    'name' => 'bad name.jpg',
                    'mime' => 'image/jpeg',
                    'data' => base64_encode('evil'),
                ],
            ],
            'model' => 'mineru',
            'processing_time_s' => 1.0,
        ];

        $this->mock(VlmClientService::class, function ($mock) use ($mockVlmData, $attachedFile) {
            $mock->shouldReceive('extractWithFallback')
                ->once()
                ->with(\Mockery::on(function ($arg) use ($attachedFile) {
                    return $arg->id === $attachedFile->id;
                }))
                ->andReturn($mockVlmData);
        });

        $job = new ProcessVlmExtraction($attachedFile);
        $job->handle($this->app->make(VlmClientService::class));

        $baseDir = 'tenants/'.$attachedFile->tenant_id.'/Ledger/vlm-images/'.$attachedFile->hashedbasename;
        $files = Storage::disk('local')->files($baseDir);
        $this->assertCount(0, $files);
    }
}
