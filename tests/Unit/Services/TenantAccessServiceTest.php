<?php

namespace Tests\Unit\Services;

use App\Models\Folder;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class TenantAccessServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private TenantAccessService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->service = app(TenantAccessService::class);
    }

    #[Test]
    public function it_returns_accessible_tenants_correctly_for_a_user_with_permissions(): void
    {
        // 準備 (Arrange)
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $tenantC = Tenant::factory()->create(); // このテナントには権限を与えない

        $folderA = Folder::factory()->for($tenantA)->create();
        $folderB = Folder::factory()->for($tenantB)->create();

        $role = Role::create(['name' => 'editor']);
        $user = User::factory()->create();

        // 中間テーブルに直接レコードを作成して権限を付与
        DB::table('role_folder_permissions')->insert([
            ['role_id' => $role->id, 'folder_id' => $folderA->id, 'permission' => 1, 'modifier_id' => $user->id],
            ['role_id' => $role->id, 'folder_id' => $folderB->id, 'permission' => 1, 'modifier_id' => $user->id],
        ]);

        $user->assignRole($role);

        // 実行 (Act)
        $accessibleTenants = $this->service->getAccessibleTenants($user);

        // 評価 (Assert)
        $this->assertCount(2, $accessibleTenants);
        $this->assertTrue($accessibleTenants->contains('id', $tenantA->id));
        $this->assertTrue($accessibleTenants->contains('id', $tenantB->id));
        $this->assertFalse($accessibleTenants->contains('id', $tenantC->id));
    }

    #[Test]
    public function it_includes_tenants_granted_via_organization_role_assignment_without_a_direct_role(): void
    {
        // 準備: ユーザーは直接ロールを持たず、所属組織にロールが割り当てられている
        $tenant = Tenant::factory()->create();
        $folder = Folder::factory()->for($tenant)->create();
        $role = Role::create(['name' => 'org-baseline']);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Org', 'org_id' => bin2hex(random_bytes(8))]);

        DB::table('role_folder_permissions')->insert([
            ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => 1, 'modifier_id' => $user->id],
        ]);

        $user->organizations()->attach($organization);
        $organization->assignRole($role);

        // 実行
        $accessibleTenants = $this->service->getAccessibleTenants($user);

        // 評価: 直接ロールを持たなくても、組織経由でテナントにアクセスできる
        $this->assertTrue($accessibleTenants->contains('id', $tenant->id));
    }

    #[Test]
    public function it_returns_an_empty_collection_for_a_user_with_no_permissions(): void
    {
        // 準備
        $user = User::factory()->create();
        Tenant::factory()->create(); // テナントは存在するが、ユーザーに権限はない

        // 実行
        $accessibleTenants = $this->service->getAccessibleTenants($user);

        // 評価
        $this->assertCount(0, $accessibleTenants);
    }

    #[Test]
    public function it_uses_cache_on_the_second_call(): void
    {
        // 準備
        $tenant = Tenant::factory()->create();
        $folder = Folder::factory()->for($tenant)->create();
        $role = Role::create(['name' => 'viewer']);
        $user = User::factory()->create();

        DB::table('role_folder_permissions')->insert([
            ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => 1, 'modifier_id' => $user->id],
        ]);

        $user->assignRole($role);

        // 実行と評価
        DB::enableQueryLog();

        // 1回目の呼び出し（クエリが実行される）
        $this->service->getAccessibleTenants($user);
        $queryCountAfterFirstCall = count(DB::getQueryLog());
        $this->assertGreaterThan(0, $queryCountAfterFirstCall);

        DB::flushQueryLog();

        // 2回目の呼び出し（キャッシュが使われ、クエリは実行されない）
        $this->service->getAccessibleTenants($user);
        $queryCountAfterSecondCall = count(DB::getQueryLog());
        $this->assertEquals(0, $queryCountAfterSecondCall);

        DB::disableQueryLog();
    }

    #[Test]
    public function it_returns_the_same_complete_result_regardless_of_active_tenant_context(): void
    {
        // 準備: ユーザーはテナントA・テナントBの両方にフォルダ権限を持つ
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $folderA = Folder::factory()->for($tenantA)->create();
        $folderB = Folder::factory()->for($tenantB)->create();

        $role = Role::create(['name' => 'multi-tenant-editor']);
        $user = User::factory()->create();
        $user->assignRole($role);

        DB::table('role_folder_permissions')->insert([
            ['role_id' => $role->id, 'folder_id' => $folderA->id, 'permission' => 1, 'modifier_id' => $user->id],
            ['role_id' => $role->id, 'folder_id' => $folderB->id, 'permission' => 1, 'modifier_id' => $user->id],
        ]);

        // 実行: 最初の呼び出し（キャッシュ生成）をテナントAのコンテキスト中に行う。
        // Folder モデルの TenantScope により、修正前はここでテナントBが欠落していた。
        tenancy()->initialize($tenantA);
        $inContextResult = $this->service->getAccessibleTenants($user)->pluck('id')->all();
        tenancy()->end();

        // 評価: コンテキスト中の呼び出しでも完全な結果が返り、かつキャッシュ経由の
        // 後続のセントラルコンテキスト呼び出しにも汚染が伝播しないこと
        $this->assertContains($tenantA->id, $inContextResult);
        $this->assertContains($tenantB->id, $inContextResult);

        $centralResult = $this->service->getAccessibleTenants($user)->pluck('id')->all();
        $this->assertContains($tenantA->id, $centralResult);
        $this->assertContains($tenantB->id, $centralResult);
    }

    // -------------------------------------------------------
    // clearUserCache テスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function clear_user_cache_allows_fresh_query_on_next_call(): void
    {
        $user = User::factory()->create();

        // 1回目でキャッシュ生成
        $this->service->getAccessibleTenants($user);

        // キャッシュクリア後は再クエリが走ることを確認
        $this->service->clearUserCache($user);

        DB::enableQueryLog();
        $this->service->getAccessibleTenants($user);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertGreaterThan(0, $queryCount);
    }

    #[Test]
    public function clear_user_cache_does_not_throw_when_cache_not_exists(): void
    {
        $user = User::factory()->create();

        // キャッシュなしで clearUserCache を呼んでも例外が発生しない
        $this->expectNotToPerformAssertions();
        $this->service->clearUserCache($user);
    }

    // -------------------------------------------------------
    // clearAllCache テスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function clear_all_cache_flushes_all_tenant_access_caches(): void
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        // 複数ユーザーのキャッシュを生成
        $this->service->getAccessibleTenants($user1);
        $this->service->getAccessibleTenants($user2);

        // 全クリア後に両者のキャッシュが再生成されることを確認
        $this->service->clearAllCache();

        DB::enableQueryLog();
        $this->service->getAccessibleTenants($user1);
        $this->service->getAccessibleTenants($user2);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // キャッシュがクリアされたため、両ユーザーともクエリが発行される
        $this->assertGreaterThan(0, $queryCount);
    }

    // -------------------------------------------------------
    // getCacheKey テスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function get_cache_key_returns_expected_format(): void
    {
        $user = User::factory()->create();

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('getCacheKey');
        $method->setAccessible(true);

        $key = $method->invoke($this->service, $user);

        $this->assertEquals("user.{$user->id}.accessible_tenants", $key);
    }
}
