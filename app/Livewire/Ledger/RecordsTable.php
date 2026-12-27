<?php

namespace App\Livewire\Ledger;

use App\Helpers\SearchHelper;
use App\Http\Requests\Ledger\SearchRequest;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\BuildsLedgerListSignature;
use App\Livewire\Traits\HandlesFileInspectorSelection;
use App\Livewire\Traits\HasSortingLabels;
use App\Livewire\Traits\InitializesTenantContext;
use App\Livewire\Traits\LogPerformance;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerDefineStatsService;
use App\Services\Ledger\LedgerListQuery;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\RecordsGroupingService;
use App\Services\Ledger\SearchContext;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\SynonymService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Manages the records table UI for displaying and interacting with ledger records.
 *
 * Handles search, filtering, sorting, pagination, and file inspector integration
 * for the ledger records list view. Supports both semantic and keyword search modes.
 *
 * @property-read array $exportSearchOptions
 */
#[Lazy(isolate: false)]
class RecordsTable extends BaseLivewireComponent
{
    use BuildsLedgerListSignature;
    use HandlesFileInspectorSelection;
    use HasSortingLabels;
    use InitializesTenantContext;
    use LogPerformance;
    use Toast;
    use WithPagination;

    #[Reactive]
    public $perPage = 100;

    public string|int|null $currentTenantId = null;

    public bool $hasDispatchedLedgerSectionsRendered = false;

    #[Reactive]
    public $search = '';

    #[Reactive]
    public $orderBy = 'composite_score';

    #[Reactive]
    public $orderAsc = false;

    #[Reactive]
    public $filterStatus = '';

    #[Reactive]
    public $filter = [];

    public $defineId = null;

    public $ledgerDefineRecords;

    public $folderRecords;

    public $currentFolder = null;

    public int $prepareFolderAssetInvocationCount = 0;

    public $breadcrumbs = [];

    #[Reactive]
    public $selectedLedgerDefineIds = [];

    #[Reactive]
    public $selectedFolderIds = [];

    #[Reactive]
    public $currentFolderId;

    #[Reactive]
    public int $displayLevel = 1;

    #[Reactive]
    public $tags = [];

    #[Reactive]
    public $keywords = [];

    /**
     * 打った語ごとの名詞の検索語（#484 の経路 2。`SearchContext::$nounTerms`）
     *
     * @var array<string, array<int, string>>
     */
    #[Reactive]
    public array $nounTerms = [];

    public $totalRecords;

    public bool $totalRecordsLoaded = false;

    public string $totalRecordsQuerySignature = '';

    #[Reactive]
    public $highlights = [];

    #[Reactive]
    public $synonyms = [];

    #[Reactive]
    public bool $useSemanticSearch = false;

    #[Reactive]
    public $useSynonym = true;

    #[Reactive]
    public $useTechnicalTerm = true;

    #[Reactive]
    public bool $useScopePartialMatch = false;

    // セマンティック検索ON前の同義語トグル状態を保存
    private $savedUseSynonymState = null;

    private SynonymService $synonymService;

    private SearchContext $searchContext;

    private $synonymServiceConfig;

    public bool $showPermissionModal = false;

    public bool $showActivityModal = false;

    public ?string $modalTitle = null;

    public ?int $modalResourceId = null;

    public ?string $modalResourceType = null;

    public bool $hasWorkflowEnabled = false;

    public string $orderByLabel = '';

    #[Reactive]
    public array $defaultSortColumns = []; // 追加: デフォルトソートカラムを保持

    /**
     * Renders the #[Lazy] placeholder during async loading.
     */
    public function placeholder(): View
    {
        return view('livewire.ledger.records-table-placeholder');
    }

