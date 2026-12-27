<?php

namespace App\Livewire\Ledger;

use App\Enums\SearchScopeKind;
use App\Helpers\SearchHelper; // 追加
use App\Http\Requests\Ledger\SearchRequest;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\HasSortingLabels;
use App\Livewire\Traits\InitializesTenantContext;
use App\Livewire\Traits\LogPerformance;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Services\ConfidentialityLevelService;
use App\Services\Config\SynonymServiceConfig;
use App\Services\FavoriteFolderService;
use App\Services\FolderViewHistoryService;
use App\Services\Ledger\SavedSearchService;
use App\Services\Ledger\SearchContext;
use App\Services\Ledger\SearchHistoryService; // 追加
use App\Services\Ledger\SearchKeywordService;
use App\Services\PermissionService;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\Search\SearchScopeQuery;
use App\Services\SynonymService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as FacadesSchema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Mary\Traits\Toast;

/**
 * 台帳リスト（旧 IndexManager と新 V2\IndexManager）が共有する状態と処理（#512）。
 *
 * 検索、検索範囲、保存した検索、フォルダ選択、並び替えの状態と処理はここに 1 つだけ置く。
 * 旧と新の違いは描画（render() と Blade）だけである。挙動を変えるときは両方に効くことを前提にする。
 * 切り出しは挙動を変えない移動であり、メンバーの並びは元の IndexManager のまま。
 *
 * @property-read mixed $breadcrumbs
 * @property-read mixed $currentFolder
 * @property-read mixed $currentUserPermissionForFolder
 * @property-read mixed $folderRecords
 * @property-read mixed $ledgerDefineRecords
 */
abstract class LedgerIndexComponent extends BaseLivewireComponent
{
    use HasSortingLabels;
    use InitializesTenantContext;
    use LogPerformance;
    use Toast;

    #[Url(as: 'q')]
    public $search = '';

    #[Url(as: 'sort')]
    public $orderBy = 'composite_score';

    #[Url(as: 'dir')]
    public $orderAsc = false;

    #[Url(as: 'status')]
    public $filterStatus = '';

    #[Url(as: 'filter')]
    public $filter = [];

    #[Url(as: 'l')]
    public $selectedLedgerDefineIds = [];

    #[Url(as: 'f')]
    public $selectedFolderIds = [];

    #[Url(as: 'cf')]
    public $currentFolderId;

    /**
     * 検索範囲の一致を種類ごとに持つ（ADD-20b / Issue #360、設計 §2・§3）。
     *
     * 検索語があるときは 3 種すべてのキーを必ず持つ。一致 0 件の種類もバッジを出すため、
     * 「その種類には無い」ことと「まだ検索していない」ことを区別できる必要がある。
     *
     * Livewire の公開プロパティは素の配列でなければならないため、
     * `SearchScopeCandidate` ではなく配列へ落として持つ。
     *
     * @var array<string, array{kind: string, label: string, icon: string, overflow: int, total: int, items: array<int, array{id: int, label: string}>}>
     */
    public array $scopeCandidateGroups = [];

    /**
     * `RecordsTable` から受け取った結果集合のファセット（種類 => total/overflow/items）。
     *
     * @var array<string, array{total: int, overflow: int, items: array<int, array{id: int, label: string}>}>
     */
    public array $scopeFacets = [];

    /**
     * 名前だけが一致したもの。本文にヒットが無いため結果集合のファセットには現れない。
     * 正本 PUCS §2.5 の「断片だけ思い出せる」場面のために残す。
     *
     * @var array<string, array{kind: string, label: string, icon: string, overflow: int, total: int, items: array<int, array{id: int, label: string}>}>
     */
    public array $scopeNameMatchGroups = [];

    /**
     * 現在の検索文字列に含まれる検索範囲のトークン。
     *
     * @var array<int, string>
     */
    public array $scopeActiveTokens = [];

    /** 全種類を通した一致の総数。 */
    public int $scopeTotalMatches = 0;

    /**
     * 中身を開いている種類のバッジ（ADD-20b）。
     *
     * 既存の件数バッジをトグルにして一致した名前を出す形にしたため、
     * 既定は「バッジだけ」であり、種類ごとに開く。
     *
     * @var array<int, string>
     */
    public array $scopeExpandedKinds = [];

    #[Url(as: 'dl')]
    public int $displayLevel = 1;

    #[Url(as: 'pp')]
    public $perPage = 100;

    #[Url(as: 'sem', history: true)]
    public bool $useSemanticSearch = false;

    #[Url(as: 'syn')]
    public $useSynonym = true;

    #[Url(as: 'tt')]
    public $useTechnicalTerm = true;

    /**
     * `#` トークンを名前の一部でも当てるか（Issue #419）。
     *
     * 既定は false（完全一致）。`#urgent` が `Urgentcase` フォルダに当たっていたのを止める。
     * 断片から探す導線は、素の語で検索して候補チップを押す経路が担う（設計 §1）。
     */
    #[Url(as: 'sp')]
    public bool $useScopePartialMatch = false;

    public string $orderByLabel = '';

    public array $defaultSortColumns = [];

    public bool $hasWorkflowEnabled = false;

    public $currentTenantId;

    public $keywords = [];

    /**
     * 打った語ごとの名詞の検索語（#484 の経路 2。`SearchContext::$nounTerms`）
     *
     * @var array<string, array<int, string>>
     */
    public array $nounTerms = [];

    public $tags = [];

    public $synonyms = [];

    public $totalRecords = 0;

    public bool $totalRecordsLoaded = false;

    public int $recordsTableMountKey = 0;

    public $highlights = [];

    public bool $showSearchSuggestions = false;

    public array $recentSearches = [];

    public array $savedSearches = [];

    public bool $showSaveSearchModal = false;

    public string $saveSearchName = '';

    /**
     * 保存モーダルの「検索範囲（フォルダ・台帳）も保存する」チェックボックス。
     * true = 現行動作（範囲込みで保存、デフォルト）。
     */
    public bool $saveIncludeScope = true;

    #[Url(as: 'ss')]
    public ?int $activeSavedSearchId = null;

    public string $activeSavedSearchName = '';

    public ?int $deletingSavedSearchId = null;

    public string $deletingSavedSearchName = '';

    public array $popularKeywords = [];

    public array $querySuggestions = [];

    protected ?SearchContext $searchContext = null;

    public bool $isCurrentFolderFavorite = false;

    // フォルダーアセット関連
    #[Computed]
    public function currentFolder()
    {
        if (empty($this->currentFolderId)) {
            return null;
        }

        return Folder::with('ancestors')->find($this->currentFolderId);
    }

