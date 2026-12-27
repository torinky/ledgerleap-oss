<?php

namespace Tests\Unit\Repositories;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * WritableFolderRepository のキャッシュキーがテナントをまたいで汚染されないことを検証する。
 *
 * Folder は BelongsToTenant でテナントスコープされているが、以前は
 * getCacheKey()/getManageableFolderIds() のキャッシュキーに tenant_id が
 * 含まれておらず、同一ユーザーが複数テナントで異なるフォルダ権限を持つ場合に、
 * 一方のテナントで計算されたフォルダID一覧がもう一方のテナントに漏れていた。
 *
 * @see app/Repositories/WritableFolderRepository.php
 */
class WritableFolderRepositoryTenantIsolationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function manageable_folder_ids_do_not_leak_across_tenants(): void
    {
        $user = User::factory()->create();

        $tenantA = $this->getTenant();
        tenancy()->initialize($tenantA);
        $roleA = Role::create(['name' => 'admin-role-tenant-a']);
        $folderA = Folder::factory()->create(['tenant_id' => $tenantA->id]);
        $user->assignRole($roleA);
        RoleFolderPermission::create([
            'role_id' => $roleA->id,
            'folder_id' => $folderA->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $user->id,
        ]);

        $repository = new WritableFolderRepository;
        $manageableInTenantA = $repository->getManageableFolderIds($user);
        $this->assertContains($folderA->id, $manageableInTenantA);
        tenancy()->end();

        $tenantB = Tenant::factory()->create();
        tenancy()->initialize($tenantB);
        // tenantB にはロール・フォルダ権限を何も付与しない

        $manageableInTenantB = $repository->getManageableFolderIds($user);

        $this->assertNotContains($folderA->id, $manageableInTenantB);
        $this->assertNotEquals($manageableInTenantA, $manageableInTenantB);
        tenancy()->end();
    }

    #[Test]
    public function clear_all_cache_forgets_the_manageable_folder_ids_cache_key(): void
    {
        $user = User::factory()->create();
        $tenant = $this->getTenant();
        tenancy()->initialize($tenant);

        $role = Role::create(['name' => 'admin-role']);
        $folder = Folder::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $user->id,
        ]);

        $repository = new WritableFolderRepository;
        $repository->getManageableFolderIds($user);

        $cacheKey = "tenant_{$tenant->id}_user_{$user->id}_manageable_folder_ids";
        $this->assertTrue(Cache::has($cacheKey));

        $repository->clearAllCache($user);

        $this->assertFalse(Cache::has($cacheKey));
        tenancy()->end();
    }
}
