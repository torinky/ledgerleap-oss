<?php

namespace Tests\Unit\Services\Vlm;

use App\Services\EmbeddingService;
use App\Services\Vlm\OutputConsensusChecker;
use Illuminate\Support\Facades\Config;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OutputConsensusCheckerTest extends TestCase
{
    /**
     * @param  array<int, array<int, float>>|null  $vectors  embed()が返すベクトル。nullなら呼ばれない想定。
     */
    private function checker(?array $vectors = null): OutputConsensusChecker
    {
        /** @var EmbeddingService&MockInterface $embedding */
        $embedding = Mockery::mock(EmbeddingService::class);

        if ($vectors === null) {
            $embedding->shouldReceive('embed')->never();
        } else {
            $embedding->shouldReceive('embed')->andReturn($vectors);
        }

        return new OutputConsensusChecker($embedding);
    }

    protected function setUp(): void
    {
        parent::setUp();
        // 意味レベル一致度は個別のテストでのみ有効にする
        Config::set('rag.enabled', false);
        Config::set('vlm.quality.consensus_edit_distance_enabled', false);
    }

    // ========================================
    // ngramAgreement — 主指標
    // ========================================

    #[Test]
    public function ngram_agreement_is_one_for_identical_text(): void
    {
        $checker = $this->checker();
        $text = $checker->normalize('請求書 2026年8月分 合計 12,345円');

        $this->assertSame(1.0, $checker->ngramAgreement($text, $text));
    }

    #[Test]
    public function ngram_agreement_is_low_for_completely_different_text(): void
    {
        $checker = $this->checker();

        $agreement = $checker->ngramAgreement(
            $checker->normalize('請求書 株式会社LedgerLeap御中 合計金額1234500円'),
            $checker->normalize('今日は良い天気ですね散歩に行きましょう公園まで三十分')
        );

        $this->assertLessThan(0.2, $agreement);
    }

    #[Test]
    public function ngram_agreement_ignores_block_reordering(): void
    {
        // レイアウト解析器が違えばブロックの読み取り順は食い違う。
        // 順序差は誤読ではないので高い一致度になる必要がある（§2.3）。
        $checker = $this->checker();
        $blocks = ['請求書株式会社御中', '件名システム開発費用', '合計金額1234500円', '支払期日2026年9月30日'];

        $primary = $checker->normalize(implode("\n", $blocks));
        $secondary = $checker->normalize(implode("\n", [$blocks[0], $blocks[2], $blocks[1], $blocks[3]]));

        $this->assertGreaterThan(0.9, $checker->ngramAgreement($primary, $secondary));
    }

    #[Test]
    public function ngram_agreement_ignores_markdown_formatting_difference(): void
    {
        // paddleocr-vl-mlxは素のテキスト行、mineruは見出しと表を含むMarkdownを返す（§1.3）。
        $checker = $this->checker();

        $mineruStyle = $checker->normalize("# 請求書\n\n| 品目 | 金額 |\n|---|---|\n| 設計 | 100 |\n\n![fig](img/1.png)");
        $mlxStyle = $checker->normalize("請求書\n\n品目 金額\n設計 100");

        $this->assertGreaterThan(0.9, $checker->ngramAgreement($mineruStyle, $mlxStyle));
    }

    #[Test]
    public function ngram_agreement_ignores_full_width_half_width_variance(): void
    {
        $checker = $this->checker();

        $agreement = $checker->ngramAgreement(
            $checker->normalize('金額１２３４５円　ﾃｽﾄ項目'),
            $checker->normalize('金額12345円 テスト項目')
        );

        $this->assertSame(1.0, $agreement);
    }

    #[Test]
    public function ngram_agreement_returns_one_for_two_empty_strings(): void
    {
        $this->assertSame(1.0, $this->checker()->ngramAgreement('', ''));
    }

    #[Test]
    public function ngram_agreement_returns_zero_when_one_side_is_empty(): void
    {
        $this->assertSame(0.0, $this->checker()->ngramAgreement('請求書', ''));
    }

    // ========================================
    // charAgreement — 副指標（既定で無効）
    // ========================================

    #[Test]
    public function char_agreement_is_null_when_edit_distance_is_disabled(): void
    {
        $this->assertNull($this->checker()->charAgreement('請求書', '請求書'));
    }

    #[Test]
    public function char_agreement_is_one_for_identical_text_when_enabled(): void
    {
        Config::set('vlm.quality.consensus_edit_distance_enabled', true);

        $this->assertSame(1.0, $this->checker()->charAgreement('請求書2026年8月分', '請求書2026年8月分'));
    }

    #[Test]
    public function char_agreement_clamps_long_text_to_configured_max_chars(): void
    {
        Config::set('vlm.quality.consensus_edit_distance_enabled', true);
        Config::set('vlm.quality.consensus_edit_distance_max_chars', 10);

        // クランプが効いていなければ5000文字同士のDPで数秒かかる。
        $start = microtime(true);
        $agreement = $this->checker()->charAgreement(str_repeat('あ', 5000), str_repeat('あ', 5000));

        $this->assertSame(1.0, $agreement);
        $this->assertLessThan(1.0, microtime(true) - $start);
    }

    // ========================================
    // semanticAgreement
    // ========================================

    #[Test]
    public function semantic_agreement_returns_null_when_rag_is_disabled(): void
    {
        Config::set('rag.enabled', false);

        $this->assertNull($this->checker()->semanticAgreement('本文A', '本文B'));
    }

    #[Test]
    public function semantic_agreement_returns_cosine_similarity_from_embedding_service(): void
    {
        Config::set('rag.enabled', true);

        $checker = $this->checker([[1.0, 0.0], [1.0, 0.0]]);

        $this->assertSame(1.0, $checker->semanticAgreement('本文A', '本文B'));
    }

    #[Test]
    public function semantic_agreement_returns_null_when_embedding_service_fails(): void
    {
        Config::set('rag.enabled', true);

        /** @var EmbeddingService&MockInterface $embedding */
        $embedding = Mockery::mock(EmbeddingService::class);
        $embedding->shouldReceive('embed')->andThrow(new \RuntimeException('service unavailable'));

        $this->assertNull((new OutputConsensusChecker($embedding))->semanticAgreement('本文A', '本文B'));
    }

    #[Test]
    public function semantic_agreement_returns_null_for_empty_text(): void
    {
        Config::set('rag.enabled', true);

        $this->assertNull($this->checker()->semanticAgreement('', '本文B'));
    }

    // ========================================
    // compare
    // ========================================

    #[Test]
    public function compare_flags_low_quality_below_threshold(): void
    {
        Config::set('vlm.quality.consensus_agreement_threshold', 0.6);

        $result = $this->checker()->compare(
            '請求書 株式会社LedgerLeap御中 合計金額1234500円',
            '今日は良い天気ですね散歩に行きましょう公園まで三十分'
        );

        $this->assertTrue($result['low_quality']);
        $this->assertLessThan(0.6, $result['agreement']);
        $this->assertNull($result['char_agreement']);
        $this->assertNull($result['semantic_agreement']);
    }

    #[Test]
    public function compare_does_not_flag_low_quality_above_threshold(): void
    {
        Config::set('vlm.quality.consensus_agreement_threshold', 0.6);

        $result = $this->checker()->compare(
            "# 請求書\n\n| 品目 | 金額 |\n|---|---|\n| 設計 | 100 |",
            "請求書\n\n品目 金額\n設計 100"
        );

        $this->assertFalse($result['low_quality']);
    }
}
