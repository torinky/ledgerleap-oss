<?php

namespace App\Livewire\Ledger\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Tenant;
use App\Services\FavoriteFolderService;
use App\Services\Folder\FolderTreeDataService;
use App\Services\Ledger\ScopeExclaveResolver;
use App\Support\Folder\FolderPermissionLevel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Livewire\Attributes\Renderless;
use Stancl\Tenancy\Tenancy;

/**
 * 新一覧（#514）のフォルダドロワーのツリー表。
 *
 * 旧フォルダツリー（App\Livewire\Folder\Tree、x-folder.tree）は 1 列の一覧で、
 * 旧一覧・ledger-define・グローバルドロワー・マイポータルも使うため触らない。
 * ここはモック v15 のツリー表（名前、件数、最新、★、対象）を新一覧専用に描く。
 * 取得と索引は FolderTreeDataService を旧と共有する。
 *
 * 選択の状態（selectedFolderIds / selectedLedgerDefineIds）は親の V2\IndexManager（基底
 * LedgerIndexComponent）が持つ。この子は操作をイベントで親へ送り、#[Reactive] で受け取る。
 */
class FolderTree extends BaseLivewireComponent
{
    use InitializesTenantContext;

    /**
     * フォルダのツリー（台帳定義と記録の件数つき）。公開しない。
     * 公開すると Livewire が往復ごとにモデルを ID から復元し、withCount の件数（ledgers_count）が落ちて 0 になる。
     * 往復ごとに treeFolders() が引き直す。
     *
     * @var Collection<int, Folder>|null
     */
    protected ?Collection $folders = null;

    #[Reactive]
    public $currentFolderId = null;

    /** @var array<int, int> */
    #[Reactive]
    public ?array $selectedLedgerDefineIds = [];

    /**
     * 対象に入れたフォルダーの集合（#551）。
     *
     * 台帳を持たないフォルダーの行の三状態を決めるのに使う。台帳の有無だけで三状態を決めると、
     * 台帳を持たないフォルダーは、対象に入れても外れたままに見え、押しても印が残らない。
     * 行の三状態を、基底のトグルと同じ判断（対象のフォルダーの集合）に揃える。
     *
     * @var array<int, int>
     */
    #[Reactive]
    public ?array $selectedFolderIds = [];

    /** @var array<int, bool> */
    public array $favoriteFolderIds = [];

    /**
     * 行の対象の三状態（行キー => 'true'|'false'|'mixed'）。#514 item10 で、チェックの見た目を
     * 画面側（Alpine）で先に切り替えるため、サーバの真値を $wire.triMap から読めるように公開する。
     * render() が buildRows() の結果から毎回組み立てる。#[Locked] はクライアントからの書き換えを防ぐ。
     *
     * @var array<string, string|null>
     */
    #[Locked]
    public array $triMap = [];

    /**
     * 子孫に含まれる台帳定義 ID の索引（フォルダ ID => 定義 ID の配列）。描画のたびに組む。
     *
     * @var array<int, array<int, int>>
     */
    private array $subtreeDefineIds = [];

    /**
     * 対象に入れたフォルダー ID の索引（フォルダ ID => 元の並び位置）。描画のたびに組む（#551）。
     *
     * @var array<int, int>
     */
    private array $selectedFolderIdIndex = [];

    /**
     * 今いるフォルダの配下か、そのフォルダ自身かを問わず、対象のチェックを出す切替（#551、計画 S1）。
     * false のときは今いるフォルダ配下の行にだけ出す（現行のまま）。切り戻しの第一手段。
     */
    private function scopeExclaveEnabled(): bool
    {
        return (bool) config('ledgerleap.features.ledger_v2_scope_exclave');
    }

    /**
     * @return Collection<int, Folder>
     */
    protected function treeFolders(): Collection
    {
        return $this->folders ??= app(FolderTreeDataService::class)->loadFolders();
    }

