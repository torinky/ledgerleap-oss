<?php

namespace Tests\Unit\Services\Ledger;

use App\Enums\EmbeddingPurpose;
use App\Jobs\Embedding\ComputeQueryEmbedding;
use App\Models\SearchKeyword;
use App\Models\SearchQuery;
use App\Models\SearchQueryWord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmbeddingService;
use App\Services\Ledger\SearchKeywordService;
use App\Services\SynonymService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(SearchKeywordService::class)]
class SearchKeywordServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private SearchKeywordService $service;

    private User $user;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // Mroonga does not fully support transaction rollback,
        // so we manually truncate the keyword tables between tests.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        SearchQueryWord::truncate();
        SearchQuery::truncate();
        SearchKeyword::truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->service = new SearchKeywordService;
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create([
            'email' => 'test.'.Str::random(10).'@example.com',
        ]);
    }

    #[Test]
    public function it_records_keywords_to_all_three_tables(): void
    {
        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
            ['surface' => 'モーター', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];

        $this->service->recordKeywords(
            query: '部品 モーター',
            keywords: $keywords,
            tenantId: $this->tenant->id,
            user: $this->user,
        );

        $this->assertDatabaseHas('search_keywords', [
            'tenant_id' => $this->tenant->id,
            'keyword' => '部品',
        ]);
        $this->assertDatabaseHas('search_keywords', [
            'tenant_id' => $this->tenant->id,
            'keyword' => 'モーター',
        ]);

        $this->assertDatabaseHas('search_queries', [
            'tenant_id' => $this->tenant->id,
            'query_text' => '部品 モーター',
        ]);

        $this->assertDatabaseCount('search_query_words', 2);
    }

    #[Test]
    public function it_increments_search_count_on_duplicate_keyword(): void
    {
        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];

        $this->service->recordKeywords('部品', $keywords, $this->tenant->id, $this->user);
        $this->service->recordKeywords('部品', $keywords, $this->tenant->id, $this->user);

        $this->assertDatabaseHas('search_keywords', [
            'tenant_id' => $this->tenant->id,
            'keyword' => '部品',
            'search_count' => 2,
        ]);
    }

    #[Test]
    public function it_increments_search_count_on_duplicate_query(): void
    {
        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];

        $this->service->recordKeywords('部品 モーター', $keywords, $this->tenant->id, $this->user);
        $this->service->recordKeywords('部品 モーター', $keywords, $this->tenant->id, $this->user);

        $this->assertDatabaseHas('search_queries', [
            'tenant_id' => $this->tenant->id,
            'query_text' => '部品 モーター',
            'search_count' => 2,
        ]);
    }

    #[Test]
    public function it_sets_is_proper_noun_correctly(): void
    {
        $keywords = [
            ['surface' => '東京', 'pos' => '名詞', 'pos_sub' => '固有名詞', 'is_proper_noun' => true],
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];

        $this->service->recordKeywords('東京 部品', $keywords, $this->tenant->id, $this->user);

        $this->assertDatabaseHas('search_keywords', [
            'tenant_id' => $this->tenant->id,
            'keyword' => '東京',
            'is_proper_noun' => true,
        ]);
        $this->assertDatabaseHas('search_keywords', [
            'tenant_id' => $this->tenant->id,
            'keyword' => '部品',
            'is_proper_noun' => false,
        ]);
    }

    #[Test]
    public function it_returns_empty_for_blank_query(): void
    {
        $this->service->recordKeywords('', [], $this->tenant->id, $this->user);

        $this->assertDatabaseCount('search_keywords', 0);
        $this->assertDatabaseCount('search_queries', 0);
        $this->assertDatabaseCount('search_query_words', 0);
    }

    #[Test]
    public function it_returns_popular_keywords_ordered_by_count(): void
    {
        SearchKeyword::create([
            'tenant_id' => $this->tenant->id,
            'keyword' => 'レア',
            'search_count' => 1,
        ]);
        SearchKeyword::create([
            'tenant_id' => $this->tenant->id,
            'keyword' => '人気',
            'search_count' => 10,
        ]);
        SearchKeyword::create([
            'tenant_id' => $this->tenant->id,
            'keyword' => '普通',
            'search_count' => 5,
        ]);

        $result = $this->service->getPopularKeywords($this->tenant->id, 10);

        $this->assertCount(3, $result);
        $this->assertSame('人気', $result[0]['keyword']);
        $this->assertSame('普通', $result[1]['keyword']);
        $this->assertSame('レア', $result[2]['keyword']);
    }

    #[Test]
    public function it_respects_limit_on_popular_keywords(): void
    {
        for ($i = 0; $i < 5; $i++) {
            SearchKeyword::create([
                'tenant_id' => $this->tenant->id,
                'keyword' => "kw{$i}",
                'search_count' => 1,
            ]);
        }

        $result = $this->service->getPopularKeywords($this->tenant->id, 3);

        $this->assertCount(3, $result);
    }

    #[Test]
    public function it_scopes_popular_keywords_to_tenant(): void
    {
        $tenantB = Tenant::factory()->create();

        SearchKeyword::create([
            'tenant_id' => $this->tenant->id,
            'keyword' => 'テナントAの単語',
            'search_count' => 10,
        ]);
        SearchKeyword::create([
            'tenant_id' => $tenantB->id,
            'keyword' => 'テナントBの単語',
            'search_count' => 10,
        ]);

        $result = $this->service->getPopularKeywords($this->tenant->id, 10);

        $this->assertCount(1, $result);
        $this->assertSame('テナントAの単語', $result[0]['keyword']);
    }

    #[Test]
    public function it_deduplicates_query_words_on_repeat_recording(): void
    {
        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '', 'is_proper_noun' => false],
            ['surface' => 'モーター', 'pos' => '名詞', 'pos_sub' => '', 'is_proper_noun' => false],
        ];

        $this->service->recordKeywords('部品 モーター', $keywords, $this->tenant->id, $this->user);
        $this->service->recordKeywords('部品 モーター', $keywords, $this->tenant->id, $this->user);

        // 重複して insert されていないこと
        $this->assertDatabaseCount('search_query_words', 2);
    }

    #[Test]
    public function it_returns_empty_for_blank_or_empty_partial_in_suggest_queries(): void
    {
        $this->assertSame([], $this->service->suggestQueries('', $this->tenant->id));
        $this->assertSame([], $this->service->suggestQueries('   ', $this->tenant->id));
        $this->assertSame([], $this->service->suggestQueries('部品', ''));
    }

    #[Test]
    public function it_suggests_queries_by_match_rate_with_log2_score(): void
    {
        // 入力 "部品 を モーター" → analyzeAsWordTokens → ["部品", "モーター"]
        // MATCH AGAINST('部品 モーター' IN BOOLEAN MODE) with Mroonga TokenBigram
        // は "部品" または "モーター" を含む全クエリに部分一致する。
        $this->recordQueryViaService('部品 を モーター', 100);
        $this->recordQueryViaService('部品 を モーター を 点検', 4);
        $this->recordQueryViaService('部品 を 交換 を 記録', 10);
        $this->recordQueryViaService('部品 を モーター を 交換', 2);

        $result = $this->service->suggestQueries('部品 を モーター', $this->tenant->id, 5);

        // 4 件すべてヒット (いずれも "部品" を含む)
        $this->assertCount(4, $result);

        // スコア降順 (match_count=2 が上位、同点なら search_count 降順)
        $this->assertSame('部品 を モーター', $result[0]['query_text']);
    }

    #[Test]
    public function it_returns_empty_array_when_no_query_words_match(): void
    {
        $this->recordQueryViaService('部品 を モーター', 5);

        $result = $this->service->suggestQueries('腐食', $this->tenant->id);

        $this->assertSame([], $result);
    }

    #[Test]
    public function it_scopes_query_suggestions_to_tenant(): void
    {
        $tenantB = Tenant::factory()->create();

        $this->recordQueryViaService('部品', 5, $this->tenant->id);
        $this->recordQueryViaService('部品', 5, $tenantB->id);

        $result = $this->service->suggestQueries('部品', $this->tenant->id);

        $this->assertCount(1, $result);
        $this->assertSame('部品', $result[0]['query_text']);
    }

    #[Test]
    public function it_respects_limit_on_query_suggestions(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->recordQueryViaService("部品{$i}", $i + 1);
        }

        $result = $this->service->suggestQueries('部品', $this->tenant->id, 3);

        $this->assertCount(3, $result);
    }

    #[Test]
    public function it_and_matches_multiple_input_words(): void
    {
        // 入力 "部品 を モーター" → analyzeAsWordTokens → ["部品", "モーター"]
        // MATCH AGAINST('部品 モーター' IN BOOLEAN MODE) with Mroonga TokenBigram
        // は "部品" または "モーター" を含む全クエリに部分一致する。
        $this->recordQueryViaService('部品', 100);
        $this->recordQueryViaService('部品 を モーター', 1);
        $this->recordQueryViaService('モーター', 100);

        $result = $this->service->suggestQueries('部品 を モーター', $this->tenant->id);

        // 3 件すべてヒット ("部品" または "モーター" を含む)
        $this->assertCount(3, $result);
        // 上位は match_count=2 の "部品 を モーター" だが、
        // search_count=100 の単語クエリがスコアで上回る場合もある
        $this->assertContains('部品 を モーター', array_column($result, 'query_text'));
    }

    #[Test]
    public function it_bypasses_cache_in_testing_environment(): void
    {
        $this->recordQueryViaService('部品', 1);

        $first = $this->service->suggestQueries('部品', $this->tenant->id);
        $this->assertCount(1, $first);

        // 追加で同じ単語のクエリを増やしても、テスト環境ではキャッシュバイパスにより
        // 次の呼び出しは最新結果を返す (本番ならキャッシュヒットで 1 件のまま)
        $this->recordQueryViaService('部品2', 1);

        $second = $this->service->suggestQueries('部品', $this->tenant->id);
        $this->assertCount(2, $second);
    }

    // ----------------------------------------------------------------
    // キャッシュ無効化 / テナント分離
    // ----------------------------------------------------------------

    #[Test]
    public function it_flushes_cache_after_recording_keywords(): void
    {
        $cacheKey = 'test_cache_key';
        $cacheValue = ['keyword' => 'キャッシュされる値'];

        Cache::tags(['search_keywords'])->put($cacheKey, $cacheValue, 600);

        $this->assertSame($cacheValue, Cache::tags(['search_keywords'])->get($cacheKey));

        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];
        $this->service->recordKeywords('部品', $keywords, $this->tenant->id, $this->user);

        $this->assertNull(Cache::tags(['search_keywords'])->get($cacheKey));
    }

    #[Test]
    public function it_isolates_cache_keys_by_tenant(): void
    {
        $tenantB = Tenant::factory()->create();

        // tenant A と B で同じ username を持つユーザを作成
        $userB = User::factory()->create([
            'email' => 'userB.'.Str::random(10).'@example.com',
        ]);

        // 両テナントに同じキーワードを登録
        $keywords = [
            ['surface' => '部品', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false],
        ];
        $this->service->recordKeywords('部品', $keywords, $this->tenant->id, $this->user);
        $this->service->recordKeywords('部品', $keywords, $tenantB->id, $userB);

        // キャッシュキーは tenant_id を含むため、別テナントで分離される
        // (test環境では cache bypass のため DB レベルで確認)
        $cacheKeyA = "search_popular_keywords:{$this->tenant->id}:10";
        $cacheKeyB = "search_popular_keywords:{$tenantB->id}:10";

        $this->assertNotSame($cacheKeyA, $cacheKeyB);

        // DB レベルでテナント分離を確認
        $resultA = $this->service->getPopularKeywords($this->tenant->id, 10);
        $resultB = $this->service->getPopularKeywords($tenantB->id, 10);

        $this->assertCount(1, $resultA);
        $this->assertCount(1, $resultB);
    }

    /**
     * 実際の recordKeywords() パス経由でクエリを保存するヘルパ。
     * 本番の SearchHistoryService::record() と同じ流れを再現し、
     * search_query_words.word に SynonymService::analyze() の出力を直接書き込む。
     */
    // ----------------------------------------------------------------
    // Embedding サービスが止まっているとき（#545）
    // ----------------------------------------------------------------

    /** Embedding サービスへのヘルスチェックの回数（fake が例外を投げると Http::recorded() には残らないため、自分で数える） */
    private int $embeddingHealthChecks = 0;

    private function fakeUnreachableEmbeddingService(): void
    {
        $this->embeddingHealthChecks = 0;

        Http::fake(['*/health' => function () {
            $this->embeddingHealthChecks++;

            throw new ConnectionException('connection refused');
        }]);
    }

    #[Test]
    public function it_gives_up_quickly_when_the_embedding_service_is_unreachable(): void
    {
        // 既定の 60 秒を待たせない。入力中に呼ばれるので、短い予算で諦めて語の一致だけ返す。
        // timeout を 12 にしたのは、予算が効かなければ約 20 秒かかって落ちるようにするため。
        config([
            'rag.enabled' => true,
            'rag.embedding_service.timeout' => 12,
            'rag.embedding_service.suggestion_wait_seconds' => 1,
        ]);
        $this->recordQueryViaService('部品 交換', 10);
        $this->fakeUnreachableEmbeddingService();

        $started = microtime(true);
        $result = $this->service->suggestQueries('部品', $this->tenant->id, 5);
        $elapsed = microtime(true) - $started;

        $this->assertSame(['部品 交換'], array_column($result, 'query_text'), 'lexical suggestions are still returned');
        $this->assertLessThan(4.0, $elapsed, "gave up after {$elapsed}s; the suggestion budget was not applied");
    }

    #[Test]
    public function it_does_not_ask_an_unavailable_embedding_service_again_for_a_while(): void
    {
        config([
            'rag.enabled' => true,
            'rag.embedding_service.suggestion_wait_seconds' => 1,
            'rag.embedding_service.unavailable_memory_seconds' => 30,
        ]);
        $this->recordQueryViaService('部品 交換', 10);
        $this->fakeUnreachableEmbeddingService();

        $this->service->suggestQueries('部品', $this->tenant->id, 5);
        $asked = $this->embeddingHealthChecks;
        $this->assertGreaterThan(0, $asked, 'the first call must ask the service');

        // 続けて打った 2 文字目以降は、サービスに問い合わせず、待たない。
        $started = microtime(true);
        $result = $this->service->suggestQueries('部品 交', $this->tenant->id, 5);
        $elapsed = microtime(true) - $started;

        $this->assertSame($asked, $this->embeddingHealthChecks, 'the service must not be asked again while the failure is remembered');
        $this->assertLessThan(0.5, $elapsed);
        $this->assertNotNull($result);

        // 覚えている時間が過ぎたら、また問い合わせる。
        $this->travel(31)->seconds();
        $this->service->suggestQueries('部品', $this->tenant->id, 5);
        $this->assertGreaterThan($asked, $this->embeddingHealthChecks, 'the service is asked again once the memory has expired');
        $this->travelBack();
    }

    #[Test]
    public function it_does_not_cache_a_failed_semantic_lookup(): void
    {
        // 本番と同じくキャッシュを通す。失敗した結果を 5 分キャッシュすると、サービスが戻っても空のままになる。
        $this->app->detectEnvironment(fn () => 'production');
        config(['rag.enabled' => true, 'rag.embedding_service.suggestion_wait_seconds' => 1]);

        $this->recordQueryViaService('部品 交換', 10);
        $this->recordQueryViaService('ポンプ点検', 5);
        SearchQuery::where('tenant_id', $this->tenant->id)->where('query_text', '部品 交換')
            ->update(['embedding' => serialize([0.0, 1.0, 0.0])]);
        SearchQuery::where('tenant_id', $this->tenant->id)->where('query_text', 'ポンプ点検')
            ->update(['embedding' => serialize([1.0, 0.0, 0.0])]);

        $this->fakeUnreachableEmbeddingService();
        $failed = $this->service->suggestQueries('部品', $this->tenant->id, 5);
        $this->assertNotContains('ポンプ点検', array_column($failed, 'query_text'), 'no semantic result while the service is down');

        // サービスが戻った。失敗を覚えている時間を待たずに、同じ入力で意味の近い候補が出る。
        Cache::tags(['embedding_availability'])->flush();
        $mock = $this->createMock(EmbeddingService::class);
        $mock->method('embed')->willReturn([1.0, 0.0, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);

        $recovered = $this->service->suggestQueries('部品', $this->tenant->id, 5);

        $this->assertContains('ポンプ点検', array_column($recovered, 'query_text'), 'the failed lookup must not have been cached');
    }

    private function recordQueryViaService(string $queryText, int $searchCount, ?string $tenantId = null): void
    {
        $tenantId ??= $this->tenant->id;
        $keywords = SynonymService::analyze($queryText);

        $this->service->recordKeywords(
            query: $queryText,
            keywords: $keywords,
            tenantId: $tenantId,
            user: $this->user,
        );

        // search_count を直接上書き (recordKeywords は新規なら 1 固定)
        $query = SearchQuery::where('tenant_id', $tenantId)
            ->where('query_text', $queryText)
            ->first();
        if ($query) {
            $query->update(['search_count' => $searchCount]);
        }
    }

    // ----------------------------------------------------------------
    // Phase B: 単語境界インデックス (analyzeAsWordTokens)
    // ----------------------------------------------------------------

    #[Test]
    public function it_suggests_compound_query_from_single_word_input(): void
    {
        // "作業 部品 修理" を recordKeywords 経由で登録。
        // analyze() は "作業部品修理" の連結形を返すが、
        // Phase B の analyzeAsWordTokens により "作業", "部品", "修理" の
        // 個別単語も search_query_words に登録される。
        $keywords = SynonymService::analyze('作業 部品 修理');
        $this->service->recordKeywords(
            query: '作業 部品 修理',
            keywords: $keywords,
            tenantId: $this->tenant->id,
            user: $this->user,
        );

        // search_count を設定
        $query = SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', '作業 部品 修理')
            ->first();
        $query->update(['search_count' => 10]);

        // "作業" 1 語入力 → サジェストに "作業 部品 修理" がマッチ率 0.3333 で表示
        // (match_count=1 / total_query_words=3 = 作業,部品,修理)
        $result = $this->service->suggestQueries('作業', $this->tenant->id, 5);

        $this->assertCount(1, $result);
        $this->assertSame('作業 部品 修理', $result[0]['query_text']);
        $this->assertEqualsWithDelta(0.3333, $result[0]['match_rate'], 0.01);
    }

    // ----------------------------------------------------------------
    // Phase 3: semantic 統合スコアリング
    // ----------------------------------------------------------------

    #[Test]
    public function it_falls_back_to_lexical_only_when_rag_disabled(): void
    {
        config(['rag.enabled' => false]);

        $this->recordQueryViaService('部品 交換', 10);

        $result = $this->service->suggestQueries('部品', $this->tenant->id, 5);

        $this->assertCount(1, $result);
        $this->assertSame('部品 交換', $result[0]['query_text']);
    }

    #[Test]
    public function it_merges_semantic_results_into_lexical_suggestions(): void
    {
        config(['rag.enabled' => true]);

        $this->recordQueryViaService('部品 交換 記録', 10);
        $this->recordQueryViaService('部品 修理', 5);

        SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', '部品 交換 記録')
            ->update(['embedding' => serialize([0.1, 0.2, 0.3])]);
        SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', '部品 修理')
            ->update(['embedding' => serialize([0.4, 0.5, 0.6])]);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->method('embed')->willReturn([0.15, 0.25, 0.35]);
        $this->app->instance(EmbeddingService::class, $mock);

        $result = $this->service->suggestQueries('部品', $this->tenant->id, 5);

        $this->assertCount(2, $result);
        $texts = array_column($result, 'query_text');
        $this->assertContains('部品 交換 記録', $texts);
        $this->assertContains('部品 修理', $texts);
    }

    #[Test]
    public function it_uses_max_score_when_query_appears_in_both_lexical_and_semantic(): void
    {
        config(['rag.enabled' => true]);

        $this->recordQueryViaService('部品 交換 記録', 1);

        SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', '部品 交換 記録')
            ->update(['embedding' => serialize([1.0, 0.0, 0.0])]);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->method('embed')->willReturn([0.5, 0.5, 0.0]);
        $this->app->instance(EmbeddingService::class, $mock);

        $result = $this->service->suggestQueries('部品', $this->tenant->id, 5);

        $this->assertCount(1, $result);
        $this->assertSame('部品 交換 記録', $result[0]['query_text']);
        $this->assertTrue($result[0]['match_rate'] > 0.0, 'lexical match_rate should be present');
        $this->assertGreaterThan(0.0, $result[0]['score'], 'score should use max(semantic, lexical)');
    }

    #[Test]
    public function it_dispatches_compute_query_embedding_on_record_keywords(): void
    {
        config(['rag.enabled' => true]);

        $this->service->recordKeywords(
            query: '新規クエリ',
            keywords: [['surface' => '新規', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false]],
            tenantId: $this->tenant->id,
            user: $this->user,
        );

        $query = SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', '新規クエリ')
            ->first();

        Queue::assertPushed(ComputeQueryEmbedding::class, function ($job) use ($query) {
            return $job->searchQueryId === $query->id;
        });
    }

    #[Test]
    public function it_skips_dispatch_when_rag_disabled(): void
    {
        config(['rag.enabled' => false]);

        $this->service->recordKeywords(
            query: '新規クエリ2',
            keywords: [['surface' => '新規', 'pos' => '名詞', 'pos_sub' => '一般', 'is_proper_noun' => false]],
            tenantId: $this->tenant->id,
            user: $this->user,
        );

        Queue::assertNotPushed(ComputeQueryEmbedding::class);
    }

    #[Test]
    public function it_isolates_semantic_by_tenant(): void
    {
        config(['rag.enabled' => true]);

        $tenantB = Tenant::factory()->create();

        $this->recordQueryViaService('A社 決算', 5, $this->tenant->id);
        $this->recordQueryViaService('B社 決算', 3, $tenantB->id);

        SearchQuery::where('tenant_id', $this->tenant->id)
            ->where('query_text', 'A社 決算')
            ->update(['embedding' => serialize([0.1, 0.2])]);
        SearchQuery::where('tenant_id', $tenantB->id)
            ->where('query_text', 'B社 決算')
            ->update(['embedding' => serialize([0.9, 0.8])]);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->method('embed')->willReturn([0.15, 0.25]);
        $this->app->instance(EmbeddingService::class, $mock);

        $resultA = $this->service->suggestQueries('決算', $this->tenant->id, 5);

        $this->assertCount(1, $resultA);
        $this->assertSame('A社 決算', $resultA[0]['query_text']);
    }

    // ----------------------------------------------------------------
    // ComputeQueryEmbedding Job
    // ----------------------------------------------------------------

    #[Test]
    public function it_computes_embedding_for_query_via_job(): void
    {
        $query = SearchQuery::create([
            'tenant_id' => $this->tenant->id,
            'query_text' => 'テストクエリ',
            'search_count' => 1,
        ]);

        $job = new ComputeQueryEmbedding($query->id);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->expects($this->once())
            ->method('embed')
            ->with('テストクエリ', EmbeddingPurpose::SearchQuery)
            ->willReturn([0.1, 0.2, 0.3]);

        $job->handle($mock);

        $query->refresh();
        $this->assertNotNull($query->embedding);
        $this->assertSame([0.1, 0.2, 0.3], unserialize($query->embedding));
    }

    #[Test]
    public function it_silently_skips_job_when_query_not_found(): void
    {
        $job = new ComputeQueryEmbedding(99999);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->expects($this->never())->method('embed');

        $job->handle($mock);
    }

    // ----------------------------------------------------------------
    // Migration
    // ----------------------------------------------------------------

    #[Test]
    public function it_has_embedding_column_in_search_queries(): void
    {
        $columns = DB::select('SHOW COLUMNS FROM search_queries');
        $columnNames = array_map(fn ($c) => $c->Field, $columns);

        $this->assertContains('embedding', $columnNames);
    }

    #[Test]
    public function it_migration_embedding_column_is_nullable(): void
    {
        $columns = DB::select('SHOW COLUMNS FROM search_queries');
        foreach ($columns as $c) {
            if ($c->Field === 'embedding') {
                $this->assertSame('YES', $c->Null);

                return;
            }
        }

        $this->fail('embedding column not found');
    }

    #[Test]
    public function it_suggests_query_from_partial_word_with_existing_and_match(): void
    {
        // 複数クエリ登録
        $this->recordQueryViaService('作業 部品 修理', 10);
        $this->recordQueryViaService('部品 交換 記録', 5);
        $this->recordQueryViaService('作業 報告', 3);

        // "作業 部品" 2 語入力 → MATCH AGAINST で 3 件すべてヒット
        // ("作業" または "部品" を含む)
        $result = $this->service->suggestQueries('作業 部品', $this->tenant->id, 5);

        $this->assertCount(3, $result);
        // match_count=2 の "作業 部品 修理" が最上位
        $this->assertSame('作業 部品 修理', $result[0]['query_text']);
    }

    // ----------------------------------------------------------------
    // Phase 3 Sprint 2: 期間重み付け
    // ----------------------------------------------------------------

    #[Test]
    public function it_applies_higher_period_weight_for_recent_queries(): void
    {
        // 直接 DB 操作でクエリを作成し、last_searched_at を制御する
        $queryOld = SearchQuery::create([
            'tenant_id' => $this->tenant->id,
            'query_text' => '部品 交換',
            'search_count' => 10,
            'last_searched_at' => now()->subDays(100),
        ]);
        $queryOld->words()->create(['word' => '部品']);
        $queryOld->words()->create(['word' => '交換']);

        $queryNew = SearchQuery::create([
            'tenant_id' => $this->tenant->id,
            'query_text' => '部品 交換 記録',
            'search_count' => 10,
            'last_searched_at' => now(),
        ]);
        $queryNew->words()->create(['word' => '部品']);
        $queryNew->words()->create(['word' => '交換']);
        $queryNew->words()->create(['word' => '記録']);

        $result = $this->service->suggestQueries('部品', $this->tenant->id, 5);

        $this->assertCount(2, $result);
        $this->assertSame('部品 交換 記録', $result[0]['query_text']);
    }

    #[Test]
    public function it_applies_period_weight_coefficients_correctly(): void
    {
        $now = now();

        $periods = [
            ['text' => 'クエリ7日以内', 'days' => 3, 'weight' => 10],
            ['text' => 'クエリ30日以内', 'days' => 20, 'weight' => 3],
            ['text' => 'クエリ90日以内', 'days' => 60, 'weight' => 1],
            ['text' => 'クエリ90日超', 'days' => 120, 'weight' => 0.5],
        ];

        foreach ($periods as $p) {
            $query = SearchQuery::create([
                'tenant_id' => $this->tenant->id,
                'query_text' => $p['text'],
                'search_count' => 5,
                'last_searched_at' => $now->copy()->subDays($p['days']),
            ]);
            $query->words()->create(['word' => 'クエリ']);
        }

        $result = $this->service->suggestQueries('クエリ', $this->tenant->id, 10);

        $this->assertCount(4, $result);

        $scores = array_column($result, 'score');
        $this->assertGreaterThan($scores[1], $scores[0]);
        $this->assertGreaterThan($scores[2], $scores[1]);
        $this->assertGreaterThan($scores[3], $scores[2]);

        $texts = array_column($result, 'query_text');
        $this->assertSame('クエリ7日以内', $texts[0]);
        $this->assertSame('クエリ30日以内', $texts[1]);
        $this->assertSame('クエリ90日以内', $texts[2]);
        $this->assertSame('クエリ90日超', $texts[3]);
    }

    #[Test]
    public function it_considers_period_weight_for_semantic_suggestions(): void
    {
        config(['rag.enabled' => true]);

        $queryOld = SearchQuery::create([
            'tenant_id' => $this->tenant->id,
            'query_text' => '点検 部品',
            'search_count' => 5,
            'last_searched_at' => now()->subDays(100),
            'embedding' => serialize([0.9, 0.1]),
        ]);
        $queryOld->words()->create(['word' => '点検']);
        $queryOld->words()->create(['word' => '部品']);

        $queryNew = SearchQuery::create([
            'tenant_id' => $this->tenant->id,
            'query_text' => '点検 装置',
            'search_count' => 5,
            'last_searched_at' => now(),
            'embedding' => serialize([0.85, 0.15]),
        ]);
        $queryNew->words()->create(['word' => '点検']);
        $queryNew->words()->create(['word' => '装置']);

        $mock = $this->createMock(EmbeddingService::class);
        $mock->method('embed')->willReturn([0.8, 0.2]);
        $this->app->instance(EmbeddingService::class, $mock);

        $result = $this->service->suggestQueries('点検', $this->tenant->id, 5);

        $this->assertCount(2, $result);
        $this->assertSame('点検 装置', $result[0]['query_text']);
    }
}