    /**
     * Initializes the component on first request.
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function mount(SynonymServiceConfig $synonymServiceConfig, SearchRequest $request)
    {
        $startedAt = microtime(true);
        $selectedFolderCount = is_countable($this->selectedFolderIds)
            ? count($this->selectedFolderIds)
            : 0;
        $selectedLedgerDefineCount = is_countable($this->selectedLedgerDefineIds)
            ? count($this->selectedLedgerDefineIds)
            : 0;

        if (session()->has('success')) {
            $this->success(session('success'));
        }

        $this->currentTenantId = tenant()?->id
            ?? $this->tenantId  // #[Lazy] ロード時: boot() が $this->tenantId からテナント初期化済み
            ?? null;

        // 状態初期化の多くは IndexManager (親) に移行したため、
        // RecordsTable では計算が必要なプロパティの初期化のみを行う。

        $this->synonymServiceConfig = $synonymServiceConfig;

        // フォルダーアセットを準備
        $this->prepareFolderAsset();

        $this->hasWorkflowEnabled = $this->ledgerDefineRecords->contains('workflow_enabled', true);

        // 初期orderByLabelの設定
        $this->orderByLabel = $this->getStandardSortLabel($this->orderBy);

        $this->logPerformance('ledger_records_mount', (microtime(true) - $startedAt) * 1000, [
            'current_folder_id' => $this->currentFolderId,
            'selected_folder_count' => $selectedFolderCount,
            'selected_ledger_define_count' => $selectedLedgerDefineCount,
            'has_workflow_enabled' => $this->hasWorkflowEnabled,
        ]);
    }

    /**
     * CSV 出力を一覧と同じ条件で絞るための検索設定（#485）。
     *
     * @return array{use_synonym: bool, use_technical_term: bool, status: string}
     */
    #[Computed]
    public function exportSearchOptions(): array
    {
        return ExportCacheService::normalizeOptions([
            'use_synonym' => $this->useSynonym,
            'use_technical_term' => $this->useTechnicalTerm,
            'status' => $this->filterStatus,
        ]);
    }

    /**
     * Initializes the search context with current keyword, tag, and filter state.
     *
     * @return void
     */
    protected function initSearchContext()
    {
        $synonymService = new SynonymService($this->synonymServiceConfig);
        $this->searchContext = new SearchContext($synonymService);

        // 親から受け取った状態をそのまま利用し、タグだけを検索コンテキストに注入する。
        $this->searchContext->keywords = $this->keywords ?? [];
        $this->searchContext->nounTerms = $this->nounTerms;
        $this->searchContext->tags = $this->tags ?? [];
        $this->searchContext->highlights = $this->highlights ?? [];
        $this->searchContext->synonyms = $this->synonyms ?? [];
        $this->searchContext->filter = $this->filter ?? [];
    }

    /**
     * Returns the performance context for logging.
     */
    protected function getPerformanceContext(): array
    {
        $selectedFolderCount = is_countable($this->selectedFolderIds)
            ? count($this->selectedFolderIds)
            : 0;
        $selectedLedgerDefineCount = is_countable($this->selectedLedgerDefineIds)
            ? count($this->selectedLedgerDefineIds)
            : 0;

        return [
            'tenant_id' => $this->currentTenantId ?? tenant()?->id,
            'current_folder_id' => $this->currentFolderId,
            'display_level' => $this->displayLevel,
            'per_page' => $this->perPage,
            'use_semantic_search' => $this->useSemanticSearch,
            'selected_folder_count' => $selectedFolderCount,
            'selected_ledger_define_count' => $selectedLedgerDefineCount,
            'has_workflow_enabled' => $this->hasWorkflowEnabled,
        ];
    }

    /**
     * Clears the total records count cache.
     */
    protected function clearTotalRecordsCache(): void
    {
        $this->totalRecordsLoaded = false;
        $this->totalRecordsQuerySignature = '';
    }

    /**
     * Dispatches the total records count changed event.
     */
    /**
     * 件数と、結果集合のファセットを同じイベントで通知する（ADD-20b / Issue #360）。
     *
     * 2 つのイベントに分けてはならない。IndexManager の `receiveRecordsCount` は性能のため
     * `skipRender()` を呼んでおり（#207 / IMP-01）、同じリクエストで両方が届くと
     * 片方の skipRender() がもう片方の描画を巻き添えにして、バッジが 0 のまま残る。
     *
     * 本イベントは IndexManager の `#[On]` リスナーを起こす。したがって `render()` から
     * 送ってよいのは、**送るたびに条件が前へ進む経路だけ**である。件数の署名が変わった回
     * （キャッシュミス）は次の描画で必ず署名が一致するため、そこで連鎖が止まる。
     * 無条件に送る経路へ置くと往復が自己再生する（Issue #419）。件数だけを返したいときは
     * `dispatchTotalRecordsSettled()` を使う。
     *
     * @param  array<int, int>|null  $matchedDefineIds  ヒットしたレコードを持つ台帳定義の ID。
     *                                                  null なら母集団を数えられない経路であり、
     *                                                  ファセットは送らない（前の値を保つ）
     */
    protected function dispatchTotalRecordsChanged(int $totalRecords, ?array $matchedDefineIds = null): void
    {
        $this->dispatch(
            'ledger-records-count-updated',
            total: $totalRecords,
            facets: $matchedDefineIds === null
                ? null
                : app(SearchScopeCandidateService::class)->facetsForDefineIds($matchedDefineIds),
        );
    }