    /** 今いるフォルダのモデル（描画のたびに 1 度だけ引く）。 */
    private ?Folder $currentFolderCache = null;

    private bool $currentFolderResolved = false;

    /** 描画中だけ持つ権限の段階（buildRows で作る。Livewire の状態には載せない）。 */
    private ?FolderPermissionLevel $permissionLevels = null;

    public function mount(Tenancy $tenancy, FolderTreeDataService $folderTreeDataService): void
    {
        // 旧ツリーと同じテナント解決（#[Lazy] のとき boot フックより先に走る場合がある）。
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

        $data = $folderTreeDataService->buildForNavigation(Auth::user());
        $this->folders = $data['folders'];
        $this->favoriteFolderIds = $data['favoriteFolderIds'];
    }

    /**
     * フォルダ行の★。旧ツリーと同じく自分の表示を即時反映し、親へ再描画を促す。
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

        $this->favoriteFolderIds[$folderId] = $favoriteFolderService->toggle(Auth::user(), tenant(), $folder);
        $this->dispatch('favorite-folders-updated');
    }

    /**
     * 今いるフォルダへ移動する。対象は移動先の配下すべてに戻る（基底 changeCurrentFolder と同じ）。
     * 飛地があるまま移るときの確認は、移動を受ける親（V2\IndexManager）が出す（#551、計画 §2.5）。
     *
     * この 1 通は描き直しを伴わない（#[Renderless]）。ツリーの描き直しは親の 1 通（子を内包する）が行う。
     * 尋ねるだけの往復（親が描き直さない）では、ツリーも描き直す必要が無い（今いるフォルダも対象も変わらない）。
     * 押した直後の強調は画面側が先に付け、親の応答で確定する。
     */
    #[Renderless]
    public function navigateTo(int $folderId): void
    {
        $this->dispatch('currentFolderChangeRequested', newFolderId: $folderId);
    }

    /**
     * 今いるフォルダの「アクセスと権限」と「活動履歴」のモーダルを開く（モック v15 の data-folderpanel）。
     * モーダルは親（V2\IndexManager）が持つので、旧一覧と同じ形（種別 Folder、ID、名前）のイベントで頼む。
     */
    public function openFolderPermission(): void
    {
        $this->dispatchFolderPanel('openPermissionModal');
    }

    public function openFolderActivity(): void
    {
        $this->dispatchFolderPanel('openActivityModal');
    }

    private function dispatchFolderPanel(string $event): void
    {
        $folder = $this->currentFolderModel();
        if (! $folder) {
            return;
        }

        $this->dispatch($event, resourceType: 'Folder', resourceId: (int) $folder->id, title: $folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title);
    }

    /**
     * フォルダ（配下の台帳を含む）を対象に入れる / 外す。
     */
    public function toggleFolder(int $folderId): void
    {
        $this->dispatch('folderIdToggled', folderId: $folderId);
    }

    /**
     * 台帳を対象に入れる / 外す。
     */
    public function toggleDefine(int $defineId): void
    {
        $this->dispatch('ledgerDefineIdToggled', ledgerDefineId: $defineId);
    }

    /**
     * まとめて送られた対象の状態を、1 通で親へ送る（#551）。
     *
     * 押すたびに 1 往復すると、複数入れるほど待ち時間が積み上がる。ドロワーの画面側
     * （ledger-v2-folder-tree.js）が押した分を溜め、ここへ 1 通で渡す。運ぶのは切り替えではなく、
     * 押した後に見えている状態（入れたい / 外したい）。入れる / 外すの規則（読めないフォルダーを
     * 足さない、記録を後回しにする）は親の受け口のままにする。
     * 受け取る値は画面から来る。親（V2\IndexManager::applyScopeToggles）が種類、状態、ID を確かめる。
     *
     * この 1 通は描き直しを伴わない（#[Renderless]）。押した回数だけ一覧を描き直さないためである。
     * 描き直しは renderScopeChanges が 1 通だけ行う。
     *
     * @param  mixed  $ops  array<int, array{kind?: string, id?: int|string, on?: bool}>
     */
    #[Renderless]
    public function requestScopeToggles($ops): void
    {
        if (! is_array($ops)) {
            return;
        }

        $this->dispatch('scopeTogglesRequested', ops: array_values($ops));
    }

