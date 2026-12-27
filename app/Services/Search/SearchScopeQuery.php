<?php

namespace App\Services\Search;

use Illuminate\Support\Str;

/**
 * 検索文字列を、全文検索のキーワードと検索範囲のトークンへ分解する（ADD-20b / Issue #360）。
 *
 * 設計 `内部の設計メモ` §4。
 *
 * | 記法 | 意味 |
 * |---|---|
 * | `#営業部 #月次` | AND（既定） |
 * | `#月次\|#週次` | OR |
 * | `#月次 OR #週次` | OR（同義） |
 * | `-#完了` | 除外 |
 * | `#"[DEMO] 営業日報"` | 空白を含む名前を 1 つのトークンとして指す |
 *
 * 括弧は採らない。`|` を「隣接する同種トークンだけを結ぶ、結合の強い演算子」と定義することで、
 * `#a|#b #c` は「a または b、かつ c」と一意に読める。優先順位を覚える負担が facet 検索の
 * 利得を上回るため、Elasticsearch 式の `( )` は導入しない。
 *
 * 引用符は `#` トークンのためだけの記法である。素の語は今までどおり空白で切る（Issue #419）。
 * 検索範囲の一致を完全一致にした以上、「[DEMO] 営業日報」のように空白を含む名前を
 * 一語として指す手段が要る。`"` を語句のまとまりに使うことは Elasticsearch の
 * `simple_query_string` の `PHRASE` フラグと Gmail の `"…"` に一致する。
 * 語句のまとまりを表す記号であって、`( )` のような優先順位の記号ではない。
 *
 * トークンは文字列であってオブジェクトを指さない。同じ語がフォルダ名にもタグ名にも一致すれば
 * 両方に当たる（設計 §1、§6）。
 */
final class SearchScopeQuery
{
    /**
     * @param  array<int, string>  $keywords  全文検索へ渡す素の語
     * @param  array<int, array<int, string>>  $scopeGroups  AND で結ぶ OR グループの並び
     * @param  array<int, string>  $excluded  除外するトークン
     */
    private function __construct(
        public readonly array $keywords,
        public readonly array $scopeGroups,
        public readonly array $excluded,
    ) {}

    public static function parse(?string $search): self
    {
        $words = self::tokenize(self::normalize((string) $search));

        $keywords = [];
        $scopeGroups = [];
        $excluded = [];
        $pendingOr = false;

        foreach ($words as $word) {
            // `OR` キーワードは直前と直後のトークンを結ぶ。Gmail と同じ扱い。
            if (mb_strtoupper($word) === 'OR') {
                $pendingOr = true;

                continue;
            }

            if (Str::startsWith($word, ['-#', '-＃'])) {
                foreach (self::splitAlternatives(mb_substr($word, 1)) as $token) {
                    $excluded[] = $token;
                }
                $pendingOr = false;

                continue;
            }

            if (Str::startsWith($word, ['#', '＃'])) {
                $group = self::splitAlternatives($word);

                if ($group === []) {
                    $pendingOr = false;

                    continue;
                }

                if ($pendingOr && $scopeGroups !== []) {
                    $last = array_pop($scopeGroups);
                    $scopeGroups[] = array_values(array_unique(array_merge($last, $group)));
                } else {
                    $scopeGroups[] = $group;
                }

                $pendingOr = false;

                continue;
            }

            // 引用は `#` トークンのための記法である。素の語は今までどおり空白で切る。
            foreach (preg_split('/\s+/u', $word) ?: [] as $piece) {
                if ($piece !== '') {
                    $keywords[] = $piece;
                }
            }

            $pendingOr = false;
        }

        return new self(
            array_values(array_unique($keywords)),
            $scopeGroups,
            array_values(array_unique($excluded)),
        );
    }

    /**
     * 検索文字列を語へ切る。引用符で囲んだ部分は空白を含んでも 1 語として保つ。
     *
     * `SearchContext::extractKeywordsAndTags()` も本メソッドを通す。切り出しの規則が
     * 二つあると、`#"[DEMO] 営業日報"` の後半が本文の検索語として残り、打っていない語で
     * 結果が絞られる（Issue #419）。
     *
     * @return array<int, string>
     */
    public static function tokenize(string $text): array
    {
        // 引用符が閉じていないときは末尾までを一語として扱う。
        if (mb_substr_count($text, '"') % 2 === 1) {
            $text .= '"';
        }

        preg_match_all('/(?:[^\s"]|"[^"]*")+/u', $text, $matches);

        return array_values(array_filter($matches[0] ?? [], 'strlen'));
    }

    /**
     * 検索範囲のトークンが 1 つでもあるか。
     */
    public function hasScope(): bool
    {
        return $this->scopeGroups !== [] || $this->excluded !== [];
    }

    /**
     * AND / OR / 除外を通した、平坦なトークン一覧。バッジ表示に使う。
     *
     * @return array<int, string>
     */
    public function allTokens(): array
    {
        return array_values(array_unique(array_merge(
            ...array_merge($this->scopeGroups, [$this->excluded])
        )));
    }

