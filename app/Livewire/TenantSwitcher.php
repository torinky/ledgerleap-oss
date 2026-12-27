<?php

namespace App\Livewire;

use App\Filament\Pages\AdministeredRoles;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\AdminAnnouncementResource;
use App\Filament\Resources\ApiKeyResource;
use App\Filament\Resources\AutoLinkResource;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\HangingAttachedFileResource;
use App\Filament\Resources\OrganizationResource;
use App\Filament\Resources\RoleResource;
use App\Filament\Resources\Synonym\TansiResource;
use App\Filament\Resources\Synonym\TechnicalTermGroupResource;
use App\Filament\Resources\Synonym\WordResource;
use App\Filament\Resources\TagResource;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\UserResource;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Tenant;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Support\TenantAccess;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class TenantSwitcher extends BaseLivewireComponent
{
    use InitializesTenantContext;

    /**
     * Filamentパネル内で、同一テナント内では「同じ画面」を維持したまま切り替えられるリソース/ページ。
     * daisyuiNavigation.blade.php の management_section_project と同じ分類（Issue #321）。
     *
     * @var array<class-string>
     */
    private const TENANT_SCOPED_CLASSES = [
        FolderResource::class,
        RoleResource::class,
        TagResource::class,
        TechnicalTermGroupResource::class,
        TansiResource::class,
        WordResource::class,
        AutoLinkResource::class,
        AdministeredRoles::class,
    ];

    /**
     * テナントに依存しないグローバルリソース/ページ（management_section_organization / system_owner）。
     *
     * @var array<class-string>
     */
    private const GLOBAL_CLASSES = [
        OrganizationResource::class,
        UserResource::class,
        ApiKeyResource::class,
        TenantResource::class,
        AdminAnnouncementResource::class,
        HangingAttachedFileResource::class,
    ];

    public Collection $tenants;

    public ?Tenant $currentTenant;

    public ?int $currentFolderId = null;

    public $selectedFolderIds;

    public bool $showFolders = true;

    /**
     * Filamentパネル内から描画されているか。この場合のみ、テナント切替はリンク遷移ではなく
     * wire:click による画面維持ロジック（resolveSwitchUrl）を使い、グローバル切替の導線を出す。
     * 通常のアプリ画面（daisyuiNavigation単体）では常に false になる。
     *
     * #[Locked] を付与し、クライアントからの /livewire/update 経由での書き換えを防ぐ。
     * ただし switchToTenant/switchToGlobal の認可は、このプロパティの値に関わらず
     * 独立して再検証しており（Issue #320/#321 のレビュー指摘）、Lockedは多層防御。
     */
    #[Locked]
    public bool $inFilamentPanel = false;

    /**
     * 表示制御専用（「グローバルに切り替え」項目を出すかどうか）。
     * switchToGlobal() 内の認可判定はこのプロパティを信用せず、都度 view_tenants 権限を再検証する。
     */
    #[Locked]
    public bool $canSwitchToGlobal = false;

    /**
     * マウント時点（Filamentページの初回リクエスト）のルート名。
     * switchToTenant/switchToGlobal は wire:click 経由の別リクエスト（/livewire/update）で
     * 実行されるため、その時点の request()->route() は参照できない。マウント時に保存しておく。
     */
    public ?string $currentRouteName = null;

    /**
     * マウント時点のルートパラメータ。{record}/{role}/{user} 等が含まれていれば
     * レコード紐付き画面と判定し、画面維持の対象から除外する。
     *
     * @var array<string, mixed>
     */
    public array $currentRouteParameters = [];

    /**
     * @param  string|null  $currentRouteName  埋め込み元Bladeから明示指定する場合に使用（主にテスト用）。
     *                                         未指定時は mount() 実行時点の request()->route() から解決する。
     * @param  array<string, mixed>  $currentRouteParameters
     */
    public function mount(
        TenantAccessService $tenantAccessService,
        ?string $currentRouteName = null,
        array $currentRouteParameters = []
    ): void {
        $this->updateCurrentTenant();
        $this->currentFolderId = request()->route('folderId');

        $this->inFilamentPanel = Filament::getCurrentPanel() !== null;
        $this->canSwitchToGlobal = $this->inFilamentPanel
            && Auth::user() !== null
            && app(UserService::class)->hasPermission(Auth::user(), 'view_tenants');
        if ($this->inFilamentPanel) {
            // Filamentパネル内はリソースのURLで画面を維持するため、フォルダ階層ドリルダウンは対象外
            $this->showFolders = false;
        }
        // G1 外枠（#628、案 C）: v2 では切り替えの面はスペースの一覧だけにする。
        // フォルダーの階層は新一覧の左のツリーが受け持つ。旧（ledger_v2 が OFF）は今のまま。
        if (config('ledgerleap.features.ledger_v2')) {
            $this->showFolders = false;
        }

        $route = request()->route();
        $this->currentRouteName = $currentRouteName ?? $route?->getName();
        $this->currentRouteParameters = $currentRouteParameters !== []
            ? $currentRouteParameters
            : ($route?->parameters() ?? []);

        $this->initializeTenantsMenu($tenantAccessService);
    }

    #[On('tenancy.initialized')]
    public function updateCurrentTenant(): void
    {
        $this->currentTenant = tenant();
        if (! $this->currentTenant) {
            $currentTenantId = session()->get('filament_from_tenant_id');
            $this->currentTenant = Tenant::find($currentTenantId);
        }
    }

    #[On('permissions-changed')]
    public function refreshTenants(TenantAccessService $tenantAccessService)
    {
        $this->initializeTenantsMenu($tenantAccessService);
    }

    #[On('permissions-changed')]
    public function refresh(TenantAccessService $tenantAccessService)
    {
        $this->initializeTenantsMenu($tenantAccessService);
    }

    #[On('currentFolderChangedByMain'), On('currentFolderChangedByTree')]
    public function changeCurrentFolder($newFolderId, $newSelectedFolderIds, TenantAccessService $tenantAccessService)
    {
        $this->currentFolderId = $newFolderId;
        $this->selectedFolderIds = $newSelectedFolderIds;
        $this->initializeTenantsMenu($tenantAccessService);
    }

    /**
     * Filamentパネル内で指定テナントへ切り替える。表示上は所属テナントのみをリンク化しているが、
     * wire:click は直接呼び出し可能なため、サーバー側でも改めてアクセス可否を検証する（Issue #320）。
     */
    public function switchToTenant(string $tenantId): void
    {
        if (! $this->inFilamentPanel || ! TenantAccess::canAccessTenantId($tenantId)) {
            return;
        }

        $this->redirect($this->resolveSwitchUrl($tenantId));
    }

    /**
     * Filamentパネル内でグローバル表示に切り替える。
     * クエリパラメータを外すだけでは古い session('filament_from_tenant_id') が残り、
     * 次回リクエストで topbar.blade.php により再初期化されてしまうため、明示的に破棄する。
     *
     * $canSwitchToGlobal は表示制御用のプロパティであり認可の根拠にはしない。
     * wire:click は直接呼び出し可能なため、view_tenants 権限をこのメソッド内で改めて検証する。
     */
    public function switchToGlobal(): void
    {
        if (
            ! $this->inFilamentPanel || Auth::user() === null
            || ! app(UserService::class)->hasPermission(Auth::user(), 'view_tenants')
        ) {
            return;
        }

        session()->forget('filament_from_tenant_id');

        $this->redirect($this->resolveSwitchUrl(null));
    }

    /**
     * 現在表示中のリソース/ページを判定し、可能な限り同じ画面を維持したまま
     * 切り替え先（$targetTenantId が null ならグローバル）へのURLを組み立てる。
     */
    protected function resolveSwitchUrl(?string $targetTenantId): string
    {
        $routeName = $this->currentRouteName;

        if ($routeName === null) {
            return $this->dashboardUrl($targetTenantId);
        }

        if ($routeName === Dashboard::getRouteName()) {
            return $this->dashboardUrl($targetTenantId);
        }

        if ($routeName === AdministeredRoles::getRouteName()) {
            return $targetTenantId !== null
                ? AdministeredRoles::getUrl(['tenant' => $targetTenantId])
                : $this->dashboardUrl(null);
        }

        [$resourceClass, $page] = $this->matchResource($routeName);

        if ($resourceClass === null) {
            // レコードに紐づくカスタムページ（role-participants等）を含む未知のルートはDashboardへ
            return $this->dashboardUrl($targetTenantId);
        }

        // record（{record} 等）に紐づく画面はテナントを跨ぐと無効になるため、リソースのindexへ差し替える
        if ($this->currentRouteParameters !== []) {
            $page = 'index';
        }

        if ($targetTenantId !== null) {
            return in_array($resourceClass, self::TENANT_SCOPED_CLASSES, true)
                ? $resourceClass::getUrl($page, ['tenant' => $targetTenantId])
                : $this->dashboardUrl($targetTenantId);
        }

        return in_array($resourceClass, self::GLOBAL_CLASSES, true)
            ? $resourceClass::getUrl($page)
            : $this->dashboardUrl(null);
    }

    /**
     * 現在のFilamentパネルに登録されたリソースの中から、ルート名に一致するものを探す。
     *
     * @return array{0: class-string|null, 1: string|null} [リソースクラス, ページ名]
     */
    protected function matchResource(string $routeName): array
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null) {
            return [null, null];
        }

        foreach ($panel->getResources() as $resourceClass) {
            // getRouteBaseName() は "filament.{panelId}.resources.xxx" まで含んだ完全なプレフィックスを返す
            $prefix = $resourceClass::getRouteBaseName($panel).'.';

            if (str_starts_with($routeName, $prefix)) {
                return [$resourceClass, substr($routeName, strlen($prefix))];
            }
        }

        return [null, null];
    }

    protected function dashboardUrl(?string $tenantId): string
    {
        return Dashboard::getUrl($tenantId !== null ? ['tenant' => $tenantId] : []);
    }

    public function render()
    {
        return view('livewire.tenant-switcher');
    }

    public function initializeTenantsMenu(TenantAccessService $tenantAccessService): void
    {
        // Tenancy::central() を使って、中央のコンテキストでテナント情報を取得
        tenancy()->central(function () use ($tenantAccessService) {
            $allTenants = Tenant::all();
            $accessibleTenantIds = $tenantAccessService->getAccessibleTenants(Auth::user())->pluck('id')->toArray();

            $this->tenants = $allTenants->map(function ($tenant) use ($accessibleTenantIds) {
                $tenant->is_member = in_array($tenant->id, $accessibleTenantIds);
                $tenant->folders_tree = collect();

                if ($this->showFolders && $tenant->is_member) {
                    $tenant->run(function () use ($tenant) {
                        $tenant->folders_tree = Folder::get()->toTree()->toArray();
                    });
                }

                return $tenant;
            });
        });
    }
}