    /**
     * 溜まった押下の結果を、画面へ 1 回だけ描き直す（#551）。
     *
     * 押し続けている間は描き直さず、手が止まってから画面側がここを 1 通だけ呼ぶ。
     * ツリーはここで描き直され、新しい三状態（triMap）を返す。親（V2\IndexManager）は
     * イベントを受けて、後回しにした記録を描く。
     */
    public function renderScopeChanges(): void
    {
        $this->dispatch('scopeChangesRequested');
    }

    /**
     * 台帳の行へ移動する（その台帳を選び、一覧の該当区間へ送る）。
     */
    public function focusDefine(int $defineId): void
    {
        $this->dispatch('focusLedgerDefineRequested', defineId: $defineId);
    }

    /**
     * 今いるフォルダの配下すべてを対象に戻す（対象の要約の「すべて」）。
     */
    public function selectAllDefines(): void
    {
        $this->dispatch('ledgerScopeAllRequested');
    }

    /**
     * 今いるフォルダの直下の台帳だけを対象にする。母集団が変わる操作（2026-10-05 の回答）。
     */
    public function selectDirectDefinesOnly(): void
    {
        $this->dispatch('ledgerScopeDirectRequested', folderId: (int) $this->currentFolderId);
    }

    public function render()
    {
        $rows = $this->buildRows();
        // チェックの三状態は Alpine（$wire.triMap）が読む（#514 item10）。buildRows の結果から移す。
        $this->triMap = array_column($rows, 'tri', 'key');

        return view('livewire.ledger.v2.folder-tree', [
            'rows' => $rows,
            // お気に入りの節（モック v15 の tsec）。お気に入りがあるときだけ先頭に出す。行は $rows の使い回し。
            'favorites' => array_values(array_filter($rows, fn ($row) => $row['isFolder'] && $row['isFavorite'])),
            'summary' => $this->buildScopeSummary(),
            'crumbs' => $this->buildBreadcrumbs(),
            // 対象のチェックを、今いるフォルダの外のフォルダ行とお気に入りの節にも出すか（#551、S1）。
            'scopeExclave' => $this->scopeExclaveEnabled(),
        ]);
    }

