<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 必須の印の棒の色が、コントラストの感度が落ちた利用者にも読めるかを確かめる（WCAG 1.4.11）。
 *
 * 棒は色に加えて形と太さと文でも示すが、色自体が背景との 3:1 を下回ると棒が見えない。
 * 2026-10-12 に橙を #e69f00 から #c07d00 に落としたのは、ライトテーマで 2.25:1 だったためである。
 * 同じ後退を止めるために、CSS の変数を読んで比を計算する。
 */
class LedgerFormV2ColorContrastTest extends TestCase
{
    /** WCAG 1.4.11 が非文字の要素に求めるコントラストの比。 */
    private const MINIMUM_RATIO = 3.0;

    /**
     * 棒が乗るカードの背景。ライトは corporate の base-100（白）、
     * ダークは coffee の base-100（oklch(24% 0.023 329.708) を 16 進にしたもの）。
     */
    private const CARD_BACKGROUNDS = ['#ffffff', '#261b25'];

    #[Test]
    public function the_three_bar_colors_keep_the_minimum_contrast_on_both_themes(): void
    {
        $css = file_get_contents(base_path('resources/css/ledger-form-v2.css'));
        $this->assertNotFalse($css);

        preg_match_all('/--ll-req-(todo|done|err):\s*(#[0-9a-fA-F]{6})/', $css, $matches, PREG_SET_ORDER);
        $this->assertCount(3, $matches, '必須の棒の色の変数（--ll-req-todo、--ll-req-done、--ll-req-err）が 3 つ見つかること');

        foreach ($matches as [, $state, $color]) {
            foreach (self::CARD_BACKGROUNDS as $background) {
                $ratio = $this->contrastRatio($color, $background);
                $this->assertGreaterThanOrEqual(
                    self::MINIMUM_RATIO,
                    $ratio,
                    sprintf('%s の棒（%s）は背景 %s に対して %.2f:1 で、%.1f:1 に届かない', $state, $color, $background, $ratio, self::MINIMUM_RATIO),
                );
            }
        }
    }

    /** WCAG 2.x の相対輝度。 */
    private function relativeLuminance(string $hex): float
    {
        $channels = array_map(
            fn (string $channel): float => hexdec($channel) / 255,
            str_split(ltrim($hex, '#'), 2),
        );
        $linear = array_map(
            fn (float $channel): float => $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4,
            $channels,
        );

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    private function contrastRatio(string $a, string $b): float
    {
        $first = $this->relativeLuminance($a);
        $second = $this->relativeLuminance($b);

        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }
}
