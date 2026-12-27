<?php

namespace Tests\Unit\Services;

use App\Models\AttachedFile;
use App\Services\VlmCircuitBreaker;
use App\Services\VlmClientService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VlmClientServiceFallbackTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // 素ストア（テナント非依存）をクリア。Cache::flush() は tenancy 初期化中は
        // テナントタグ付きになり素ストアを消せないため、Cache::store()->flush() を使う。
        Cache::store()->flush();

        Config::set('vlm.url', 'http://vlm.test');
        Config::set('vlm.timeout', 5);
        Config::set('vlm.default_model', 'test-model');
        Config::set('vlm.log_channel', 'stack');
        Config::set('vlm.job_timeout.image', 120);
        Config::set('vlm.job_timeout.pdf', 3600);
        // Issue #277: ready_wait_timeout は HTTP timeout (vlm.timeout) と独立。
        // テストでは実 sleep を避けるため短くする。
        Config::set('vlm.ready_wait_timeout', 1);
        // Issue #277: backends.* も vlm.url に統一
        Config::set('vlm.backends.image', 'http://vlm.test');
        Config::set('vlm.backends.pdf', 'http://vlm.test');
        Config::set('vlm.backends.pdf_fallback', 'http://vlm.test');
        Config::set('vlm.backends.fallback', 'http://vlm.test');
    }

    private function createAttachedFile(string $extension, ?string $physicalPath = null): AttachedFile
    {
        Storage::fake('public');
        $fileName = $physicalPath ?? "test.{$extension}";
        Storage::disk('public')->put($fileName, 'dummy content');

        return AttachedFile::factory()->create(['path' => $fileName]);
    }

    #[Test]
    public function extract_with_fallback_succeeds_on_first_backend(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# PDF Content',
                'model' => 'marker',
            ], 200),
        ]);

        $service = new VlmClientService;
        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# PDF Content', $result['markdown']);
    }

    #[Test]
    public function extract_with_fallback_falls_through_on_failure(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm-marker.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm-mineru.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm-marker.test/extract/structured' => Http::response('Server Error', 500),
            'http://vlm-mineru.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# MinerU Fallback',
                'model' => 'mineru',
            ], 200),
        ]);

        Config::set('vlm.backends.pdf', 'http://vlm-marker.test');
        Config::set('vlm.backends.pdf_fallback', 'http://vlm-mineru.test');

        $service = new VlmClientService;
        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# MinerU Fallback', $result['markdown']);
    }

    #[Test]
    public function extract_with_fallback_throws_when_all_backends_exhausted(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response('Server Error', 500),
        ]);

        $service = new VlmClientService;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All VLM backends exhausted');

        $service->extractWithFallback($attachedFile);
    }

    #[Test]
    public function extract_with_fallback_skips_open_circuit(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        $circuitBreaker = $this->createMock(VlmCircuitBreaker::class);
        $circuitBreaker->method('isOpen')
            ->willReturnMap([
                ['pdf', true],
                ['pdf_fallback', false],
            ]);
        $circuitBreaker->expects($this->once())->method('recordSuccess');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Fallback after circuit open',
            ], 200),
        ]);

        $service = new VlmClientService($circuitBreaker);
        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# Fallback after circuit open', $result['markdown']);
    }

    #[Test]
    public function extract_with_fallback_skips_half_open_backend_when_token_unavailable(): void
    {
        // 半開 backend（トークン取得済み = 他プロセスがプローブ中）をスキップして
        // 次の backend へ fallback することを、実 CB × 実 Client で検証する。
        // 本変更の核心（全ワーカーの並行プローブ防止）であり、mock では検証できない。
        //
        // pdf（marker）を 200 系で fake する: もし半開 skip が効かず marker へ
        // 試行したら '# Marker' が返り assertSame が落ちる。さらに
        // Http::assertNotSent で「marker へのリクエストが発生しない」ことを直接検証する。
        $attachedFile = $this->createAttachedFile('pdf');

        Config::set('vlm.backends.pdf', 'http://vlm-marker.test');
        Config::set('vlm.backends.pdf_fallback', 'http://vlm-mineru.test');
        Config::set('vlm.fallback_chain.pdf', ['pdf', 'pdf_fallback']);

        // pdf を開 → 半開にし、通行トークンを先取りする（他プロセスがプローブ中の状態）
        $circuitBreaker = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $circuitBreaker->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($circuitBreaker->tryAcquireHalfOpen('pdf'));

        Http::fake([
            'http://vlm-marker.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm-marker.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Marker',
                'model' => 'marker',
            ], 200),
            'http://vlm-mineru.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm-mineru.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# MinerU Fallback',
                'model' => 'mineru',
            ], 200),
        ]);

        $service = new VlmClientService($circuitBreaker);
        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# MinerU Fallback', $result['markdown']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'vlm-marker.test'));
    }

    #[Test]
    public function extract_with_fallback_succeeds_on_image_first_try(): void
    {
        $attachedFile = $this->createAttachedFile('jpg');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Image OCR',
                'model' => 'paddleocr',
            ], 200),
        ]);

        $service = new VlmClientService;
        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# Image OCR', $result['markdown']);
    }

    #[Test]
    public function get_fallback_chain_returns_image_only_for_image(): void
    {
        $service = new VlmClientService;

        $chain = $service->getFallbackChain('image');

        $this->assertSame(['image'], $chain);
    }

    #[Test]
    public function get_fallback_chain_uses_config_order_when_set(): void
    {
        Config::set('vlm.fallback_chain.pdf', ['pdf_fallback', 'pdf']);

        $service = new VlmClientService;

        $chain = $service->getFallbackChain('pdf');

        $this->assertSame(['pdf_fallback', 'pdf'], $chain);
    }

    #[Test]
    public function get_fallback_chain_defaults_to_gpu_order_when_no_cuda_env(): void
    {
        putenv('VLM_GPU_ENABLED');
        putenv('VLM_RUNTIME');

        Config::set('vlm.fallback_chain.pdf', null);

        $service = new VlmClientService;
        $chain = $service->getFallbackChain('pdf');

        $this->assertSame(['pdf_fallback', 'pdf'], $chain);
    }

    #[Test]
    public function get_fallback_chain_returns_pdf_first_when_gpu_enabled(): void
    {
        putenv('VLM_GPU_ENABLED=true');

        Config::set('vlm.fallback_chain.pdf', null);

        $service = new VlmClientService;
        $chain = $service->getFallbackChain('pdf');

        $this->assertSame(['pdf', 'pdf_fallback'], $chain);
    }

    #[Test]
    public function image_does_not_require_health_check(): void
    {
        $attachedFile = $this->createAttachedFile('jpg');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Fast Image',
            ], 200),
        ]);

        $service = new VlmClientService;

        $result = $service->extractWithFallback($attachedFile);

        $this->assertEquals('# Fast Image', $result['markdown']);
    }

    #[Test]
    public function extract_with_fallback_records_success_on_circuit_breaker(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        $circuitBreaker = $this->createMock(VlmCircuitBreaker::class);
        $circuitBreaker->method('isOpen')->willReturn(false);
        $circuitBreaker->expects($this->once())->method('recordSuccess')->with('pdf');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response([
                'success' => true,
                'markdown' => '# Success',
            ], 200),
        ]);

        $service = new VlmClientService($circuitBreaker);
        $service->extractWithFallback($attachedFile);
    }

    #[Test]
    public function extract_with_fallback_records_failure_on_circuit_breaker(): void
    {
        $attachedFile = $this->createAttachedFile('pdf');

        $circuitBreaker = $this->createMock(VlmCircuitBreaker::class);
        $circuitBreaker->method('isOpen')->willReturn(false);
        $circuitBreaker->expects($this->atLeastOnce())->method('recordFailure');

        Http::fake([
            'http://vlm.test/health' => Http::response(['status' => 'healthy'], 200),
            'http://vlm.test/extract/structured' => Http::response('Server Error', 500),
        ]);

        $service = new VlmClientService($circuitBreaker);

        try {
            $service->extractWithFallback($attachedFile);
            $this->fail('Exception expected');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('All VLM backends exhausted', $e->getMessage());
        }
    }

    #[Test]
    public function circuit_breaker_state_is_shared_across_tenants(): void
    {
        // 素ストア（テナント非依存）をクリアする。Cache::flush() は tenancy 初期化中は
        // テナントタグ付きになり素ストアを消せないため、Cache::store()->flush() を使う。
        Cache::store()->flush();

        config([
            'vlm.circuit_breaker.failure_threshold' => 3,
            'vlm.circuit_breaker.cooldown_seconds' => 300,
        ]);

        $tenant = static::getSharedTenantForCurrentProcess();
        tenancy()->initialize($tenant);

        $cb = new VlmCircuitBreaker;
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $this->assertTrue($cb->isOpen('pdf'));

        // テナントを抜けても同じ（グローバルな）状態が見える
        tenancy()->end();

        $cb2 = new VlmCircuitBreaker;
        $this->assertTrue($cb2->isOpen('pdf'), 'CB 状態はテナント横断で共有される');
        $this->assertSame(3, $cb2->getFailureCount('pdf'));
    }
}
