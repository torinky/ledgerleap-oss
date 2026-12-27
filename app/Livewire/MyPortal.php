<?php

namespace App\Livewire;

use App\Models\Folder;
use App\Models\Organization;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Repositories\WorkflowTaskRepository;
use App\Repositories\WritableFolderRepository;
use App\Services\AdminAnnouncementService;
use App\Services\NotificationService;
use App\Services\Search\SearchScopeCandidateService;
use App\Support\Folder\FolderBranchIndexBuilder;
use App\Support\Folder\FolderCountIndexBuilder;
use App\Traits\ResolvesRoleLinkUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Log;

class MyPortal extends BaseLivewireComponent
{
    use ResolvesRoleLinkUrl;

    public User $user;

    public ?Organization $primaryOrganization; // Nullable に

    public string $primaryOrganizationName = '';

    public string $primaryOrganizationNote = '';

    public string $primaryRoleName = '';

    public Collection $otherOrganizations;

    public Collection $activeRoles;

    public string $roleDisplayString = ''; // 表示用の役割文字列

    // ステップ2で追加: 主な権限とその有無を保持する配列
    public array $majorPermissions = [];

    // ステップ3で追加: 担当フォルダリスト
    public Collection $assignedFolders;

    // #332で追加: 管理しているプロジェクト（ロール）リスト（上位5件）
    public Collection $administeredRoles;

    // #332で追加: 閲覧者がview_roles/manage_roles保有者（全ロール管理可能）かどうか。
    // 冗長でも一覧は常に表示するが、フォルダ権限に基づく参考表示である旨の注記に使う。
    public bool $administeredRolesViewerHasFullAccess = false;

    // ステップ3で追加: 管理可能フォルダID (ビューでの権限判定用)
    public array $manageableFolderIds = [];

    // ステップ3で追加: 書き込み可能フォルダID (ビューでの権限判定用)
    public array $writableFolderIds = []; // 読み取り専用の場合もあるため、書き込み可能も保持

    // ステップ4で追加: 全フォルダツリー表示用データ
    public Collection $allRootFolders; // ルートフォルダのコレクション

    public array $readableFolderIds = []; // 読み取り可能フォルダID (Write/Manage も含む)

    /**
     * 絞り込み索引（Issue #339、ADD-20c / #362、IMP-10 / #363）。詳細は FolderBranchIndexBuilder 参照。
     * 連結した branch 文字列ではなく、自身の語と親子関係だけを持つ。
     *
     * @var array<int, string>
     */
    public array $folderFilterIndex = ['terms' => [], 'parents' => []];

    /**
     * フォルダID => 直下と配下を含む枠組み数・レコード件数のマップ（ADD-19 / Issue #357）。
     * 詳細は FolderCountIndexBuilder を参照。
     *
     * @var array<int, array{defines: int, records: int, subtree_defines: int, subtree_records: int}>
     */
    public array $folderCountMap = [];

    // --- 承認待ち件数用 ---
    public int $pendingTaskCount = 0;

    public int $notificationCount = 0;
    //    protected WorkflowTaskRepository $taskRepository;

    // 表示する主要権限リスト (ここで定義)
    protected array $permissionsToCheck = [
        'create_ledgers',         // 台帳を作成できる
        'update_ledgers',         // 台帳を更新できる
        'create_ledger_defines',  // 台帳定義を作成できる
        'create_folders',         // フォルダーを作成できる
        'update_folders',         // フォルダーを更新できる
        'manage_users',            // ユーザーを管理できる (Seederにはないが、想定として)
        'manage_organizations',    // 組織を管理できる (Seederにはないが、想定として)
        'view_activity_logs',     // アクティビティログを閲覧できる
    ];

    // WritableFolderRepository をインジェクト
    protected WritableFolderRepository $writableFolderRepository;

    /**
     * ツリーの絞り込み索引へ入れる名前を、権限で絞って取り出すために使う（ADD-20c / Issue #362）。
     */
    protected SearchScopeCandidateService $candidateService;

    // Livewire 8+ の場合、コンストラクタインジェクションより boot() や mount() でのインジェクトが推奨される場合あり
    // Repository をインジェクト
    public function boot(
        WritableFolderRepository $writableFolderRepository,
        SearchScopeCandidateService $candidateService,
    ): void {
        $this->writableFolderRepository = $writableFolderRepository;
        $this->candidateService = $candidateService;
    }

