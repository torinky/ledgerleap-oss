<?php

namespace Tests\Feature\Livewire;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\OrganizationResource;
use App\Filament\Resources\PermissionResource;
use App\Livewire\TenantSwitcher;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class TenantSwitcherTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function component_is_not_visible_to_guests(): void
    {
        $tenant = Tenant::create(['id' => 'dummy']);
        $this->get(route('my-portal', ['tenant' => $tenant->id]))
            ->assertDontSeeLivewire('tenant-switcher');
    }

    #[Test]
    public function component_is_visible_to_authenticated_users(): void
    {
        $tenant = Tenant::create(['id' => 'test-tenant']);
        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenant->run(function () use ($role, $user) {
            $parentFolder = Folder::factory()->create(['title' => 'Parent Folder', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $parentFolder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenant);

        $this->get(route('my-portal', ['tenant' => $tenant->id]))
            ->assertOk()
            ->assertSee(__('ledger.navigation.my_tenants'));
    }

    #[Test]
    public function it_shows_all_tenants_and_distinguishes_membership(): void
    {
        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenantA = Tenant::create(['id' => 'tenant-a']);
        $tenantB = Tenant::create(['id' => 'tenant-b']);
        $tenantC = Tenant::create(['id' => 'tenant-c']);

        // tenantAとtenantBにアクセス権を付与
        $tenantA->run(function () use ($role, $user) {
            $folderA = Folder::factory()->create(['title' => 'Folder A', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folderA->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });
        $tenantB->run(function () use ($role, $user) {
            $folderB = Folder::factory()->create(['title' => 'Folder B', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folderB->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenantA);

        Livewire::test(TenantSwitcher::class)
            ->assertSee($tenantA->name)
            ->assertSee($tenantB->name)
            ->assertSee($tenantC->name)
            ->assertSeeHtml('<li class="disabled">')
            ->assertSeeHtmlInOrder([__('ledger.navigation.my_tenants'), $tenantA->name, $tenantB->name, __('ledger.navigation.other_tenants'), $tenantC->name]);
    }

    #[Test]
    public function it_shows_folder_hierarchy_for_member_tenants(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenant = Tenant::create(['id' => 'member-tenant']);

        $tenant->run(function () use ($role, $user) {
            $parentFolder = Folder::factory()->create(['title' => 'Parent Folder', 'parent_id' => null]);
            $childFolder = Folder::factory()->create(['title' => 'Child Folder', 'parent_id' => $parentFolder->id]);

            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $parentFolder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenant);

        Livewire::test(TenantSwitcher::class)
            ->assertSee('Parent Folder')
            ->assertSee('Child Folder');
    }

    #[Test]
    public function it_hides_folder_hierarchy_when_ledger_v2_is_on(): void
    {
        // G1 外枠（#628、案 C）: v2 では切り替えの面はスペースの一覧だけにし、フォルダーの階層は新一覧のツリーに任せる。
        config()->set('ledgerleap.features.ledger_v2', true);

        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenant = Tenant::create(['id' => 'v2-member-tenant']);

        $tenant->run(function () use ($role, $user) {
            $parentFolder = Folder::factory()->create(['title' => 'Parent Folder', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $parentFolder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenant);

        Livewire::test(TenantSwitcher::class)
            ->assertSee($tenant->name)
            ->assertDontSee('Parent Folder');
    }

    #[Test]
    public function links_are_generated_correctly(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenant = Tenant::create(['id' => 'link-tenant']);

        $folder = null; // Initialize $folder outside the closure
        $tenant->run(function () use ($role, $user, &$folder) {
            $folder = Folder::factory()->create(['title' => 'Test Folder', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenant);

        Livewire::test(TenantSwitcher::class)
            ->assertSee(route('my-portal', ['tenant' => $tenant->id]))
            ->assertSee(route('ledgersByFolderId', ['tenant' => $tenant->id, 'folderId' => $folder->id]));
    }

    #[Test]
    public function dropdown_panel_wraps_long_tenant_names_without_clipping(): void
    {
        // NAV-01 (#299): 長いテナント名でパネル幅がビューポートを超過し、
        // モバイルで左側が見切れる問題の回帰防止。
        $longTenantName = '一般財団法人日本設備保全推進機構 東日本支部';

        $user = User::factory()->create();
        $role = Role::factory()->create(['name' => 'test-role']);
        $user->assignRole($role);

        $tenant = Tenant::create(['id' => 'long-name-tenant', 'name' => $longTenantName]);

        $tenant->run(function () use ($role, $user) {
            $folder = Folder::factory()->create(['title' => 'Folder', 'parent_id' => null]);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $user->id,
            ]);
        });

        $this->actingAs($user);
        tenancy()->initialize($tenant);

        $html = Livewire::test(TenantSwitcher::class)
            ->assertSee($longTenantName)
            ->assertDontSeeHtml('min-w-max')
            ->html();

        $this->assertStringNotContainsString('min-w-max', $html);
        $this->assertStringContainsString('w-72', $html);
        $this->assertStringContainsString('max-sm:fixed', $html);
        $this->assertStringContainsString('max-sm:left-2', $html);
        $this->assertStringContainsString('max-sm:right-2', $html);
        $this->assertStringContainsString('max-sm:top-14', $html);
        $this->assertStringContainsString('max-sm:w-auto', $html);
        $this->assertStringContainsString('z-60', $html);
        $this->assertStringNotContainsString('z-10 p-2', $html);
    }

    // --------------------------------------------------------------------
    // Filamentパネル内でのGlobal⇔Tenant切替導線のテスト（Issue #321）。
    //
    // テナントスコープのリソースは同一画面を維持したまま切り替わり、
    // レコード紐付き画面やグローバルリソースは Dashboard へフォールバックすることを検証する。
    //
    // TenantSwitcher はページ本体ではなく topbar（daisyuiNavigation経由）に埋め込まれる
    // コンポーネントのため、switchToTenant/switchToGlobal は実運用では /livewire/update 経由の
    // 別リクエストで実行され、その時点の request()->route() は元の画面を指さない。実際の埋め込み
    // 時は mount() 時点の request()->route() から解決されるが、Livewire::test() は独立した
    // リクエストでコンポーネントをマウントするため、現在表示中の画面を実際に visit した直後の
    // request()->route() を明示的に mount パラメータとして渡すことで、本番の埋め込み挙動を再現する。
    // --------------------------------------------------------------------
    private array $filamentSwitchingPermissions = ['view_folders', 'update_folders', 'view_organizations', 'view_tenants'];

    /**
     * @return array{0: Tenant, 1: Tenant, 2: Tenant, 3: User}
     */
    private function setUpFilamentSwitchingScenario(): array
    {
        $tenantA = Tenant::create();
        $tenantA->domains()->create(['domain' => 'switcher-a.localhost']);

        $tenantB = Tenant::create();
        $tenantB->domains()->create(['domain' => 'switcher-b.localhost']);

        $inaccessibleTenant = Tenant::create();
        $inaccessibleTenant->domains()->create(['domain' => 'switcher-c.localhost']);

        foreach ($this->filamentSwitchingPermissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => 'switcher-test-role', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::all());

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        tenancy()->initialize($tenantA);
        $this->grantFolderPermission($role, $user, $tenantA);

        tenancy()->initialize($tenantB);
        $this->grantFolderPermission($role, $user, $tenantB);

        tenancy()->initialize($tenantA);

        return [$tenantA, $tenantB, $inaccessibleTenant, $user];
    }

    private function grantFolderPermission(Role $role, User $user, Tenant $tenant): void
    {
        $folder = Folder::factory()->create([
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
            'modifier_id' => $user->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    /**
     * 直前の $this->get() で解決されたルートを、mount パラメータとして明示的に渡した
     * TenantSwitcher のテストインスタンスを生成する。
     */
    private function switcherForCurrentPage(): Testable
    {
        $route = request()->route();

        return Livewire::test(TenantSwitcher::class, [
            'currentRouteName' => $route?->getName(),
            'currentRouteParameters' => $route?->parameters() ?? [],
        ]);
    }

    #[Test]
    public function switching_tenant_in_filament_panel_preserves_a_tenant_scoped_index_screen(): void
    {
        [$tenantA, $tenantB] = $this->setUpFilamentSwitchingScenario();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToTenant', $tenantB->id)
            ->assertRedirect(FolderResource::getUrl('index', ['tenant' => $tenantB->id]));
    }

    #[Test]
    public function switching_tenant_in_filament_panel_from_a_record_bound_page_falls_back_to_index(): void
    {
        [$tenantA, $tenantB, , $user] = $this->setUpFilamentSwitchingScenario();
        $role = $user->roles()->first();

        $folder = Folder::factory()->create([
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            // フォルダの編集画面は管理の段が要る（#561）
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();

        $this->get(FolderResource::getUrl('edit', ['record' => $folder->getKey(), 'tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToTenant', $tenantB->id)
            ->assertRedirect(FolderResource::getUrl('index', ['tenant' => $tenantB->id]));
    }

    #[Test]
    public function switching_tenant_in_filament_panel_from_a_global_resource_falls_back_to_dashboard(): void
    {
        [$tenantA, $tenantB] = $this->setUpFilamentSwitchingScenario();

        $this->get(OrganizationResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToTenant', $tenantB->id)
            ->assertRedirect(Dashboard::getUrl(['tenant' => $tenantB->id]));
    }

    #[Test]
    public function switch_to_global_preserves_a_global_resource_and_clears_session(): void
    {
        [$tenantA] = $this->setUpFilamentSwitchingScenario();
        session(['filament_from_tenant_id' => $tenantA->id]);

        $this->get(OrganizationResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToGlobal')
            ->assertRedirect(OrganizationResource::getUrl('index'));

        $this->assertNull(session('filament_from_tenant_id'));
    }

    #[Test]
    public function switch_to_global_from_a_tenant_scoped_resource_falls_back_to_dashboard(): void
    {
        [$tenantA] = $this->setUpFilamentSwitchingScenario();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToGlobal')
            ->assertRedirect(Dashboard::getUrl());
    }

    #[Test]
    public function switch_to_global_is_hidden_without_view_tenants_permission(): void
    {
        [$tenantA, , , $user] = $this->setUpFilamentSwitchingScenario();
        $user->roles()->first()->revokePermissionTo('view_tenants');
        app(UserService::class)->flushAllUserPermissionsCache();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->assertDontSeeHtml('switchToGlobal');
    }

    /**
     * switchToGlobal() は $canSwitchToGlobal（表示制御用プロパティ）を信用せず、
     * 呼び出しの都度 view_tenants 権限を再検証する。wire:click は直接呼び出し可能なため、
     * 権限を持たないユーザーが直接 switchToGlobal() を呼んでもリダイレクトされないことを確認する。
     */
    #[Test]
    public function switch_to_global_is_rejected_server_side_without_view_tenants_permission(): void
    {
        [$tenantA, , , $user] = $this->setUpFilamentSwitchingScenario();
        $user->roles()->first()->revokePermissionTo('view_tenants');
        app(UserService::class)->flushAllUserPermissionsCache();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToGlobal')
            ->assertNoRedirect();
    }

    /**
     * $canSwitchToGlobal / $inFilamentPanel は #[Locked] により、クライアントからの
     * /livewire/update 経由の書き換え自体が拒否されることを確認する（多層防御の裏付け）。
     */
    #[Test]
    public function can_switch_to_global_property_cannot_be_tampered_with_from_the_client(): void
    {
        [$tenantA] = $this->setUpFilamentSwitchingScenario();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->switcherForCurrentPage()->set('canSwitchToGlobal', true);
    }

    #[Test]
    public function switching_to_an_inaccessible_tenant_in_filament_panel_is_rejected(): void
    {
        [$tenantA, , $inaccessibleTenant] = $this->setUpFilamentSwitchingScenario();

        $this->get(FolderResource::getUrl('index', ['tenant' => $tenantA->id]))
            ->assertSuccessful();

        $this->switcherForCurrentPage()
            ->call('switchToTenant', $inaccessibleTenant->id)
            ->assertNoRedirect();
    }

    /**
     * TENANT_SCOPED_CLASSES/GLOBAL_CLASSES は daisyuiNavigation.blade.php の管理▾メニュー構成と
     * 手動で同期させている（コード上の強制はない）。新しいリソースが管理パネルへ登録されたのに
     * どちらの定数にも追加し忘れると、resolveSwitchUrl() は常にDashboardへフォールバックし、
     * 気づかれないまま画面維持機能が効かなくなる。このテストはその同期漏れを検知する。
     */
    #[Test]
    public function every_registered_resource_is_classified_or_explicitly_exempted(): void
    {
        // PermissionResource はナビ非表示・{record}紐づきのリンクからしか到達しない
        // （resources/views/filament/pages/view-effective-permissions.blade.php）ため、
        // record紐づき画面として常にDashboardへフォールバックする。分類は不要。
        $intentionallyUnclassified = [PermissionResource::class];

        $reflection = new ReflectionClass(TenantSwitcher::class);
        $classified = [
            ...$reflection->getConstant('TENANT_SCOPED_CLASSES'),
            ...$reflection->getConstant('GLOBAL_CLASSES'),
        ];

        $registeredResources = Filament::getPanel('admin')->getResources();

        $unaccountedFor = array_diff($registeredResources, $classified, $intentionallyUnclassified);

        $this->assertSame(
            [],
            array_values($unaccountedFor),
            'Filamentパネルに登録済みだが TENANT_SCOPED_CLASSES / GLOBAL_CLASSES / '
            .'$intentionallyUnclassified のいずれにも分類されていないリソースがあります。'
        );
    }
}