    /**
     * 件数の再計算を省いた回に、待機表現だけを解除する（Issue #419）。
     *
     * `ledger-records-count-updated` を使ってはならない。あれには IndexManager 側に
     * `#[On]` リスナーが付いており、`render()` から送ると往復が自己再生する。
     * 送る → IndexManager が commit される → `#[Reactive]` props で本コンポーネントが
     * 同乗描画される → 条件は変わっていないので再びキャッシュヒット → また送る、の順で
     * 無限に回る。実測で毎秒 1.7 往復が無操作のまま続き、利用者の操作がキューに埋もれた。
     *
     * そのため本イベントには PHP のリスナーを付けない。バッジの Alpine だけが受ける。
     * IndexManager の `$totalRecords`（ActivityLog の `result_count` 用）は、直前の
     * キャッシュミス時に `ledger-records-count-updated` が同期済みであり、キャッシュ
     * ヒットとは件数が変わっていない回のことなので、同期を省いても値はずれない。
     */
    protected function dispatchTotalRecordsSettled(int $totalRecords): void
    {
        $this->dispatch('ledger-records-count-settled', total: $totalRecords);
    }

    /**
     * Updates the sort label when orderBy changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedOrderBy($value)
    {
        $this->orderByLabel = $this->getStandardSortLabel($value);
    }

    /**
     * Resets pagination when the search term changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedSearch($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when the filter changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedFilter($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination and reloads folder assets when the current folder changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedCurrentFolderId($value)
    {
        $this->resetPage();
        $this->prepareFolderAsset();
    }

    /**
     * Resets pagination when selected folders change.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedSelectedFolderIds($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when selected ledger defines change.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedSelectedLedgerDefineIds($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when the sort direction changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedOrderAsc($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when the semantic search toggle changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedUseSemanticSearch($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when the synonym toggle changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedUseSynonym($value)
    {
        $this->resetPage();
    }

    /**
     * Resets pagination when the technical term toggle changes.
     *
     * @param  mixed  $value
     * @return void
     */
    public function updatedUseTechnicalTerm($value)
    {
        $this->resetPage();
    }

    /**
     * Sets the display level for column visibility.
     */
    public function setDisplayLevel(int $level): void
    {
        $this->dispatch('displayLevelRequested', level: $level);
    }

    /**
     * Refreshes the component state when a ledger is stored or permissions change.
     */
    #[On('ledgerStored')]
    #[On('permissions-changed')]
    public function refresh(): void
    {
        $this->clearTotalRecordsCache();
        $this->prepareFolderAsset();
    }

