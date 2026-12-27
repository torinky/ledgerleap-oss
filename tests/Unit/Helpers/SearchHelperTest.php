<?php

namespace Tests\Unit\Helpers;

use App\Helpers\SearchHelper;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SearchHelperTest extends TestCase
{
    #[Test]
    public function it_returns_empty_for_null_or_empty_input(): void
    {
        $this->assertSame('', SearchHelper::normalizeQuery(null));
        $this->assertSame('', SearchHelper::normalizeQuery(''));
    }

    #[Test]
    public function it_converts_fullwidth_digits_to_halfwidth(): void
    {
        $this->assertSame('12345', SearchHelper::normalizeQuery('１２３４５'));
    }

    #[Test]
    public function it_converts_fullwidth_ascii_letters_to_halfwidth(): void
    {
        $this->assertSame('abcXYZ', SearchHelper::normalizeQuery('ａｂｃＸＹＺ'));
    }

    #[Test]
    public function it_converts_fullwidth_symbols_to_halfwidth(): void
    {
        $this->assertSame('A-B/C_D.E', SearchHelper::normalizeQuery('Ａ-Ｂ/Ｃ_Ｄ.Ｅ'));
    }

    #[Test]
    public function it_converts_fullwidth_space_to_halfwidth_space(): void
    {
        // 全角スペース (U+3000) を半角スペースへ
        $this->assertSame('hello world', SearchHelper::normalizeQuery('hello　world'));
    }

    #[Test]
    public function it_preserves_japanese_characters(): void
    {
        $this->assertSame('部品 を 交換', SearchHelper::normalizeQuery('部品 を 交換'));
        $this->assertSame('東京', SearchHelper::normalizeQuery('東京'));
    }

    #[Test]
    public function it_preserves_trailing_whitespace_for_word_separator(): void
    {
        // 単語区切りのための末尾スペースは保持される
        // (trim が必要な呼び出し側は `trimSearch()` を併用する)
        $this->assertSame('部品 ', SearchHelper::normalizeQuery('部品 '));
        $this->assertSame('部品  交換', SearchHelper::normalizeQuery('部品  交換'));
    }

    #[Test]
    public function it_preserves_leading_whitespace_for_typing_state(): void
    {
        // 先頭スペースもユーザの途中入力状態を壊さないよう保持
        $this->assertSame(' hello', SearchHelper::normalizeQuery(' hello'));
    }

    #[Test]
    public function trim_search_removes_leading_and_trailing_whitespace(): void
    {
        $this->assertSame('hello', SearchHelper::trimSearch('  hello  '));
        $this->assertSame('hello', SearchHelper::trimSearch("\u{3000}hello\u{3000}"));
        $this->assertSame('部品', SearchHelper::trimSearch('  部品  '));
        // 内部のスペースは保持される
        $this->assertSame('hello world', SearchHelper::trimSearch('  hello world  '));
    }

    #[Test]
    public function trim_search_does_not_corrupt_utf8_starting_with_e3_byte(): void
    {
        // U+3000 (全角スペース) の UTF-8 バイト列は E3 80 80。
        // trim() の charlist はバイト単位でマッチするため、E3 から始まる
        // ひらがな・カタカナ等を渡すと先頭バイトが誤って剥ぎ取られ、
        // 不正な UTF-8 に破損する回帰バグがあった (preg_split が false を返す)。
        $this->assertSame('ええええ', SearchHelper::trimSearch('ええええ'));
        $this->assertSame('ああ', SearchHelper::trimSearch('ああ'));
        $this->assertTrue(mb_check_encoding(SearchHelper::trimSearch('ええええ'), 'UTF-8'));
        $this->assertSame('カタカナ', SearchHelper::trimSearch('  カタカナ  '));
    }

    #[Test]
    public function it_handles_mixed_full_and_halfwidth(): void
    {
        $this->assertSame('部品 123', SearchHelper::normalizeQuery('部品 １２３'));
        $this->assertSame('Hello123 部品', SearchHelper::normalizeQuery('Ｈｅｌｌｏ１２３ 部品'));
    }

    #[Test]
    public function it_returns_same_value_for_already_normalized_input(): void
    {
        $this->assertSame('hello world', SearchHelper::normalizeQuery('hello world'));
        $this->assertSame('ABC-123', SearchHelper::normalizeQuery('ABC-123'));
    }

    #[Test]
    public function 完全一致で当たった名前は全体が包まれる(): void
    {
        $html = SearchHelper::highlightScopeName('日報', ['日報']);

        $this->assertStringContainsString('<mark data-scope-hit', $html);
        $this->assertStringContainsString('>日報</mark>', $html);
    }

    #[Test]
    public function 完全一致で当たらない名前は包まれない(): void
    {
        // ここが本題。部分文字列で光らせると、絞り込んでいない名前が光る（Issue #419）
        $html = SearchHelper::highlightScopeName('[DEMO] 営業日報', ['日報']);

        $this->assertStringNotContainsString('<mark', $html);
        $this->assertStringContainsString('営業日報', $html);
    }

    #[Test]
    public function 部分一致では当たった部分だけが包まれる(): void
    {
        $html = SearchHelper::highlightScopeName('[DEMO] 営業日報', ['日報'], partialMatch: true);

        $this->assertStringContainsString('<mark data-scope-hit', $html);
        $this->assertStringContainsString('営業<mark', $html);
    }

    #[Test]
    public function 名前は必ずエスケープされる(): void
    {
        $html = SearchHelper::highlightScopeName('<script>alert(1)</script>', ['日報']);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    #[Test]
    public function トークンが空なら素のエスケープ済み文字列を返す(): void
    {
        $this->assertSame('日報', SearchHelper::highlightScopeName('日報', []));
        $this->assertSame('', SearchHelper::highlightScopeName(null, ['日報']));
    }
}
