<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\FolderResource;
use App\Http\Middleware\SanitizeFilamentTenantSession;
use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Support\TenantAccess;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Filament 管理画面のテナントコンテキスト初期化に対する認可チェックのテスト（Issue #320）。
 *
 * AdminPanelProvider::panel() は認証確立前に URL クエリ ?tenant= を
 * セッションへ保存するため、SanitizeFilamentTenantSession ミドルウェアが
 * 認証後にアクセス不可なテナント ID を除去することを検証する。
 * あわせて FolderResource::resolveTenantId() のユーザー入力検証を確認する。
 */
#[CoversClass(TenantAccess::class)]
#[CoversClass(SanitizeFilamentTenantSession::class)]
class TenantContextAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Tenant $otherTenant;

    protected Role $adminRole;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::create();
        $this->tenant->domains()->create(['domain' => 'tenant-authz-test.localhost']);

        $this->otherTenant = Tenant::create();
        $this->otherTenant->domains()->create(['domain' => 'tenant-authz-other.localhost']);

        tenancy()->initialize($this->tenant);

        $this->adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($this->adminRole);

        // $this->tenant にのみフォルダ権限を付与する（$this->otherTenant には付与しない）
        $this->grantFolderPermission($this->adminRole, $this->tenant);

        $this->actingAs($this->adminUser);
    }

    /**
     * 指定ロールへ指定テナント配下のフォルダ権限を付与します。
     *
     * TenantAccessService::getAccessibleTenants() はロールのフォルダ権限から
     * アクセス可能テナントを導出するため、role_folder_permissions へ直接レコードを作成する。
     * Role 変更後のキャッシュクリア規約に従い、権限キャッシュとテナントアクセスキャッシュを両方クリアする。
     */
    private function grantFolderPermission(Role $role, Tenant $tenant): void
    {
        $folder = Folder::factory()->for($tenant)->create([
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => 1,
            'modifier_id' => $this->adminUser->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    // ================================================================
    // SanitizeFilamentTenantSession ミドルウェア
    // ================================================================

    #[Test]
    public function inaccessible_tenant_id_in_session_is_removed_and_context_not_initialized(): void
    {
        tenancy()->end();

        // AdminPanelProvider::panel() が boot 時に ?tenant= を無検証でセッション保存した状態を再現する
        $this->withSession(['filament_from_tenant_id' => $this->otherTenant->id])
            ->get(Dashboard::getUrl().'?tenant='.$this->otherTenant->id)
            ->assertSuccessful();

        $this->assertNull(session('filament_from_tenant_id'));
        $this->assertNull(tenant());
    }

    #[Test]
    public function accessible_tenant_id_in_session_is_kept_and_context_initialized(): void
    {
        tenancy()->end();

        $this->withSession(['filament_from_tenant_id' => $this->tenant->id])
            ->get(Dashboard::getUrl())
            ->assertSuccessful();

        $this->assertSame($this->tenant->id, session('filament_from_tenant_id'));
        $this->assertNotNull(tenant());
        $this->assertSame($this->tenant->id, tenant()->id);
    }

    // ================================================================
    // FolderResource::resolveTenantId()
    // ================================================================

    #[Test]
    public function resolve_tenant_id_ignores_inaccessible_query_param(): void
    {
        request()->query->set('tenant', $this->otherTenant->id);

        $this->assertSame($this->tenant->id, FolderResource::resolveTenantId());
    }

    #[Test]
    public function resolve_tenant_id_accepts_accessible_query_param(): void
    {
        $secondTenant = Tenant::create();
        $secondTenant->domains()->create(['domain' => 'tenant-authz-second.localhost']);
        $this->grantFolderPermission($this->adminRole, $secondTenant);

        // TenantAccessService::getAccessibleTenants() は常にセントラルコンテキスト相当で
        // 導出するため（Issue #331）、$this->tenant のコンテキストを維持したままでも
        // $secondTenant へのアクセス権を正しく判定できる。
        request()->query->set('tenant', $secondTenant->id);

        $this->assertSame($secondTenant->id, FolderResource::resolveTenantId());
    }

    #[Test]
    public function resolve_tenant_id_ignores_inaccessible_session_value(): void
    {
        session()->put('filament_from_tenant_id', $this->otherTenant->id);

        $this->assertSame($this->tenant->id, FolderResource::resolveTenantId());
    }

    // ================================================================
    // TenantAccess ヘルパ
    // ================================================================

    #[Test]
    public function can_access_tenant_id_returns_false_for_guest(): void
    {
        auth()->logout();

        $this->assertFalse(TenantAccess::canAccessTenantId((string) $this->tenant->id));
    }

    #[Test]
    public function can_access_tenant_id_returns_false_for_blank_id(): void
    {
        $this->assertFalse(TenantAccess::canAccessTenantId(null));
        $this->assertFalse(TenantAccess::canAccessTenantId(''));
    }
}
