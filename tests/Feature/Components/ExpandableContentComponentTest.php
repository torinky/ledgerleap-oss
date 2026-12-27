<?php

namespace Tests\Feature\Components;

use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ExpandableContentComponentTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    public function test_expandable_content_component_renders(): void
    {
        $content = '<p>This is a test content that should be expandable.</p>';

        $view = $this->blade(
            '<x-expandable-content :content="$content" />',
            ['content' => $content]
        );

        // コンポーネントが正しくレンダリングされることを確認
        $view->assertSee('x-data', false);
        $view->assertSee('expanded', false);
        $view->assertSee('x-intersect.once.threshold.10="activate()"', false);
        $view->assertSee('This is a test content that should be expandable.', false);
        $view->assertDontSee('showToggleHint', false);
        $view->assertDontSee('skipMeasurement', false);
    }

    public function test_expandable_content_with_custom_max_height(): void
    {
        $content = '<p>Test content</p>';

        $view = $this->blade(
            '<x-expandable-content :content="$content" max-height="10rem" />',
            ['content' => $content]
        );

        // カスタムの最大高さが適用されていることを確認
        $view->assertSee('10rem', false);
    }

    public function test_expandable_content_includes_show_more_button(): void
    {
        $content = '<p>Test content</p>';

        $view = $this->blade(
            '<x-expandable-content :content="$content" />',
            ['content' => $content]
        );

        // ボタンが含まれていることを確認
        $view->assertSee('btn', false);
        $view->assertSee('chevron', false);
    }

    public function test_expandable_content_short_content_keeps_measurement_based_markup(): void
    {
        $content = '<p>短文セル</p>';

        $view = $this->blade(
            '<x-expandable-content :content="$content" />',
            ['content' => $content]
        );

        $view->assertSee('短文セル', false);
        $view->assertSee('x-show="showToggle"', false);
        $view->assertSee('x-intersect.once.threshold.10="activate()"', false);
        $view->assertDontSee('showToggleHint', false);
        $view->assertDontSee('skipMeasurement', false);
    }

    /**
     * IMP-01c 対策1: コンポーネント本体の出力契約をピン留めするトリップワイヤー。
     *
     * table-row.blade.php は行ループ内の高頻度呼び出し（約90回/リクエスト）のため、
     * 本コンポーネントの出力を直書きで複製している。本体のマークアップを変更する
     * 場合は table-row.blade.php の直書きブロックも同時に更新する必要があり、
     * このテストはその同期漏れを検出する。アサーション内容は
     * RecordsTableQueryTest::it_preserves_expandable_content_markup_after_inlining
     * が行コピー側にピン留めしている連続フラグメントと対になっている。
     */
    public function test_component_markup_matches_the_inlined_copy_contract(): void
    {
        $view = $this->blade(
            '<x-expandable-content :content="$content" max-height="6rem" :observe-resize="true" />',
            ['content' => '<p>契約確認用</p>']
        );

        $view->assertSee(<<<'HTML'
x-data="expandableContent({
    maxHeight: '6rem',
    observeResize: true,
})" x-intersect.once.threshold.10="activate()" class="relative">
HTML, false);
        $view->assertSee('x-ref="content"', false);
        $view->assertSee('class="transition-all duration-500"', false);
        $view->assertSee('x-show="showToggle" @click="toggle()"', false);
    }
}