    #[Computed]
    public function currentUserPermissionForFolder()
    {
        if (! $this->currentFolder) {
            return null;
        }

        return app(PermissionService::class)->getCurrentUserHighestPermission($this->currentFolder->id, 'Folder');
    }

    #[Computed]
    public function breadcrumbs()
    {
        if (! $this->currentFolder) {
            return [];
        }

        $breadcrumbs = $this->currentFolder->ancestors->all();
        $breadcrumbs[] = $this->currentFolder;

        return $breadcrumbs;
    }

    #[Computed]
    public function folderRecords()
    {
        if (! $this->currentFolder) {
            return collect();
        }

        return $this->currentFolder->children()
            ->addSelect(['ledger_defines_count' => LedgerDefine::selectRaw('count(*)')
                ->whereIn('folder_id', function ($query) {
                    $query->select('id')
                        ->from('folders as f2')
                        ->whereColumn('f2._lft', '>=', 'folders._lft')
                        ->whereColumn('f2._lft', '<', 'folders._rgt');
                }),
            ])
            ->get();
    }

    #[Computed]
    public function ledgerDefineRecords()
    {
        if (empty($this->currentFolderId)) {
            return collect();
        }

        return LedgerDefine::where('folder_id', '=', $this->currentFolderId)
            ->withLedgersCount()
            ->get();
    }

    // セマンティック検索ON前の同義語トグル状態を保存
    private $savedUseSynonymState = null;

    public function mount(SearchRequest $request, $folderId = null, $defineId = null)
    {
        $startedAt = microtime(true);
        $selectedFolderCount = is_countable($this->selectedFolderIds)
            ? count($this->selectedFolderIds)
            : 0;
        $selectedLedgerDefineCount = is_countable($this->selectedLedgerDefineIds)
            ? count($this->selectedLedgerDefineIds)
            : 0;

        $this->currentTenantId = tenant()?->id;

        // 初期表示レベルのバリデーション
        if (! in_array($this->displayLevel, [1, 2, 3])) {
            $this->displayLevel = 1;
        }

        // RecordsTable の mount ロジックの一部を移行
        // 検索キーワードの初期化
        $search = $request->keyword();
        if (empty($this->search) && ! empty($search)) {
            $this->search = $search;
        } elseif (empty($this->search)) {
            $this->search = session()->get('search', '');
        }

        $this->filter = $request->filter ?? $this->filter;

        // 現在のフォルダーIDを初期化
        // ルートパラメータ {folderId} を最優先
        if ($folderId) {
            $this->currentFolderId = $folderId;
            $this->selectedFolderIds = Folder::descendantsAndSelf($folderId)->pluck('id')->toArray();
            $this->selectedLedgerDefineIds = LedgerDefine::whereIn('folder_id', $this->selectedFolderIds)->pluck('id')->toArray();
            // NAV-06: /ledger/folder/{folderId} への直接遷移（ledgersByFolderId）を閲覧履歴として記録する。
            $this->recordFolderView($folderId);
        } elseif (empty($this->selectedFolderIds) && $request->folderId()) {
            $this->selectedFolderIds = Folder::descendantsAndSelf($request->folderId())->pluck('id')->toArray();
            $this->selectedLedgerDefineIds = LedgerDefine::whereIn('folder_id', $this->selectedFolderIds)->pluck('id')->toArray();
        }

        if (empty($this->currentFolderId)) {
            $this->currentFolderId = $request->currentFolderId();
        }

        // もし台帳IDが指定されていれば、選択済みリストに追加
        // ルートパラメータ {defineId} を最優先
        if ($defineId) {
            $this->selectedLedgerDefineIds = [$defineId];
        } elseif (empty($this->selectedLedgerDefineIds) && $request->ledgerDefineId()) {
            $this->selectedLedgerDefineIds = [$request->ledgerDefineId()];
        }

        // currentFolderId が未だに空（または不正）な場合の最終的なフォールバック
        if (empty($this->currentFolderId) || ! Folder::find($this->currentFolderId)) {
            $rootFolder = Folder::root()->first();
            if ($rootFolder) {
                $this->currentFolderId = $rootFolder->id;
            }
        }

        $this->updateSearchMetadata();
        $this->initSearchContext();

        $this->recentSearches = $this->loadRecentSearches();
        $this->savedSearches = $this->loadSavedSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestions();

        // NAV-08: ナビの保存済み検索リンク（?ss={id}）からの遷移をドロップダウン適用と
        // 同一経路（applySavedSearch）に載せ、条件復元・適用中ラベル・markUsed を一括で成立させる。
        // URL パラメータへ条件を展開する方式では activeSavedSearchId が立たずラベルが出ない。
        // 適用前に一度 null へ戻すのは、他ユーザーの id 等で適用が成立しなかったとき
        // URL 由来の値が残留して空ラベル枠が表示されるのを防ぐため。
        if ($this->activeSavedSearchId !== null) {
            $requestedSavedSearchId = (int) $this->activeSavedSearchId;
            $this->activeSavedSearchId = null;
            $this->applySavedSearch($requestedSavedSearchId);
        }

        $this->logPerformance('ledger_index_mount', (microtime(true) - $startedAt) * 1000, [
            'selected_folder_count' => $selectedFolderCount,
            'selected_ledger_define_count' => $selectedLedgerDefineCount,
            'search_present' => ! empty($this->search),
        ]);

        $this->refreshCurrentFolderFavorite(app(FavoriteFolderService::class));
    }

    public function initSearchContext()
    {
        $synonymServiceConfig = new SynonymServiceConfig([
            'useSynonym' => $this->useSynonym,
            'useTechnicalTerm' => $this->useTechnicalTerm,
        ]);
        $synonymService = new SynonymService($synonymServiceConfig);
        $this->searchContext = new SearchContext($synonymService);

        $this->searchContext->setSearch($this->search);
        $this->searchContext->setFilter($this->filter);

        $this->keywords = $this->searchContext->keywords ?? [];
        $this->nounTerms = $this->searchContext->nounTerms;
        $this->tags = $this->searchContext->tags ?? [];
        $this->highlights = $this->searchContext->highlights ?? [];
        $this->synonyms = $this->searchContext->synonyms ?? [];

        $this->refreshScopeState();

        // ADD-20b の件数カードは `wire:ignore` を持ち、ブラウザイベントだけで値が変わる。
        // 条件が変わった時点で「未確定」へ落とさないと、新しい件数が届くまで古い値を
        // 確定値として出し続ける（Issue #419）。検索範囲のバッジ 3 つと歩調を揃える。
        $this->dispatch('ledger-records-count-pending');
    }

