<?php

namespace Tests\Unit\Services\Ledger;

use App\Models\ColumnDefine;
use App\Services\AutoLinkService;
use App\Services\Ledger\ColumnHtmlService;
use App\Services\Util\HtmlProcessorService;
use Mockery;
use Spatie\LaravelMarkdown\MarkdownRenderer;
use Tests\TestCase;

/**
 * 新一覧のセルの出し分け（#514）。variant=v2 のときだけ、select が淡いバッジ、担当者がアバターになる。
 * 既定（variant なし）は旧一覧と詳細の従来の描画のままであることを固定する。
 */
class ColumnHtmlServiceVariantTest extends TestCase
{
    protected bool $tenancy = true;

    private function service(): ColumnHtmlService
    {
        $autoLink = Mockery::mock(AutoLinkService::class);
        $autoLink->shouldReceive('convert')->andReturnUsing(fn ($html) => $html);

        $markdown = Mockery::mock(MarkdownRenderer::class);
        $htmlProcessor = Mockery::mock(HtmlProcessorService::class);

        return new ColumnHtmlService($autoLink, $markdown, $htmlProcessor);
    }

    private function define(string $type, int $id): ColumnDefine
    {
        return new ColumnDefine([
            'id' => $id,
            'name' => $type,
            'type' => $type,
            'order' => 1,
            'options' => [],
            'required' => false,
            'unique' => false,
            'sort_index' => null,
            'hint' => null,
            'file' => [],
            'display_level' => 3,
            'group' => null,
        ]);
    }

    public function test_default_select_keeps_the_outline_badge(): void
    {
        $html = (string) $this->service()->show($this->define('select', 11), 'A');

        $this->assertStringContainsString('badge-outline', $html);
        $this->assertStringNotContainsString('ll-v2-sel', $html);
    }

    public function test_v2_select_uses_the_faint_badge(): void
    {
        $html = (string) $this->service()->setVariant('v2')->show($this->define('select', 11), 'A');

        $this->assertStringContainsString('ll-v2-sel', $html);
        $this->assertStringNotContainsString('badge-outline', $html);
    }

    public function test_v2_user_name_renders_the_avatar_and_the_name(): void
    {
        $html = (string) $this->service()->setVariant('v2')->show($this->define('user_name', 12), '山田 太郎');

        $this->assertStringContainsString('ll-v2-av', $html);
        $this->assertStringContainsString('山', $html);
        $this->assertStringContainsString('山田 太郎', $html);
    }

    public function test_v2_user_name_splits_multiple_names_into_avatars(): void
    {
        $html = (string) $this->service()->setVariant('v2')->show($this->define('user_name', 12), '山田 太郎, 佐藤 花子');

        $this->assertSame(2, substr_count($html, 'll-v2-av'));
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_v2_date_adds_the_japanese_era_in_parentheses(): void
    {
        $html = (string) $this->service()->setVariant('v2')->show($this->define('YMD', 12), '2025-10-01');

        $this->assertStringContainsString('2025-10-01', $html);
        $this->assertStringContainsString('data-ll-wareki>(R7)<', $html);
    }

    public function test_v2_date_follows_the_era_boundaries(): void
    {
        $service = fn (string $date) => (string) $this->service()->setVariant('v2')->show($this->define('YMD', 12), $date);

        $this->assertStringContainsString('(R1)', $service('2019-05-01'));
        $this->assertStringContainsString('(H31)', $service('2019-04-30'));
        $this->assertStringContainsString('(H1)', $service('1989-01-08'));
        $this->assertStringContainsString('(S64)', $service('1989-01-07'));
    }

    public function test_v2_date_with_a_time_and_an_unreadable_value(): void
    {
        $withTime = (string) $this->service()->setVariant('v2')->show($this->define('YMD', 12), '2025-10-01 09:30');
        $this->assertStringContainsString('2025-10-01 09:30', $withTime);
        $this->assertStringContainsString('(R7)', $withTime);

        // 読み取れない値は、和暦を付けずにそのまま出す。
        $broken = (string) $this->service()->setVariant('v2')->show($this->define('YMD', 12), '不明');
        $this->assertStringContainsString('不明', $broken);
        $this->assertStringNotContainsString('data-ll-wareki', $broken);
    }

    public function test_default_date_keeps_the_plain_text_for_the_old_list(): void
    {
        $html = (string) $this->service()->show($this->define('YMD', 12), '2025-10-01');

        $this->assertStringContainsString('2025-10-01', $html);
        $this->assertStringNotContainsString('data-ll-wareki', $html);
    }

    public function test_v2_multi_value_uses_small_faint_badges_that_wrap_and_default_keeps_the_old_ones(): void
    {
        $old = (string) $this->service()->show($this->define('chk', 12), ['a', 'b']);
        $this->assertStringContainsString('badge-outline', $old);

        $html = (string) $this->service()->setVariant('v2')->show($this->define('chk', 12), ['a', 'b']);
        $this->assertStringContainsString('flex flex-wrap', $html);
        $this->assertStringContainsString('badge-sm ll-v2-sel', $html);
        $this->assertStringNotContainsString('badge-outline', $html);
        $this->assertStringNotContainsString('badge-lg', $html);
    }
}
