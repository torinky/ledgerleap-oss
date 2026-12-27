<?php

namespace Tests\Feature\Http\Middleware;

use App\Http\Middleware\RestoreTenantContextForCentralRoutes;
use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * central / web ルート（`profile.edit` 等、`{tenant}` パスを持たない画面）における
 * テナントコンテキスト復元ミドルウェアのテスト（Issue #321）。
 *
 * Filament 側の TenantContextAuthorizationTest（#320）と同じ認可基準
 * （TenantAccess::canAccessTenantId()）を central ルート側でも満たすことを検証する。
 */
#[CoversClass(RestoreTenantContextForCentralRoutes::class)]
class RestoreTenantContextForCentralRoutesTest extends TestCase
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
        $this->tenant->domains()->create(['domain' => 'central-restore-test.localhost']);

        $this->otherTenant = Tenant::create();
        $this->otherTenant->domains()->create(['domain' => 'central-restore-other.localhost']);

        $this->adminRole = Role::firstOrCreate(['name' => 'central-restore-test-role', 'guard_name' => 'web']);

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($this->adminRole);

        tenancy()->initialize($this->tenant);
        $this->grantFolderPermission($this->tenant);
        tenancy()->end();

        $this->actingAs($this->adminUser);
    }

    private function grantFolderPermission(Tenant $tenant): void
    {
        $folder = Folder::factory()->create([
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $this->adminRole->id,
            'folder_id' => $folder->id,
            'permission' => 1,
            'modifier_id' => $this->adminUser->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    #[Test]
    public function accessible_tenant_id_in_session_is_restored(): void
    {
        $this->withSession(['filament_from_tenant_id' => $this->tenant->id])
            ->get(route('profile.edit'))
            ->assertSuccessful();

        $this->assertNotNull(tenant());
        $this->assertSame($this->tenant->id, tenant()->id);
    }

    #[Test]
    public function inaccessible_tenant_id_in_session_is_not_restored(): void
    {
        $this->withSession(['filament_from_tenant_id' => $this->otherTenant->id])
            ->get(route('profile.edit'))
            ->assertSuccessful();

        $this->assertNull(tenant());
    }

    #[Test]
    public function accessible_tenant_query_param_is_restored_and_persisted_to_session(): void
    {
        $this->get(route('profile.edit', ['tenant' => $this->tenant->id]))
            ->assertSuccessful();

        $this->assertNotNull(tenant());
        $this->assertSame($this->tenant->id, tenant()->id);
        $this->assertSame($this->tenant->id, session('filament_from_tenant_id'));
    }

    #[Test]
    public function inaccessible_tenant_query_param_does_not_overwrite_an_accessible_session_value(): void
    {
        // 直前のセッション値（アクセス可能）がある状態で、無効な ?tenant= 付きリンクを踏んでも、
        // そのセッション値へのフォールバックが失われないことを検証する
        // （query param が session よりも常に優先されると、無効な query が正当な session を
        // 上書きしてグローバル表示に落ちてしまうバグを再発させないための回帰テスト）。
        $this->withSession(['filament_from_tenant_id' => $this->tenant->id])
            ->get(route('profile.edit', ['tenant' => $this->otherTenant->id]))
            ->assertSuccessful();

        $this->assertNotNull(tenant());
        $this->assertSame($this->tenant->id, tenant()->id);
        $this->assertSame($this->tenant->id, session('filament_from_tenant_id'));
    }

    #[Test]
    public function no_tenant_context_when_neither_query_nor_session_present(): void
    {
        $this->get(route('profile.edit'))
            ->assertSuccessful();

        $this->assertNull(tenant());
    }
}