    /**
     * 件数カードに出す検索範囲の一致と、現在有効なトークンを作り直す（ADD-20b / Issue #360）。
     *
     * 探索語は素のキーワードと `#` トークンの両方である。`#` は候補提示の条件ではない
     * （設計 §1、W-1）。素の語だけを探索語にすると、`#月次` のように多数へ一致する
     * トークンを打った利用者が、そこから 1 件へ絞る手段を失う。素の語で見えていた候補が
     * 明示記号を付けた途端に消えるのは、記号の意味と逆である。
     *
     * 既に条件へ入っている語は候補から落とす。押しても結果が変わらないためである。
     */
    private function refreshScopeState(): void
    {
        $this->scopeCandidateGroups = [];
        $this->scopeNameMatchGroups = [];
        $this->scopeActiveTokens = [];
        $this->scopeTotalMatches = 0;

        $user = auth()->user();

        if (! $user) {
            return;
        }

        $parsed = SearchScopeQuery::parse($this->search);
        $this->scopeActiveTokens = $parsed->allTokens();

        $service = app(SearchScopeCandidateService::class);

        $terms = array_merge($parsed->keywords, $this->scopeActiveTokens);

        if ($terms === []) {
            return;
        }

        // 適用済みのトークンも候補に残す（ADD-20c / 2026-08-09 の実機指摘）。
        //
        // ADD-20b では「押しても何も変わらない」ことを理由に候補から落としていた。
        // その前提はチップが追加専用だったときのもので、押すと外れるトグルにした以上、
        // 落とすと**絞り込んだ場所で解除できない**という指摘そのものになる。
        // 適用中かどうかの表示と、押したときの動作は `search-scope-matches` が持つ。
        $groups = collect($service->candidateGroups(
            $user,
            $terms,
            SearchScopeCandidateService::DEFAULT_PER_GROUP,
        ))->keyBy(fn (array $group) => $group['kind']->value);

        // 名前だけの一致。結果集合のファセットに現れないもの（本文にヒットが無いが
        // 名前に一致するもの）はここへ残す。正本 PUCS §2.5 の「正式名を覚えていないが
        // 断片だけ思い出せる」場面は、本文へのヒットが無くても名前で見つける必要がある。
        foreach (SearchScopeKind::ordered() as $kind) {
            $group = $groups->get($kind->value);

            $this->scopeTotalMatches += $group['total'] ?? 0;

            $this->scopeNameMatchGroups[$kind->value] = [
                'kind' => $kind->value,
                'label' => __($kind->labelKey()),
                'icon' => $kind->icon(),
                'tint' => $kind->badgeTint(),
                'overflow' => $group['overflow'] ?? 0,
                'total' => $group['total'] ?? 0,
                'items' => array_map(
                    fn ($candidate) => ['id' => $candidate->id, 'label' => $candidate->label],
                    $group['items'] ?? []
                ),
            ];
        }

        $this->rebuildScopeGroups();
    }

    /**
     * 件数バッジに出すグループを作り直す（ADD-20b / Issue #360）。
     *
     * バッジの数は**結果集合のファセット**である。タグ ▸ フォルダ ▸ 台帳定義 ▸ レコードが
     * 同じ母集団を数えることで、大→小の絞り込みとして読める。
     * 名前だけの一致（本文にヒットが無いもの）は別の行へ回す。
     */
    private function rebuildScopeGroups(): void
    {
        $this->scopeCandidateGroups = [];

        if ($this->search === '' && $this->scopeActiveTokens === []) {
            return;
        }

        // ファセットは `RecordsTable` が結果集合から数えて送ってくる。届くまでは
        // 「0 件」ではなく「まだ分からない」であり、両者を数で区別できない。
        // 一覧は lazy なので、画面に入るまで届かないこともある（ADD-20c §7.4.1）。
        // 判定は Blade 側が `$wire.scopeFacets` を直接見る。ここで真偽値にして渡すと、
        // Alpine の式へ焼き込まれて morph 後に更新されなくなる。
        foreach (SearchScopeKind::ordered() as $kind) {
            $facet = $this->scopeFacets[$kind->value] ?? ['total' => 0, 'overflow' => 0, 'items' => []];

            $this->scopeCandidateGroups[$kind->value] = [
                'kind' => $kind->value,
                'label' => __($kind->labelKey()),
                'icon' => $kind->icon(),
                'tint' => $kind->badgeTint(),
                'overflow' => $facet['overflow'] ?? 0,
                'total' => $facet['total'] ?? 0,
                'items' => $facet['items'] ?? [],
            ];
        }
    }

    /**
     * `RecordsTable` から結果集合のファセットを受け取る。
     *
     * レコードのクエリは `RecordsTable` にしか無いため、母集団もそこで数えて渡す。
     * ここで別クエリを組むと、一覧とファセットで束縛が食い違う（Issue #348 と同じ形）。
     */
    #[On('ledger-search-scope-facets-updated')]
    public function handleSearchScopeFacets(array $facets): void
    {
        $this->applySearchScopeFacets($facets);
    }

    /**
     * 受け取ったファセットを反映し、実際に変化したかを返す。
     *
     * @param  array<string, mixed>  $facets
     */
    protected function applySearchScopeFacets(array $facets): bool
    {
        if ($facets === $this->scopeFacets) {
            return false;
        }

        $this->scopeFacets = $facets;
        $this->rebuildScopeGroups();

        return true;
    }

    /**
     * 候補チップの押下。トークンを**追加**する。置換にしない（設計 §2、W-2）。
     */
    public function applyScopeToken(string $label): void
    {
        $this->executeSearch(SearchScopeQuery::addToken($this->search, $label));
    }

    /**
     * チップの ×。個別のトークンを外す（設計 §6 リセットの 3 層）。
     */
    public function removeScopeToken(string $label): void
    {
        $this->executeSearch(SearchScopeQuery::removeToken($this->search, $label));
    }

    /**
     * グループの ×。その種類に一致しているトークンをまとめて外す（設計 §6）。
     */
    public function removeScopeKind(string $kind): void
    {
        $user = auth()->user();
        $scopeKind = SearchScopeKind::tryFrom($kind);

        if (! $user || ! $scopeKind) {
            return;
        }

        $tokens = app(SearchScopeCandidateService::class)
            ->tokensMatchingKind(
                $user,
                SearchScopeQuery::parse($this->search)->allTokens(),
                $scopeKind,
                $this->useScopePartialMatch,
            );

        $this->executeSearch(SearchScopeQuery::removeTokens($this->search, $tokens));
    }

    /**
     * すべてクリア。`clearSearch()` は `$this->search` しか戻さず、フォルダと台帳の選択が
     * 残る（設計 §6）。全条件を 1 操作で戻す導線としてこちらを使う。
     */
    public function clearAllConditions(): void
    {
        $this->selectedFolderIds = [];
        $this->selectedLedgerDefineIds = [];
        $this->filter = [];
        $this->filterStatus = '';
        $this->scopeExpandedKinds = [];
        $this->scopeFacets = [];

        $this->clearSearch();

        $this->dispatch(
            'currentFolderChangedByMain',
            newFolderId: $this->currentFolderId,
            newSelectedFolderIds: $this->selectedFolderIds
        );
    }

