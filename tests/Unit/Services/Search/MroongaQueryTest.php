<?php

namespace Tests\Unit\Services\Search;

use App\Models\Ledger;
use App\Services\Search\MroongaQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #479 計画 §4.2：MroongaQuery が組み立てる AGAINST の文字列を固定する。
 *
 * ここではクエリを実行せず、`toSql()` / `getBindings()` で組み立てた SQL とバインドだけを見る
 * （§2.6 の索引列の定数で実際に MATCH がヒットすることを確かめるテストは別クラス。
 * `tests/Feature/Search/MroongaQueryIndexColumnsTest.php`）。
 *
 * スプリント2で構文を `query()` の形へ切り替えた（計画 §2.2、§2.3、§3 スプリント2の2）。
 */
#[CoversClass(MroongaQuery::class)]
class MroongaQueryTest extends TestCase
{
    // ================================================================
    // whereAnyTerm() — OR 検索
    // ================================================================

    #[Test]
    public function where_any_term_builds_query_function_with_or_and_binds_as_a_single_string(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereAnyTerm($query, ['"引用', 'ABC-123'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $sql = $query->toSql();
        $bindings = $query->getBindings();

        $this->assertStringContainsString('match(content) against (? IN BOOLEAN MODE)', $sql);
        // 索引列は1つの query() の中で || でつなぎ、MATCH は1つだけ足す（計画 §2.7）。
        $this->assertCount(1, $bindings);

        // nowdoc: 二重エスケープの手打ちを避け、生の文字列をそのまま埋め込む。
        $expected = <<<'EXPECTED'
query("ledgers#content.index || ledgers#content_attached.index", "\"\\\"引用\" OR \"ABC-123\"")
EXPECTED;
        $this->assertSame($expected, $bindings[0]);
    }

    #[Test]
    public function where_any_term_escapes_backslash_and_double_quote(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereAnyTerm($query, ['逃げ\\括弧'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame(
            'query("ledgers#content.index || ledgers#content_attached.index", "\"逃げ\\\\\\\\括弧\"")',
            $query->getBindings()[0]
        );
    }

    #[Test]
    public function where_any_term_does_not_escape_parentheses_colon_asterisk_minus_or_or(): void
    {
        // §2.5 のとおり、+ - OR などの演算子はただの文字として検索される（エスケープ不要）。
        $cases = [
            '(x)' => 'query("ledgers#content.index || ledgers#content_attached.index", "\"(x)\"")',
            'id:1' => 'query("ledgers#content.index || ledgers#content_attached.index", "\"id:1\"")',
            '*W1' => 'query("ledgers#content.index || ledgers#content_attached.index", "\"*W1\"")',
            '-a' => 'query("ledgers#content.index || ledgers#content_attached.index", "\"-a\"")',
            'OR' => 'query("ledgers#content.index || ledgers#content_attached.index", "\"OR\"")',
        ];

        foreach ($cases as $term => $expected) {
            $query = Ledger::query();
            MroongaQuery::whereAnyTerm($query, [$term], Ledger::FULLTEXT_INDEX_COLUMNS);
            $this->assertSame($expected, $query->getBindings()[0], "term={$term}");
        }
    }

    #[Test]
    public function where_any_term_with_empty_array_adds_no_condition(): void
    {
        $withoutCondition = Ledger::query()->toSql();

        $query = Ledger::query();
        MroongaQuery::whereAnyTerm($query, [], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame($withoutCondition, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function where_any_term_with_empty_index_columns_adds_no_condition(): void
    {
        $withoutCondition = Ledger::query()->toSql();

        $query = Ledger::query();
        MroongaQuery::whereAnyTerm($query, ['term'], []);

        $this->assertSame($withoutCondition, $query->toSql());
    }

    #[Test]
    public function where_any_term_filters_out_blank_terms(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereAnyTerm($query, [' ', '', 'real'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame(
            'query("ledgers#content.index || ledgers#content_attached.index", "\"real\"")',
            $query->getBindings()[0]
        );
    }

    // ================================================================
    // whereTermInSection() — 列の絞り込み
    // ================================================================

    #[Test]
    public function where_term_in_section_builds_query_function_with_zero_based_section(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereTermInSection($query, 'id:1', 2, Ledger::FULLTEXT_INDEX_COLUMNS);

        $sql = $query->toSql();
        $bindings = $query->getBindings();

        $this->assertStringContainsString('match(content) against (? IN BOOLEAN MODE)', $sql);
        $this->assertCount(1, $bindings);
        // columnId=2 は0始まりのまま [2] になる（計画 §2.2。*W の1始まりはスプリント1限り）。
        $this->assertSame(
            'query("ledgers#content.index[2] || ledgers#content_attached.index[2]", "\"id:1\"")',
            $bindings[0]
        );
    }

    #[Test]
    public function where_term_in_section_escapes_quote_and_backslash_inside_the_term(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereTermInSection($query, '記号"引用\\逃げ)括弧', 0, Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame(
            'query("ledgers#content.index[0] || ledgers#content_attached.index[0]", "\"記号\\\\\"引用\\\\\\\\逃げ)括弧\"")',
            $query->getBindings()[0]
        );
    }

    #[Test]
    public function where_term_in_section_with_blank_term_adds_no_condition(): void
    {
        $withoutCondition = Ledger::query()->toSql();

        $query = Ledger::query();
        MroongaQuery::whereTermInSection($query, '   ', 0, Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame($withoutCondition, $query->toSql());
    }

    #[Test]
    public function where_term_in_section_with_a_single_index_column_omits_the_double_pipe(): void
    {
        // MroongaSearchableColumn は content だけを対象にする（本文だけの重複チェック）。
        $query = Ledger::query();

        MroongaQuery::whereTermInSection($query, 'id:1', 2, [Ledger::FULLTEXT_INDEX_COLUMNS[0]]);

        $this->assertSame(
            'query("ledgers#content.index[2]", "\"id:1\"")',
            $query->getBindings()[0]
        );
    }

    // ================================================================
    // whereNoTerm() — 除外語
    // ================================================================

    #[Test]
    public function where_no_term_builds_all_records_minus_query(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereNoTerm($query, ['a', 'b'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $sql = $query->toSql();
        $bindings = $query->getBindings();

        $this->assertStringContainsString('match(content) against (? IN BOOLEAN MODE)', $sql);
        $this->assertCount(1, $bindings);
        $this->assertSame(
            'all_records() &! query("ledgers#content.index || ledgers#content_attached.index", "\"a\" OR \"b\"")',
            $bindings[0]
        );
    }

    #[Test]
    public function where_no_term_with_empty_array_adds_no_condition(): void
    {
        $withoutCondition = Ledger::query()->toSql();

        $query = Ledger::query();
        MroongaQuery::whereNoTerm($query, [], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame($withoutCondition, $query->toSql());
    }

    // ================================================================
    // whereAnyPath() — 経路の OR を括弧で書く（#484）
    // ================================================================

    #[Test]
    public function where_any_path_wraps_every_group_and_path_in_parentheses(): void
    {
        $query = Ledger::query();

        MroongaQuery::whereAnyPath($query, [
            [['請求書を送付']],
            [['請求書', 'インボイス'], ['送付', '発送']],
        ], Ledger::FULLTEXT_INDEX_COLUMNS);

        $bindings = $query->getBindings();

        $this->assertStringContainsString('match(content) against (? IN BOOLEAN MODE)', $query->toSql());
        // 経路どうしを SQL の OR でつながず、1つの MATCH にまとめる（#479 の全文索引を使わない OR に戻さない）。
        $this->assertCount(1, $bindings);

        $expected = <<<'EXPECTED'
query("ledgers#content.index || ledgers#content_attached.index", "((\"請求書を送付\")) OR ((\"請求書\" OR \"インボイス\") (\"送付\" OR \"発送\"))")
EXPECTED;
        $this->assertSame($expected, $bindings[0]);
    }

    #[Test]
    public function where_any_path_drops_blank_terms_and_any_path_with_an_empty_group(): void
    {
        $query = Ledger::query();

        // 2 つ目の経路は AND の語群の片方が空なので、残りの語群（"b"）だけで成立させず経路ごと捨てる。
        MroongaQuery::whereAnyPath($query, [[['a', ' ']], [['b'], [' ']], [[]], []], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame(
            'query("ledgers#content.index || ledgers#content_attached.index", "((\\"a\\"))")',
            $query->getBindings()[0]
        );
    }

    #[Test]
    public function where_any_path_with_no_terms_adds_no_condition(): void
    {
        $withoutCondition = Ledger::query()->toSql();

        $query = Ledger::query();
        MroongaQuery::whereAnyPath($query, [[[' ']], []], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertSame($withoutCondition, $query->toSql());
    }

    // ================================================================
    // splitTerms()
    // ================================================================

    #[Test]
    public function split_terms_splits_on_whitespace_and_comma_and_drops_empty_pieces(): void
    {
        $this->assertSame(['a', 'b', 'c'], MroongaQuery::splitTerms('a, b,,c'));
        $this->assertSame([], MroongaQuery::splitTerms('   '));
        $this->assertSame([], MroongaQuery::splitTerms(''));
    }
}
