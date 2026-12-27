<?php

namespace Tests\Unit\Services;

use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Services\VlmClientService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VlmClientServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // VLMサービスURLとタイムアウトをテスト用に固定
        Config::set('vlm.url', 'http://vlm.test');
        Config::set('vlm.timeout', 5); // テスト用に短く
        Config::set('vlm.default_model', 'test-model');
        Config::set('vlm.log_channel', 'stack');
        // Issue #277: ready_wait_timeout は HTTP timeout (vlm.timeout) と独立。
        // テストでは実 sleep を避けるため短くする。
        Config::set('vlm.ready_wait_timeout', 1);
        // Issue #277: backends.* も vlm.url に統一しないと、config/vlm.php の
        // デフォルト (vlm-marker:8000 など) が解決されて実 HTTP が飛んでしまう。
        Config::set('vlm.backends.image', 'http://vlm.test');
        Config::set('vlm.backends.pdf', 'http://vlm.test');
        Config::set('vlm.backends.pdf_fallback', 'http://vlm.test');
        Config::set('vlm.backends.office', 'http://vlm.test');
        Config::set('vlm.backends.fallback', 'http://vlm.test');
    }

    #[Test]
    public function extract_successfully_calls_vlm_service_and_returns_data(): void
    {
        // Arrange
        Storage::fake('public');
        $fileName = 'test.pdf';
        Storage::disk('public')->put($fileName, 'dummy pdf content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
        ]);

        // healthCheckをhealthyにすることでwaitUntilReadyを即座に完了させる
        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Test Invoice\n\nAmount: $100',
                'structured_data' => ['amount' => 100],
                'model' => 'test-model',
                'processing_time_s' => 1.5,
            ], 200),
        ]);

        $service = new VlmClientService;

        // Act
        $result = $service->extract($attachedFile);

        // Assert
        Http::assertSent(function ($request) {
            return $request->url() === 'http://vlm.test/extract/structured'
                && $request->hasFile('file');
        });

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertEquals('# Test Invoice\n\nAmount: $100', $result['markdown']);
        $this->assertEquals('test-model', $result['model']);
        $this->assertArrayHasKey('structured_data', $result);
    }

    #[Test]
    public function extract_uses_correct_extension_when_original_filename_differs_from_physical_file(): void
    {
        // Arrange
        Storage::fake('public');
        // 物理ファイルはPDF (OCR処理後)
        $fileName = 'test_file.pdf';
        Storage::disk('public')->put($fileName, 'dummy pdf content');

        // LedgerとAttachedFileのセットアップ
        // original_filename (.jpg) を返すための準備
        $originalName = 'receipt.jpg';
        $hashedName = 'test_file.jpg'; // AttachedFileのhashedbasenameはこれになるはず（拡張子が変わる前の名前）

        // Ledger作成
        // contentのカラム構造を模倣: index 0 にファイル情報
        $ledger = Ledger::factory()->create([
            'content' => [
                [$hashedName => $originalName],
            ],
        ]);

        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 0, // contentのindex 0に対応
            'hashedbasename' => $hashedName,
            'path' => $fileName, // 物理パスは .pdf
        ]);

        // healthCheckのモック
        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response(['success' => true, 'markdown' => 'ok'], 200),
        ]);

        $service = new VlmClientService;

        // Act
        $service->extract($attachedFile);

        // Assert
        Http::assertSent(function ($request) use ($originalName) {
            // 送信されるファイル名は、元の名前のベース部分 + 物理ファイルの拡張子 (.pdf) になっているべき
            $expectedName = pathinfo($originalName, PATHINFO_FILENAME).'.pdf';

            // マルチパートデータのファイル名を確認するのは難しいが、
            // Guzzle/Laravel Httpクライアントの内部構造に依存せず確認するには
            // 少なくとも .pdf で終わっていることを確認したい。
            // LaravelのHttp::assertSentの$requestはIlluminate\Http\Client\Request

            // dataプロパティにマルチパート情報がある
            foreach ($request->data() as $part) {
                if ($part['name'] === 'file' && $part['filename'] === $expectedName) {
                    return true;
                }
            }

            return false;
        });
    }

    #[Test]
    public function resolve_backend_key_routes_image_to_pdf_when_physical_file_is_pdf(): void
    {
        Storage::fake('public');
        $fileName = 'ocr_converted.pdf';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => 'image/jpeg',
            'mime' => 'application/pdf',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('pdf', $result, 'Image→PDF converted file should use pdf backend (MinerU/Marker provide better table/layout detection)');
    }

    #[Test]
    public function resolve_backend_key_routes_image_as_image_when_physical_file_is_still_image(): void
    {
        Storage::fake('public');
        $fileName = 'photo.jpg';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => 'image/jpeg',
            'mime' => 'image/jpeg',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('image', $result, 'Still-image file should use image backend (PaddleOCR)');
    }

    #[Test]
    public function resolve_backend_key_uses_current_mime_when_original_mime_is_null(): void
    {
        Storage::fake('public');
        $fileName = 'test.png';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => null,
            'mime' => 'image/png',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('image', $result);
    }

    #[Test]
    public function resolve_backend_key_falls_back_to_physical_extension_when_mime_not_image_or_pdf(): void
    {
        Storage::fake('public');
        $fileName = 'document.jpg';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => null,
            'mime' => 'text/plain',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('image', $result);
    }

    #[Test]
    public function resolve_backend_key_falls_back_to_physical_extension_pdf(): void
    {
        Storage::fake('public');
        $fileName = 'document.pdf';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => null,
            'mime' => 'text/plain',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('pdf', $result);
    }

    #[Test]
    public function resolve_backend_key_returns_fallback_when_no_physical_path(): void
    {
        $attachedFile = $this->createMock(AttachedFile::class);
        $attachedFile->method('getPhysicalPath')->willReturn(null);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('fallback', $result);
    }

    #[Test]
    public function resolve_backend_key_routes_pdf_via_original_mime_type(): void
    {
        Storage::fake('public');
        $fileName = 'document.pdf';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => 'application/pdf',
            'mime' => 'application/pdf',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('pdf', $result);
    }

    #[Test]
    public function resolve_backend_key_defaults_to_fallback_for_unknown_extensions(): void
    {
        Storage::fake('public');
        $fileName = 'data.csv';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => null,
            'mime' => 'text/csv',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('fallback', $result);
    }

    #[Test]
    public function resolve_backend_key_routes_office_via_original_mime_type(): void
    {
        Storage::fake('public');
        $fileName = 'document.docx';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('office', $result);
    }

    #[Test]
    public function resolve_backend_key_uses_current_mime_for_office_when_original_is_null(): void
    {
        Storage::fake('public');
        $fileName = 'sheet.xlsx';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => null,
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('office', $result);
    }

    #[Test]
    public function resolve_backend_key_respects_image_priority_over_office(): void
    {
        Storage::fake('public');
        $fileName = 'photo.jpg';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create([
            'path' => $fileName,
            'original_mime_type' => 'image/jpeg',
            'mime' => 'image/jpeg',
        ]);

        $service = new VlmClientService;

        $result = $service->resolveBackendKey($attachedFile);

        $this->assertSame('image', $result);
    }

    #[Test]
    public function extract_throws_exception_on_vlm_service_error(): void
    {
        // Arrange
        Storage::fake('public');
        $fileName = 'test.pdf';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create(['path' => $fileName]);

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response('Internal Server Error', 500),
        ]);

        $service = new VlmClientService;

        // Act & Assert
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VLM service returned status 500');

        $service->extract($attachedFile);
    }

    #[Test]
    public function extract_throws_exception_on_connection_timeout(): void
    {
        // Arrange
        Storage::fake('public');
        $fileName = 'test.pdf';
        Storage::disk('public')->put($fileName, 'dummy content');

        $attachedFile = AttachedFile::factory()->create(['path' => $fileName]);

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => function () {
                throw new ConnectionException('Connection timed out');
            },
        ]);

        $service = new VlmClientService;

        // Act & Assert
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Connection timed out');

        $service->extract($attachedFile);
    }

    #[Test]
    public function health_check_handles_healthy_status(): void
    {
        // Arrange
        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
        ]);

        // Issue #277: シングルトン経由だとコンストラクタが config('vlm.url') を確定済みで
        // テスト中の Config::set が反映されないため、直接 new する。
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheck();

        // Assert
        $this->assertEquals('healthy', $result['status']);
        Http::assertSent(function ($request) {
            return $request->url() === 'http://vlm.test/health';
        });
    }

    #[Test]
    public function health_check_handles_server_error(): void
    {
        // Arrange
        Http::fake([
            'http://vlm.test/health' => Http::response(['error' => 'Service unavailable'], 500),
        ]);

        // Issue #277: シングルトン回避
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheck();

        // Assert
        $this->assertEquals('unhealthy', $result['status']);
        $this->assertArrayHasKey('message', $result);
    }

    #[Test]
    public function health_check_handles_connection_failure(): void
    {
        // Arrange
        Http::fake([
            'http://vlm.test/health' => function () {
                throw new ConnectionException('Connection refused');
            },
        ]);

        // Issue #277: シングルトン回避
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheck();

        // Assert
        $this->assertEquals('unreachable', $result['status']);
    }

    #[Test]
    public function health_check_all_returns_results_for_all_backends(): void
    {
        // Arrange
        Config::set('vlm.backends.image', 'http://image.test');
        Config::set('vlm.backends.pdf', 'http://pdf.test');
        Config::set('vlm.backends.pdf_fallback', 'http://pdf-fallback.test');
        Config::set('vlm.backends.office', 'http://office.test');

        Http::fake([
            'http://image.test/health' => Http::response(['status' => 'healthy', 'model' => 'paddleocr'], 200),
            'http://pdf.test/health' => Http::response(['status' => 'healthy', 'model' => 'marker'], 200),
            'http://pdf-fallback.test/health' => Http::response(['status' => 'healthy', 'model' => 'mineru'], 200),
            'http://office.test/health' => Http::response(['status' => 'healthy', 'model' => 'mineru'], 200),
        ]);

        // Issue #277: シングルトン回避
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheckAll();

        // Assert
        $this->assertCount(4, $result);
        $this->assertArrayHasKey('image', $result);
        $this->assertArrayHasKey('pdf', $result);
        $this->assertArrayHasKey('pdf_fallback', $result);
        $this->assertArrayHasKey('office', $result);
        $this->assertEquals('healthy', $result['image']['status']);
        $this->assertEquals('healthy', $result['pdf']['status']);
        $this->assertEquals('healthy', $result['pdf_fallback']['status']);
        $this->assertEquals('healthy', $result['office']['status']);
        $this->assertEquals('paddleocr', $result['image']['model']);
        $this->assertEquals('marker', $result['pdf']['model']);
        $this->assertEquals('mineru', $result['pdf_fallback']['model']);
        $this->assertEquals('mineru', $result['office']['model']);
    }

    #[Test]
    public function health_check_all_reports_unhealthy_backend(): void
    {
        // Arrange
        Config::set('vlm.backends.image', 'http://image.test');
        Config::set('vlm.backends.pdf', 'http://pdf.test');

        Http::fake([
            'http://image.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://pdf.test/health' => Http::response(['error' => 'Service unavailable'], 500),
        ]);

        // Issue #277: シングルトン回避
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheckAll();

        // Assert
        $this->assertEquals('healthy', $result['image']['status']);
        $this->assertEquals('unhealthy', $result['pdf']['status']);
    }

    #[Test]
    public function health_check_all_handles_connection_failure(): void
    {
        // Arrange
        Config::set('vlm.backends.image', 'http://image.test');
        Config::set('vlm.backends.pdf', 'http://pdf.test');

        Http::fake([
            'http://image.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://pdf.test/health' => function () {
                throw new ConnectionException('Connection refused');
            },
        ]);

        // Issue #277: シングルトン回避
        $service = new VlmClientService;

        // Act
        $result = $service->healthCheckAll();

        // Assert
        $this->assertEquals('healthy', $result['image']['status']);
        $this->assertEquals('unreachable', $result['pdf']['status']);
    }

    #[Test]
    public function wait_until_ready_returns_immediately_when_backend_healthy(): void
    {
        // Issue #277: 独立した ready_wait_timeout の境界値テスト
        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
        ]);

        $service = new VlmClientService;

        $reflection = new \ReflectionMethod($service, 'waitUntilReady');
        $reflection->setAccessible(true);

        $start = microtime(true);
        $reflection->invoke($service, 'http://vlm.test', 60);
        $elapsed = microtime(true) - $start;

        // healthy なら 1秒以内に抜けてくる
        $this->assertLessThan(1.0, $elapsed, 'waitUntilReady should return immediately when backend is healthy');
    }

    #[Test]
    public function wait_until_ready_throws_when_budget_exceeded(): void
    {
        // Issue #277: ready_wait_timeout=1s で unhealthy 応答が返り続ける場合、1秒budget を超えると RuntimeException
        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'unhealthy'], 200),
        ]);

        $service = new VlmClientService;

        $reflection = new \ReflectionMethod($service, 'waitUntilReady');
        $reflection->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VLM service did not become ready within 1 seconds.');

        $reflection->invoke($service, 'http://vlm.test', 1);
    }
}