    /**
     * 件数バッジのトグル。その種類に一致した名前の開閉（ADD-20b）。
     *
     * 既存の件数バッジをそのまま開閉できるようにすることで、一致の提示に別の行を
     * 増やさずに済む。設計 §3 が「総数が多いときは件数カードごと折りたたむ」と
     * していた段階的な折りたたみは、種類ごとのトグルが代わりを果たす。
     */
    public function toggleScopeKind(string $kind): void
    {
        if (! SearchScopeKind::tryFrom($kind)) {
            return;
        }

        $this->scopeExpandedKinds = in_array($kind, $this->scopeExpandedKinds, true)
            ? array_values(array_diff($this->scopeExpandedKinds, [$kind]))
            : [...$this->scopeExpandedKinds, $kind];
    }

    public function updateSearchMetadata()
    {
        // ワークフロー対応の判定
        $this->hasWorkflowEnabled = LedgerDefine::whereIn('id', $this->selectedLedgerDefineIds)
            ->where('workflow_enabled', true)
            ->exists();

        if (empty($this->selectedLedgerDefineIds) && ! empty($this->currentFolderId)) {
            // フォルダ内すべての台帳を対象にする場合のチェック (簡易実装)
            $this->hasWorkflowEnabled = LedgerDefine::where('folder_id', $this->currentFolderId)
                ->where('workflow_enabled', true)
                ->exists();
        }

        // デフォルトソート設定の読み込み
        $this->defaultSortColumns = [];
        if (count($this->selectedLedgerDefineIds) === 1) {
            $singleLedgerDefine = LedgerDefine::find(head($this->selectedLedgerDefineIds));
            if ($singleLedgerDefine) {
                $this->defaultSortColumns = collect($singleLedgerDefine->column_define)
                    ->filter(fn ($column) => isset($column->sort_index))
                    ->sortBy('sort_index')
                    ->map(fn ($column) => $column->toArray()) // (array) ではなく toArray() を使用
                    ->values()
                    ->toArray();

                if (! empty($this->defaultSortColumns) && $this->orderBy === 'composite_score') {
                    $this->orderBy = 'default';
                    $this->orderAsc = true;
                }
            }
        }

        // composite_scoreカラムの存在確認
        if ($this->orderBy !== 'default' && ! FacadesSchema::hasColumn('ledgers', 'composite_score')) {
            $this->orderBy = 'id';
        }

        $this->orderByLabel = $this->getStandardSortLabel($this->orderBy);
    }

    public function updatedOrderBy($value)
    {
        if ($this->getStandardSortLabel($value) === '' && $value === $this->orderBy) {
            $this->orderBy = 'composite_score';
        }
        $this->orderByLabel = $this->getStandardSortLabel($this->orderBy);
    }

    /**
     * クリアボタン押下時。search を空にし、RecordsTable の再描画のみを行う。
     */
    public function clearSearch(): void
    {
        $this->search = '';
        $this->initSearchContext();
        $this->recordsTableMountKey++;
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = [];
        $this->dismissActiveSavedSearch();
    }

    /**
     * サジェスト更新用の軽量メソッド。台帳検索は走らせず、
     * サジェスト候補・人気キーワード・最近の検索のみを更新します。
     * Alpine の 250ms idle タイマから呼ばれます。
     *
     * $this->search は更新しない (RecordsTable の再検索を防ぐため)。
     */
    public function updateSuggestions(string $value): void
    {
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestionsFor($value);
    }

    /**
     * Enter キー確定時の検索実行メソッド。台帳検索を含む全処理を実行します。
     * Alpine の sendSearchRequest() から呼ばれます。
     */
    public function executeSearch(string $value): void
    {
        $this->search = SearchHelper::normalizeQuery($value);
        // ADD-20c §7.4.1: 前の検索のファセットを残さない。残すと、新しい結果が届くまでの
        // あいだ、連ねた 4 つのバッジが古い母集団を数えたままになる（Issue #360 の型）。
        // 空にしておけば「まだ分からない」として待機表現が出る。
        $this->scopeFacets = [];
        $this->recordsTableMountKey++;
        $this->initSearchContext();
        $this->recordSearchHistory();
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestions();
        $this->dismissActiveSavedSearch();
    }

    public function updatedSearch()
    {
        Log::info('updatedSearch called', ['search' => $this->search]);
        $this->search = SearchHelper::normalizeQuery((string) $this->search);
        $this->initSearchContext();
        $this->recordSearchHistory();
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestions();
        $this->dismissActiveSavedSearch();
    }

    /**
     * 検索入力の文字種をサーバ側で正規化する (SearchHelper::normalizeQuery への薄いラッパー)。
     * 末尾/先頭スペースは保持する (単語区切り文字を壊さないため)。
     */
    protected function normalizeSearchInput(string $value): string
    {
        return SearchHelper::normalizeQuery($value);
    }

    /**
     * 現在の検索状態を URL パラメータ形式の条件配列にする。
     * 履歴記録（recordSearchHistory）と保存済み検索（saveCurrentSearch)の共通入力。
     */
    protected function currentSearchConditions(): array
    {
        return [
            'q' => $this->search,
            'sort' => $this->orderBy,
            'dir' => $this->orderAsc ? 'asc' : 'desc',
            'status' => $this->filterStatus,
            'filter' => $this->filter,
            'l' => $this->selectedLedgerDefineIds,
            'f' => $this->selectedFolderIds,
            'cf' => $this->currentFolderId,
            'dl' => $this->displayLevel,
            'pp' => $this->perPage,
            'sem' => $this->useSemanticSearch,
            'syn' => $this->useSynonym,
            'tt' => $this->useTechnicalTerm,
            'sp' => $this->useScopePartialMatch,
        ];
    }

    protected function hasMeaningfulSearchConditions(): bool
    {
        return ! empty($this->search)
            || ! empty($this->filterStatus)
            || ! empty($this->filter);
    }

    /**
     * NAV-06: フォルダの台帳一覧閲覧をユーザー×テナント×フォルダ単位で記録する。
     * ナビの「最近使ったフォルダ」に反映される（{@see FolderViewHistoryService}）。
     */
    protected function recordFolderView($folderId): void
    {
        if (! auth()->check() || ! tenant() || empty($folderId)) {
            return;
        }

        $folder = Folder::find($folderId);
        if (! $folder) {
            return;
        }

        app(FolderViewHistoryService::class)->record(auth()->user(), tenant(), $folder);
    }