    /**
     * コンポーネントのマウント時にデータを準備
     */
    public function mount(
        NotificationService $notificationService,
        AdminAnnouncementService $adminAnnouncementService
    ): void {
        $this->user = Auth::user();

        // G3-a R6: ledger_v2 が ON のときは v2 のシェル（livewire.portal.v2.my-portal）を返し、
        // 子コンポーネントが各自でデータを用意する。旧画面の準備は走らせない。
        // 分岐の先例は app/Livewire/Ledger/Show.php（render でビューを切り替える）。
        if (config('ledgerleap.features.ledger_v2')) {
            return;
        }

        $this->primaryOrganization = $this->user->primaryOrganization(); // 主所属を取得 (NULL可能性あり)
        $otherOrgIds = $this->primaryOrganization ? [$this->primaryOrganization->id] : [];
        $this->otherOrganizations = $this->user->organizations()
            ->whereNotIn('organizations.id', $otherOrgIds)
            ->orderBy('name')
            ->get();
        $this->activeRoles = $this->user->getAllUniqueRoles(); // 既存のメソッドを利用

        // 「主な役割/担当」文字列の生成 (初期版ロジック)
        $this->prepareRoleDisplayString();
        $this->prepareMajorPermissions();
        // ステップ3で追加: 担当フォルダの準備
        $this->prepareAssignedFolders();

        // #332で追加: 管理しているプロジェクト（ロール）の準備
        $this->prepareAdministeredRoles();

        // ステップ4で追加: 全フォルダツリー用データの準備
        $this->prepareAllFolderTreeData();

        $this->pendingTaskCount = $this->user->pending_inspection_count
            + $this->user->pending_approval_count; // <<<--- 修正: User モデルから直接取得
        $this->notificationCount = $notificationService->getUnreadNotificationCountForUser($this->user)
            + count($adminAnnouncementService->notificationCenterAnnouncements());
    }

    /**
     * 「主な役割/担当」の表示文字列を生成するヘルパーメソッド
     */
    protected function prepareRoleDisplayString(): void
    {
        $orgName = $this->primaryOrganization?->name ?? __('organization.no_primary'); // 主所属がない場合の代替テキスト
        $roleName = '';

        // 代表的なロール名を決定 (例: 最初のロール、または特定の優先度)
        if ($this->activeRoles->isNotEmpty()) {
            // ここでは単純に最初のロール名を使う例
            // より高度なロジックが必要な場合 (例: 'Admin' ロールを優先) は調整
            $representativeRole = $this->activeRoles->first();
            $roleName = $representativeRole->label ?? $representativeRole->name;
        } else {
            $roleName = __('ledger.no_specific_role'); // ロールがない場合の代替テキスト
        }

        // 主所属がある場合は "(主所属)" を付ける
        $primaryBadge = '';

        if ($this->primaryOrganization) {
            $primaryBadge = ' ('.__('organization.primary').')';
        }

        $this->primaryOrganizationName = $orgName;
        if ($this->primaryOrganization) {
            $this->primaryOrganizationNote = __('organization.primary');
        } elseif ($this->otherOrganizations->isNotEmpty()) {
            $this->primaryOrganizationNote = __('organization.no_primary');
        } else {
            $this->primaryOrganizationNote = __('ledger.no_organization_assigned');
        }
        $this->primaryRoleName = $roleName;

        $this->roleDisplayString = sprintf('%s %s%s', $orgName, $roleName, $primaryBadge);

        // 主所属がなく、その他の所属がある場合は、最初のその他の所属を使うなどの代替ロジックも検討可能
        if (! $this->primaryOrganization && $this->otherOrganizations->isNotEmpty()) {
            $firstOtherOrg = $this->otherOrganizations->first();
            $this->roleDisplayString = sprintf('%s %s', $firstOtherOrg->name, $roleName);
            // この場合、主所属ではないことを示す何らかの表示が必要かもしれない
        } elseif (! $this->primaryOrganization && $this->otherOrganizations->isEmpty()) {
            // 主所属もその他の所属もない場合の表示
            $this->roleDisplayString = __('ledger.no_organization_assigned').' '.$roleName;
        }
    }

    /**
     * 主な権限の有無を確認し、表示用データを作成する
     */
    protected function prepareMajorPermissions(): void
    {
        // ユーザーの全権限名を一度だけ取得
        $userPermissionNames = $this->user->getAllUniquePermissions()->pluck('name')->all();
        // dd($userPermissionNames);
        foreach ($this->permissionsToCheck as $permissionName) {
            $hasPermission = in_array($permissionName, $userPermissionNames);
            $translationKey = 'ledger.permission_description.'.$permissionName;

            // 翻訳が存在するか確認し、表示用配列に追加
            if (trans()->has($translationKey)) {
                $this->majorPermissions[] = [
                    'description' => __($translationKey),
                    'has' => $hasPermission,
                ];
            } else {
                // 翻訳がない場合はログに残すなどの処理も検討
                Log::warning('Missing translation key: '.$translationKey);
            }
        }
    }

