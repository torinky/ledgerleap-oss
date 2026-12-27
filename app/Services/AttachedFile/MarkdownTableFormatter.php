<?php

namespace App\Services\AttachedFile;

use Dom\Element;
use Dom\HTMLDocument;
use Throwable;

/**
 * 抽出結果 Markdown に含まれる HTML テーブルを、GFM のパイプ記法へ変換する。
 *
 * MinerU は Markdown 出力の中にテーブルを HTML で書き出す。
 * 保存値はその形のまま残し、読み出し側でこのクラスを通して表記を選ぶ。
 * 判断の根拠は 内部の設計メモ にある。
 */
class MarkdownTableFormatter
{
    /** 抽出バックエンドの出力をそのまま使う。 */
    public const FORMAT_HTML = 'html';

    /** HTML テーブルを GFM のパイプ記法へ変換する。 */
    public const FORMAT_PIPE = 'pipe';

    /** 上のセルから縦に結合された後続セルに置く記号。MultiMarkdown の記法に合わせる。 */
    private const CONTINUATION_UP = '^';

    /** 左のセルから横に結合された後続セルに置く記号。 */
    private const CONTINUATION_LEFT = '<';

    /** colspan / rowspan の上限。壊れた抽出値による resource exhaustion を防ぐ。 */
    private const MAX_SPAN = 1000;

    /**
     * 表記の指定を既知の値へ丸める。
     *
     * 未知の値と null はパイプ記法として扱う。
     */
    public static function normalizeFormat(?string $format): string
    {
        return $format === self::FORMAT_HTML ? self::FORMAT_HTML : self::FORMAT_PIPE;
    }

    /**
     * 指定された表記を Markdown に適用する。
     *
     * html を指定した場合は入力をそのまま返す。
     */
    public function apply(?string $markdown, ?string $format): ?string
    {
        if (! is_string($markdown) || $markdown === '') {
            return $markdown;
        }

        if (self::normalizeFormat($format) === self::FORMAT_HTML) {
            return $markdown;
        }

        return $this->toPipe($markdown);
    }

    /**
     * Markdown 内のすべての HTML テーブルをパイプ記法へ変換する。
     *
     * 変換できないテーブルは元の HTML のまま残す。
     */
    public function toPipe(string $markdown): string
    {
        $converted = preg_replace_callback(
            '#<table\b[^>]*>.*?</table>#is',
            fn (array $matches): string => $this->convertTable($matches[0]) ?? $matches[0],
            $markdown
        );

        return $converted ?? $markdown;
    }

    /**
     * 単一の HTML テーブルをパイプ記法へ変換する。
     *
     * 解析できない場合と入れ子のテーブルを含む場合は null を返す。
     */
    private function convertTable(string $html): ?string
    {
        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        } catch (Throwable) {
            return null;
        }

        // 入れ子のテーブルは行の帰属を判別できないため変換しない。
        if ($document->getElementsByTagName('table')->length > 1) {
            return null;
        }

        $matrix = $this->buildMatrix($document);
        if ($matrix === []) {
            return null;
        }

        $matrix = $this->dropTrailingEmptyColumns($matrix);
        $width = count($matrix[0]);
        if ($width === 0) {
            return null;
        }

        $lines = [];
        foreach ($matrix as $index => $row) {
            $lines[] = '| '.implode(' | ', $row).' |';
            if ($index === 0) {
                $lines[] = '|'.str_repeat(' --- |', $width);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * colspan と rowspan を展開し、矩形の格子を作る。
     *
     * @return array<int, array<int, string>>
     */
    private function buildMatrix(HTMLDocument $document): array
    {
        $grid = [];
        $taken = [];
        $rowIndex = 0;

        foreach ($document->getElementsByTagName('tr') as $tr) {
            $columnIndex = 0;

            foreach ($tr->childNodes as $cell) {
                if (! $cell instanceof Element) {
                    continue;
                }
                if (! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }

                while (isset($taken[$rowIndex][$columnIndex])) {
                    $columnIndex++;
                }

                $colspan = min(self::MAX_SPAN, max(1, (int) ($cell->getAttribute('colspan') ?: 1)));
                $rowspan = min(self::MAX_SPAN, max(1, (int) ($cell->getAttribute('rowspan') ?: 1)));

                for ($i = 0; $i < $rowspan; $i++) {
                    for ($j = 0; $j < $colspan; $j++) {
                        $grid[$rowIndex + $i][$columnIndex + $j] = match (true) {
                            $i === 0 && $j === 0 => $this->cellText($cell),
                            $j > 0 => self::CONTINUATION_LEFT,
                            default => self::CONTINUATION_UP,
                        };
                        $taken[$rowIndex + $i][$columnIndex + $j] = true;
                    }
                }

                $columnIndex += $colspan;
            }

            $rowIndex++;
        }

        if ($grid === []) {
            return [];
        }

        ksort($grid);

        $width = 0;
        foreach ($grid as $row) {
            if ($row !== []) {
                $width = max($width, max(array_keys($row)) + 1);
            }
        }
        if ($width === 0) {
            return [];
        }

        $matrix = [];
        foreach ($grid as $row) {
            $line = [];
            for ($i = 0; $i < $width; $i++) {
                $line[] = $row[$i] ?? '';
            }
            $matrix[] = $line;
        }

        return $matrix;
    }

    /**
     * セルの文字列を取り出し、パイプ記法で安全な形に整える。
     *
     * 改行は <br> に置き換える。パイプ記法のセルは改行を含められないため。
     */
    private function cellText(Element $cell): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $cell->textContent);
        $text = preg_replace('/[ \t\x{00A0}\x{3000}]+/u', ' ', $text) ?? $text;
        $text = trim($text);
        $text = preg_replace('/\s*\n\s*/u', '<br>', $text) ?? $text;

        return str_replace('|', '\\|', $text);
    }

    /**
     * 末尾の空列を落とす。
     *
     * MinerU は実在しない列を出すことがあり、そのまま並べると空欄が続く。
     *
     * @param  array<int, array<int, string>>  $matrix
     * @return array<int, array<int, string>>
     */
    private function dropTrailingEmptyColumns(array $matrix): array
    {
        $width = count($matrix[0]);

        while ($width > 1) {
            $last = $width - 1;

            foreach ($matrix as $row) {
                if ($row[$last] !== '' && $row[$last] !== self::CONTINUATION_LEFT) {
                    return $matrix;
                }
            }

            foreach ($matrix as $index => $row) {
                array_pop($row);
                $matrix[$index] = $row;
            }
            $width--;
        }

        return $matrix;
    }
}
