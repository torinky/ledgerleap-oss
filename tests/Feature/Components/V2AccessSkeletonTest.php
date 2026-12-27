<?php

namespace Tests\Feature\Components;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * アクセスと権限タブの読み込み待ちの骨組み（x-v2.access-skeleton）。
 * タブを開いてから本物が描かれるまでの間、本物と同じ 2 列の形を出す。
 */
class V2AccessSkeletonTest extends TestCase
{
    #[Test]
    public function 骨組みは本物と同じ形で出て_読み上げ用の読み込み中を持つ(): void
    {
        $html = $this->blade('<x-v2.access-skeleton />')->__toString();

        $this->assertStringContainsString('data-ll-access-skeleton', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString(__('ledger.v2_grid.records_loading'), $html);
        // 骨組みの本体は読み上げから外す（読み込み中の 1 文だけを読ませる）。
        $this->assertStringContainsString('aria-hidden="true"', $html);
        // 広い幅は 2 列（左が情報オーナーの 3 段、右が読める範囲）。段の間は本物と同じ pb-9（番号の丸をつなぐ線つき）。
        $this->assertStringContainsString('@min-[840px]:grid-cols-2', $html);
        $this->assertStringContainsString('pb-9', $html);
        $this->assertSame(3, substr_count($html, 'grid grid-cols-[1.75rem_minmax(0,1fr)]'));
    }

    #[Test]
    public function 骨組みには実在の名前やメールを出さない(): void
    {
        $html = $this->blade('<x-v2.access-skeleton />')->__toString();

        $this->assertStringNotContainsString('@', strip_tags(preg_replace('/<[^>]+>/', '', $html)));
        $this->assertStringNotContainsString('example', $html);
    }
}
