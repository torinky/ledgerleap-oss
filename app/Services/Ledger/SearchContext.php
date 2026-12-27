<?php

namespace App\Services\Ledger;

use App\Services\Search\SearchScopeQuery;
use App\Services\SynonymService;
use Illuminate\Support\Str;

class SearchContext
{
    /**
     * 検索文字列
     *
     * @var string
     */
    private $search;

    /**
     * 検索キーワード（打った語）
     *
     * 打った語どうしは AND でつなぐ。形態素の断片は入れない（#484）。
     *
     * @var array
     */
    public $keywords = [];

    /**
     * 打った語ごとの名詞の検索語（#484 の経路 2）
     *
     * 名詞の検索語が打った語と同じになる語と、名詞を含まない語はキーを持たない。
     *
     * @var array<string, array<int, string>>
     */
    public array $nounTerms = [];

    /**
     * 検索した語（打った語と名詞の検索語）ごとの類義語
     *
     * @var array
     */
    public $synonyms = [];

    /**
     * kind 付きの検索候補
     *
     * @var array<int, array{term:string, kind:string}>
     */
    public array $selectedTerms = [];

    /**
     * 検索 trace
     *
     * @var array<string, mixed>
     */
    public array $trace = [];

    /**
     * ハイライト用の語句
     *
     * @var array
     */
    public $highlights = [];

    /**
     * フィルター条件
     *
     * @var array
     */
    public $filter = [];

    /**
     * タグ
     *
     * @var array
     */
    public $tags = [];

    /**
     * 正規化済みの検索文字列
     */
    private string $normalizedSearch = '';

    private SynonymService $synonymService;

    /**
     * コンストラクタ
     *
     * @param  string  $search  検索文字列
     * @param  array  $filter  フィルター条件
     */
    public function __construct(SynonymService $synonymService)
    {
        $this->synonymService = $synonymService;
    }

    /**
     * 検索文字列を設定する
     *
     * @param  string  $search  検索文字列
     */
    public function setSearch($search)
    {
        $this->search = $search;
        $this->updateContext();
    }

    /**
     * 検索キーワードを設定する
     *
     * @param  array  $keywords  検索キーワード
     */
    public function setKeywords(array $keywords)
    {
        $this->keywords = $keywords;
        $this->nounTerms = $this->buildNounTerms($keywords);
        $this->updateSynonymsAndHighlights();
        $this->trace = $this->buildTrace();
    }

    /**
     * ハイライト用の語句を設定する
     *
     * @param  array  $highlights  ハイライト用の語句
     */
    public function setHighlights(array $highlights)
    {
        $this->highlights = $highlights;
    }

    /**
     * フィルター条件を設定する
     *
     * @param  array  $filter  フィルター条件
     */
    public function setFilter(array $filter)
    {
        $this->filter = $filter;
    }

    /**
     * 検索文字列から検索キーワード、タグ、類義語、ハイライト用の語句を更新する
     */
    private function updateContext()
    {
        $this->normalizedSearch = $this->normalizeSearch($this->search);
        [$this->keywords, $this->tags] = $this->extractKeywordsAndTags($this->search);
        $this->nounTerms = $this->buildNounTerms($this->keywords);
        $this->updateSynonymsAndHighlights();
        $this->trace = $this->buildTrace();
    }

    /**
     * 類義語とハイライト用の語句を更新する
     */
    private function updateSynonymsAndHighlights()
    {
        $searchTerms = $this->getSearchTerms();
        $this->synonyms = $this->findSynonyms($searchTerms);
        $this->selectedTerms = $this->findSelectedTerms($searchTerms);
        $this->highlights = $this->generateHighlights($searchTerms, $this->synonyms, $this->filter);
    }

