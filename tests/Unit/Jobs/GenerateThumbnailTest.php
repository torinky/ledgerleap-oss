<?php

namespace Tests\Unit\Jobs;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Models\AttachedFile;
use App\Services\AttachedFile\StuckAttachedFileFinder;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;
use Throwable;

class GenerateThumbnailTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Storage::fake('public');
        Queue::fake(); // Bus::fake() から Queue::fake() に変更
    }

    #[Test]
    public function it_generates_a_thumbnail_for_an_image_file()
    {
        // --- Arrange ---
        Log::shouldReceive('info')->with(Mockery::pattern('/Thumbnail successfully generated/'))->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $mockImage = Mockery::mock(\Illuminate\Image\Image::class);
        $mockImage->shouldReceive('scale')->with(200, null)->andReturnSelf();
        $mockImage->shouldReceive('storeAs')->andReturnUsing(function ($path, $name, $disk) {
            $fullPath = trim($path.'/'.$name, '/');
            Storage::disk($disk)->put($fullPath, '');

            return $fullPath;
        });

        Image::shouldReceive('fromBytes')->once()->andReturn($mockImage);

        // ステータス更新ガードの除外リスト（StuckAttachedFileFinder::processingStatuses()）に
        // 含まれない状態であれば通過することを検証する。READY_FOR_FINALIZATION は
        // 現状アプリコードから実際に書き込まれることはないが、除外リスト外の任意の値として使う。
        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'image/jpeg',
            'path' => 'attachments/test_image.jpg',
            'hashedbasename' => 'some_hash.jpg',
            'status' => AttachedFileStatus::READY_FOR_FINALIZATION,
        ]);
        Storage::disk('public')->put($attachedFile->path, 'dummy content');

        // --- Act ---
        $job = new GenerateThumbnail($attachedFile->id);
        $job->handle();

        // --- Assert ---
        $expectedThumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath($attachedFile->hashedbasename);
        Storage::disk('public')->assertExists($expectedThumbnailPath);

        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);
    }

    #[Test]
    public function it_aborts_if_attached_file_is_not_found()
    {
        // --- Arrange ---
        $nonExistentFileId = 999;

        Log::shouldReceive('warning')->with(Mockery::pattern('/AttachedFile not found/'))->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        // --- Act ---
        $job = new GenerateThumbnail($nonExistentFileId);
        $job->handle();
    }

    #[Test]
    public function it_updates_status_to_failed_on_exception()
    {
        // --- Arrange ---
        // IMP-06b (CustomActivity::created) が factory 経由の activity 作成時に
        // Log::channel('activity_transfer')->info() を呼ぶ。Log モック下では
        // channel() への期待値がないと Mockery 例外→フォールバック Log::error('IMP-06b...')
        // となり、本命の 'Failed to generate thumbnail' 限定モックと衝突する (#446)。
        // 他テストと同様に channel と汎用 error を許容する。
        Log::shouldReceive('channel')->zeroOrMoreTimes()->andReturnSelf();
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function ($message) {
                return str_contains($message, 'Failed to generate thumbnail');
            });
        Log::shouldReceive('error')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        Image::shouldReceive('fromBytes')->once()->andThrow(new \Exception('Image processing failed'));

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'image/jpeg',
            'path' => 'attachments/test_image.jpg',
            'status' => AttachedFileStatus::INITIAL_PROCESSING,
        ]);
        Storage::disk('public')->put($attachedFile->path, 'dummy content');

        // --- Act ---
        $caughtException = null;
        try {
            $job = new GenerateThumbnail($attachedFile->id);
            $job->handle();
        } catch (Throwable $e) {
            $caughtException = $e;
        }

        // --- Assert ---
        $this->assertNotNull($caughtException, 'Expected an exception to be thrown, but it was not.');
        $this->assertInstanceOf(\Exception::class, $caughtException);
        $this->assertEquals('Image processing failed', $caughtException->getMessage());

        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'status' => AttachedFileStatus::THUMBNAIL_FAILED->value,
        ]);
    }

    #[Test]
    public function it_skips_generation_for_non_image_files()
    {
        // --- Arrange ---
        // 非対象ファイルのステータス更新ガードも、除外リスト外の状態でのみ更新する。
        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::READY_FOR_FINALIZATION,
        ]);

        Log::shouldReceive('info')->with(Mockery::pattern('/File is not an image/'))->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        // --- Act ---
        $job = new GenerateThumbnail($attachedFile->id);
        $job->handle();

        // --- Assert ---
        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);
    }

    #[Test]
    public function it_falls_back_to_original_image_if_current_file_is_pdf()
    {
        // --- Arrange ---
        // Mock setting
        Log::shouldReceive('info')->with(Mockery::pattern('/Using original file as source/'))->once();
        Log::shouldReceive('info')->with(Mockery::pattern('/Thumbnail successfully generated/'))->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $mockImage = Mockery::mock(\Illuminate\Image\Image::class);
        $mockImage->shouldReceive('scale')->with(200, null)->andReturnSelf();
        $mockImage->shouldReceive('storeAs')->andReturnUsing(function ($path, $name, $disk) {
            $fullPath = trim($path.'/'.$name, '/');
            Storage::disk($disk)->put($fullPath, '');

            return $fullPath;
        });

        Image::shouldReceive('fromBytes')->once()->andReturn($mockImage);

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'application/pdf',
            'path' => 'attachments/test.pdf',
            'original_file_path' => 'attachments/originals/test.jpg',
            'original_mime_type' => 'image/jpeg',
            'hashedbasename' => 'test.jpg',
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        Storage::disk('public')->put($attachedFile->original_file_path, 'dummy original content');

        // --- Act ---
        $job = new GenerateThumbnail($attachedFile->id);
        $job->handle();

        // --- Assert ---
        $expectedThumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath($attachedFile->hashedbasename);
        Storage::disk('public')->assertExists($expectedThumbnailPath);
    }

    /**
     * ハング自動リカバリ（AttachedFile::retryProcessing()）は status を
     * PENDING_INITIAL_PROCESSING に戻した直後、ProcessAttachedFile（低速）と
     * GenerateThumbnail（高速）を同時に dispatch する。GenerateThumbnail が
     * 先に完了すると、Tika/VLM/OCR が未着手のまま status が COMPLETED へ
     * 上書きされ、processing_finalized_at が永遠に設定されない不具合を防ぐ。
     *
     * ガードの除外リストは StuckAttachedFileFinder::processingStatuses() を直接使うため、
     * その全件を対象にする。一部の状態だけを個別テストすると、3箇所ある
     * ガードのうち1箇所だけ将来書き換わった場合に検知できない。
     */
    #[Test]
    #[DataProvider('processingStatusProvider')]
    public function it_does_not_update_status_while_processing_is_ongoing(AttachedFileStatus $status)
    {
        // --- Arrange ---
        Log::shouldReceive('info')->with(Mockery::pattern('/Thumbnail successfully generated/'))->once();
        Log::shouldReceive('info')->with(Mockery::pattern('/Status update skipped/'))->once();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $mockImage = Mockery::mock(\Illuminate\Image\Image::class);
        $mockImage->shouldReceive('scale')->with(200, null)->andReturnSelf();
        $mockImage->shouldReceive('storeAs')->andReturnUsing(function ($path, $name, $disk) {
            $fullPath = trim($path.'/'.$name, '/');
            Storage::disk($disk)->put($fullPath, '');

            return $fullPath;
        });

        Image::shouldReceive('fromBytes')->once()->andReturn($mockImage);

        $attachedFile = AttachedFile::factory()->create([
            'mime' => 'image/jpeg',
            'path' => 'attachments/test_image.jpg',
            'hashedbasename' => 'test.jpg',
            'status' => $status,
        ]);
        Storage::disk('public')->put($attachedFile->path, 'dummy content');

        // --- Act ---
        $job = new GenerateThumbnail($attachedFile->id);
        $job->handle();

        // --- Assert ---
        // 処理中扱いの状態のあいだは status が COMPLETED へ書き換わらない
        $this->assertDatabaseHas('attached_files', [
            'id' => $attachedFile->id,
            'status' => $status->value,
        ]);
    }

    /**
     * @return array<string, array{AttachedFileStatus}>
     */
    public static function processingStatusProvider(): array
    {
        return collect(StuckAttachedFileFinder::processingStatuses())
            ->mapWithKeys(fn (string $value) => [$value => [AttachedFileStatus::from($value)]])
            ->all();
    }
}
