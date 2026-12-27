<?php

namespace Tests\Unit\Jobs;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Ledger\OcrAndOptimizeFile;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
// use Mockery;
use Illuminate\Support\Facades\Storage; // ★ use を変更
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class OcrAndOptimizeFileTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Storage::fake('public');
        Bus::fake();
        // Process::fake() は各テストメソッド内で個別に設定します
    }

    #[Test]
    public function ocr_job_processes_ocr_eligible_files()
    {
        // ★ Process ファサードをフェイク化し、成功をシミュレート
        Process::fake();

        // --- Arrange ---
        $ledger = Ledger::factory()->create();
        $user = User::factory()->create();

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'image/jpeg',
            'status' => AttachedFileStatus::PENDING_OCR, // Enumインスタンスを直接渡す
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'column_id' => 1,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'hashedbasename' => Str::random(40).'.jpeg',
            'optimized' => false,
            'original_file_path' => 'originals/test.jpeg',
        ]);

        // OCR対象の元ファイルを仮想ストレージに配置
        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy image content');

        // OCR後の出力ファイルを事前に作成しておく
        // ジョブ内で Storage::size() が呼ばれるため、ファイルが存在しないとエラーになるのを防ぎます
        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        // --- Act ---
        $job = new OcrAndOptimizeFile($attachedFile);
        $job->handle();

        // --- Assert ---
        // ProcessAttachedFile がディスパッチされたことを確認
        Bus::assertDispatched(ProcessAttachedFile::class);

        // データベースのレコードが正しく更新されたことを確認
        $attachedFile->refresh();
        $this->assertSame(AttachedFileStatus::PENDING_INITIAL_PROCESSING, $attachedFile->status);
        $this->assertTrue($attachedFile->optimized);
        $this->assertEquals('application/pdf', $attachedFile->mime);
        $this->assertEquals($outputStoragePath, $attachedFile->path);

        // OCR後のファイルが存在することを確認
        Storage::disk('public')->assertExists($outputStoragePath);

        // (オプション) 実行されたコマンドをアサート
        Process::assertRan(function ($process) {
            // 配列をスペースで連結した文字列に変換してから、特定のコマンドが含まれているかチェックします。
            return str_contains(implode(' ', $process->command), 'ocrmypdf');
        });
    }

    #[Test]
    public function ocr_job_does_not_move_ocr_processed_at_forward_when_already_recorded()
    {
        // Issue #349: 二重実行された2件目のOCRジョブが遅れて成功した場合、
        // 既に記録済みの ocr_processed_at を後ろにずらしてタイムラインを壊してはならない。
        Process::fake();

        $ledger = Ledger::factory()->create();
        $user = User::factory()->create();
        // datetime カラムは秒精度のため、比較用タイムスタンプも秒精度に丸める
        $originalOcrProcessedAt = now()->subMinutes(10)->startOfSecond();
        $finalizedAt = now()->subMinutes(9)->startOfSecond();

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'image/jpeg',
            'status' => AttachedFileStatus::COMPLETED,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'column_id' => 1,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'hashedbasename' => Str::random(40).'.jpeg',
            'optimized' => false,
            'original_file_path' => 'originals/test.jpeg',
            'ocr_processed_at' => $originalOcrProcessedAt,
            'processing_finalized_at' => $finalizedAt,
            'finalized_source' => 'tika',
        ]);

        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy image content');

        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        $job = new OcrAndOptimizeFile($attachedFile);
        $job->handle();

        $attachedFile->refresh();

        // ocr_processed_at は最初の完了時刻のまま
        $this->assertTrue($attachedFile->ocr_processed_at->equalTo($originalOcrProcessedAt));
        // タイムライン不変量: processing_finalized_at より前であり続ける
        $this->assertTrue($attachedFile->ocr_processed_at->lessThan($attachedFile->processing_finalized_at));
        // 最終化済みガードにより status/processing_finalized_at は変化しない
        $this->assertEquals(AttachedFileStatus::COMPLETED, $attachedFile->status);
        $this->assertTrue($attachedFile->processing_finalized_at->equalTo($finalizedAt));
    }

    #[Test]
    public function ocr_processing_fails_and_updates_status()
    {
        // ★ Process ファサードをフェイク化し、失敗をシミュレート
        Process::fake([
            '*' => Process::result(
                exitCode: 1, // 0以外のコードで失敗
                errorOutput: 'OCR error message'
            ),
        ]);

        // --- Arrange ---
        $ledger = Ledger::factory()->create();
        $user = User::factory()->create();

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::PENDING_OCR,
            'original_file_path' => 'originals/test.pdf',
        ]);

        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy pdf content');

        // --- Act ---
        $job = new OcrAndOptimizeFile($attachedFile);
        $job->handle();

        // --- Assert ---
        // ステータスが OCR_FAILED に更新されたことを確認
        // ★ Enum インスタンス同士で比較することで、型安全なアサーションになります
        $this->assertSame(AttachedFileStatus::OCR_FAILED, $attachedFile->fresh()->status);

        // ProcessAttachedFile がディスパッチされていないことを確認
        Bus::assertNotDispatched(ProcessAttachedFile::class);
    }

    #[Test]
    public function ocr_job_does_not_record_failure_when_a_successful_outcome_is_already_recorded()
    {
        // Issue #349: 二重実行された2件目が「先に成功記録された後」に失敗しても、
        // 成功結果を OCR_FAILED で塗り替えてはならない。
        Process::fake([
            '*' => Process::result(
                exitCode: 1,
                errorOutput: 'OCR error message'
            ),
        ]);

        $originalOcrProcessedAt = now()->subMinutes(5)->startOfSecond();

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED,
            'original_file_path' => 'originals/test.pdf',
            'ocr_processed_at' => $originalOcrProcessedAt,
            'processing_finalized_at' => now()->subMinutes(4)->startOfSecond(),
            'finalized_source' => 'ocr',
        ]);

        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy pdf content');

        $job = new OcrAndOptimizeFile($attachedFile);
        $job->handle();

        $attachedFile->refresh();

        $this->assertNull($attachedFile->ocr_failed_at);
        $this->assertEquals(AttachedFileStatus::COMPLETED, $attachedFile->status);
        $this->assertTrue($attachedFile->ocr_processed_at->equalTo($originalOcrProcessedAt));

        Bus::assertNotDispatched(ProcessAttachedFile::class);
    }

    #[Test]
    public function job_implements_should_be_unique_keyed_by_attached_file_id()
    {
        // Issue #349: OcrAndOptimizeFile 完了時の ProcessAttachedFile::dispatch() 再トリガーと
        // Redisキューの retry_after 猶予切れが競合すると同一ファイルにOCRジョブが二重発行されうる。
        $attachedFile = AttachedFile::factory()->create();

        $job = new OcrAndOptimizeFile($attachedFile);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame((string) $attachedFile->id, $job->uniqueId());
        $this->assertGreaterThan(3600, $job->uniqueFor, 'uniqueFor must outlast Process::timeout(3600).');
    }

    #[Test]
    public function job_routes_to_the_long_running_redis_connection()
    {
        // Issue #350: 共有 redis 接続の retry_after=90 では ocrmypdf（最大3600秒）の実行中に
        // Redis が同一ペイロードを再配信しうるため、専用接続（retry_after=3900）にルーティングする。
        $attachedFile = AttachedFile::factory()->create();

        $job = new OcrAndOptimizeFile($attachedFile);

        $this->assertSame('redis-long-running', $job->connection);
        $this->assertGreaterThan(
            config('queue.connections.redis.retry_after'),
            config('queue.connections.redis-long-running.retry_after'),
            'redis-long-running retry_after must exceed the shared redis connection.'
        );
        $this->assertGreaterThan(
            3600,
            config('queue.connections.redis-long-running.retry_after'),
            'redis-long-running retry_after must outlast Process::timeout(3600).'
        );
    }

    #[Test]
    public function it_flattens_alpha_before_running_ocr_for_images()
    {
        Process::fake([
            '*python*' => Process::result(output: "FLATTENED\n"),
            '*' => Process::result(output: ''),
        ]);

        $ledger = Ledger::factory()->create();
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'mime' => 'image/png',
            'original_mime_type' => 'image/png',
            'original_file_path' => 'originals/test.png',
            'path' => 'originals/test.png',
            'hashedbasename' => Str::random(40).'.png',
            'status' => AttachedFileStatus::UPLOADED,
        ]);
        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy');

        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        (new OcrAndOptimizeFile($attachedFile))->handle();

        // 不透明化が走ること
        Process::assertRan(fn ($process) => in_array('/app/.venv/bin/python', $process->command, true));

        // ocrmypdf の入力が一時ファイルへ差し替わること
        Process::assertRan(function ($process) use ($attachedFile) {
            if (! in_array('/app/.venv/bin/ocrmypdf', $process->command, true)) {
                return false;
            }

            return (bool) preg_grep('#^/tmp/ocr-noalpha-'.$attachedFile->id.'-#', $process->command);
        });

        // 一時ファイルが削除されること
        Process::assertRan(fn ($process) => in_array('rm', $process->command, true));
    }

    #[Test]
    public function it_does_not_flatten_alpha_for_pdf_input()
    {
        Process::fake();

        $ledger = Ledger::factory()->create();
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'original_file_path' => 'originals/test.pdf',
            'path' => 'originals/test.pdf',
            'hashedbasename' => Str::random(40).'.pdf',
            'status' => AttachedFileStatus::UPLOADED,
        ]);
        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy');

        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        (new OcrAndOptimizeFile($attachedFile))->handle();

        Process::assertNotRan(fn ($process) => in_array('/app/.venv/bin/python', $process->command, true));
    }

    #[Test]
    public function it_falls_back_to_the_original_image_when_flattening_fails()
    {
        Process::fake([
            '*python*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1),
            '*' => Process::result(output: ''),
        ]);
        Log::spy();

        $ledger = Ledger::factory()->create();
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'mime' => 'image/png',
            'original_mime_type' => 'image/png',
            'original_file_path' => 'originals/test.png',
            'path' => 'originals/test.png',
            'hashedbasename' => Str::random(40).'.png',
            'status' => AttachedFileStatus::UPLOADED,
        ]);
        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy');

        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        (new OcrAndOptimizeFile($attachedFile))->handle();

        // 前処理が失敗しても ocrmypdf は元画像で実行される
        Process::assertRan(function ($process) {
            if (! in_array('/app/.venv/bin/ocrmypdf', $process->command, true)) {
                return false;
            }

            return empty(preg_grep('#^/tmp/ocr-noalpha-#', $process->command));
        });

        // 失敗を握り潰さず記録すること。これが無いと NO_ALPHA 判定と区別できず、
        // 前処理が壊れていても誰も気づけない
        Log::shouldHaveReceived('warning')
            ->withArgs(function (...$args) {
                [$message, $context] = [$args[0] ?? '', $args[1] ?? []];

                return str_contains((string) $message, 'Alpha flattening failed')
                    && trim((string) ($context['errorOutput'] ?? '')) === 'boom';
            })
            ->once();
    }

    #[Test]
    public function it_uses_the_original_image_when_it_has_no_alpha_channel()
    {
        // 透過のない画像はスクリプトが NO_ALPHA を返し、一時ファイルは作られない。
        // FLATTENED 判定を外すと、存在しない /tmp のパスを ocrmypdf へ渡してしまう。
        Process::fake([
            '*python*' => Process::result(output: "NO_ALPHA\n"),
            '*' => Process::result(output: ''),
        ]);

        $ledger = Ledger::factory()->create();
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'mime' => 'image/jpeg',
            'original_mime_type' => 'image/jpeg',
            'original_file_path' => 'originals/opaque.jpg',
            'path' => 'originals/opaque.jpg',
            'hashedbasename' => Str::random(40).'.jpg',
            'status' => AttachedFileStatus::UPLOADED,
        ]);
        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy');

        $outputFilename = pathinfo($attachedFile->hashedbasename, PATHINFO_FILENAME).'.pdf';
        $outputStoragePath = AttachedFilePathHelper::getAttachmentPath($attachedFile->ledger_define_id, $outputFilename);
        Storage::disk('public')->put($outputStoragePath, 'dummy ocr content');

        (new OcrAndOptimizeFile($attachedFile))->handle();

        // 判定は行われる
        Process::assertRan(fn ($process) => in_array('/app/.venv/bin/python', $process->command, true));

        // ocrmypdf の入力は元画像のまま
        Process::assertRan(function ($process) {
            if (! in_array('/app/.venv/bin/ocrmypdf', $process->command, true)) {
                return false;
            }

            return empty(preg_grep('#^/tmp/ocr-noalpha-#', $process->command));
        });

        // 作っていない一時ファイルを消しにいかない
        Process::assertNotRan(fn ($process) => in_array('rm', $process->command, true));
    }
}
