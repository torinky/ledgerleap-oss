<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Services\RagSearchService;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 台帳リストの 1 ページ分の記録を引く（#513）。
 *
 * 旧一覧（RecordsTable）と新一覧（V2\IndexManager）が、同じ条件から同じ記録を同じ順で得るための共有点である。
 * 通常検索（LedgerListQuery）と意味検索（RAG）、件数、ファセット、ページング、台帳定義の読み込みを担う。
 * コンポーネントの状態（件数のキャッシュ、イベントの送信、性能ログ）は呼び出し側に残す。
 * 権限の絞り込みは、台帳定義 ID を作る段（LedgerListQuery::resolveTargetDefineIds()）で済んでいる前提とする。
 */
class LedgerListRecords
{
    public function __construct(private readonly LedgerListQuery $query) {}

    /**
     * @param  array<int, int>  $targetDefineIds  LedgerListQuery::resolveTargetDefineIds() の ids
     * @param  array<int|string, string>  $filter  列 ID をキーにした列フィルタ
     * @param  int|null  $knownTotal  通常検索で件数を数え直さないとき、既知の件数。null なら数える
     * @param  bool  $semantic  意味検索（RAG）で引くか。呼び出し側が「有効かつ検索語あり」を判断して渡す
     * @param  mixed  $user  意味検索の権限判定に渡す利用者
     * @param  bool  $byDefine  新一覧の流れ（#514）。台帳定義ごとの件数とステータスの内訳を返し、同じ台帳の記録を分けない。
     *                          台帳の並びは、検索語があれば結果全体の平均スコアの高い順（通常は composite_score、
     *                          意味検索は semantic_score）、無ければ台帳定義 ID の昇順。旧一覧は false のまま
     * @param  array<int, array{hits: int, statuses: array<string, int>, score: float}>|null  $knownDefineCounts
     *                                                                                                            byDefine で件数を数え直さないとき、前回の台帳ごとの件数（並びもこの順に従う）
     * @param  array{0: Carbon, 1: Carbon}|null  $createdRange  作成日の範囲（新一覧の期間）。null なら絞らない
     * @param  int|null  $ownerId  「自分の」の利用者 ID（作った人か直近で変えた人）。null なら絞らない
     */
    public function fetch(
        array $targetDefineIds,
        SearchContext $searchContext,
        string $search,
        array $filter,
        string $status,
        string $orderBy,
        bool $orderAsc,
        int $perPage,
        bool $semantic,
        mixed $user = null,
        ?int $knownTotal = null,
        bool $byDefine = false,
        ?array $knownDefineCounts = null,
        ?array $createdRange = null,
        ?int $ownerId = null,
    ): LedgerListPage {
        return $semantic
            ? $this->fetchSemantic($targetDefineIds, $searchContext, $search, $filter, $status, $orderBy, $orderAsc, $perPage, $user, $byDefine, $createdRange, $ownerId)
            : $this->fetchNormal($targetDefineIds, $searchContext, $filter, $status, $orderBy, $orderAsc, $perPage, $knownTotal, $byDefine, $search !== '', $knownDefineCounts, $createdRange, $ownerId);
    }