    protected function recordSearchHistory(): void
    {
        if (! auth()->check()) {
            return;
        }

        if (! $this->hasMeaningfulSearchConditions()) {
            return;
        }

        app(SearchHistoryService::class)->record(
            conditions: $this->currentSearchConditions(),
            resultCount: (int) ($this->totalRecords ?? 0),
            searchTrace: $this->searchContext?->getTrace() ?? [],
        );
    }

    public function updatedFilter()
    {
        $this->initSearchContext();
    }

    public function updatedUseSynonym()
    {
        $this->initSearchContext();
    }

    public function updatedUseTechnicalTerm()
    {
        $this->initSearchContext();
    }

    public function updatedUseScopePartialMatch()
    {
        $this->initSearchContext();
    }

    public function updatedUseSemanticSearch($value)
    {
        if ($value) {
            $this->savedUseSynonymState = $this->useSynonym;
            $this->useSynonym = false;
        } else {
            if ($this->savedUseSynonymState !== null) {
                $this->useSynonym = $this->savedUseSynonymState;
                $this->savedUseSynonymState = null;
            }
            if ($this->orderBy === 'semantic_score') {
                $this->orderBy = 'composite_score';
                $this->orderByLabel = $this->getStandardSortLabel('composite_score');
            }
        }

        // 同義語の集合が変わるため検索コンテキストを組み直す。件数の未確定も
        // ここから合図する（Issue #419）。
        $this->initSearchContext();
    }

    public function setDisplayLevel(int $level): void
    {
        if (in_array($level, [1, 2, 3])) {
            $this->displayLevel = $level;
        }
    }

    #[On('sortRequested')]
    public function sort($columnName, $columnLabel = null)
    {
        $this->orderBy = $columnName;
        $this->orderAsc = ! $this->orderAsc;

        // 手動でラベルが渡されない（ヘッダーからのソートなど）場合、
        // getStandardSortLabel 内で台帳の選択状態に基づいたラベルを取得する
        $this->orderByLabel = $columnLabel ?? $this->getStandardSortLabel($columnName);
    }

    #[On('displayLevelRequested')]
    public function updateDisplayLevel($level)
    {
        $this->setDisplayLevel($level);
    }

    public function updatedPerPage()
    {
        $this->dispatch('perPageUpdated', perPage: $this->perPage);
    }

    #[On('currentFolderChangeRequested')]
    public function changeCurrentFolder($newFolderId)
    {
        $startedAt = microtime(true);
        Log::info('[IndexManager] Received currentFolderChangeRequested', ['newFolderId' => $newFolderId]);
        Log::info('[IndexManager] changeCurrentFolder called', ['newFolderId' => $newFolderId]);
        if ($newFolderId == 1) {
            $this->selectedFolderIds = [];
            $this->selectedLedgerDefineIds = [];
        } else {
            if ($newFolderId == $this->currentFolderId && ! empty($this->selectedFolderIds)) {
                $this->selectedFolderIds = [];
            } else {
                $this->selectedFolderIds = Folder::descendantsAndSelf($newFolderId)->pluck('id')->sort()->values()->toArray();
                $this->selectedLedgerDefineIds = LedgerDefine::whereIn('folder_id', $this->selectedFolderIds)->pluck('id')->sort()->values()->toArray();
                // NAV-06: フォルダツリー等からのフォルダ切り替え（1=全解除は対象外）を閲覧履歴として記録する。
                $this->recordFolderView($newFolderId);
                $this->dispatch('recent-folders-updated');
            }
        }
        $this->currentFolderId = $newFolderId;
        $this->recordsTableMountKey++;
        $this->updateSearchMetadata();
        $this->refreshCurrentFolderFavorite(app(FavoriteFolderService::class));
        $this->dispatch('currentFolderChangedByMain', newFolderId: $this->currentFolderId, newSelectedFolderIds: $this->selectedFolderIds);
        $this->dismissActiveSavedSearch();

        $this->logPerformance('ledger_change_current_folder', (microtime(true) - $startedAt) * 1000, [
            'new_folder_id' => $newFolderId,
            'selected_folder_count' => is_countable($this->selectedFolderIds)
                ? count($this->selectedFolderIds)
                : 0,
            'selected_ledger_define_count' => is_countable($this->selectedLedgerDefineIds)
                ? count($this->selectedLedgerDefineIds)
                : 0,
        ]);

        // Update browser URL to match the new folder path so that reloading
        // shows the same folder (via route param {folderId}) instead of
        // falling back to the initial folder via the #[Url] query param.
        if (tenant()) {
            $url = $this->folderChangeUrl((int) $newFolderId);
            $this->js("window.history.replaceState({}, '', '{$url}')");
        }
    }

    /**
     * フォルダ移動のあとに履歴へ残す URL。旧一覧は旧ルートを返す。新一覧（V2）は上書きする。
     */
    protected function folderChangeUrl(int $folderId): string
    {
        return $folderId === 1
            ? route('ledger.index', ['tenant' => tenant()->id])
            : route('ledgersByFolderId', ['tenant' => tenant()->id, 'folderId' => $folderId]);
    }

    #[On('focusLedgerDefineRequested')]
    public function focusLedgerDefine($defineId)
    {
        $startedAt = microtime(true);
        $this->selectedLedgerDefineIds = [$defineId];
        $this->updateSearchMetadata();

        $this->logPerformance(
            'ledger_focus_define',
            (microtime(true) - $startedAt) * 1000,
            [
                'define_id' => $defineId,
                'selected_ledger_define_count' => 1,
            ]
        );
    }

    #[On('folderIdToggled')]
    public function toggleFolderId($folderId)
    {
        $startedAt = microtime(true);
        if ($folderId == 1) {
            $this->selectedFolderIds = [];
            $this->selectedLedgerDefineIds = [];
        } elseif (in_array($folderId, $this->selectedFolderIds)) {
            $removeFolderIds = Folder::descendantsAndSelf($folderId)->pluck('id')->toArray();
            $this->selectedFolderIds = array_values(array_diff($this->selectedFolderIds, $removeFolderIds));

            $removeLedgerRecordIds = LedgerDefine::whereIn('folder_id', $removeFolderIds)->pluck('id')->toArray();
            $this->selectedLedgerDefineIds = array_values(array_diff($this->selectedLedgerDefineIds, $removeLedgerRecordIds));
        } else {
            $mergingFolderIds = Folder::descendantsAndSelf($folderId)->pluck('id')->toArray();
            $this->selectedFolderIds = array_merge($this->selectedFolderIds, $mergingFolderIds);
            $this->selectedLedgerDefineIds = array_merge($this->selectedLedgerDefineIds, LedgerDefine::whereIn('folder_id', $mergingFolderIds)->pluck('id')->toArray());
        }

        sort($this->selectedFolderIds);
        sort($this->selectedLedgerDefineIds);

        $this->updateSearchMetadata();

        $this->logPerformance(
            'ledger_toggle_folder',
            (microtime(true) - $startedAt) * 1000,
            [
                'folder_id' => $folderId,
                'selected_folder_count' => is_countable($this->selectedFolderIds)
                    ? count($this->selectedFolderIds)
                    : 0,
                'selected_ledger_define_count' => is_countable($this->selectedLedgerDefineIds)
                    ? count($this->selectedLedgerDefineIds)
                    : 0,
            ]
        );
    }