    /**
     * ツリーの行を平坦な配列にする。開閉と名前で探すは Alpine が受け持つ。
     *
     * @return array<int, array{id: int, key: string, parentKey: string|null, depth: int, isFolder: bool, name: string, search: string, count: string, countTitle: string, latest: string, isCurrent: bool, isFavorite: bool, perm?: string, tri: string|null, inScope: bool}>
     */
    private function buildRows(): array
    {
        $this->subtreeDefineIds = [];
        foreach ($this->treeFolders() as $root) {
            $this->collectSubtreeDefineIds($root);
        }

        $this->selectedFolderIdIndex = array_flip(array_map('intval', $this->selectedFolderIds ?? []));
        // 権限の印（2026-11-25、マイポータルのツリーと同じ案 A）。描画のたびに引き直す（権限の変更を次の往復で映す）。
        $this->permissionLevels = FolderPermissionLevel::forUser(Auth::user());

        $currentModel = $this->currentFolderModel();
        $rows = [];
        foreach ($this->treeFolders() as $root) {
            $here = $currentModel === null || $currentModel->isRoot();
            $this->walkFolder($root, 0, $here, $rows);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function walkFolder(Folder $folder, int $depth, bool $here, array &$rows): void
    {
        $isCurrent = $this->currentFolderModel() !== null && (int) $folder->id === (int) $this->currentFolderId;
        $inScope = $here || $isCurrent;

        $defineIds = $this->subtreeDefineIds[$folder->id] ?? [];
        $selected = $this->selectedDefineIds();
        $total = count($defineIds);
        $included = count(array_intersect($defineIds, $selected));

        $tri = null;
        if ($inScope || $this->scopeExclaveEnabled()) {
            // 台帳を持たないフォルダーは、台帳の有無では三状態を決められない。対象に入れても外れたままに見え、
            // 押した印が残らない（#551）。そのときは、対象のフォルダーの集合で決める。
            $tri = $total === 0
                ? (isset($this->selectedFolderIdIndex[(int) $folder->id]) ? 'true' : 'false')
                : ($included === 0 ? 'false' : ($included >= $total ? 'true' : 'mixed'));
        }

        $name = $folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title;

        $rows[] = [
            'id' => (int) $folder->id,
            'key' => 'f'.$folder->id,
            'parentKey' => $folder->parent_id ? 'f'.(int) $folder->parent_id : null,
            'depth' => $depth,
            'isFolder' => true,
            'name' => $name,
            'search' => $this->normalize($name),
            'count' => $inScope ? $included.'/'.$total : (string) $total,
            'countTitle' => $inScope
                ? __('ledger.v2_tree.col_count_target_title')
                : __('ledger.v2_tree.col_count_all_title'),
            'latest' => optional($folder->updated_at)->format('Y-m-d') ?? '',
            'isCurrent' => $isCurrent,
            'isFavorite' => (bool) ($this->favoriteFolderIds[$folder->id] ?? false),
            'perm' => $this->permissionLevels?->of((int) $folder->id) ?? 'read',
            'tri' => $tri,
            'inScope' => $inScope,
        ];

        foreach ($folder->ledgerDefines as $define) {
            $selectedDefine = in_array((int) $define->id, $selected, true);
            $rows[] = [
                'id' => (int) $define->id,
                'key' => 'd'.$define->id,
                'parentKey' => 'f'.$folder->id,
                'depth' => $depth + 1,
                'isFolder' => false,
                'name' => (string) $define->title,
                'search' => $this->normalize((string) $define->title),
                'count' => (string) (int) ($define->ledgers_count ?? 0),
                'countTitle' => __('ledger.v2_tree.col_count_ledger_title'),
                'latest' => optional($define->updated_at)->format('Y-m-d') ?? '',
                'isCurrent' => false,
                'isFavorite' => false,
                'tri' => $inScope ? ($selectedDefine ? 'true' : 'false') : null,
                'inScope' => $inScope,
            ];
        }

        foreach ($folder->children as $child) {
            $this->walkFolder($child, $depth + 1, $inScope, $rows);
        }
    }

    /**
     * @return array<int, int>
     */
    private function collectSubtreeDefineIds(Folder $folder): array
    {
        if (isset($this->subtreeDefineIds[$folder->id])) {
            return $this->subtreeDefineIds[$folder->id];
        }

        $ids = [];
        foreach ($folder->ledgerDefines as $define) {
            $ids[] = (int) $define->id;
        }
        foreach ($folder->children as $child) {
            $ids = array_merge($ids, $this->collectSubtreeDefineIds($child));
        }

        return $this->subtreeDefineIds[$folder->id] = $ids;
    }

    /**
     * 対象の要約（対象 n/m 台帳、外している名前、すべて / 直下だけ）。
     *
     * フラグが true のときは、母集団を選択全体（今いるフォルダの部分木と飛地の部分木）へ広げる（#551、計画 §2.4）。
     * 数え方は ScopeExclaveResolver に置く。畳んだレールの件数印（V2\IndexManager::railScopeCount）と同じ規則にするためである。
     *
     * @return array{included: int, total: int, excluded: array<int, string>}
     */
    private function buildScopeSummary(): array
    {
        $current = $this->currentFolderModel();
        if ($current === null) {
            return ['included' => 0, 'total' => 0, 'excluded' => []];
        }

        $selected = $this->selectedDefineIds();

        if ($this->scopeExclaveEnabled()) {
            $scope = app(ScopeExclaveResolver::class)->resolve($this->treeFolders(), (int) $current->id, $selected);

            $excluded = [];
            foreach ($scope['roots'] as $root) {
                $this->collectExcludedNames($root, $selected, $excluded);
            }

            return [
                'included' => $scope['included'],
                'total' => count($scope['defineIds']),
                'excluded' => array_values(array_unique($excluded)),
            ];
        }

        $defines = $this->subtreeDefineIds[$current->id] ?? [];
        $excluded = [];
        $this->collectExcludedNames($current, $selected, $excluded);

        return [
            'included' => count(array_intersect($defines, $selected)),
            'total' => count($defines),
            'excluded' => array_values(array_unique($excluded)),
        ];
    }

    /**
     * 外している名前を集める。部分木ごと外れていればフォルダ名 1 つに畳む（モックの scopeSummary）。
     *
     * @param  array<int, int>  $selected
     * @param  array<int, string>  $excluded
     */
    private function collectExcludedNames(Folder $folder, array $selected, array &$excluded): void
    {
        foreach ($folder->ledgerDefines as $define) {
            if (! in_array((int) $define->id, $selected, true)) {
                $excluded[] = (string) $define->title;
            }
        }

        foreach ($folder->children as $child) {
            $ids = $this->subtreeDefineIds[$child->id] ?? [];
            $included = count(array_intersect($ids, $selected));
            if ($ids !== [] && $included === 0) {
                $excluded[] = (string) $child->title;
            } else {
                $this->collectExcludedNames($child, $selected, $excluded);
            }
        }
    }

    /**
     * 今いるフォルダのパンくず（親をたどる）。
     *
     * @return array<int, array{id: int, name: string, isCurrent: bool}>
     */
    private function buildBreadcrumbs(): array
    {
        $current = $this->currentFolderModel();
        if ($current === null) {
            return [];
        }

        $chain = [];
        $node = $current;
        $guard = 0;
        while ($node !== null && $guard < 100) {
            array_unshift($chain, $node);
            $node = $node->parent_id ? $this->findFolder((int) $node->parent_id) : null;
            $guard++;
        }

        $crumbs = [];
        foreach ($chain as $folder) {
            $crumbs[] = [
                'id' => (int) $folder->id,
                'name' => $folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title,
                'isCurrent' => (int) $folder->id === (int) $this->currentFolderId,
            ];
        }

        return $crumbs;
    }

    public function currentFolderModel(): ?Folder
    {
        if ($this->currentFolderResolved) {
            return $this->currentFolderCache;
        }

        $this->currentFolderResolved = true;

        $model = empty($this->currentFolderId)
            ? $this->treeFolders()->first()
            : ($this->findFolder((int) $this->currentFolderId) ?? $this->treeFolders()->first());

        return $this->currentFolderCache = $model;
    }

    /**
     * 読み込み済みのツリーからフォルダを引く（追加クエリを出さない）。
     */
    private function findFolder(int $id): ?Folder
    {
        foreach ($this->treeFolders() as $root) {
            if ((int) $root->id === $id) {
                return $root;
            }
            foreach ($root->descendants as $descendant) {
                if ((int) $descendant->id === $id) {
                    return $descendant;
                }
            }
        }

        return null;
    }

    /**
     * 対象として選ばれている台帳定義 ID を int に揃えて返す（URL 経由の文字列を混ぜない）。
     *
     * @return array<int, int>
     */
    private function selectedDefineIds(): array
    {
        return array_map('intval', $this->selectedLedgerDefineIds ?? []);
    }

    /**
     * 名前で探すの照合に使う正規化（NFKC + 小文字）。JS 側と同じ規則にする。
     */
    private function normalize(string $value): string
    {
        $normalized = class_exists(\Normalizer::class)
            ? (\Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value)
            : $value;

        return mb_strtolower($normalized);
    }
}