    /**
     * 担当フォルダリストを準備する
     */
    protected function prepareAssignedFolders(): void
    {
        // 権限のあるフォルダIDを取得 (Repository を使用)
        $this->writableFolderIds = $this->writableFolderRepository->getWritableFolderIds($this->user);
        $this->manageableFolderIds = $this->writableFolderRepository->getManageableFolderIds($this->user);

        // 書き込みまたは管理権限のあるフォルダIDを結合
        $targetFolderIds = array_unique(array_merge($this->writableFolderIds, $this->manageableFolderIds));

        if (empty($targetFolderIds)) {
            $this->assignedFolders = new Collection; // 空のコレクションをセット

            return;
        }

        // 該当するフォルダを取得し、階層でフィルタリング (depth < 2 はルート直下と第1階層)
        // ルートフォルダ(ID=1)は除外する場合が多い
        $this->assignedFolders = Folder::whereIn('id', $targetFolderIds)
            ->where('id', '!=', 1) // ルートフォルダを除外
            ->withDepth() // depth カラムを取得するためにスコープを追加
            ->having('depth', '<', 2) // having 句で階層を制限 (0 と 1)
            ->orderBy('_lft')
            ->take(5)
            ->get();

        if ($this->assignedFolders->count() == 0) {
            $this->assignedFolders = Folder::whereIn('id', $targetFolderIds)
                ->where('id', '!=', 1) // ルートフォルダを除外
                ->orderBy('_lft')
                ->get();
        }
    }

    /**
     * 管理しているプロジェクト（ロール）を準備する（#332）。
     *
     * 一覧の絞り込み判定は`RolePolicy::visibleRolesQuery()`（`AdministeredRoles`ページと
     * 共通）に委譲する。表示条件をこのメソッドで独自に再実装すると、#332フォローアップで
     * 見つかった「到達はできるが一覧が常に空になる」という食い違いを再発させるため。
     *
     * view_roles/manage_roles/view_users/manage_users保有者（システムオーナー・組織管理者）
     * にも常に表示する。問い合わせ対応時にこの画面を開けないと状況を確認できないため、
     * UserResource等の既存導線と重複しても隠さない方針とした（#332フォローアップ）。
     */
    protected function prepareAdministeredRoles(): void
    {
        $rolePolicy = app(RolePolicy::class);

        $this->administeredRolesViewerHasFullAccess = $rolePolicy->hasUnrestrictedRoleVisibility($this->user);

        if (empty($this->manageableFolderIds) && ! $this->administeredRolesViewerHasFullAccess) {
            $this->administeredRoles = new Collection;

            return;
        }

        $this->administeredRoles = $rolePolicy->visibleRolesQuery($this->user)->orderBy('name')->take(5)->get();
    }

    /**
     * 全フォルダツリー表示用のデータを準備する
     */
    protected function prepareAllFolderTreeData(): void
    {
        // ルートフォルダとその子孫を Eager Loading で取得 (パフォーマンス改善のため)
        // 必要なリレーション (children など) を with で指定
        //
        // ADD-19: x-folder.tree のバッジは ledgerDefines の件数と ledgers_count を必要とする。
        // 以前はビューが $folder->ledgerDefines を直接たどっており、ここで eager load して
        // いなかったため行ごとに遅延ロードが走っていた。各階層で明示的に読み込む。
        $withDefines = fn ($query) => $query->withLedgersCount();

        $this->allRootFolders = Folder::whereIsRoot()
            ->with([
                'ledgerDefines' => $withDefines,
                'children' => function ($query) use ($withDefines) {
                    $query->with([
                        'ledgerDefines' => $withDefines,
                        'children' => fn ($childQuery) => $childQuery->with(['ledgerDefines' => $withDefines]),
                    ])->orderBy('_lft');
                },
            ])
            ->orderBy('_lft')
            ->get();

        // 検索窓が無い画面でも索引は Folder\Tree と同じものにする（実装計画 §7.3）。
        // 同じ見た目の入力欄が画面によって当たる対象を変えると、利用者は画面ごとに挙動を
        // 覚え直すことになる。5 画面の差は「打った語を検索窓へ反映するかどうか」だけに閉じる。
        $this->folderFilterIndex = FolderBranchIndexBuilder::build(
            $this->allRootFolders,
            $this->candidateService->displayableScopeIndexByFolder($this->user),
        );
        $this->folderCountMap = FolderCountIndexBuilder::build($this->allRootFolders);

        // 読み取り可能な全フォルダIDを取得 (書き込み・管理可能も含むはず)
        // 既存のリポジトリメソッドを使用
        $this->readableFolderIds = $this->writableFolderRepository->getReadableFolderIds($this->user);
        // $this->writableFolderIds と $this->manageableFolderIds は prepareAssignedFolders で既に取得済み
    }

    /**
     * ビューをレンダリング
     */
    public function render(): View
    {
        if (config('ledgerleap.features.ledger_v2')) {
            return view('livewire.portal.v2.my-portal')
                ->layout('layouts.app', ['title' => __('ledger.my_portal_title')]);
        }

        // ビューにデータを渡す (mount で public プロパティにセットしたので自動的に渡る)
        return view('livewire.my-portal')
            ->layout('layouts.app', ['title' => __('ledger.my_portal_title')]); // アプリケーションのレイアウトを使用
    }
}