    /**
     * 台帳定義ごとの件数とステータスの内訳（通常検索）。ステータスを含む全条件の AND で数える。
     * 返す順が流れの順（台帳の開始位置の基準）になる。$orderByScore なら結果全体の平均 composite_score
     * （正の値だけ。RecordsGroupingService と同じ数え方）の高い順、同点と既定は台帳定義 ID の昇順。
     *
     * @param  array<int, int>  $targetDefineIds
     * @param  array<int|string, string>  $filter
     * @param  array{0: Carbon, 1: Carbon}|null  $createdRange  作成日の範囲。null なら絞らない
     * @return array<int, array{hits: int, statuses: array<string, int>, score: float}> 記録のある台帳定義だけ
     */
    public function defineCounts(array $targetDefineIds, SearchContext $searchContext, array $filter, string $status, bool $orderByScore = false, ?array $createdRange = null, ?int $ownerId = null): array
    {
        // 検索語、列フィルタ、ステータス、期間、「自分の」の無い通常の一覧は、索引だけで数える（#516）。
        if ($status === '' && $createdRange === null && $ownerId === null && $this->query->isPlainScope($searchContext, $filter)) {
            $fast = $this->defineCountsFromIndexes($targetDefineIds);
            if ($fast !== null) {
                return $this->orderDefineCounts($fast, $orderByScore);
            }
        }

        $rows = $this->query->recordsQuery($targetDefineIds, $searchContext, $filter, $status, 'default', true, createdRange: $createdRange, ownerId: $ownerId)
            ->reorder()
            ->toBase()
            // 全文検索の無いときだけ、索引を指名する（MATCH と併せると全文索引が使えない）。
            ->when($this->query->isPlainScope($searchContext, $filter), fn ($query) => $query->from(new Expression('`ledgers` FORCE INDEX (`'.Ledger::INDEX_DEFINE_STATUS.'`)')))
            ->select(['ledger_define_id', 'status'])
            ->selectRaw('COUNT(*) AS aggregate')
            ->selectRaw('SUM(CASE WHEN composite_score > 0 THEN composite_score ELSE 0 END) AS score_sum')
            ->selectRaw('SUM(CASE WHEN composite_score > 0 THEN 1 ELSE 0 END) AS score_count')
            // 差戻し（作成中のうち、直近の履歴に差し戻し日時があるもの）。状態の内訳には別のキーで足す。
            ->selectRaw('SUM(CASE WHEN ledgers.status = ? AND EXISTS (SELECT 1 FROM ledger_diffs WHERE ledger_diffs.id = ledgers.latest_diff_id AND ledger_diffs.returned_at > ?) THEN 1 ELSE 0 END) AS returned_count', [WorkflowStatus::DRAFT->value, '1970-01-02'])
            ->groupBy('ledger_define_id', 'status')
            ->get();

        $counts = [];
        $scores = [];
        foreach ($rows as $row) {
            $defineId = (int) $row->ledger_define_id;
            $counts[$defineId] ??= ['hits' => 0, 'statuses' => [], 'score' => 0.0];
            $counts[$defineId]['hits'] += (int) $row->aggregate;
            $statusKey = (string) ($row->status ?? '');
            $counts[$defineId]['statuses'][$statusKey] = ($counts[$defineId]['statuses'][$statusKey] ?? 0) + (int) $row->aggregate;
            if ((int) $row->returned_count > 0) {
                $counts[$defineId]['statuses'][Ledger::STATUS_RETURNED] = ($counts[$defineId]['statuses'][Ledger::STATUS_RETURNED] ?? 0) + (int) $row->returned_count;
            }
            $scores[$defineId] = [($scores[$defineId][0] ?? 0.0) + (float) $row->score_sum, ($scores[$defineId][1] ?? 0) + (int) $row->score_count];
        }
        foreach ($scores as $defineId => [$sum, $count]) {
            $counts[$defineId]['score'] = $count > 0 ? round($sum / $count, 1) : 0.0;
        }

        return $this->orderDefineCounts($counts, $orderByScore);
    }

    /**
     * 台帳定義ごとの件数と内訳を、索引だけで数える（検索語、列フィルタ、ステータス、期間が無いとき）。
     * GROUP BY の経路（defineCounts の続き）と同じ形、同じ値を返す。内訳が合わなければ null。
     *
     * @param  array<int, int>  $targetDefineIds
     * @return array<int, array{hits: int, statuses: array<string, int>, score: float}>|null
     */
    private function defineCountsFromIndexes(array $targetDefineIds): ?array
    {
        $aggregates = app(LedgerDefineAggregates::class);
        $breakdown = $aggregates->statusBreakdown($targetDefineIds);
        if ($breakdown === null) {
            return null;
        }
        $defineIds = array_keys($breakdown);
        $returned = $defineIds === [] ? [] : $aggregates->returnedCounts($defineIds);
        $scores = $defineIds === [] ? [] : $aggregates->scores($defineIds);

        $counts = [];
        foreach ($breakdown as $defineId => $statuses) {
            if (($returned[$defineId] ?? 0) > 0) {
                $statuses[Ledger::STATUS_RETURNED] = $returned[$defineId];
            }
            $positive = $scores[$defineId]['count'] ?? 0;
            $counts[$defineId] = [
                'hits' => array_sum(array_diff_key($statuses, [Ledger::STATUS_RETURNED => true])),
                'statuses' => $statuses,
                'score' => $positive > 0 ? round($scores[$defineId]['sum'] / $positive, 1) : 0.0,
            ];
        }

        return $counts;
    }

    /**
     * 台帳定義ごとの件数を流れの順に並べる。$orderByScore なら score の高い順、同点と既定は台帳定義 ID の昇順。
     *
     * @param  array<int, array{hits: int, statuses: array<string, int>, score: float}>  $counts
     * @return array<int, array{hits: int, statuses: array<string, int>, score: float}>
     */
    private function orderDefineCounts(array $counts, bool $orderByScore): array
    {
        uksort($counts, fn ($a, $b) => $orderByScore
            ? [$counts[$b]['score'], (int) $a] <=> [$counts[$a]['score'], (int) $b]
            : (int) $a <=> (int) $b);

        return $counts;
    }

