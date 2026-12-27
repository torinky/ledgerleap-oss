<?php

namespace Tests\Feature\Components;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 詳細画面のタブの読み込み待ち。3 つの骨組みは同じ部品（.ll-skeleton、濃い列名の行）で描き、読み上げには「読み込み中」だけを渡す。
 */
class V2TabSkeletonsTest extends TestCase
{
    #[Test]
    public function 関連レコードと履歴の骨組みは同じ部品で描かれ_読み上げを持つ(): void
    {
        foreach (['<x-v2.related-skeleton />' => 'data-ll-related-skeleton', '<x-v2.tab-skeleton />' => 'data-ll-tab-skeleton'] as $tag => $marker) {
            $html = $this->blade($tag)->__toString();
            $this->assertStringContainsString($marker, $html);
            $this->assertStringContainsString('role="status"', $html);
            $this->assertStringContainsString(__('ledger.v2_grid.records_loading'), $html);
            $this->assertStringContainsString('aria-hidden="true"', $html);
            $this->assertStringContainsString('ll-skeleton', $html);
            $this->assertStringContainsString('bg-base-300', $html, '列名の行は本物と同じく 1 段濃い');
        }
    }

    #[Test]
    public function 関連レコードの骨組みは群の面で囲む(): void
    {
        $html = $this->blade('<x-v2.related-skeleton />')->__toString();

        $this->assertSame(2, substr_count($html, 'rounded-box border border-base-300 bg-base-200 p-4'));
    }
}
