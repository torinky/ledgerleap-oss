<?php

namespace App\Helpers;

/**
 * ファイル名を、一覧の狭い欄で見分けられる長さにする。
 */
final class FilenameHelper
{
    /** 添付の小さい表示で、およそ 2 行に収まる幅。単位は全角 1 文字を 100 とする。 */
    public const TWO_LINES = 2300;

    /** これより長い拡張子は、拡張子として扱わない（名前の中の「.」とみなす）。 */
    private const MAX_EXTENSION_LENGTH = 10;

    /**
     * 幅を超える名前の中央を「…」で省く。先頭、末尾、拡張子は残す。
     *
     * 似た文書は末尾だけが違うことが多いので、末尾を切る省略は使わない。
     */
    public static function shortenMiddle(string $name, int $maxWidth = self::TWO_LINES): string
    {
        // macOS から来た名前は濁点が別の文字になっていることがあるので、見た目の 1 文字ずつに分ける。
        if (! preg_match_all('/\X/u', $name, $matches) || self::width($matches[0]) <= $maxWidth) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && mb_strlen($extension) <= self::MAX_EXTENSION_LENGTH ? '.'.$extension : '';
        preg_match_all('/\X/u', $suffix === '' ? $name : mb_substr($name, 0, -mb_strlen($suffix)), $matches);
        $characters = $matches[0];

        preg_match_all('/\X/u', $suffix, $suffixMatches);
        $rest = $maxWidth - self::width($suffixMatches[0]) - self::width(['…']);
        $tail = self::take(array_reverse($characters), intdiv($rest, 2));
        $head = self::take($characters, $rest - self::width($tail));

        return implode('', $head).'…'.implode('', array_reverse($tail)).$suffix;
    }

    /**
     * 先頭から、幅に収まる分だけを取る。
     *
     * @param  list<string>  $characters
     * @return list<string>
     */
    private static function take(array $characters, int $width): array
    {
        $taken = [];
        foreach ($characters as $character) {
            $width -= self::width([$character]);
            if ($width < 0) {
                break;
            }
            $taken[] = $character;
        }

        return $taken;
    }

    /**
     * @param  list<string>  $characters
     */
    private static function width(array $characters): int
    {
        return array_sum(array_map(fn (string $c) => strlen($c) === 1 ? 55 : 100, $characters));
    }
}
