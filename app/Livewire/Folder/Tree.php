<?php

namespace App\Livewire\Folder;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Tenant;
use App\Repositories\WritableFolderRepository;
use App\Services\FavoriteFolderService;
use App\Services\Folder\FolderTreeDataService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Stancl\Tenancy\Tenancy;

/**
 * Renders the interactive folder tree for navigation.
 *
 * Displays **every** folder in the tenant. `loadFolders()` applies no permission
 * filter and the `x-folder.tree` template has no permission skip, so the structure
 * is visible regardless of folder permissions — that is deliberate, not an oversight
 * (Issue #352). Permission level is conveyed by the folder icon and its tooltip;
 * folders the user cannot read are labelled `ledger.no_view_permissions`.
 *
 * The ledger define and record counts carried by `$folderCountMap` follow the same
 * rule: they are metadata about the structure and are shown for unreadable folders
 * too (Issue #357). Record *content* remains gated elsewhere.
 *
 * Tracks writable, manageable, and readable folder IDs for permission-aware
 * rendering and provides folder selection events to parent components.
 */
class Tree extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public Collection $folders;

    #[Reactive]
    public $currentFolderId = null;

    #[Reactive]
    public ?array $selectedFolderIds = [];

    /**
     * parentComponentId なし（スタンドアロン）時に currentFolderChangeRequested イベントで
     * 更新するフォルダID。#[Reactive] の currentFolderId は親から渡される値のため
     * 子から直接 mutate できない。スタンドアロン時はこちらで追跡する。
     */
    public $standaloneFolderId = null;

    public array $writableFolderIds;

    public array $manageableFolderIds;

    public array $readableFolderIds;

    /**
     * フォルダID => お気に入り登録済みかのマップ（NAV-07）。
     * ツリー描画時に一括取得し、行ごとの個別クエリ（N+1）を避ける。
     *
     * @var array<int, bool>
     */
    public array $favoriteFolderIds = [];

    /**
     * 絞り込み索引（Issue #339、ADD-20c / #362、IMP-10 / #363）。
     * `terms` はフォルダ ID => 自身のタイトルと自身の台帳定義、`parents` は親子関係。
     * 祖先と子孫への波及は `folder-tree-filter.js` が親子関係を辿って求めるため、
     * ここには連結した文字列を持たせない。詳細は `FolderBranchIndexBuilder` を参照。
     *
     * @var array{
     *     terms: array<int, array{t: string, d: array<int, array{n: string, r: int, g: array<int, string>}>}>,
     *     parents: array<int, int|null>
     * }
     */
    #[Locked]
    public array $folderFilterIndex = ['terms' => [], 'parents' => []];

    /**
     * フォルダID => 直下と配下を含む枠組み数・レコード件数のマップ（ADD-19 / Issue #357）。
     * 詳細は FolderCountIndexBuilder を参照。ツリーと同時に mount() で一括構築する。
     *
     * @var array<int, array{defines: int, records: int, subtree_defines: int, subtree_records: int}>
     */
    public array $folderCountMap = [];

    public $parentComponentId;

    /**
     * true の場合、フォルダクリックで直接 ledgersByFolderId へ遷移する
     * （NAV-05: グローバルドロワー等、親コンポーネントを持たないスタンドアロン用途向け）。
     * false（デフォルト）では既存の currentFolderChangeRequested イベント経由の
     * インタラクティブ選択動作を維持する。
     */
    public bool $clickNavigatesToLedgerList = false;

    public function mount(
        Tenancy $tenancy,
        FolderTreeDataService $folderTreeDataService,
    ) {
        // #[Lazy] + tenant トラップ対策（開発規約 既知制約）:
        // lazy 化されたインスタンス（NAV-05 グローバルドロワー）では boot() フックの
        // bootInitializesTenantContext がルートパラメータをまだ解決できていない場合があるため、
        // mount() でも明示的にテナントIDを解決・初期化する。tenant() のみに依存しないこと。
        if (is_null($this->tenantId)) {
            $route = request()->route();
            if ($route) {
                $this->tenantId = $route->originalParameters()['tenant'] ?? null;
            }
        }

        if ($this->tenantId && ! $tenancy->initialized) {
            $tenant = Tenant::find($this->tenantId);
            if ($tenant) {
                $tenancy->initialize($tenant);
            }
        }

        // 取得と索引の構築は新一覧のツリー表と共有する（FolderTreeDataService、#514）。
        // 以前ここにあった descendants の一括取得、件数索引、権限、お気に入り、絞り込み索引を
        // サービスへ移した。クエリ数は階層の深さに依存しない。
        //
        // currentFolderId と selectedFolderIds は親 (IndexManager) から Reactive プロパティとして
        // 渡されるため、ここでの再初期化は不要。また、Reactive プロパティを子で書き換えると
        // CannotMutateReactivePropException の原因になる。
        $data = $folderTreeDataService->build(Auth::user());
        $this->folders = $data['folders'];
        $this->folderFilterIndex = $data['folderFilterIndex'];
        $this->folderCountMap = $data['folderCountMap'];
        $this->favoriteFolderIds = $data['favoriteFolderIds'];
        $this->manageableFolderIds = $data['manageableFolderIds'];
        $this->writableFolderIds = $data['writableFolderIds'];
        $this->readableFolderIds = $data['readableFolderIds'];
    }

    /**
     * フォルダ行の星トグルから呼ばれる。登録・解除を切り替え、ツリー内の表示を即時反映する。
     * favorite-folders-updated イベントを dispatch し、ナビの Livewire コンポーネント
     * （NavFavoriteFolders）およびタイトルカードの星（IndexManager）の再描画を促す。
     */
    public function toggleFavorite(int $folderId, FavoriteFolderService $favoriteFolderService): void
    {
        if (! tenant()) {
            return;
        }

        $folder = Folder::find($folderId);
        if (! $folder) {
            return;
        }

        $isFavorited = $favoriteFolderService->toggle(Auth::user(), tenant(), $folder);
        $this->favoriteFolderIds[$folderId] = $isFavorited;

        $this->dispatch('favorite-folders-updated');
    }

    /**
     * parentComponentId なし（スタンドアロン）でツリーを使用している画面向け。
     * IndexManager 配下では Reactive プロパティとして親から渡されるため不要だが、
     * ledgerDefine 等の独立ページでは #[On] でイベントを受け取り standaloneFolderId を更新する。
     * #[Reactive] の currentFolderId は親から渡される値のため子から mutate できない。
     */
    #[On('currentFolderChangeRequested')]
    public function syncCurrentFolder($newFolderId): void
    {
        if (! $this->parentComponentId) {
            $this->standaloneFolderId = $newFolderId;
        }
    }

    /**
     * RecordsTable 等のメインコンポーネントがサーバーサイドで dispatch する
     * currentFolderChangedByMain イベントを受け取り、standaloneFolderId を同期する。
     * currentFolderChangeRequested はフロントエンドから発火されるが、
     * RecordsTable が同イベントをキャッチして changeCurrentFolder を実行した後に
     * このイベントを dispatch するため、両方をリッスンして確実に同期する。
     */
    #[On('currentFolderChangedByMain')]
    public function syncCurrentFolderFromMain($newFolderId): void
    {
        $this->standaloneFolderId = $newFolderId;
    }

    #[On('permissions-changed')]
    public function refreshPermissions(WritableFolderRepository $writableFolderRepository)
    {
        $this->initializePermissions($writableFolderRepository);
    }

    private function initializePermissions(WritableFolderRepository $writableFolderRepository): void
    {
        $this->manageableFolderIds = $writableFolderRepository->getManageableFolderIds(Auth::user());
        $this->writableFolderIds = $writableFolderRepository->getWritableFolderIds(Auth::user());
        $this->readableFolderIds = $writableFolderRepository->getReadableFolderIds(Auth::user());
    }

    /**
     * lazy 属性でロードされた場合に mount/render 完了まで表示されるプレースホルダ
     * （NAV-05: グローバルドロワーの初回オープン時ロード用）。
     * ルート要素はコンポーネント本体の <div class="w-full min-w-0"> と型を揃える。
     */
    public function placeholder()
    {
        return view('livewire.folder.tree-placeholder');
    }

    public function render()
    {
        // スタンドアロン（parentComponentId なし）の場合は standaloneFolderId を優先する。
        // IndexManager 配下では #[Reactive] の currentFolderId が親から渡される。
        $effectiveFolderId = $this->standaloneFolderId ?? $this->currentFolderId;

        Log::info('[Folder\Tree] rendering', [
            'currentFolderId' => $this->currentFolderId,
            'standaloneFolderId' => $this->standaloneFolderId,
            'effectiveFolderId' => $effectiveFolderId,
            'selectedFolderIds' => $this->selectedFolderIds,
        ]);

        // selectedFolderIds および effectiveFolderId の先祖フォルダを計算し、
        // ツリーで選択済みフォルダへのパスを自動展開するために使用する。
        $targetIds = array_filter(array_unique(array_merge(
            $this->selectedFolderIds,
            $effectiveFolderId ? [$effectiveFolderId] : []
        )));

        $selectedFolderAncestorIds = [];
        if (! empty($targetIds)) {
            $targetFolders = Folder::whereIn('id', $targetIds)->get(['id', '_lft', '_rgt']);
            if ($targetFolders->isNotEmpty()) {
                $selectedFolderAncestorIds = Folder::where(function ($query) use ($targetFolders) {
                    foreach ($targetFolders as $folder) {
                        $query->orWhere(function ($q) use ($folder) {
                            $q->where('_lft', '<', $folder->_lft)
                                ->where('_rgt', '>', $folder->_rgt);
                        });
                    }
                })->pluck('id')->toArray();
            }
        }

        return view('livewire.folder.tree', [
            'selectedFolderAncestorIds' => $selectedFolderAncestorIds,
            'effectiveFolderId' => $effectiveFolderId,
        ]);
    }
}
