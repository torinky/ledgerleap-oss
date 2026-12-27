<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Markdown や HTML で書かれた本文を、読む文字だけにする。
 *
 * 見出しや強調の記号と URL は、語の抜き出しと抜粋の両方で、内容ではない文字として混ざる。
 */
class PlainText
{
    /** 1 行にした文。抜粋に使う。 */
    public static function fromMarkdown(string $body): string
    {
        return implode(' ', self::lines($body));
    }

    /**
     * 段落、見出し、箇条書き、表のマスごとに分けた行。
     * 語を抜き出すときは、この単位で区切らないと、となりの行の名詞がつながって 1 語になる。
     *
     * @return list<string>
     */
    public static function lines(string $body): array
    {
        $html = Str::markdown($body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        // 強調などの文中のタグでは文字を離さない
        $html = (string) preg_replace('~</?(?:p|div|h[1-6]|li|ul|ol|table|tr|td|th|br|hr|pre|blockquote)\b~i', "\n$0", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('~(?:https?|ftp)://[^\s　、。「」（）]+~u', "\n", $text);

        return collect(explode("\n", $text))
            ->map(fn (string $line) => trim((string) preg_replace('/[\s　]+/u', ' ', $line)))
            ->filter(fn (string $line) => $line !== '')
            ->values()->all();
    }
}
