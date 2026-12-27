<?php

namespace Tests\Feature\Search;

use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\SearchQueryWord;
use App\Models\User;
use App\Services\Search\MroongaQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #479 計画 §2.6、§4.2：索引列の名前の定数と、接続の構文設定が実際に効いていることを確かめる。
 *
 * `tests/Unit/Services/Search/MroongaQueryTest.php` は `toSql()` / `getBindings()` だけを見て
 * クエリを実行しない。ここでは実際に MATCH を実行し、Mroonga を更新して索引列の名前が変わったら
 * このテストが落ちて気づけるようにする。
 */
#[CoversClass(MroongaQuery::class)]
#[Group('database-migrations')]
class MroongaQueryIndexColumnsTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;
    }

    /**
     * Mroonga を更新して索引列の名前が変わったときに気づけるよう、
     * `Ledger::FULLTEXT_INDEX_COLUMNS` の索引列で実際に1件ヒットすることを確かめる（計画 §2.6）。
     */
    #[Test]
    public function ledger_fulltext_index_columns_actually_match_a_row(): void
    {
        $user = User::factory()->create();
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, 'タイトル', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'content' => [0 => 'MroongaIndexColumnsProbe479'],
        ]);

        $query = Ledger::where('id', $ledger->id);
        MroongaQuery::whereAnyTerm($query, ['MroongaIndexColumnsProbe479'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $this->assertTrue(
            $query->exists(),
            'Ledger::FULLTEXT_INDEX_COLUMNS の索引列名がMroongaの実際の索引名と一致しない可能性がある。'
        );
    }

    /**
     * `SearchQueryWord::FULLTEXT_INDEX_COLUMNS` も同様に、実際にヒットすることを確かめる。
     */
    #[Test]
    public function search_query_word_fulltext_index_columns_actually_match_a_row(): void
    {
        $queryId = DB::table('search_queries')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'query_text' => 'MroongaSqwIndexColumnsProbe479',
            'search_count' => 1,
            'last_searched_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('search_query_words')->insert([
            'query_id' => $queryId,
            'word' => 'MroongaSqwIndexColumnsProbe479',
        ]);

        $query = DB::table('search_query_words')->where('query_id', $queryId);
        MroongaQuery::whereAnyTerm($query, ['MroongaSqwIndexColumnsProbe479'], SearchQueryWord::FULLTEXT_INDEX_COLUMNS);

        $this->assertNotEmpty(
            $query->get(),
            'SearchQueryWord::FULLTEXT_INDEX_COLUMNS の索引列名がMroongaの実際の索引名と一致しない可能性がある。'
        );
    }

    /**
     * §2.3：アプリの接続で構文が SYNTAX_SCRIPT に切り替わっていること。
     * クエリ単位の SET_VAR ヒントは効かなかったため、接続時の初期化コマンド
     * （`config/database.php` の `PDO::MYSQL_ATTR_INIT_COMMAND`）で切り替える。
     */
    #[Test]
    public function the_connection_uses_syntax_script_for_mroonga_boolean_mode(): void
    {
        $flags = DB::selectOne('SELECT @@mroonga_boolean_mode_syntax_flags AS flags')->flags;

        $this->assertSame('SYNTAX_SCRIPT', $flags);
    }
}
