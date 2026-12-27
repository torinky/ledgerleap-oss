<?php

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Mroonga の MATCH ... AGAINST を組み立てる唯一の窓口（#479）。
 *
 * 計画 `内部の設計メモ` §2.4 のとおり、
 * MATCH の文字列はここでしか組み立てない。AGAINST の値は必ず `whereRaw` のバインドで渡し、
 * SQL 文字列へ直接埋め込まない（`scopeContentsFilter()` の SQL インジェクションもここで塞ぐ）。
 *
 * スプリント2で、構文を Groonga のスクリプト構文（`query()`）に切り替えた（計画 §2.2、§2.3）。
 * 呼び出し側が渡す `$indexColumns` は、以前は MATCH の対象カラム（`content` など）だったが、
 * いまは Mroonga が内部で付ける全文索引の名前（`{表名}#{索引名}.index`、計画 §2.6）である。
 * `Ledger::FULLTEXT_INDEX_COLUMNS` / `SearchQueryWord::FULLTEXT_INDEX_COLUMNS` を渡す。
 *
 * 公開する4関数の意味（計画 §3 の表）は変えてはならない。内部の組み立て方だけが
 * スプリント間で変わる。#484 で、経路の OR を括弧で書く `whereAnyPath()` を足した。
 */
final class MroongaQuery
{
    /**
     * 索引列の名前（`{表名}#{索引名}.index`）から、MATCH() へ渡す実カラム名を決める表。
     *
     * MATCH() の対象は、照合先の表が持つ全文索引付きカラムであれば何でもよい
     * （実際の照合対象は `query()` の第1引数である索引列の名前で決まる。計画 §3 スプリント2の2）。
     * SQL のエイリアス（`sqw` 等）に依存しないよう、あえて非修飾のカラム名だけを使う
     * （2026-09-26 にテスト DB で `MATCH(word)` と `MATCH(sqw.word)` が同じ結果になることを確認済み）。
     *
     * @var array<string, string>
     */
    private const MATCH_COLUMN_BY_TABLE = [
        'ledgers' => 'content',
        'search_query_words' => 'word',
    ];

