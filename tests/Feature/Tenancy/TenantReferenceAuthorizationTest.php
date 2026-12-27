<?php

namespace Tests\Feature\Tenancy;

use App\Http\Middleware\EnsureAuthenticatedUserHasCurrentTenantAccess;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * テナントを参照した時点でのアクセス権判定のテスト（ADD-16 / Issue #352）。
 *
 * 2 つの経路を検証する。
 * 1. テナント Web ルート。`InitializeTenancyByPath` はパスからテナントを解決するだけで
 *    アクセス権を見ないため、`EnsureAuthenticatedUserHasCurrentTenantAccess` を
 *    `routes/tenant.php` のグループへ追加した。
 * 2. Livewire の更新エンドポイント。ハッシュ付きの `livewire-xxxx` 配下にある update は
 *    テナントプレフィックスを持たずルートグループの外にあるため、ルート層では届かない。
 *    `InitializesTenantContext::$tenantId` に `#[Locked]` を付け、ペイロードからの
 *    書き換えを Livewire に拒否させる。初期値の出所はルート層かサーバ側の算出に
 *    限られるため、そこを塞げばテナント境界は閉じる。
 *
 * 既存の `TenantIsolationTest::user_cannot_access_another_tenants_resource_via_direct_url()`
 * はアクセス権のあるテナントの URL に他テナントのレコード ID を渡す行スコープの検証であり、
 * 「アクセス権の無いテナントへ入れるか」は検証していない。本テストがその欠落を埋める。
 */
#[CoversClass(EnsureAuthenticatedUserHasCurrentTenantAccess::class)]
#[CoversClass(InitializesTenantContext::class)]
class TenantReferenceAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $accessibleTenant;

    protected Tenant $inaccessibleTenant;

    protected Role $role;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->accessibleTenant = Tenant::create();
        $this->accessibleTenant->domains()->create(['domain' => 'tenant-ref-accessible.localhost']);

        $this->inaccessibleTenant = Tenant::create();
        $this->inaccessibleTenant->domains()->create(['domain' => 'tenant-ref-inaccessible.localhost']);

        tenancy()->initialize($this->accessibleTenant);

        $this->role = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);

        $this->user = User::factory()->create();
        $this->user->assignRole($this->role);

        // accessibleTenant にのみフォルダ権限を与える。
        // getAccessibleTenants() はロールのフォルダ権限からテナントを導出するため、
        // これが「そのテナントに配属されている」ことの表現になる。
        $this->grantFolderPermission($this->accessibleTenant);

        $this->actingAs($this->user);
    }

    /**
     * 指定テナント配下のフォルダ権限をロールへ付与します。
     *
     * Role 変更後のキャッシュクリア規約に従い、権限キャッシュと
     * テナントアクセスキャッシュを両方クリアします。
     */
    private function grantFolderPermission(Tenant $tenant): void
    {
        $folder = Folder::factory()->for($tenant)->create([
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $this->role->id,
            'folder_id' => $folder->id,
            'permission' => 1,
            'modifier_id' => $this->user->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    // ================================================================
    // ルート層: EnsureAuthenticatedUserHasCurrentTenantAccess
    // ================================================================

    #[Test]
    public function inaccessible_tenant_shows_japanese_guidance_without_tenant_content(): void
    {
        $this->get('/'.$this->inaccessibleTenant->id.'/my-portal')
            ->assertForbidden()
            ->assertSee(__('ledger.tenant_no_access_title'))
            ->assertSee(__('ledger.tenant_no_access_ask_admin'))
            ->assertSee(route('global.my-portal'), false)
            ->assertDontSee('You do not have access to this tenant.')
            ->assertDontSee('data-nav-group', false);
    }

    #[Test]
    public function inaccessible_tenant_names_the_administrator_to_write_to(): void
    {
        $url = '/'.$this->inaccessibleTenant->id.'/my-portal';
        $this->get($url)->assertForbidden()->assertDontSee('data-ll-membership-contact', false);

        $admin = User::factory()->create(['name' => '管理 花子', 'email' => 'hanako@example.com']);
        $admin->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));

        $this->get($url)->assertForbidden()
            ->assertSee(__('ledger.portal_v2.intro.step_ask_hint', ['name' => ChangeContactService::displayName($admin)]))
            ->assertSee('mailto:hanako@example.com?subject='.rawurlencode(__('ledger.portal_v2.roles.ask_subject')), false);
        $this->getJson($url)->assertForbidden()->assertDontSee('hanako@example.com');
    }

    #[Test]
    public function inaccessible_tenant_json_request_keeps_the_plain_403(): void
    {
        // API と MCP も同じ middleware を通る。JSON を求める要求に案内の HTML を返さない。
        $this->getJson('/'.$this->inaccessibleTenant->id.'/my-portal')
            ->assertForbidden()
            ->assertJson(['message' => 'You do not have access to this tenant.'])
            ->assertDontSee(__('ledger.tenant_no_access_title'));
    }

    #[Test]
    public function inaccessible_tenant_web_route_is_forbidden(): void
    {
        $this->get('/'.$this->inaccessibleTenant->id.'/ledger')
            ->assertForbidden();
    }

    #[Test]
    public function accessible_tenant_web_route_is_reachable(): void
    {
        $this->get('/'.$this->accessibleTenant->id.'/ledger-v2')
            ->assertSuccessful();
    }

    #[Test]
    public function inaccessible_tenant_my_portal_route_is_forbidden(): void
    {
        $this->get('/'.$this->inaccessibleTenant->id.'/my-portal')
            ->assertForbidden();
    }

    // ================================================================
    // Livewire 層: InitializesTenantContext
    // ================================================================

    #[Test]
    public function tenant_id_cannot_be_overwritten_from_the_client(): void
    {
        // クライアントからの書き換えは、値がアクセス可能かどうかに関係なく拒否される。
        // これが /livewire/update に残る唯一の経路であり、#[Locked] がそれを閉じる。
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(TenantReferenceProbeComponent::class, ['tenantId' => $this->accessibleTenant->id])
            ->set('tenantId', $this->inaccessibleTenant->id);
    }

    #[Test]
    public function server_side_mount_argument_still_sets_tenant_id(): void
    {
        // #[Locked] が塞ぐのはクライアント経由の更新だけであり、
        // mount の引数（サーバ側で算出した値）は従来どおり通る必要がある。
        Livewire::test(TenantReferenceProbeComponent::class, ['tenantId' => $this->accessibleTenant->id])
            ->assertOk()
            ->assertSet('tenantId', $this->accessibleTenant->id);
    }

    #[Test]
    public function null_tenant_id_is_not_an_error(): void
    {
        // tenantId が解決できない状態は「絞り込みの境界が無い」だけであり、
        // 権限違反ではない。ここで落とすとセントラルルート上のコンポーネントが
        // 一律に動かなくなる。
        Livewire::test(TenantReferenceProbeComponent::class)
            ->assertOk()
            ->assertSet('tenantId', null);
    }
}

/**
 * InitializesTenantContext の判定だけを露出させる検証用コンポーネント。
 */
class TenantReferenceProbeComponent extends Component
{
    use InitializesTenantContext;

    public function render(): string
    {
        return '<div></div>';
    }
}