    /**
     * トークンを 1 つ足した検索文字列を返す。置換ではなく追加する（設計 §2、W-2）。
     *
     * 置換にすると利用者が打った素の語による本文検索が消え、「絞る」と言いながら結果が
     * 増える場合すら生じる。追加なら既定が AND であるため必ず狭まる。
     */
    public static function addToken(?string $search, string $label): string
    {
        $current = self::normalize((string) $search);
        $token = self::normalize($label);

        if ($token === '') {
            return $current;
        }

        // 同じ語が既に入っているかは、文字列ではなく解釈した結果で判定する。
        // 引用の有無で見た目が変わっても同じトークンだからである。
        if (in_array($token, self::parse($current)->allTokens(), true)) {
            return $current;
        }

        $words = self::tokenize($current);
        $words[] = '#'.self::quoteIfNeeded($token);

        return implode(' ', $words);
    }

    /**
     * トークンを 1 つ外した検索文字列を返す（設計 §6 リセットの 3 層、チップの ×）。
     *
     * 同名が複数種にまたがるとき、× はトークンごと消す。トークンが文字列である以上、
     * 「フォルダ名としての営業だけを外す」をクエリ文字列で表せないためである（設計 §6 (a)）。
     * 開発データでの同名重複は 0% であり、例外的な事象として扱う。
     */
    public static function removeToken(?string $search, string $label): string
    {
        $target = self::normalize($label);
        $words = self::tokenize(self::normalize((string) $search));

        $kept = [];

        foreach ($words as $word) {
            if (mb_strtoupper($word) === 'OR') {
                continue;
            }

            $bare = ltrim($word, '-');

            if (! Str::startsWith($bare, ['#', '＃'])) {
                $kept[] = $word;

                continue;
            }

            $remaining = array_values(array_filter(
                self::splitAlternatives($bare),
                fn (string $token) => $token !== $target
            ));

            if ($remaining === []) {
                continue;
            }

            $prefix = str_starts_with($word, '-') ? '-' : '';
            $kept[] = $prefix.implode('|', array_map(
                fn (string $t) => '#'.self::quoteIfNeeded($t),
                $remaining
            ));
        }

        return implode(' ', $kept);
    }

    /**
     * 複数のトークンをまとめて外す（グループの ×。種類ごとの解除）。
     *
     * @param  array<int, string>  $labels
     */
    public static function removeTokens(?string $search, array $labels): string
    {
        $result = (string) $search;

        foreach ($labels as $label) {
            $result = self::removeToken($result, $label);
        }

        return $result;
    }

    /**
     * `#a|#b` / `#a|b` を ['a', 'b'] へ分解する。先頭の `#` と囲みの引用符は落とす。
     *
     * `SearchContext` も `#` トークンからタグ名を取り出すために使う。
     *
     * @return array<int, string>
     */
    public static function splitAlternatives(string $word): array
    {
        // 引用符の内側にある `|` では切らない。名前そのものに `|` を含む場合を壊さないため。
        $parts = preg_split('/[|｜](?=(?:[^"]*"[^"]*")*[^"]*$)/u', $word) ?: [];

        $tokens = [];

        foreach ($parts as $part) {
            $token = self::unquote(trim(ltrim($part, '#＃')));

            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * 空白や `|` を含む名前を引用符で包む。含まないものはそのまま返す。
     *
     * 名前そのものに `"` が含まれる場合は落とす。入れ子の引用を表す記法を持たないためである。
     */
    private static function quoteIfNeeded(string $token): string
    {
        if (preg_match('/[\s|｜"]/u', $token) !== 1) {
            return $token;
        }

        return '"'.str_replace('"', '', $token).'"';
    }

    /**
     * 囲みの引用符を外す。囲まれていない文字列はそのまま返す。
     */
    private static function unquote(string $value): string
    {
        if (mb_strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return trim(mb_substr($value, 1, mb_strlen($value) - 2));
        }

        return $value;
    }

    /**
     * `SearchContext::normalizeSearch()` と同じ正規化。
     */
    private static function normalize(string $value): string
    {
        return self::normalizeName($value);
    }

    /**
     * 名前の照合に使う正規化。全角と半角の揺れを吸収する。
     *
     * `SearchScopeCandidateService` も本メソッドを通す。正規化の規則が二つあると、
     * 絞り込みに使った規則と強調表示に使った規則がずれ、当たっていない名前が光る
     * （Issue #419 後続）。同じ実装が 2 クラスに重複していたのをここへ畳んだ。
     */
    public static function normalizeName(string $value): string
    {
        $text = mb_convert_kana($value, 'asKV', 'UTF-8');

        return preg_replace('/\s+/u', ' ', trim($text)) ?? '';
    }

    /**
     * 名前が検索範囲のトークンに当たるか。絞り込みと強調表示で同じ規則を使う。
     *
     * 正規化の当て方が完全一致と部分一致で非対称なのは、既存の
     * `SearchScopeCandidateService::matches()` / `matchesExactly()` の振る舞いを
     * そのまま写しているためである。対称に「直す」と候補提示の当たり方が変わり、
     * #419 の「候補提示側は変更しない」に反する。
     *
     * @param  bool  $partialMatch  false（既定）なら名前がぴったり一致したときだけ真
     */
    public static function matchesName(string $label, string $token, bool $partialMatch = false): bool
    {
        if (trim($token) === '') {
            return false;
        }

        if ($partialMatch) {
            return mb_stripos(self::normalizeName($label), $token) !== false;
        }

        return mb_strtolower(self::normalizeName($label)) === mb_strtolower(self::normalizeName($token));
    }
}
