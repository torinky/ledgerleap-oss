<?php

namespace Tests\Unit\Services\AttachedFile;

use App\Services\AttachedFile\MarkdownTableFormatter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarkdownTableFormatterTest extends TestCase
{
    private MarkdownTableFormatter $formatter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formatter = new MarkdownTableFormatter;
    }

    #[Test]
    public function 結合のない表をパイプ記法へ変換する(): void
    {
        $html = '<table><tr><td>見出し1</td><td>見出し2</td></tr><tr><td>値1</td><td>値2</td></tr></table>';

        $this->assertSame(
            "| 見出し1 | 見出し2 |\n| --- | --- |\n| 値1 | 値2 |",
            $this->formatter->toPipe($html)
        );
    }

    #[Test]
    public function colspan_を展開して左向きの記号を置く(): void
    {
        $html = '<table><tr><td colspan="3">内容</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></table>';

        $this->assertStringContainsString('| 内容 | < | < |', $this->formatter->toPipe($html));
    }

    #[Test]
    public function rowspan_を展開して上向きの記号を置く(): void
    {
        $html = '<table><tr><td rowspan="2">縦</td><td>x</td></tr><tr><td>y</td></tr></table>';

        $result = $this->formatter->toPipe($html);

        $this->assertStringContainsString('| 縦 | x |', $result);
        $this->assertStringContainsString('| ^ | y |', $result);
    }

    #[Test]
    public function 縦横の両方から結合された位置は左向きの記号にする(): void
    {
        $html = '<table><tr><td rowspan="2" colspan="2">両</td><td>x</td></tr><tr><td>y</td></tr></table>';

        $result = $this->formatter->toPipe($html);

        $this->assertStringContainsString('| 両 | < | x |', $result);
        $this->assertStringContainsString('| ^ | < | y |', $result);
    }

    #[Test]
    public function 極端に大きい_colspan_や_rowspan_は上限で丸められる(): void
    {
        $html = '<table><tr><td colspan="999999999" rowspan="999999999">壊れた値</td><td>b</td></tr><tr><td>a</td><td>c</td></tr></table>';

        $result = $this->formatter->toPipe($html);

        $this->assertStringContainsString('壊れた値', $result);
        $this->assertStringNotContainsString('<table>', $result);
    }

    #[Test]
    public function 引用符のない属性を解釈する(): void
    {
        $html = '<table><tr><td rowspan=1 colspan=2>結合</td><td>末尾</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></table>';

        $this->assertStringContainsString('| 結合 | < | 末尾 |', $this->formatter->toPipe($html));
    }

    #[Test]
    public function セル内のパイプをエスケープする(): void
    {
        $html = '<table><tr><td>a|b</td></tr></table>';

        $this->assertStringContainsString('| a\\|b |', $this->formatter->toPipe($html));
    }

    #[Test]
    public function セル内の改行を_br_に置き換える(): void
    {
        $html = "<table><tr><td>上\n下</td></tr></table>";

        $this->assertStringContainsString('| 上<br>下 |', $this->formatter->toPipe($html));
    }

    #[Test]
    public function thead_がなくても先頭行をヘッダとして扱う(): void
    {
        $html = '<table><tr><td>h</td></tr><tr><td>v</td></tr></table>';

        $this->assertSame("| h |\n| --- |\n| v |", $this->formatter->toPipe($html));
    }

    #[Test]
    public function thead_と_th_を使った表も変換する(): void
    {
        $html = '<table><thead><tr><th>H</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>';

        $this->assertSame("| H |\n| --- |\n| 1 |", $this->formatter->toPipe($html));
    }

    #[Test]
    public function 末尾の空列を落とす(): void
    {
        $html = '<table><tr><td>a</td><td></td></tr><tr><td>b</td><td></td></tr></table>';

        $this->assertSame("| a |\n| --- |\n| b |", $this->formatter->toPipe($html));
    }

    #[Test]
    public function 空のテーブルは元の_html_を残す(): void
    {
        $html = '<table></table>';

        $this->assertSame($html, $this->formatter->toPipe($html));
    }

    #[Test]
    public function 入れ子のテーブルは変換しない(): void
    {
        $html = '<table><tr><td><table><tr><td>内</td></tr></table></td></tr></table>';

        $this->assertSame($html, $this->formatter->toPipe($html));
    }

    #[Test]
    public function テーブル以外の本文は変えない(): void
    {
        $markdown = "## 見出し\n\n本文\n\n<table><tr><td>a</td></tr></table>\n\n![](images/x.jpg)";

        $result = $this->formatter->toPipe($markdown);

        $this->assertStringContainsString("## 見出し\n\n本文", $result);
        $this->assertStringContainsString('![](images/x.jpg)', $result);
        $this->assertStringNotContainsString('<table>', $result);
    }

    #[Test]
    public function html_を指定した場合は入力をそのまま返す(): void
    {
        $html = '<table><tr><td>a</td></tr></table>';

        $this->assertSame($html, $this->formatter->apply($html, MarkdownTableFormatter::FORMAT_HTML));
    }

    #[Test]
    public function 未知の表記はパイプ記法に丸める(): void
    {
        $this->assertSame(MarkdownTableFormatter::FORMAT_PIPE, MarkdownTableFormatter::normalizeFormat('xml'));
        $this->assertSame(MarkdownTableFormatter::FORMAT_PIPE, MarkdownTableFormatter::normalizeFormat(null));
        $this->assertSame(MarkdownTableFormatter::FORMAT_HTML, MarkdownTableFormatter::normalizeFormat('html'));
    }

    #[Test]
    public function null_と空文字はそのまま返す(): void
    {
        $this->assertNull($this->formatter->apply(null, MarkdownTableFormatter::FORMAT_PIPE));
        $this->assertSame('', $this->formatter->apply('', MarkdownTableFormatter::FORMAT_PIPE));
    }
}