    #[On('ledgerDefineIdToggled')]
    public function toggleLedgerDefineId($ledgerDefineId)
    {
        $startedAt = microtime(true);
        if (in_array($ledgerDefineId, $this->selectedLedgerDefineIds)) {
            $this->selectedLedgerDefineIds = array_values(array_diff($this->selectedLedgerDefineIds, [$ledgerDefineId]));
        } else {
            $this->selectedLedgerDefineIds[] = $ledgerDefineId;
        }

        sort($this->selectedLedgerDefineIds);

        $this->updateSearchMetadata();

        $this->logPerformance(
            'ledger_toggle_define',
            (microtime(true) - $startedAt) * 1000,
            [
                'define_id' => $ledgerDefineId,
                'selected_ledger_define_count' => count($this->selectedLedgerDefineIds),
            ]
        );
    }

    public function updateRecordCount($total)
    {
        $this->totalRecords = $total;
        $this->totalRecordsLoaded = true;
    }

    #[On('openPermissionModal')]
    public function openPermissionModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->dispatch('openPermissionModalRequested', resourceType: $resourceType, resourceId: $resourceId, title: $title);
    }

    #[On('openActivityModal')]
    public function openActivityModal(string $resourceType, int $resourceId, string $title): void
    {
        $this->dispatch('openActivityModalRequested', resourceType: $resourceType, resourceId: $resourceId, title: $title);
    }

    public function toggleCurrentFolderFavorite(FavoriteFolderService $favoriteFolderService): void
    {
        if (! tenant() || ! $this->currentFolder) {
            return;
        }

        $favoriteFolderService->toggle(auth()->user(), tenant(), $this->currentFolder);
        $this->isCurrentFolderFavorite = ! $this->isCurrentFolderFavorite;
        $this->dispatch('favorite-folders-updated');
    }

    #[On('favorite-folders-updated')]
    public function refreshCurrentFolderFavorite(FavoriteFolderService $favoriteFolderService): void
    {
        if (! tenant() || ! $this->currentFolderId) {
            $this->isCurrentFolderFavorite = false;

            return;
        }

        $states = $favoriteFolderService->favoriteStatesFor(auth()->user(), tenant(), [$this->currentFolderId]);
        $this->isCurrentFolderFavorite = $states[$this->currentFolderId] ?? false;
    }

    /**
     * 子コンポーネント (RecordsTable 等) からフィルタが更新された際の通知
     */
    #[On('filterUpdated')]
    public function recordFilterUpdate($data)
    {
        $this->filter = $data;
        $this->initSearchContext();
    }

    /**
     * 子 RecordsTable から dispatch される検索結果件数を受け取り、
     * 検索履歴 (ActivityLog) 記録時の result_count に使用する。
     *
     * Sprint 2 で search-blade.php 内の recent バッジが常に 0 を表示していた
     * のは、このリスナーが欠落していたため totalRecords が初期値 0 のまま
     * 固定されていたのが原因。
     *
     * 件数バッジ自体は index-manager.blade.php の
     * `@ledger-records-count-updated.window` (Alpine) が同じイベントを
     * 直接受けてクライアント側だけで更新しているため、この PHP リスナーが
     * フル再描画する必要はない。ここでは $this->totalRecords の同期のみを
     * 行い、skipRender() で IndexManager 自身の冗長な再描画（263 個規模の
     * Blade テンプレート評価）を止める。
     *
     * 注意: RecordsTable 側の冗長な二重 render（IMP-01b 計測で確認、
     * ledger_records_render が 1 回のフォルダ切替で 2 回発火する事象）は
     * このメソッドだけでは解消しない。RecordsTable は #[Reactive] props で
     * IndexManager に紐づいており、IndexManager がこのイベントで commit
     * される際、Livewire が reactive props の整合性を取るために
     * RecordsTable も同一リクエストへ無条件で同乗させる（プロパティに実際の
     * 差分がなくても render() が呼ばれる）。これは Livewire v4 の
     * reactive props 同期プロトコルの挙動であり、アプリ側の #[On] リスナー
     * を直しても解消しないことを diagnostic ログ（updated() キャッチオール）
     * で確認済み。詳細: 内部の設計メモ
     * IMP-01b（#207, #192, #204）計測: フォルダ切替 1 回あたりの往復 3
     * （IndexManager の再々描画 + RecordsTable への再 $commit）のうち、
     * IndexManager 側の再描画コストのみを本メソッドで削減する。
     */
    #[On('ledger-records-count-updated')]
    public function receiveRecordsCount(int $total, ?array $facets = null): void
    {
        $this->updateRecordCount($total);

        // 件数だけなら Alpine が client-side で描き替えるため、従来どおり再描画を省く。
        // ただしファセット（件数バッジの母集団）が変わったときは DOM を作り直す必要がある。
        // ADD-20b（Issue #360）: ここで一律に skipRender() すると、プロパティは更新されるのに
        // バッジが 0 のまま残る。ファセットと件数は同じリクエストで届くため、
        // 片方のハンドラの skipRender() がもう片方の描画を巻き添えにする。
        if ($facets !== null && $this->applySearchScopeFacets($facets)) {
            return;
        }

        $this->skipRender();
    }

    /**
     * 子コンポーネントからフィルタを直接更新する (パフォーマンス向上のため $parent.method() で呼ばれる)
     */
    public function updateFilterFromChild($columnId, $value, $defineId = null)
    {
        $this->filter[$columnId] = $value;
        $this->initSearchContext();
    }

    protected function getPerformanceContext(): array
    {
        $selectedFolderCount = is_countable($this->selectedFolderIds) ? count($this->selectedFolderIds) : 0;
        $selectedLedgerDefineCount = is_countable($this->selectedLedgerDefineIds) ? count($this->selectedLedgerDefineIds) : 0;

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

    public function toggleSearchSuggestions(): void
    {
        $this->showSearchSuggestions = ! $this->showSearchSuggestions;
    }

    public function applySearch(array $conditions): void
    {
        if (! app(SearchHistoryService::class)->canRestore($conditions)) {
            $this->error(__('ledger.search_suggest.cannot_restore'));

            return;
        }

        // 履歴からの復元は確定値とみなすので trim する
        $this->search = SearchHelper::trimSearch(
            SearchHelper::normalizeQuery($conditions['q'] ?? '')
        );
        $this->orderBy = $conditions['sort'] ?? 'composite_score';
        $this->orderAsc = ($conditions['dir'] ?? 'desc') === 'asc';
        $this->filterStatus = $conditions['status'] ?? '';
        $this->filter = $conditions['filter'] ?? [];

        // scope=false のとき、保存時に l/f/cf を意図的に含めていないので現在の
        // フォルダ/台帳選択には一切触れない（既存レコードは scope キーが無いため
        // ?? true で従来通り常に範囲を復元する後方互換を維持する）。
        if (($conditions['scope'] ?? true) === true) {
            $this->selectedLedgerDefineIds = $conditions['l'] ?? [];
            $this->selectedFolderIds = $conditions['f'] ?? [];
            $this->currentFolderId = $conditions['cf'] ?? null;
        }

        $this->displayLevel = (int) ($conditions['dl'] ?? 1);
        $this->perPage = $conditions['pp'] ?? 100;
        $this->useSemanticSearch = (bool) ($conditions['sem'] ?? false);
        $this->useSynonym = $conditions['syn'] ?? true;
        $this->useTechnicalTerm = $conditions['tt'] ?? true;
        // `sp` キーの無い既存レコードは完全一致で復元する（Issue #419）。
        $this->useScopePartialMatch = (bool) ($conditions['sp'] ?? false);

        $this->updateSearchMetadata();
        $this->initSearchContext();

        $this->showSearchSuggestions = false;
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestions();
    }

    public function applyKeywordSearch(string $keyword): void
    {
        // サジェスト/人気キーワードからの選択は確定値として扱う (trim する)
        $this->search = SearchHelper::trimSearch($this->normalizeSearchInput($keyword));
        $this->recordsTableMountKey++;
        $this->initSearchContext();
        $this->recordSearchHistory();
        $this->showSearchSuggestions = false;
        $this->recentSearches = $this->loadRecentSearches();
        $this->popularKeywords = $this->loadPopularKeywords();
        $this->querySuggestions = $this->loadQuerySuggestions();
    }

    /**
     * クエリ全文サジェスト候補を適用します。applyKeywordSearch() と同じ置換型挙動で
     * 入力欄をクエリ全文で上書きし、検索を実行します。
     */
    public function applyQuerySuggestion(string $queryText): void
    {
        $this->applyKeywordSearch($queryText);
    }

    public function deleteSearchHistory(int $activityId): void
    {
        $deleted = app(SearchHistoryService::class)->delete(auth()->user(), $activityId);
        if ($deleted) {
            $this->recentSearches = $this->loadRecentSearches();
        }
    }

    /**
     * 保存モーダルを開く。Alpine 側で管理している検索入力値を
     * サーバー側 $search に同期してからモーダルを表示する。
     * Alpine debounce (250ms) より先にボタンを押しても
     * 最新の入力値がプレビューに反映される。
     */
    public function openSaveSearchModal(string $search = ''): void
    {
        if ($search !== '') {
            $this->search = SearchHelper::normalizeQuery($search);
        }

        $this->showSaveSearchModal = true;
    }

    public function saveCurrentSearch(): void
    {
        if (! $this->hasMeaningfulSearchConditions()) {
            return;
        }

        try {
            app(SavedSearchService::class)->save(
                user: auth()->user(),
                name: $this->saveSearchName,
                conditions: $this->buildSavedSearchConditions(),
            );
        } catch (ValidationException $e) {
            $message = $e->validator->errors()->first('name');
            $this->addError('saveSearchName', $message);
            $this->error($message);

            return;
        }

        $this->saveSearchName = '';
        $this->saveIncludeScope = true;
        $this->showSaveSearchModal = false;
        $this->savedSearches = $this->loadSavedSearches();
        $this->success(__('ledger.saved_search.saved'));
    }

    /**
     * 保存モーダルの「検索範囲も保存する」トグルを反映した保存用 conditions を組み立てる。
     * currentSearchConditions() は履歴記録とも共有するため変更しない
     * （検索履歴は常に全項目を記録する必要がある）。
     */
    private function buildSavedSearchConditions(): array
    {
        $conditions = $this->currentSearchConditions();

        if ($this->saveIncludeScope) {
            $conditions['scope'] = true;
        } else {
            unset($conditions['l'], $conditions['f'], $conditions['cf']);
            $conditions['scope'] = false;
        }

        return $conditions;
    }

    /**
     * 保存モーダルの検索範囲プレビュー。保存ボタン押下時に実際に保存される
     * scope を summarizeSavedSearchScope() でそのまま先取り表示する。
     */
    public function saveScopePreviewLabel(): ?string
    {
        return $this->summarizeSavedSearchScope($this->buildSavedSearchConditions());
    }

    /**
     * conditions の f/l/cf からフォルダ・台帳定義の名前を解決し、
     * 「フォルダ階層 > 台帳定義名」形式の範囲サマリー文字列を作る。
     * scope=false、または範囲情報が一切無い場合は null。
     */
    private function summarizeSavedSearchScope(array $conditions): ?string
    {
        if (($conditions['scope'] ?? true) === false) {
            return null;
        }

        $parts = [];

        $folderId = $conditions['cf'] ?? null;
        if (! empty($folderId)) {
            $folder = Folder::with('ancestors')->find($folderId);
            if ($folder) {
                $names = $folder->ancestors->pluck('name')->all();
                $names[] = $folder->name;
                $parts[] = implode(' > ', array_filter($names, fn ($name) => $name !== null && $name !== ''));
            }
        }

        $ledgerDefineIds = $conditions['l'] ?? [];
        if (! empty($ledgerDefineIds)) {
            $ledgerNames = LedgerDefine::whereIn('id', $ledgerDefineIds)->pluck('title')->all();
            if (! empty($ledgerNames)) {
                $parts[] = implode('、', $ledgerNames);
            }
        }

        if (empty($parts)) {
            return null;
        }

        return implode(' > ', $parts);
    }

    public function applySavedSearch(int $savedSearchId): void
    {
        $service = app(SavedSearchService::class);
        $saved = $service->find(auth()->user(), $savedSearchId);

        if (! $saved) {
            return;
        }

        $this->applySearch($saved->conditions ?? []);

        if (! empty($this->currentFolderId)) {
            $this->recordFolderView($this->currentFolderId);
        }

        $service->markUsed(auth()->user(), $savedSearchId);

        $this->activeSavedSearchId = $savedSearchId;
        $this->activeSavedSearchName = $saved->name;
    }

    public function dismissActiveSavedSearch(): void
    {
        $this->activeSavedSearchId = null;
        $this->activeSavedSearchName = '';
    }

    public function confirmDeleteSavedSearch(int $savedSearchId, string $name): void
    {
        $this->deletingSavedSearchId = $savedSearchId;
        $this->deletingSavedSearchName = $name;
    }

    /**
     * 確認ダイアログ（x-mary-modal）は、Esc や × で閉じるとき、モデルへ false を代入する。
     * ?int のプロパティは、false を 0 に変えて返す。0 は null でも false でもないので、
     * Alpine の :open が真と読み、Esc を押したあとの次の往復で、名前が空の削除確認が勝手に開いていた（#518）。
     * 閉じる値（0、false）は null へ戻す。
     */
    public function updatedDeletingSavedSearchId(): void
    {
        if (! $this->deletingSavedSearchId) {
            $this->deletingSavedSearchId = null;
            $this->deletingSavedSearchName = '';
        }
    }

    public function cancelDeleteSavedSearch(): void
    {
        $this->deletingSavedSearchId = null;
        $this->deletingSavedSearchName = '';
    }

    public function deleteSavedSearch(int $savedSearchId): void
    {
        $savedSearchId = $savedSearchId ?: $this->deletingSavedSearchId;

        if (app(SavedSearchService::class)->delete(auth()->user(), $savedSearchId)) {
            if ($this->activeSavedSearchId === $savedSearchId) {
                $this->activeSavedSearchId = null;
                $this->activeSavedSearchName = '';
            }

            $this->deletingSavedSearchId = null;
            $this->deletingSavedSearchName = '';
            $this->savedSearches = $this->loadSavedSearches();
            $this->success(__('ledger.saved_search.deleted'));
        }
    }

    protected function loadSavedSearches(): array
    {
        if (! auth()->check()) {
            return [];
        }

        return app(SavedSearchService::class)
            ->list(auth()->user())
            ->map(fn ($saved) => [
                'id' => $saved->id,
                'name' => $saved->name,
                'conditions' => $saved->conditions,
                'scope_label' => $this->summarizeSavedSearchScope($saved->conditions ?? []),
            ])
            ->toArray();
    }

    public function loadRecentSearches(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        return app(SearchHistoryService::class)
            ->getRecent($user, tenant()?->id, 5)
            ->map(fn ($activity) => [
                'id' => $activity->id,
                'label' => $activity->description,
                'conditions' => $activity->properties['conditions'] ?? [],
                'result_count' => $activity->properties['result_count'] ?? 0,
                'created_at' => $activity->created_at?->toIso8601String(),
            ])
            ->toArray();
    }

    public function loadPopularKeywords(): array
    {
        $tenantId = tenant()?->id;
        if (! $tenantId) {
            return [];
        }

        $keywords = app(SearchKeywordService::class)
            ->getPopularKeywords($tenantId, 10);

        // 現在の検索入力に含まれる単語を除外
        $currentWords = $this->currentSearchWords();

        if ($currentWords !== []) {
            $keywords = array_values(array_filter($keywords, function (array $kw) use ($currentWords) {
                return ! in_array(mb_strtolower($kw['keyword']), $currentWords, true);
            }));
        }

        return $keywords;
    }

    /**
     * 入力中のクエリから search_query_words 経由で search_queries を逆引き検索し、
     * マッチ率スコア + log₂(search_count+1) 重みで並べた候補を返します。
     *
     * 空入力時は空配列 (空入力は popularKeywords / recentSearches セクションで
     * カバーされる)。フォールバック判定は Blade 側 (querySuggestions.length) で行う。
     *
     * @return array<int, array{query_text: string, search_count: int, match_rate: float, score: float}>
     */
    public function loadQuerySuggestions(): array
    {
        return $this->loadQuerySuggestionsFor((string) $this->search);
    }

    private function loadQuerySuggestionsFor(string $search): array
    {
        $tenantId = tenant()?->id;

        if (! $tenantId || $search === '') {
            return [];
        }

        $result = app(SearchKeywordService::class)
            ->suggestQueries($search, $tenantId, 8);

        Log::info('loadQuerySuggestions', [
            'search' => $search,
            'tenantId' => $tenantId,
            'count' => count($result),
            'sample' => array_slice(array_column($result, 'query_text'), 0, 3),
        ]);

        return $result;
    }

    private function currentSearchWords(): array
    {
        $search = (string) $this->search;
        if ($search === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            preg_split('/[\s　]+/u', (string) $this->search),
            static fn (string $w) => $w !== ''
        )));
    }

    /**
     * 画面を描くための値。旧と新の Blade が同じ値を受け取る。
     *
     * @return array<string, mixed>
     */
    protected function indexViewData(): array
    {
        Log::info('IndexManager render', [
            'search' => $this->search,
            'useSemanticSearch' => $this->useSemanticSearch,
            'currentFolderId' => $this->currentFolderId,
            'selectedFolderIds' => $this->selectedFolderIds,
            'selectedLedgerDefineIds' => $this->selectedLedgerDefineIds,
            'orderBy' => $this->orderBy,
            'filterStatus' => $this->filterStatus,
        ]);

        $folderConfidentiality = null;
        $canEditFolderConfidentiality = false;
        if ($this->currentFolder) {
            $folderConfidentiality = ConfidentialityLevelService::getEffectiveLevel($this->currentFolder);
            $canEditFolderConfidentiality = auth()->user()->can('update', $this->currentFolder);
        }

        return [
            'keywords' => $this->keywords ?? [],
            'tags' => $this->tags ?? [],
            'synonyms' => $this->synonyms ?? [],
            'totalRecords' => $this->totalRecords ?? 0,
            'highlights' => $this->highlights ?? [],
            'orderByLabel' => $this->orderByLabel,
            'defaultSortColumns' => $this->defaultSortColumns,
            'hasWorkflowEnabled' => $this->hasWorkflowEnabled,
            'breadcrumbs' => $this->breadcrumbs,
            'folderRecords' => $this->folderRecords,
            'ledgerDefineRecords' => $this->ledgerDefineRecords,
            'currentFolder' => $this->currentFolder,
            'currentUserPermissionForFolder' => $this->currentUserPermissionForFolder,
            'confidentiality' => $folderConfidentiality,
            'canEditConfidentiality' => $canEditFolderConfidentiality,
            'recentSearches' => $this->recentSearches,
            'savedSearches' => $this->savedSearches,
            'popularKeywords' => $this->popularKeywords,
            'querySuggestions' => $this->querySuggestions,
            'showSearchSuggestions' => $this->showSearchSuggestions,
            'saveScopePreviewLabel' => $this->saveScopePreviewLabel(),
        ];
    }
}
