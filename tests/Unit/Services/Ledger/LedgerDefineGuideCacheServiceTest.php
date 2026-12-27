<?php

namespace Tests\Unit\Services\Ledger;

use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Services\Ledger\LedgerDefineGuideCacheService;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\LaravelMarkdown\MarkdownRenderer;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * IMP-01b 対策2: 台帳定義の説明文フラグメントキャッシュのテスト。
 *
 * @see LedgerDefineGuideCacheService
 */
#[CoversClass(LedgerDefineGuideCacheService::class)]
class LedgerDefineGuideCacheServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerDefineGuideCacheService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->service = app(LedgerDefineGuideCacheService::class);
        Cache::flush();
    }

    #[Test]
    public function empty_description_returns_empty_string_without_caching(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $define = LedgerDefine::factory()->create(['list_description' => '']);

        $html = $this->service->renderDescriptionHtml($define, $tenant->id);

        $this->assertSame('', $html);
    }

    #[Test]
    public function renders_markdown_description_to_html(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $define = LedgerDefine::factory()->create(['list_description' => '**重要** な台帳です']);

        $html = $this->service->renderDescriptionHtml($define, $tenant->id);

        $this->assertStringContainsString('<strong>重要</strong>', $html);
    }

    #[Test]
    public function second_call_with_unchanged_define_hits_cache_and_skips_rendering(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $define = LedgerDefine::factory()->create(['list_description' => 'キャッシュ確認用の説明文']);

        // MarkdownRenderer::toHtml() が 1 回しか呼ばれないことを検証することで、
        // 2 回目の呼び出しがキャッシュヒットしレンダリングをスキップしたことを確認する。
        $renderer = \Mockery::mock(MarkdownRenderer::class);
        $renderer->shouldReceive('toHtml')
            ->once()
            ->andReturn('<p>キャッシュ確認用の説明文</p>');
        $this->app->instance(MarkdownRenderer::class, $renderer);

        $service = $this->app->make(LedgerDefineGuideCacheService::class);

        $first = $service->renderDescriptionHtml($define, $tenant->id);
        $second = $service->renderDescriptionHtml($define, $tenant->id);

        $this->assertSame($first, $second);
        $this->assertStringContainsString('キャッシュ確認用', $second);
    }

    #[Test]
    public function cache_key_changes_when_updated_at_changes(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $define = LedgerDefine::factory()->create(['list_description' => '旧バージョンの説明文']);

        $before = $this->service->renderDescriptionHtml($define, $tenant->id);
        $this->assertStringContainsString('旧バージョン', $before);

        // updated_at を進めた別インスタンスとして扱う（実際の更新を模擬）。
        $define->update(['list_description' => '新バージョンの説明文']);
        $define->refresh();

        $after = $this->service->renderDescriptionHtml($define, $tenant->id);

        $this->assertStringContainsString('新バージョン', $after);
        $this->assertNotSame($before, $after);
    }

    #[Test]
    public function cache_key_includes_tenant_id_to_prevent_cross_tenant_leak(): void
    {
        $tenantA = Tenant::factory()->create();
        tenancy()->initialize($tenantA);
        $defineA = LedgerDefine::factory()->create(['list_description' => 'テナントA専用の説明文']);
        $this->service->renderDescriptionHtml($defineA, $tenantA->id);

        $version = ($defineA->updated_at?->timestamp ?? 0).'-'.substr(md5($defineA->list_description ?? ''), 0, 12);

        $keyForTenantA = sprintf(
            'ledger_define_guide_html:%s:%d:%s:%s',
            $tenantA->id,
            $defineA->id,
            $version,
            app()->getLocale()
        );

        $this->assertTrue(Cache::tags(['auto_links'])->has($keyForTenantA));

        $tenantB = Tenant::factory()->create();
        tenancy()->initialize($tenantB);

        $keyForTenantB = sprintf(
            'ledger_define_guide_html:%s:%d:%s:%s',
            $tenantB->id,
            $defineA->id,
            $version,
            app()->getLocale()
        );

        $this->assertFalse(Cache::tags(['auto_links'])->has($keyForTenantB));
    }

    #[Test]
    public function auto_links_tag_flush_invalidates_cached_html(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $define = LedgerDefine::factory()->create(['list_description' => '自動リンク無効化確認用の説明文']);

        // 変換結果には AutoLink 定義由来のアンカーが焼き込まれるため、AutoLinkObserver /
        // LedgerDefineObserver が実行する auto_links タグの flush で変換済み HTML も
        // 破棄され、次回呼び出しで再変換されることを検証する。
        $renderer = \Mockery::mock(MarkdownRenderer::class);
        $renderer->shouldReceive('toHtml')
            ->twice()
            ->andReturn('<p>自動リンク無効化確認用の説明文</p>');
        $this->app->instance(MarkdownRenderer::class, $renderer);

        $service = $this->app->make(LedgerDefineGuideCacheService::class);

        $first = $service->renderDescriptionHtml($define, $tenant->id);

        Cache::tags('auto_links')->flush();

        $second = $service->renderDescriptionHtml($define, $tenant->id);

        $this->assertSame($first, $second);
        $this->assertStringContainsString('自動リンク無効化確認用', $second);
    }
}