    private function fetchNormal(
        array $targetDefineIds,
        SearchContext $searchContext,
        array $filter,
        string $status,
        string $orderBy,
        bool $orderAsc,
        int $perPage,
        ?int $knownTotal,
        bool $byDefine = false,
        bool $orderDefinesByScore = false,
        ?array $knownDefineCounts = null,
        ?array $createdRange = null,
        ?int $ownerId = null,
    ): LedgerListPage {
        $timings = [];

        $counted = $knownTotal === null;
        $facetDefineIds = null;
        $defineCounts = null;
        $timings['ledger_records_query_count_ms'] = 0.0;
        if ($byDefine) {
            if ($counted) {
                // 台帳ごとの集計 1 本から、件数、ファセット、流れの順を出す（count と distinct の 2 本を置き換える）。
                $countStartedAt = microtime(true);
                $defineCounts = $this->defineCounts($targetDefineIds, $searchContext, $filter, $status, $orderDefinesByScore, $createdRange, $ownerId);
                $timings['ledger_records_query_count_ms'] = (microtime(true) - $countStartedAt) * 1000;
            } else {
                $defineCounts = $knownDefineCounts ?? [];
            }
        }

        $prepStartedAt = microtime(true);
        // 台帳定義 ID の昇順と同じなら FIELD を付けない。付けると (ledger_define_id, default_sort_value) の索引で並べられない。
        $defineOrder = $byDefine ? array_keys($defineCounts) : [];
        $ascending = $defineOrder;
        sort($ascending);
        $query = $this->query->recordsQuery(
            $targetDefineIds, $searchContext, $filter, $status, $orderBy, $orderAsc,
            $defineOrder !== $ascending ? $defineOrder : null,
            $createdRange,
            $ownerId,
        );
        $timings['ledger_records_query_prep_ms'] = (microtime(true) - $prepStartedAt) * 1000;

        if ($counted && $byDefine) {
            $total = array_sum(array_column($defineCounts, 'hits'));
            $facetDefineIds = array_keys($defineCounts);
        } elseif ($counted) {
            $countStartedAt = microtime(true);
            $total = $query->count();
            $timings['ledger_records_query_count_ms'] = (microtime(true) - $countStartedAt) * 1000;
            // reorder() と select() が要る。元のクエリは ORDER BY に SELECT list へ無い列を含んでおり、
            // そのまま DISTINCT を付けると MySQL が 3065 で落ちる。並び順はファセットの集計に関係しない。
            $facetDefineIds = (clone $query)->reorder()->select('ledger_define_id')->distinct()->pluck('ledger_define_id')->all();
        } else {
            $total = $knownTotal;
        }

        $paginateStartedAt = microtime(true);
        // 通常の一覧は、台帳 1 つずつ、並びの索引の端から必要な件数だけ読む（#516）。
        $records = $byDefine && $defineCounts !== [] && $this->query->isPlainScope($searchContext, $filter)
            ? $this->pageByDefine($defineCounts, $targetDefineIds, $searchContext, $filter, $status, $orderBy, $orderAsc, $perPage, $createdRange, $ownerId)
            : $query->simplePaginate($perPage);
        $timings['ledger_records_query_paginate_ms'] = (microtime(true) - $paginateStartedAt) * 1000;

        $defineLoadStartedAt = microtime(true);
        $records->getCollection()->load(['define:id,folder_id,workflow_enabled,column_define']);
        $timings['ledger_records_define_load_ms'] = (microtime(true) - $defineLoadStartedAt) * 1000;

        return new LedgerListPage(
            records: $records,
            defineRecords: $this->defineRecords($records),
            total: $total,
            counted: $counted,
            facetDefineIds: $facetDefineIds,
            timings: $timings,
            defineCounts: $counted ? $defineCounts : null,
        );
    }