    /**
     * 利用者の入力を検索語へ分割する。
     *
     * 計画 §3：`/[\s,]+/u` で分割し、空要素を除いた語の配列を返す。
     *
     * @return array<int, string>
     */
    public static function splitTerms(string $input): array
    {
        $parts = preg_split('/[\s,]+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : array_values($parts);
    }

    /**
     * どれかの語が、どれかの索引列に含まれる条件を足す。
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<int, string>  $terms
     * @param  array<int, string>  $indexColumns  Mroongaの索引列の名前（計画 §2.6）
     */
    public static function whereAnyTerm($query, array $terms, array $indexColumns): void
    {
        $terms = self::normalizeTerms($terms);

        if ($terms === [] || $indexColumns === []) {
            return;
        }

        $against = self::buildQueryFunction($indexColumns, self::buildOrQueryText($terms));

        self::applyMatch($query, $indexColumns, $against);
    }

    /**
     * どれかの経路を満たす条件を、1つの MATCH で足す（#484）。
     *
     * 経路は語群の AND、語群は語の OR である。
     * `[[['発注する', 'オーダーY']], [['発注', '注文']]]` は
     * `(("発注する" OR "オーダーY")) OR (("発注" OR "注文"))` になる。
     *
     * 経路どうしを SQL の OR でつなぐと全文索引を使わない OR に戻るため（#479）、
     * 1つの `query()` の中に括弧で書く。Groonga の検索式は括弧を省くと左から順に結合されるので、
     * 語群も経路も常に括弧で包む。語群の AND は空白で書く（#484 本文の実測 Q2）。
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<int, array<int, array<int, string>>>  $paths  経路 > 語群 > 語
     * @param  array<int, string>  $indexColumns
     */
    public static function whereAnyPath($query, array $paths, array $indexColumns): void
    {
        $pathTexts = [];

        foreach ($paths as $groups) {
            $groupTexts = [];

            foreach ($groups as $terms) {
                $terms = self::normalizeTerms($terms);

                // 語群は AND の必須項である。空の語群を黙って外すと経路が広がるので、経路ごと捨てる。
                if ($terms === []) {
                    $groupTexts = [];

                    break;
                }

                $groupTexts[] = '('.self::buildOrQueryText($terms).')';
            }

            if ($groupTexts !== []) {
                $pathTexts[] = '('.implode(' ', $groupTexts).')';
            }
        }

        if ($pathTexts === [] || $indexColumns === []) {
            return;
        }

        $against = self::buildQueryFunction($indexColumns, implode(' OR ', $pathTexts));

        self::applyMatch($query, $indexColumns, $against);
    }

    /**
     * 語が、各索引列の区画 `$columnId` に含まれる条件を足す。
     *
     * 区画番号は台帳の列 ID と一致し、0始まりのまま `query()` の `[n]` に渡す
     * （計画 §2.2。`*W` の1始まりへの変換はスプリント1限りだった）。
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<int, string>  $indexColumns
     */
    public static function whereTermInSection($query, string $term, int $columnId, array $indexColumns): void
    {
        $term = trim($term);

        if ($term === '' || $indexColumns === []) {
            return;
        }

        $sectionedColumns = array_map(
            static fn (string $column) => $column.'['.$columnId.']',
            $indexColumns
        );

        $against = self::buildQueryFunction($sectionedColumns, self::quoteTerm($term));

        self::applyMatch($query, $indexColumns, $against);
    }

    /**
     * どの語も、どの索引列にも含まれない条件を足す。
     *
     * `all_records() &! query(...)`（計画 §2.2, §3 スプリント2の2）。
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<int, string>  $terms
     * @param  array<int, string>  $indexColumns
     */
    public static function whereNoTerm($query, array $terms, array $indexColumns): void
    {
        $terms = self::normalizeTerms($terms);

        if ($terms === [] || $indexColumns === []) {
            return;
        }

        $against = 'all_records() &! '.self::buildQueryFunction($indexColumns, self::buildOrQueryText($terms));

        self::applyMatch($query, $indexColumns, $against);
    }

    /**
     * Groonga の `select` コマンドの文字列を組み立てる（`mroonga_command()` に渡す）。
     *
     * 件数だけを速く知りたい口（所属しないスペースの件数、#472）のために、SQL の MATCH を通さず Groonga へ直接問う。
     * 実測（50 万件、全件に当たる語）: SQL の GROUP BY は 10.5 s、Groonga の drilldown は 1.7 s（#472 の記録）。
     * 語は `quoteTerm()` の 1 段目で囲み、続けてコマンドの引数の引用（`\` と `'` のエスケープ）を通す。
     * 利用者の入力は `--query` と `--filter` の値にだけ入り、コマンドの構造を変えられない。
     *
     * @param  array<int, string>  $terms  空でない語の配列（OR で結ぶ）
     * @param  array<int, string>  $matchColumns  物理列名（索引名ではない）。例: `content`
     * @param  array<string, string|int>  $options  `--` を除いた引数名 => 値。値は文字列なら引用して渡す
     */
    public static function groongaSelect(string $table, array $terms, array $matchColumns, array $options): string
    {
        $terms = self::normalizeTerms($terms);

        if ($terms === []) {
            throw new RuntimeException('MroongaQuery::groongaSelect: 語が空');
        }

        return self::groongaCommand($table, $matchColumns, self::buildOrQueryText($terms), $options);
    }

    /**
     * 語の 2 つ組をすべて作り、`("語1" "語2") OR ("語1" "語3") …` の検索式にして Groonga の `select` を組む（#676 U3）。
     * 2 つ組の中は空白（AND）、組と組は OR。組は必ず括弧で包む。語は 2 つ以上いる。
     *
     * @param  array<int, string>  $words
     * @param  array<int, string>  $matchColumns  物理列名
     * @param  array<string, string|int>  $options  {@see self::groongaSelect()}
     */
    public static function groongaSelectPairs(string $table, array $words, array $matchColumns, array $options): string
    {
        $words = array_values(self::normalizeTerms($words));

        if (count($words) < 2) {
            throw new RuntimeException('MroongaQuery::groongaSelectPairs: 語が 2 つ未満');
        }

        $pairs = [];
        for ($i = 0; $i < count($words); $i++) {
            for ($j = $i + 1; $j < count($words); $j++) {
                $pairs[] = '('.self::quoteTerm($words[$i]).' '.self::quoteTerm($words[$j]).')';
            }
        }

        return self::groongaCommand($table, $matchColumns, implode(' OR ', $pairs), $options);
    }

    /**
     * Groonga のコマンドを `mroonga_command()` で流し、応答の JSON を配列で返す（#676 U3）。
     *
     * @return array<int, mixed>
     */
    public static function groongaRun(string $command): array
    {
        $row = DB::selectOne('select mroonga_command(?) as r', [$command]);
        $decoded = json_decode((string) ($row->r ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<int, string>  $matchColumns
     * @param  array<string, string|int>  $options
     */
    private static function groongaCommand(string $table, array $matchColumns, string $queryText, array $options): string
    {
        $command = 'select '.$table
            .' --match_columns '.self::groongaArg(implode(' || ', $matchColumns))
            .' --query '.self::groongaArg($queryText);

        foreach ($options as $name => $value) {
            $command .= ' --'.$name.' '.(is_int($value) ? (string) $value : self::groongaArg($value));
        }

        return $command;
    }

    /** Groonga のコマンドの値を `'…'` で囲み、`\` と `'` をエスケープする。 */
    public static function groongaArg(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    /** Groonga のスクリプト構文の文字列リテラル（`--filter` の中で使う）。 */
    public static function groongaLiteral(string $value): string
    {
        return self::quoteTerm($value);
    }

    /**
     * @param  array<int, string>  $terms
     * @return array<int, string>
     */
    private static function normalizeTerms(array $terms): array
    {
        $normalized = [];

        foreach ($terms as $term) {
            $term = trim((string) $term);

            if ($term !== '') {
                $normalized[] = $term;
            }
        }

        return $normalized;
    }

    /**
     * OR 検索用のクエリ構文の文字列を組み立てる（計画 §2.5の1段目、複数語）。
     *
     * @param  array<int, string>  $terms  空でない語の配列
     */
    private static function buildOrQueryText(array $terms): string
    {
        return implode(' OR ', array_map([self::class, 'quoteTerm'], $terms));
    }

    /**
     * 計画 §2.5 の1段目（クエリ構文の引用符）で語を包む。
     *
     * `\` を `\\` に、`"` を `\"` に置き換えて `"` で囲む。
     */
    private static function quoteTerm(string $term): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $term);

        return '"'.$escaped.'"';
    }

    /**
     * `query(索引列1 || 索引列2, クエリ文字列)` を組み立てる（計画 §2.2）。
     *
     * `$queryText` はクエリ構文（§2.5の1段目）を通した文字列。ここでさらに
     * スクリプト構文の文字列リテラルとして二重にエスケープする（§2.5の2段目）。
     * 二重のエスケープは `quoteTerm()` と同じ変換なので、そのまま再利用する。
     *
     * @param  array<int, string>  $indexColumns
     */
    private static function buildQueryFunction(array $indexColumns, string $queryText): string
    {
        $matchColumns = implode(' || ', $indexColumns);

        return 'query("'.$matchColumns.'", '.self::quoteTerm($queryText).')';
    }

    /**
     * 索引列の名前から MATCH() の対象カラムを決め、1つの MATCH で条件を足す（計画 §2.7）。
     *
     * @param  array<int, string>  $indexColumns  MATCH() の対象カラムを決めるための参照。
     *                                            実際に照合する索引列は `$against` の中の
     *                                            `query()` の第1引数で決まる。
     */
    private static function applyMatch($query, array $indexColumns, string $against): void
    {
        $matchColumn = self::matchColumnFor($indexColumns[0]);

        $query->whereRaw("match({$matchColumn}) against (? IN BOOLEAN MODE)", [$against]);
    }

    /**
     * 索引列の名前（`{表名}#{索引名}.index`）から、表名を取り出して MATCH() の対象カラムを決める。
     */
    private static function matchColumnFor(string $indexColumn): string
    {
        $table = substr($indexColumn, 0, strpos($indexColumn, '#') ?: 0);

        if (! isset(self::MATCH_COLUMN_BY_TABLE[$table])) {
            throw new RuntimeException(
                "MroongaQuery: 索引列の名前 [{$indexColumn}] から表 [{$table}] のMATCH対象カラムを決められない。".
                'MroongaQuery::MATCH_COLUMN_BY_TABLE に追加すること（#479 計画 §2.6）。'
            );
        }

        return self::MATCH_COLUMN_BY_TABLE[$table];
    }
}