    /**
     * Handles the event to open the permission modal for a resource.
     */
    #[On('openPermissionModalRequested')]
    public function handleOpenPermissionModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->openPermissionModal($resourceType, $resourceId, $title);
    }

    /**
     * Handles the event to open the activity modal for a resource.
     */
    #[On('openActivityModalRequested')]
    public function handleOpenActivityModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->openActivityModal($resourceType, $resourceId, $title);
    }

    /**
     * Renders the records table view with search results, pagination, and grouping.
     *
     * @return View
     */
    public function render()
    {
        if (config('ledgerleap.debug.file_inspector_diag_logs')) {
            Log::debug('[RT-DIAG] RecordsTable::render called', [
                'selectedFileId' => $this->selectedFileId,
                'selectedLedgerId' => $this->selectedLedgerId,
            ]);
        }
        $startedAt = microtime(true);
        $tenantId = tenancy()->tenant?->id ?? 'central';
        $dbName = \DB::connection()->getDatabaseName();
        $ledgerRecords = collect();
        $ledgerDefineRecords = collect();
        Log::info('[MCP Debug] RecordsTable.render START', [
            'tenantId' => $tenantId,
            'dbName' => $dbName,
            'search' => $this->search,
            'selectedLedgerDefineIds' => $this->selectedLedgerDefineIds,
        ]);

        $this->initSearchContext();

        // Export コンポーネントに検索条件をブラウザイベントとして通知する。
        // PHP の #[On] ではなく Alpine.js の x-on:refresh-children.window で受け取ることで
        // サーバーラウンドトリップを発生させず、セッションロック起因の遅延を防ぐ。
        $this->dispatch('refresh-children', data: [
            'keywords' => $this->keywords,
            'filter' => $this->filter,
            'options' => $this->exportSearchOptions,
        ]);

        $searchTargetLedgerDefineIdsStartedAt = microtime(true);
        $searchTargetLedgerDefineIdsCount = 0;
        $searchTargetLedgerDefineIdsMode = 'unscoped';
        $displayLedgerDefinesDurationMs = 0.0;
        $displayLedgerDefinesQueryDurationMs = 0.0;
        $displayLedgerDefinesLoadDurationMs = 0.0;
        $breadcrumbsPreparedDurationMs = 0.0;
        $ledgerRecordsQueryPrepDurationMs = 0.0;
        $relatedLedgerDefineIdsDurationMs = 0.0;
        $missingDefineFetchDurationMs = 0.0;
        $ledgerRecordsQueryCountDurationMs = 0.0;
        $ledgerRecordsQueryCountCacheHit = false;
        $ledgerRecordsQueryPaginateDurationMs = 0.0;
        $ledgerRecordsDefineLoadDurationMs = 0.0;
        $pageLedgerDefineCount = 0;

        // グローバル検索かどうかの判定
        $isGlobalSearch = ! empty($this->search)
            && empty($this->selectedLedgerDefineIds)
            && empty($this->selectedFolderIds);

        // ADD-20b（Issue #360）: `#` はタグ名だけでなくフォルダ名・台帳定義名にも当たる。
        // 解決は `SearchScopeCandidateService` に集約し、権限の絞り込みもそこで効かせる。
        // null は「検索範囲の指定なし」であり、空配列（該当 0 件）とは意味が違う。
        $scopeDefineIds = app(LedgerListQuery::class)
            ->resolveScopeDefineIds(auth()->user(), (string) $this->search, (bool) $this->useScopePartialMatch);

        // 対象の台帳定義 ID は新一覧と共有するサービスで求める（#511）。
        $targetDefines = app(LedgerListQuery::class)
            ->resolveTargetDefineIds($this->selectedLedgerDefineIds, $isGlobalSearch, $scopeDefineIds);
        $searchTargetLedgerDefineIdsMode = $targetDefines['mode'];
        $searchTargetLedgerDefineIds = $targetDefines['ids'];
        $searchTargetLedgerDefineIdsCount = count($searchTargetLedgerDefineIds);
        $searchTargetLedgerDefineIdsDurationMs = (microtime(true) - $searchTargetLedgerDefineIdsStartedAt) * 1000;

        // 表示対象の台帳に紐づく記録を取得する。取得は新一覧と共有するサービスで行う（#513）。
        $ledgerRecordsQueryStartedAt = microtime(true);
        $semantic = config('rag.enabled', false) && $this->useSemanticSearch && ! empty($this->search);

        $totalRecordsQuerySignature = $this->buildTotalRecordsQuerySignature($searchTargetLedgerDefineIds);
        $ledgerRecordsQueryCountCacheHit = ! $semantic
            && $this->totalRecordsLoaded
            && $this->totalRecordsQuerySignature === $totalRecordsQuerySignature;

        $page = app(LedgerListRecords::class)->fetch(
            targetDefineIds: $searchTargetLedgerDefineIds,
            searchContext: $this->searchContext,
            search: (string) $this->search,
            filter: $this->filter,
            status: (string) $this->filterStatus,
            orderBy: (string) $this->orderBy,
            orderAsc: (bool) $this->orderAsc,
            perPage: (int) $this->perPage,
            semantic: $semantic,
            user: auth()->user(),
            knownTotal: $ledgerRecordsQueryCountCacheHit ? (int) $this->totalRecords : null,
        );
        $ledgerRecords = $page->records;
        $ledgerDefineRecords = $page->defineRecords;

        if ($page->counted) {
            // ADD-20b（Issue #360）: 件数と結果集合のファセットを同じイベントで送る。
            // レコードのクエリはここにしか無いため、件数バッジの母集団もここで数える。
            // IndexManager 側で別クエリを組むと、一覧とファセットで束縛が食い違う
            // （Issue #348 の ActivityHistoryDisplay と同じ失敗）。
            $this->totalRecords = $page->total;
            $this->totalRecordsLoaded = true;
            $this->totalRecordsQuerySignature = $totalRecordsQuerySignature;
            $this->dispatchTotalRecordsChanged($page->total, $page->facetDefineIds);
        } else {
            // ADD-20b の件数カードは `wire:ignore` を持ち、イベントだけで値が変わる。
            // 再計算を省いた回に黙っていると、`ledger-records-count-pending` で
            // 未確定へ落ちたバッジが待機表現のまま固まる（Issue #419）。
            // ここは PHP リスナーの無い専用イベントで返す。`ledger-records-count-updated`
            // を使うと往復が自己再生する（`dispatchTotalRecordsSettled()` の説明を見よ）。
            $this->dispatchTotalRecordsSettled($page->total);
        }

        $ledgerRecordsQueryPrepDurationMs = $page->timings['ledger_records_query_prep_ms'] ?? 0.0;
        $ledgerRecordsQueryCountDurationMs = $page->timings['ledger_records_query_count_ms'] ?? 0.0;
        $ledgerRecordsQueryPaginateDurationMs = $page->timings['ledger_records_query_paginate_ms'] ?? 0.0;
        $ledgerRecordsDefineLoadDurationMs = $page->timings['ledger_records_define_load_ms'] ?? 0.0;
        $pageLedgerDefineCount = count($ledgerRecords->pluck('ledger_define_id')->unique()->toArray());
        $ledgerRecordsQueryDurationMs = (microtime(true) - $ledgerRecordsQueryStartedAt) * 1000;

        $breadcrumbsPreparedStartedAt = microtime(true);
        $breadcrumbsPerLedgerDefine = app(LedgerListRecords::class)->breadcrumbsPerDefine($ledgerDefineRecords);
        $breadcrumbsPreparedDurationMs = (microtime(true) - $breadcrumbsPreparedStartedAt) * 1000;

        // 検索ヒットのマーキング
        $searchHitMarkDurationMs = 0.0;
        $ledgerRecords->getCollection()->transform(function ($ledger) use (
            &$searchHitMarkDurationMs
        ) {
            if (empty($ledger->content_attached) || empty($this->search)) {
                return $ledger;
            }

            $searchHitMarkStartedAt = microtime(true);
            $contentAttached = $ledger->content_attached;
            $hits = $this->searchContext->highlights;
            foreach ($contentAttached as $key => $attached) {
                if (empty($attached)) {
                    continue;
                }
                foreach ($attached as $hashedfilename => $metaData) {
                    if (SearchHelper::isFileDataHit($metaData, $hits)) {
                        if (is_array($metaData)) {
                            $contentAttached[$key][$hashedfilename]['hit'] = true;
                        } else {
                            $contentAttached[$key][$hashedfilename]->hit = true;
                        }
                    }
                }
            }
            $searchHitMarkDurationMs += (microtime(true) - $searchHitMarkStartedAt) * 1000;
            $ledger->content_attached = $contentAttached;

            return $ledger;
        });
        $attachmentsFetchDurationMs = 0.0;

        // Filter column_define for each ledgerDefine based on displayLevel
        $filteredColumnDefinesStartedAt = microtime(true);
        $filteredColumnDefines = app(LedgerListRecords::class)->visibleColumns($ledgerDefineRecords, (int) $this->displayLevel);
        $filteredColumnDefinesDurationMs = (microtime(true) - $filteredColumnDefinesStartedAt) * 1000;

        // 統計計算とグルーピングをサービスに委譲（キャッシュ付き）
        $groupingStartedAt = microtime(true);
        $groupingResult = app(RecordsGroupingService::class)
            ->groupAndComputeStats($ledgerRecords, ! empty($this->search), $this->currentTenantId);
        $ledgerRecordsGroupByDefineIds = $groupingResult['groups'];
        $scoreStatsByDefineId = collect($groupingResult['stats']);
        $groupingTiming = $groupingResult['timing'];
        $groupingDurationMs = (microtime(true) - $groupingStartedAt) * 1000;
        $scoreStatsDurationMs = $groupingTiming['stats_compute_ms'] ?? 0;

        // 台帳定義全体統計の計算（SQL集計・キャッシュ付き）
        $overallStatsStartedAt = microtime(true);
        $overallStatsByDefineId = collect(
            app(LedgerDefineStatsService::class)
                ->computeOverallStats(
                    $searchTargetLedgerDefineIds ?? [],
                    $this->currentTenantId,
                    auth()->user()
                )
        );
        $overallStatsDurationMs = (microtime(true) - $overallStatsStartedAt) * 1000;

        $viewPrepareStartedAt = microtime(true);

        $this->logPerformance('ledger_records_render', (microtime(true) - $startedAt) * 1000, [
            'record_count' => $ledgerRecords->count(),
            'group_count' => $ledgerRecordsGroupByDefineIds->count(),
            'attachment_count' => 0,
            'search_present' => ! empty($this->search),
            'semantic_search' => $this->useSemanticSearch,
            'display_ledger_defines_ms' => round($displayLedgerDefinesDurationMs, 2),
            'display_ledger_defines_query_ms' => round($displayLedgerDefinesQueryDurationMs, 2),
            'display_ledger_defines_load_ms' => round($displayLedgerDefinesLoadDurationMs, 2),
            'breadcrumbs_prepared_ms' => round($breadcrumbsPreparedDurationMs, 2),
            'ledger_records_query_ms' => round($ledgerRecordsQueryDurationMs, 2),
            'attachments_fetch_ms' => round($attachmentsFetchDurationMs, 2),
            'search_hit_mark_ms' => round($searchHitMarkDurationMs, 2),
            'filtered_column_defines_ms' => round($filteredColumnDefinesDurationMs, 2),
            'score_stats_ms' => round($scoreStatsDurationMs, 2),
            'grouping_ms' => round($groupingDurationMs, 2),
            'overall_stats_ms' => round($overallStatsDurationMs, 2),
            'view_prepare_ms' => round((microtime(true) - $viewPrepareStartedAt) * 1000, 2),
            'ledger_records_query_prep_ms' => round($ledgerRecordsQueryPrepDurationMs ?? 0.0, 2),
            'related_ledger_define_ids_ms' => round($relatedLedgerDefineIdsDurationMs ?? 0.0, 2),
            'missing_define_fetch_ms' => round($missingDefineFetchDurationMs ?? 0.0, 2),
            'ledger_records_query_count_ms' => round($ledgerRecordsQueryCountDurationMs ?? 0.0, 2),
            'ledger_records_query_count_cache_hit' => $ledgerRecordsQueryCountCacheHit,
            'grouping_cache_hit' => $groupingTiming['cache_hit'] ?? false,
            'ledger_records_query_paginate_ms' => round($ledgerRecordsQueryPaginateDurationMs ?? 0.0, 2),
            'ledger_records_define_load_ms' => round($ledgerRecordsDefineLoadDurationMs, 2),
            'search_target_ledger_define_ids_ms' => round($searchTargetLedgerDefineIdsDurationMs, 2),
            'search_target_ledger_define_ids_count' => $searchTargetLedgerDefineIdsCount,
            'search_target_ledger_define_ids_mode' => $searchTargetLedgerDefineIdsMode,
            'page_ledger_define_count' => $pageLedgerDefineCount ?? 0,
        ]);

        if (! $this->hasDispatchedLedgerSectionsRendered) {
            $this->dispatch('ledger-sections-rendered');
            $this->hasDispatchedLedgerSectionsRendered = true;
        }

        return view('livewire.ledger.records-table', [
            'ledgerRecords' => $ledgerRecords,
            'ledgerRecordsGroupByDefineIds' => $ledgerRecordsGroupByDefineIds,
            'ledgerDefineRecordsKeyById' => $ledgerDefineRecords,
            'displayLevel' => $this->displayLevel,
            'breadcrumbsPerLedgerDefine' => $breadcrumbsPerLedgerDefine,
            'filteredColumnDefines' => $filteredColumnDefines,
            'scoreStatsByDefineId' => $scoreStatsByDefineId,
            'overallStatsByDefineId' => $overallStatsByDefineId,
            'keywords' => $this->keywords,
            'tags' => $this->tags,
            'synonyms' => $this->synonyms,
            'highlights' => $this->highlights,
            'totalRecords' => $this->totalRecords,
        ]);
    }

    /**
     * Blade テンプレート実描画の開始時刻（IMP-01b 対策2 計測点）。
     */
    private ?float $bladeRenderStartedAt = null;

    /**
     * Blade 実描画完了時刻（IMP-01b 対策2 計測点）。
     */
    private ?float $bladeRenderedAt = null;

    /**
     * IMP-01b 対策2: render() が View オブジェクトを返した直後、Livewire が
     * Blade テンプレートツリーを実際に HTML へ評価し始める直前に呼ばれる。
     *
     * render() 本体（ledger_records_render で計測済み）とリクエスト全体の
     * 所要時間の間には、Blade 実描画とスナップショット直列化という
     * 未計測区間が存在した（IMP-01a レポート §3.3）。この区間の始点を記録する。
     */
    public function rendering($view, $data): void
    {
        $this->bladeRenderStartedAt = microtime(true);
    }

    /**
     * IMP-01b 対策2: Blade テンプレートツリーの HTML への実描画が完了した直後に呼ばれる。
     *
     * rendering() から rendered() までの区間が「Blade テンプレート実描画時間」に相当する。
     */
    public function rendered($view, $html): void
    {
        if ($this->bladeRenderStartedAt === null) {
            return;
        }

        $this->bladeRenderedAt = microtime(true);

        $this->logPerformance('ledger_records_blade_render_ms', ($this->bladeRenderedAt - $this->bladeRenderStartedAt) * 1000, [
            'html_length' => is_string($html) ? strlen($html) : 0,
        ]);
    }

    /**
     * IMP-01b 対策2: レスポンス直前、コンポーネントの状態がスナップショットへ
     * 直列化される際に呼ばれる。rendered() からこのフックまでの区間が
     * 「スナップショット直列化ほか、実描画後〜レスポンス直前」の所要時間に相当する。
     */
    public function dehydrate(): void
    {
        if ($this->bladeRenderedAt === null) {
            return;
        }

        $this->logPerformance('ledger_records_dehydrate_ms', (microtime(true) - $this->bladeRenderedAt) * 1000);

        $this->bladeRenderStartedAt = null;
        $this->bladeRenderedAt = null;
    }

    /**
     * Refreshes total records cache when permissions change, then re-renders.
     *
     * @return void
     */
    #[On('permissions-changed')]
    public function refreshDueToPermissionChange()
    {
        $this->clearTotalRecordsCache();
        // このメソッドが存在し、イベントをリッスンするだけで、
        // Livewireがコンポーネントを再レンダリングし、render()が自動的に呼び出される
    }

    /**
     * Dispatches a sort request to the parent index manager.
     *
     * @param  string  $columnName
     * @param  string|null  $columnLabel
     * @return void
     */
    public function sort($columnName, $columnLabel = null)
    {
        $this->dispatch('sortRequested', columnName: $columnName, columnLabel: $columnLabel);
    }

    /**
     * Dispatches a folder change request to the parent index manager.
     *
     * @param  mixed  $newFolderId
     * @return void
     */
    public function changeCurrentFolder($newFolderId)
    {
        $this->dispatch('currentFolderChangeRequested', newFolderId: $newFolderId);
    }

    /**
     * Dispatches a folder toggle request to the parent index manager.
     *
     * @param  mixed  $folderId
     * @return void
     */
    public function toggleFolderId($folderId)
    {
        $this->dispatch('folderIdToggled', folderId: $folderId);
    }

    /**
     * Dispatches a ledger define toggle request to the parent index manager.
     *
     * @param  mixed  $ledgerDefineId
     * @return void
     */
    public function toggleLedgerDefineId($ledgerDefineId)
    {
        $this->dispatch('ledgerDefineIdToggled', ledgerDefineId: $ledgerDefineId);
    }

    /**
     * Dispatches a focus request for a single ledger define.
     *
     * @param  mixed  $defineId
     * @return void
     */
    public function focusLedgerDefine($defineId)
    {
        $this->dispatch('focusLedgerDefineRequested', defineId: $defineId);
    }

    /**
     * Prepares folder assets including breadcrumbs, child folders, and ledger defines.
     */
    public function prepareFolderAsset(): void
    {
        $this->prepareFolderAssetInvocationCount++;

        // 既に準備済みの場合はスキップ（重複実行を防ぐ）
        if (isset($this->currentFolder) && $this->currentFolder && $this->currentFolder->id === $this->currentFolderId) {
            return;
        }

        // currentFolderId が未設定、または別テナントのID/存在しないIDの可能性があるためガードする
        $currentFolder = null;

        if (! empty($this->currentFolderId)) {
            // IndexManager と同様に、子フォルダや台帳定義の件数をカウントするために withCount を追加
            $currentFolder = Folder::with(['ancestors'])->find($this->currentFolderId);
        }

        // それでも見つからなければ、例外にせず空データで返す（UI崩壊防止）
        if (! $currentFolder) {
            $this->breadcrumbs = [];
            $this->folderRecords = collect();
            $this->ledgerDefineRecords = collect();

            return;
        }

        // render() で再検索するのを避けるため、プロパティに保持
        $this->currentFolder = $currentFolder;

        $this->breadcrumbs = $currentFolder->ancestors->all();
        $this->breadcrumbs[] = $currentFolder;

        $this->folderRecords = $currentFolder->children()
            ->withCount(['ledgerDefines']) // 追加
            ->get();
        $this->ledgerDefineRecords = LedgerDefine::where('folder_id', '=', $this->currentFolderId)
            ->withLedgersCount() // 追加
            ->get();
    }

    /**
     * Calculates the last page number for pagination.
     *
     * @return int
     */
    public function lastPage()
    {
        if (empty($this->perPage) || $this->perPage == 0) {
            return 1;
        }

        return ceil(($this->totalRecords ?? 0) / $this->perPage);
    }

    /**
     * Resets the current page when the page size changes.
     *
     * @return void
     */
    public function updatingPerPage()
    {
        // perPageを変更した場合、currentPageを最初のページにリセットする
        $this->resetPage();
    }

    /**
     * Opens the permission modal for a given resource.
     */
    public function openPermissionModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->modalResourceType = $resourceType;
        $this->modalResourceId = $resourceId;
        $this->modalTitle = $title.' '.__('ledger.access_and_permissions.title');
        $this->showPermissionModal = true;
    }

    /**
     * Opens the activity modal for a given resource.
     */
    public function openActivityModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->modalResourceType = $resourceType;
        $this->modalResourceId = $resourceId;
        $this->modalTitle = $title.' '.__('ledger.activity.title');
        $this->showActivityModal = true;
    }

    /**
     * Retries processing for a failed attached file.
     */
    #[On('retryProcessingEvent')]
    public function retryProcessing(int $attachedFileId): void
    {
        $attachedFile = AttachedFile::find($attachedFileId);

        if (! $attachedFile) {
            $this->dispatch('toast', type: 'error', message: __('ledger.messages.file_not_found'));

            return;
        }

        // Livewire の更新は middleware を通らない。添付の記録を読み書きできるかをここで確かめる（#632）。
        // 再処理は添付を書き換える操作なので、閲覧（view）でなく更新（update）を求める。
        // FileInspector の再処理と V2 フォームの再処理も、記録への update を条件にしている。
        $ledger = $attachedFile->ledger;
        if (! $ledger || Gate::denies('update', $ledger)) {
            $this->dispatch('toast', type: 'error', message: __('ledger.messages.file_not_found'));

            return;
        }

        try {
            // Issue #283 第 3 版: 再投入の記録（retry_count / last_retried_at）を含む再投入は
            // AttachedFile::retryProcessing() に一元化する。直叩き（update + dispatch）すると
            // 記録が残らず、監視から見て進捗が無いまま直後の巡回で同じレコードが再検出され、
            // 自動リカバリの残り回数を削る。
            $attachedFile->retryProcessing();
            $this->dispatch('toast', type: 'success', message: __('ledger.messages.processing_retried'));
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: __('ledger.messages.processing_retry_failed', ['error' => $e->getMessage()]));
        }
    }

    /**
     * Determines whether an auto-number column is purely numeric (no prefix or revision).
     */
    private function isPurelyNumericAutoNumber(array $column): bool
    {
        if (($column['type'] ?? '') !== 'auto_number') {
            return false;
        }

        $options = $column['options'] ?? [];
        $prefix = $options['prefix'] ?? '';
        $revision = $options['revision'] ?? '';

        return empty($prefix) && empty($revision);
    }
}