    /**
     * 台帳ごとの件数（流れの順）をたどり、ページに掛かる台帳だけを 1 つずつ引いて、1 ページを組み立てる。
     *
     * 複数の台帳を 1 本の IN で並べると、台帳の昇順と、スコアや作成日の降順の組になり、索引で並べられない。
     * 台帳 1 つなら、並びの列を持つ索引を端から読める（記録 60 万件で 14 秒が数十ミリ秒）。
     * 返す記録と順は、simplePaginate と同じである（台帳の流れの順、台帳の中は指定の並び）。
     *
     * @param  array<int, array{hits: int}>  $defineCounts  流れの順の台帳ごとの件数
     * @param  array{0: Carbon, 1: Carbon}|null  $createdRange
     * @param  int|null  $ownerId  「自分の」の利用者 ID。null なら絞らない
     */
    private function pageByDefine(array $defineCounts, array $targetDefineIds, SearchContext $searchContext, array $filter, string $status, string $orderBy, bool $orderAsc, int $perPage, ?array $createdRange, ?int $ownerId = null): Paginator
    {
        $page = Paginator::resolveCurrentPage();
        $start = max(0, ($page - 1) * $perPage);
        $need = $perPage + 1; // 次のページがあるかを知るため、1 件多く読む。
        $items = new EloquentCollection;
        $cursor = 0;
        foreach ($defineCounts as $defineId => $count) {
            $rangeStart = $cursor;
            $cursor += (int) $count['hits'];
            if ($start >= $cursor) {
                continue;
            }
            $take = $need - $items->count();
            $rows = $this->query->recordsQuery([(int) $defineId], $searchContext, $filter, $status, $orderBy, $orderAsc, null, $createdRange, $ownerId)
                ->offset(max(0, $start - $rangeStart))
                ->limit($take)
                ->get();
            $items = $items->concat($rows);
            if ($items->count() >= $need) {
                break;
            }
        }

        return new Paginator($items->values(), $perPage, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']);
    }

    private function fetchSemantic(
        array $targetDefineIds,
        SearchContext $searchContext,
        string $search,
        array $filter,
        string $status,
        string $orderBy,
        bool $orderAsc,
        int $perPage,
        mixed $user,
        bool $byDefine = false,
        ?array $createdRange = null,
        ?int $ownerId = null,
    ): LedgerListPage {
        $timings = ['ledger_records_query_prep_ms' => 0.0, 'ledger_records_query_count_ms' => 0.0, 'ledger_records_query_paginate_ms' => 0.0];

        // セマンティック検索では元のキーワードのみを使う（同義語展開はしない）。
        // ベクトル検索は意味の近さを計算するため、同義語を足すとクエリの意味がぼやけて精度が落ちる。
        $searchQuery = ! empty($searchContext->keywords) ? implode(' ', $searchContext->keywords) : $search;

        $ragResults = app(RagSearchService::class)->searchLedgers(
            query: $searchQuery,
            limit: 1000, // 十分な件数を取得し、後でソートとページングをする
            filters: array_merge($filter, [
                'user' => $user,
                'ledger_define_ids' => $targetDefineIds,
            ])
        );

        $currentPage = Paginator::resolveCurrentPage();

        if (empty($ragResults)) {
            $timings['ledger_records_define_load_ms'] = 0.0;

            return new LedgerListPage(
                records: new LengthAwarePaginator([], 0, $perPage, $currentPage),
                defineRecords: collect()->keyBy('id'),
                total: 0,
                counted: true,
                facetDefineIds: [], // 0 件なのでファセットも空にする。前の検索の値が残ってはならない
                timings: $timings,
                defineCounts: $byDefine ? [] : null,
            );
        }

        $ledgerIds = array_column($ragResults, 'ledger_id');
        $scoreMap = collect($ragResults)->pluck('max_score', 'ledger_id');

        $ledgers = Ledger::whereIn('id', $ledgerIds)
            ->select(LedgerListQuery::SELECT_COLUMNS)
            ->whereIn('ledger_define_id', $targetDefineIds)
            ->when(! empty($status), fn ($query) => $query->statusFilter($status))
            ->when($createdRange !== null, fn ($query) => $query->whereBetween('ledgers.created_at', $createdRange))
            ->when($ownerId !== null, fn ($query) => $query->ownedBy($ownerId))
            ->get();

        $defineLoadStartedAt = microtime(true);
        $ledgers->load(['define:id,folder_id,workflow_enabled,column_define']);
        $timings['ledger_records_define_load_ms'] = (microtime(true) - $defineLoadStartedAt) * 1000;

        $ledgers->each(function ($ledger) use ($scoreMap) {
            $ledger->semantic_score = $scoreMap[$ledger->id] ?? 0;
        });

        // 意味検索で composite_score が選ばれているときは semantic_score で並べる。
        $sortBy = $orderBy === 'composite_score' ? 'semantic_score' : $orderBy;
        $sorted = $ledgers->sortBy($sortBy, SORT_REGULAR, ! $orderAsc);

        // 新一覧は同じ台帳の記録を分けない。台帳を結果全体の平均 semantic_score（検索語との関連度）の高い順に並べ、
        // 台帳の中は上の並びを保つ。平均が同じなら台帳定義 ID の昇順。
        $defineCounts = null;
        if ($byDefine) {
            $groups = $sorted->groupBy('ledger_define_id');
            // 差戻し（作成中のうち直近の履歴に差し戻し日時があるもの）の記録 ID。作成中の記録だけを 1 回の問い合わせで引く。
            $draftIds = $sorted->filter(fn ($ledger) => $ledger->status === WorkflowStatus::DRAFT && $ledger->latest_diff_id)->pluck('latest_diff_id', 'id');
            $returnedDiffIds = $draftIds->isEmpty()
                ? []
                : array_flip(LedgerDiff::query()->whereIn('id', $draftIds->values())->where('returned_at', '>', '1970-01-02')->pluck('id')->all());
            $returnedLedgerIds = $draftIds->filter(fn ($diffId) => isset($returnedDiffIds[$diffId]))->all();
            $defineCounts = [];
            foreach ($groups as $defineId => $records) {
                $defineCounts[(int) $defineId] = [
                    'hits' => $records->count(),
                    'statuses' => $records->countBy(fn ($ledger) => (string) ($ledger->status?->value ?? ''))->all()
                        + array_filter([Ledger::STATUS_RETURNED => $records->filter(fn ($ledger) => isset($returnedLedgerIds[$ledger->id]))->count()]),
                    'score' => round((float) $records->avg('semantic_score'), 4),
                ];
            }
            $defineCounts = $this->orderDefineCounts($defineCounts, true);
            $sorted = collect(array_keys($defineCounts))->flatMap(fn ($defineId) => $groups[$defineId])->values();
        }

        $total = $sorted->count();
        $records = new LengthAwarePaginator(
            $sorted->slice(($currentPage - 1) * $perPage, $perPage)->values(),
            $total,
            $perPage,
            $currentPage
        );

        return new LedgerListPage(
            records: $records,
            defineRecords: $this->defineRecords($records),
            total: $total,
            counted: true,
            // 母集団は実際にヒットしたレコード。
            facetDefineIds: $sorted->pluck('ledger_define_id')->unique()->values()->all(),
            timings: $timings,
            defineCounts: $defineCounts,
        );
    }

    /**
     * 台帳定義ごとのパンくず（フォルダの祖先と、そのフォルダ）。
     *
     * @param  Collection<int, LedgerDefine>  $defineRecords  id をキーにした台帳定義
     * @return array<int, array<int, mixed>>
     */
    public function breadcrumbsPerDefine(Collection $defineRecords): array
    {
        $breadcrumbs = [];
        foreach ($defineRecords as $define) {
            $breadcrumbs[$define->id] = $define->folder
                ? $define->folder->ancestors->push($define->folder)->all()
                : [];
        }

        return $breadcrumbs;
    }

    /**
     * 表示レベルで絞った列の定義（order 順）。
     *
     * @param  Collection<int, LedgerDefine>  $defineRecords  id をキーにした台帳定義
     * @return Collection<int, Collection>
     */
    public function visibleColumns(Collection $defineRecords, int $displayLevel): Collection
    {
        return $defineRecords->map(function ($define) use ($displayLevel) {
            return collect($define->column_define)
                ->filter(fn ($column) => ($column->display_level ?? 3) <= $displayLevel)
                ->sortBy('order');
        });
    }

    /**
     * 利用者が並べ替えた列順を適用する（画面だけ。CSV の列順は変えない）。
     * order にある列をその順で先に、無い列（後から足された列）は元の order 順のまま後ろへ置く。
     *
     * @param  Collection<int, mixed>  $columns  定義の order 順の列
     * @param  array<int, int>  $order  列 ID の並び
     * @return Collection<int, mixed>
     */
    public function applyColumnOrder(Collection $columns, array $order): Collection
    {
        if ($order === []) {
            return $columns;
        }
        $position = array_flip($order);

        // sortBy は安定なので、order に無い列は元の並びを保つ。
        return $columns->sortBy(fn ($column) => $position[(int) ($column->id ?? -1)] ?? PHP_INT_MAX);
    }

    /**
     * ページに載った記録が属する台帳定義（フォルダの祖先とタグ付き）。
     *
     * @return Collection<int, LedgerDefine>
     */
    private function defineRecords(PaginatorContract $records): Collection
    {
        $ids = $records->pluck('ledger_define_id')->unique()->toArray();

        return LedgerDefine::whereIn('id', $ids)
            ->with(['folder.ancestors', 'tags'])
            ->get()
            ->keyBy('id');
    }
}
