<?php

namespace App\Services\Ledger;

use App\Enums\EmbeddingPurpose;
use App\Helpers\SearchHelper;
use App\Jobs\Embedding\ComputeQueryEmbedding;
use App\Models\SearchKeyword;
use App\Models\SearchQuery;
use App\Models\SearchQueryWord;
use App\Models\User;
use App\Services\EmbeddingService;
use App\Services\Search\MroongaQuery;
use App\Services\SynonymService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SearchKeywordService
{
    /**
     * Embedding サービスが使えないと分かったことを覚えるキャッシュの、タグとキー。
     * 'search_keywords' のタグとは分ける。キーワードを記録するたびにそのタグが空にされ、
     * 覚えた失敗が消えて、入力のたびにまたサービスへ問い合わせてしまうため（#545）。
     */
    private const EMBEDDING_AVAILABILITY_TAG = 'embedding_availability';

    private const EMBEDDING_UNAVAILABLE_KEY = 'search_semantic_suggestions:embedding_unavailable';

    /**
     * 単語登録モード。
     *
     * 'a' = 品詞='名詞' のみ (Igo 生 token 境界、analyzeAsWordTokens mode 'a')
     * 'b' = 入力キーワードそのまま (空白分割、analyzeAsWordTokens mode 'b')
     */
    private string $wordRegistrationMode = 'a';

    /** 7 日以内の減衰係数 */
    private const DECAY_WITHIN_7_DAYS = 10;

    /** 30 日以内の減衰係数 */
    private const DECAY_WITHIN_30_DAYS = 3;

    /** 90 日以内の減衰係数 */
    private const DECAY_WITHIN_90_DAYS = 1;

    /** 90 日超の減衰係数 */
    private const DECAY_OVER_90_DAYS = 0.5;

    /**
     * 検索クエリとその形態素解析結果を 3 テーブルに記録します。
     *
     * @param  string  $query  検索クエリ全文
     * @param  array<int, array{surface: string, pos: string, pos_sub: string, is_proper_noun: bool}>  $keywords  形態素解析結果
     */
    public function recordKeywords(string $query, array $keywords, string $tenantId, ?User $user = null): void
    {
        // 全角スペース → 半角スペースに正規化 (クエリ間の整合性のため)
        $query = SearchHelper::normalizeQuery($query);

        if ($query === '' || $keywords === []) {
            return;
        }

        $userId = $user?->id;
        $now = now();

        $searchQuery = null;

        DB::transaction(function () use ($query, $keywords, $tenantId, $userId, $now, &$searchQuery) {
            // 1. search_queries に UPSERT
            $searchQuery = SearchQuery::where('tenant_id', $tenantId)
                ->where('query_text', $query)
                ->first();

            if ($searchQuery) {
                $searchQuery->increment('search_count');
                $searchQuery->update(['last_searched_at' => $now]);
            } else {
                $searchQuery = SearchQuery::create([
                    'tenant_id' => $tenantId,
                    'query_text' => $query,
                    'search_count' => 1,
                    'user_count' => $userId ? 1 : 0,
                    'last_searched_at' => $now,
                ]);
            }

            // 2. search_keywords に各キーワードを UPSERT
            $keywordSurfaces = [];
            foreach ($keywords as $kw) {
                $surface = $kw['surface'];
                if ($surface === '') {
                    continue;
                }

                $keywordSurfaces[] = $surface;

                $existing = SearchKeyword::where('tenant_id', $tenantId)
                    ->where('keyword', $surface)
                    ->first();

                if ($existing) {
                    $existing->increment('search_count');
                    $existing->update(['last_searched_at' => $now]);
                } else {
                    SearchKeyword::create([
                        'tenant_id' => $tenantId,
                        'keyword' => $surface,
                        'lemma' => $surface,
                        'pos' => $kw['pos'] ?? '',
                        'pos_sub' => $kw['pos_sub'] ?? '',
                        'is_proper_noun' => $kw['is_proper_noun'] ?? false,
                        'search_count' => 1,
                        'user_count' => $userId ? 1 : 0,
                        'last_searched_at' => $now,
                    ]);
                }
            }

            // 3. search_query_words に単語境界トークンを登録 (Phase B)
            // analyzeAsWordTokens で品詞境界の個別単語を抽出し、逆引きインデックスに登録する。
            // これにより "作業" 1 語入力でも "作業 部品 修理" のクエリがサジェストされる。
            // 連結形 (analyze() の出力) は search_keywords にのみ保存し、
            // search_query_words には個別単語のみを登録する。
            $wordTokens = SynonymService::analyzeAsWordTokens($query, $this->wordRegistrationMode);
            $existingWordIds = SearchQueryWord::where('query_id', $searchQuery->id)
                ->pluck('word')
                ->toArray();

            $newWordTokens = array_diff($wordTokens, $existingWordIds);

            if ($newWordTokens !== []) {
                $inserts = array_map(fn (string $word) => [
                    'query_id' => $searchQuery->id,
                    'word' => $word,
                ], array_values($newWordTokens));

                SearchQueryWord::insert($inserts);
            }
        });

        Cache::tags(['search_keywords'])->flush();

        if ($searchQuery) {
            $this->dispatchQueryEmbedding($searchQuery);
        }
    }

    /**
     * 検索クエリ記録時に embedding 計算ジョブをディスパッチします。
     *
     * recordKeywords() 内のトランザクション完了後、新規または更新された
     * search_query に対して ComputeQueryEmbedding ジョブを非同期実行します。
     */
    private function dispatchQueryEmbedding(SearchQuery $searchQuery): void
    {
        if (! config('rag.enabled', false)) {
            return;
        }

        ComputeQueryEmbedding::dispatch($searchQuery->id);
    }

    /**
     * テナント内の人気キーワードを検索回数順に取得します。
     *
     * @return array<int, array{keyword: string, search_count: int, is_proper_noun: bool}>
     */
    public function getPopularKeywords(string $tenantId, int $limit = 10): array
    {
        $cacheKey = "search_popular_keywords:{$tenantId}:{$limit}";

        if (app()->environment('testing')) {
            return $this->fetchPopularKeywords($tenantId, $limit);
        }

        return Cache::tags(['search_keywords'])->remember($cacheKey, 3600, function () use ($tenantId, $limit) {
            return $this->fetchPopularKeywords($tenantId, $limit);
        });
    }

    private function fetchPopularKeywords(string $tenantId, int $limit): array
    {
        return SearchKeyword::where('tenant_id', $tenantId)
            ->orderByDesc('search_count')
            ->limit($limit)
            ->get()
            ->map(fn (SearchKeyword $kw) => [
                'keyword' => $kw->keyword,
                'search_count' => $kw->search_count,
                'is_proper_noun' => $kw->is_proper_noun,
            ])
            ->toArray();
    }

    /**
     * 入力中クエリに対して、lexical（Mroonga 部分一致）と semantic（embedding コサイン類似度）の
     * 統合スコアリングでクエリ全文を提案します。
     *
     * スコアリング:
     * - lexical: match_rate × log2(search_count + 1)
     * - semantic: cosine_similarity スコア（embedding NOT NULL のクエリのみ）
     * - 統合: lexical ∪ semantic、query_text 重複時は max(lexical_score, semantic_score)
     *
     * キャッシュ:
     * - lexical 部分: search_query_suggestions:{tenantId}:{word_hash}:{limit}
     * - semantic 部分: search_semantic_suggestions:{tenantId}:{hash}:{limit}
     *
     * @param  string  $partial  入力中のクエリ (1 文字以上)
     * @param  string  $tenantId  テナント ID
     * @param  int  $limit  上位件数
     * @return array<int, array{query_text: string, search_count: int, match_rate: float, score: float}>
     */
    public function suggestQueries(string $partial, string $tenantId, int $limit = 10): array
    {
        $words = $this->tokenizeForLookup($partial);
        if ($words === [] || $tenantId === '') {
            return [];
        }

        $cacheKeyLexical = 'search_query_suggestions:'.$tenantId.':'.hash('xxh3', implode("\u{1F}", $words)).':'.$limit;

        $lexical = app()->environment('testing')
            ? $this->fetchQuerySuggestions($words, $tenantId, $limit)
            : Cache::tags(['search_keywords'])->remember($cacheKeyLexical, 300, function () use ($words, $tenantId, $limit) {
                return $this->fetchQuerySuggestions($words, $tenantId, $limit);
            });

        $semantic = $this->fetchSemanticSuggestions($partial, $tenantId, $limit);

        return $this->mergeSuggestions($lexical, $semantic, $limit);
    }

    /**
     * 入力テキストを search_query_words の word 列と突合できる単語リストに変換します。
     *
     * recordKeywords() と同じ SynonymService::analyzeAsWordTokens() を使うことで、
     * 検索時に保存された単語とサジェスト時の単語が同じ粒度で比較される。
     *
     * @return array<int, string>
     */
    private function tokenizeForLookup(string $partial): array
    {
        return SynonymService::analyzeAsWordTokens($partial, $this->wordRegistrationMode);
    }

    /**
     * @param  array<int, string>  $words
     * @return array<int, array{query_text: string, search_count: int, match_rate: float, score: float}>
     */
    private function fetchQuerySuggestions(array $words, string $tenantId, int $limit): array
    {
        // 空単語除去。MATCH の組み立てと語のエスケープは MroongaQuery に集約する
        // （#479 計画 §2.4、§2.5）。照合先は search_query_words#ft_word.index（計画 §2.6）。
        $terms = array_values(array_filter(array_map('trim', $words), static fn ($w) => $w !== ''));
        if ($terms === []) {
            return [];
        }

        $query = DB::table('search_queries as sq')
            ->join('search_query_words as sqw', 'sqw.query_id', '=', 'sq.id')
            ->where('sq.tenant_id', $tenantId)
            ->groupBy('sq.id', 'sq.query_text', 'sq.search_count', 'sq.last_searched_at')
            ->orderByRaw('match_count DESC, sq.search_count DESC, sq.last_searched_at DESC')
            ->limit($limit * 4)
            ->selectRaw(
                'sq.id AS query_id, sq.query_text AS query_text, sq.search_count AS search_count, '.
                'sq.last_searched_at AS last_searched_at, COUNT(sqw.id) AS match_count'
            );

        MroongaQuery::whereAnyTerm($query, $terms, SearchQueryWord::FULLTEXT_INDEX_COLUMNS);

        $rows = $query->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $queryIds = $rows->map(static fn ($r) => (int) $r->query_id)->all();
        $totalsByQuery = $this->totalWordCountByQueryIds($queryIds);

        $scored = [];
        foreach ($rows as $row) {
            $queryId = (int) $row->query_id;
            $total = $totalsByQuery[$queryId] ?? 1;
            $match = (int) $row->match_count;
            $count = (int) $row->search_count;
            $matchRate = $match / max(1, $total);
            $weight = $this->periodWeight($row->last_searched_at);
            $score = $matchRate * log($count + 1, 2) * $weight;

            $scored[] = [
                'query_text' => (string) $row->query_text,
                'search_count' => $count,
                'match_rate' => round($matchRate, 4),
                'score' => $score,
            ];
        }

        usort($scored, function (array $a, array $b) {
            return $b['score'] <=> $a['score']
                ?: $b['search_count'] <=> $a['search_count'];
        });

        return array_values(array_slice($scored, 0, $limit));
    }

    /**
     * semantic サジェスト: embedding コサイン類似度で意味的に近いクエリを取得します。
     *
     * キャッシュキー: search_semantic_suggestions:{tenantId}:{hash}:{limit}
     * TTL: 300s
     * tags: search_keywords
     *
     * @return array<int, array{query_text: string, search_count: int, score: float}>
     */
    private function fetchSemanticSuggestions(string $partial, string $tenantId, int $limit): array
    {
        if (! config('rag.enabled', false)) {
            return [];
        }

        // サービスが使えないと分かった直後は、問い合わせない。入力のたびに待たせない（#545）。
        if (Cache::tags([self::EMBEDDING_AVAILABILITY_TAG])->has(self::EMBEDDING_UNAVAILABLE_KEY)) {
            return [];
        }

        $hash = hash('xxh3', $partial);
        $cacheKey = "search_semantic_suggestions:{$tenantId}:{$hash}:{$limit}";

        if (app()->environment('testing')) {
            return $this->computeSemanticSimilaritySearch($partial, $tenantId, $limit) ?? [];
        }

        $cache = Cache::tags(['search_keywords']);
        $cached = $cache->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->computeSemanticSimilaritySearch($partial, $tenantId, $limit);
        if ($result === null) {
            // 失敗は覚えない。キャッシュに入れると、サービスが戻っても 5 分は空のままになる。
            return [];
        }

        $cache->put($cacheKey, $result, 300);

        return $result;
    }

    /**
     * embedding 計算 → コサイン類似度による類似クエリ検索を実行します。
     *
     * 入力中の処理なので、サービスの応答は短い時間しか待たない。待っても候補は得られないため、
     * 使えないと分かったら null を返し、しばらく問い合わせない（呼び出し側が結果をキャッシュしないための区別）。
     *
     * @return array<int, array{query_text: string, search_count: int, score: float}>|null null は embedding の失敗
     */
    private function computeSemanticSimilaritySearch(string $partial, string $tenantId, int $limit): ?array
    {
        try {
            $vector = app(EmbeddingService::class)->embed(
                $partial,
                EmbeddingPurpose::SearchQuery,
                (int) config('rag.embedding_service.suggestion_wait_seconds', 2),
            );
        } catch (\Exception $e) {
            Cache::tags([self::EMBEDDING_AVAILABILITY_TAG])->put(
                self::EMBEDDING_UNAVAILABLE_KEY,
                true,
                (int) config('rag.embedding_service.unavailable_memory_seconds', 30),
            );

            Log::channel(config('rag.log_channel', 'stack'))->warning('Semantic suggest embedding failed', [
                'partial' => $partial,
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $this->computeSemanticSuggestions($vector, $tenantId, $limit);
    }

    /**
     * 全クエリの embedding と入力ベクトルのコサイン類似度を PHP で計算します。
     *
     * @param  array<float>  $vector
     * @return array<int, array{query_text: string, search_count: int, score: float}>
     */
    private function computeSemanticSuggestions(array $vector, string $tenantId, int $limit): array
    {
        $queries = SearchQuery::where('tenant_id', $tenantId)
            ->whereNotNull('embedding')
            ->get(['id', 'query_text', 'search_count', 'embedding', 'last_searched_at']);

        if ($queries->isEmpty()) {
            return [];
        }

        $scored = [];
        foreach ($queries as $q) {
            $stored = unserialize($q->embedding);
            if (! is_array($stored)) {
                continue;
            }
            $similarity = $this->cosineSimilarity($vector, $stored);
            if ($similarity < 0.01) {
                continue;
            }
            $weight = $this->periodWeight($q->last_searched_at);
            $scored[] = [
                'query_text' => $q->query_text,
                'search_count' => (int) $q->search_count,
                'score' => round($similarity * $weight, 4),
            ];
        }

        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_values(array_slice($scored, 0, $limit));
    }

    /**
     * 2 つのベクトルのコサイン類似度を計算します。
     *
     * @param  array<float>  $a
     * @param  array<float>  $b
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        $len = count($a);
        for ($i = 0; $i < $len; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }
        $denom = sqrt($normA) * sqrt($normB);

        return $denom > 0 ? $dot / $denom : 0.0;
    }

    /**
     * lexical と semantic の結果をマージし、重複除去＋スコア降順ソートを行います。
     *
     * @param  array<int, array{query_text: string, search_count: int, score?: float, match_rate?: float}>  $lexical
     * @param  array<int, array{query_text: string, search_count: int, score: float}>  $semantic
     * @return array<int, array{query_text: string, search_count: int, match_rate: float, score: float}>
     */
    private function mergeSuggestions(array $lexical, array $semantic, int $limit): array
    {
        $merged = [];

        foreach ($lexical as $l) {
            $merged[$l['query_text']] = [
                'query_text' => $l['query_text'],
                'search_count' => $l['search_count'],
                'match_rate' => $l['match_rate'] ?? 0.0,
                'score' => $l['score'] ?? 0.0,
            ];
        }

        foreach ($semantic as $s) {
            $key = $s['query_text'];
            if (isset($merged[$key])) {
                if ($s['score'] > $merged[$key]['score']) {
                    $merged[$key]['score'] = $s['score'];
                }
            } else {
                $merged[$key] = [
                    'query_text' => $s['query_text'],
                    'search_count' => $s['search_count'],
                    'match_rate' => 0.0,
                    'score' => $s['score'],
                ];
            }
        }

        usort($merged, fn (array $a, array $b) => $b['score'] <=> $a['score'] ?: $b['search_count'] <=> $a['search_count']);

        return array_values(array_slice($merged, 0, $limit));
    }

    /**
     * 経過日数に基づく減衰係数を返します。
     *
     * @param  Carbon|string|null  $lastSearchedAt  最終検索日時、null の場合は現在時刻とみなす
     */
    private function periodWeight(Carbon|string|null $lastSearchedAt): float
    {
        $date = match (true) {
            $lastSearchedAt instanceof Carbon => $lastSearchedAt,
            is_string($lastSearchedAt) => Carbon::parse($lastSearchedAt),
            default => now(),
        };
        $days = (int) $date->startOfDay()->diffInDays(now()->startOfDay());

        return match (true) {
            $days <= 7 => self::DECAY_WITHIN_7_DAYS,
            $days <= 30 => self::DECAY_WITHIN_30_DAYS,
            $days <= 90 => self::DECAY_WITHIN_90_DAYS,
            default => self::DECAY_OVER_90_DAYS,
        };
    }

    /**
     * @param  array<int, int>  $queryIds
     * @return array<int, int>
     */
    private function totalWordCountByQueryIds(array $queryIds): array
    {
        if ($queryIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($queryIds), '?'));
        $rows = DB::select(
            "SELECT query_id, COUNT(*) AS total FROM search_query_words WHERE query_id IN ({$placeholders}) GROUP BY query_id",
            $queryIds
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->query_id] = (int) $row->total;
        }

        return $map;
    }
}