    /**
     * 検索文字列を正規化する
     */
    private function normalizeSearch(string $search): string
    {
        $text = mb_convert_kana($search, 'asKV', 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';

        return $text;
    }

    /**
     * 検索文字列から検索キーワードとタグを抽出する。
     *
     * 語の切り出しは `SearchScopeQuery::tokenize()` に合わせる（Issue #419）。
     * 規則が二つあると、`#"[DEMO] 営業日報"` の後半が本文の検索語として残り、
     * 打っていない語で結果が絞られる。
     *
     * @param  string  $search  検索文字列
     * @return array 検索キーワードとタグの配列
     */
    private function extractKeywordsAndTags($search)
    {
        $text = $this->normalizeSearch((string) $search);
        $words = SearchScopeQuery::tokenize($text);

        if (empty($words)) {
            return [[], []];
        }

        $tags = [];
        $keywords = [];

        foreach ($words as $word) {
            // `OR` は範囲トークンを結ぶ演算子であり、本文の検索語ではない。
            if (mb_strtoupper($word) === 'OR') {
                continue;
            }

            // `-#完了` は除外の指定であり、本文の検索語ではない。
            // Mroonga の BOOLEAN MODE では `-` が否定演算子なので、素の語として渡すと
            // 打っていない条件で本文が絞られる余地が残る。
            if (Str::startsWith($word, ['-#', '-＃'])) {
                continue;
            }

            if (Str::startsWith($word, ['#', '＃'])) {
                foreach (SearchScopeQuery::splitAlternatives($word) as $tag) {
                    $tags[] = $tag;
                }

                continue;
            }

            // 形態素の断片はキーワードに足さない。断片を AND の必須語にすると、
            // 打った語を同義語で言い換えた台帳が断片の条件で落ちる（#484）。
            // 名詞の断片は buildNounTerms() が経路 2 として別に持つ。
            foreach (preg_split('/\s+/u', $word) ?: [] as $piece) {
                if ($piece !== '') {
                    $keywords[] = $piece;
                }
            }
        }

        $keywords = array_values(array_unique(array_filter(array_map(
            static fn ($keyword) => trim((string) $keyword),
            $keywords
        ), static fn (string $keyword) => $keyword !== '')));
        $tags = array_values(array_unique(array_filter(array_map(
            static fn ($tag) => trim((string) $tag),
            $tags
        ), static fn (string $tag) => $tag !== '')));

        return [$keywords, $tags];
    }

    /**
     * 打った語ごとに、経路 2 の名詞の検索語を作る（#484）。
     *
     * 名詞の検索語が打った語そのもの 1 つだけの場合（「総勘定元帳」「SUS-304」）と、
     * 名詞がない場合（「壊れた」）は、経路 1 と同じか作れないので持たない。
     *
     * @param  array<int, string>  $keywords  打った語
     * @return array<string, array<int, string>>
     */
    private function buildNounTerms(array $keywords): array
    {
        $nounTerms = [];

        foreach ($keywords as $keyword) {
            $keyword = (string) $keyword;
            $terms = SynonymService::nounTerms($keyword);

            if ($terms === [] || $terms === [$keyword]) {
                continue;
            }

            $nounTerms[$keyword] = $terms;
        }

        return $nounTerms;
    }

    /**
     * 実際に検索した語（打った語と名詞の検索語）を、重複なく出現順に返す。
     *
     * 検索結果カードのバッジ、類義語、ハイライトはこの語から作る。
     * 捨てた語（「する」「を」など）は含まない（#484）。
     *
     * @return array<int, string>
     */
    public function getSearchTerms(): array
    {
        return self::flattenSearchTerms($this->keywords, $this->nounTerms);
    }

    /**
     * 打った語と名詞の検索語を、重複なく出現順に並べる。
     *
     * Livewire の画面は `SearchContext` を持たず、`keywords` と `nounTerms` を別々に受け取るため、
     * 静的関数としても呼べるようにしている。
     *
     * @param  array<int, string>  $keywords
     * @param  array<string, array<int, string>>  $nounTerms
     * @return array<int, string>
     */
    public static function flattenSearchTerms(array $keywords, array $nounTerms): array
    {
        $terms = [];

        foreach ($keywords as $keyword) {
            $terms[] = (string) $keyword;

            foreach ($nounTerms[$keyword] ?? [] as $nounTerm) {
                $terms[] = (string) $nounTerm;
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * 打った語 1 つを探す経路を、`MroongaQuery::whereAnyPath()` の形で返す（#484）。
     *
     * 経路 1 は打った語かその同義語。
     * 経路 2 は名詞の検索語ごとに語かその同義語で、検索語どうしは AND になる。
     *
     * @return array<int, array<int, array<int, string>>> 経路 > 語群 > 語
     */
    public function getKeywordPaths(string $keyword): array
    {
        $paths = [[$this->getFlattenedSynonymsForKeyword($keyword)]];

        $nounGroups = array_map(
            fn (string $nounTerm) => $this->getFlattenedSynonymsForKeyword($nounTerm),
            $this->nounTerms[$keyword] ?? []
        );

        if ($nounGroups !== []) {
            $paths[] = $nounGroups;
        }

        return $paths;
    }

    /**
     * 検索キーワードから類義語を取得する
     *
     * @param  array  $keywords  検索キーワード
     * @return array 類義語の配列
     */
    private function findSynonyms($keywords)
    {
        $synonyms = [];

        foreach ($keywords as $keyword) {
            $synonyms[$keyword] = $this->synonymService->getSynonymsFromWord($keyword);
        }

        return $synonyms;
    }

    /**
     * 検索候補を kind 付きで取得する
     *
     * @return array<int, array{term:string, kind:string}>
     */
    private function findSelectedTerms(array $keywords): array
    {
        $selectedTerms = [];

        foreach ($keywords as $keyword) {
            $terms = $this->synonymService->getSearchTermsFromWord($keyword);

            foreach ($terms as $term) {
                $value = trim((string) ($term['term'] ?? ''));
                if ($value === '') {
                    continue;
                }

                if (! isset($selectedTerms[$value])) {
                    $selectedTerms[$value] = [
                        'term' => $value,
                        'kind' => (string) ($term['kind'] ?? 'synonym'),
                    ];
                }
            }
        }

        return array_values($selectedTerms);
    }

    /**
     * 検索キーワード、類義語、フィルター条件からハイライト用の語句を生成する
     *
     * @param  array  $keywords  検索キーワード
     * @param  array  $synonyms  類義語
     * @param  array  $filter  フィルター条件
     * @return array ハイライト用の語句の配列
     */
    private function generateHighlights($keywords, $synonyms, $filter)
    {
        $highlights = array_merge($keywords, $this->flattenSynonyms($synonyms), $filter);
        if (empty($highlights)) {
            return [];
        }

        return array_unique($highlights);
    }

    /**
     * 類義語の配列を平坦化する
     *
     * @param  array  $synonyms  類義語の配列
     * @return array 平坦化された類義語の配列
     */
    public function flattenSynonyms($synonyms)
    {
        $result = [];
        foreach ($synonyms as $key => $synonym) {
            $result = $this->getArr($synonym, $result, $synonyms[$key]);
        }
        $result = array_unique($result);

        return $result;
    }

    /**
     * SQLクエリ用の出力を生成する
     *
     * @return string SQLクエリ用の出力
     */
    public function __toString()
    {
        if (empty($this->selectedTerms)) {
            return '';
        }
        $result = array_merge(
            array_map(static fn (array $term) => $term['term'], $this->selectedTerms),
            $this->filter
        );
        $result = array_values(array_unique(array_filter(array_map(
            static fn ($term) => trim((string) $term),
            $result
        ), static fn (string $term) => $term !== '')));

        return implode(' ', $result);
    }

    /**
     * 配列または値を結合または追加する
     *
     * @param  mixed  $synonym  結合または追加する値
     * @param  array  $result  結合または追加する配列
     * @param  array  $synonyms  $synonymが配列の場合に結合する配列
     * @return array 結合または追加された配列
     */
    public function getArr(mixed $synonym, mixed $result, $synonyms): mixed
    {
        if (is_array($synonym)) {
            $result = array_merge($result, $synonyms);
        } else {
            $result[] = $synonym;
        }

        return $result;
    }

    /**
     * キーワードに対応する平坦化された類義語の配列を取得する
     */
    public function getFlattenedSynonymsForKeyword(string $keyword): array
    {
        $synonyms = $this->synonyms[$keyword] ?? [];

        return array_merge([$keyword], $this->flattenSynonyms($synonyms));
    }

    /**
     * 検索 trace を返す
     *
     * @return array<string, mixed>
     */
    public function getTrace(): array
    {
        if ($this->trace !== []) {
            return $this->trace;
        }

        return $this->buildTrace();
    }

    /**
     * 検索 trace を組み立てる
     *
     * @return array<string, mixed>
     */
    private function buildTrace(): array
    {
        return [
            'original_q' => $this->search ?? '',
            'normalized_q' => $this->normalizedSearch,
            'keywords' => $this->keywords,
            'noun_terms' => $this->nounTerms,
            'tags' => $this->tags,
            'selected_terms' => $this->selectedTerms,
            'excluded_terms' => [],
            'highlights' => $this->highlights,
        ];
    }
}
