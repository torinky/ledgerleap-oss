<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\EffectivePermissionService;
use App\Services\TenantAccessService;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class EffectivePermissionServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private EffectivePermissionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(EffectivePermissionService::class);
    }

    #[Test]
    public function it_reports_a_direct_role_grant_with_its_source(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'direct-role']);
        $folder = Folder::factory()->create();

        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);

        $folderEntry = $view['folderPermissions']->firstWhere('folder.id', $folder->id);
        $this->assertNotNull($folderEntry);
        $this->assertSame(FolderPermissionType::ADMIN, $folderEntry['level']);
        $this->assertCount(1, $folderEntry['contributions']);
        $this->assertSame('direct', $folderEntry['contributions'][0]['sources'][0]['type']);
    }

    #[Test]
    public function it_reports_an_organization_role_grant_without_a_direct_role(): void
    {
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Org', 'org_id' => bin2hex(random_bytes(8))]);
        $role = Role::create(['name' => 'org-role']);
        $folder = Folder::factory()->create();

        $user->organizations()->attach($organization);
        $organization->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);

        $folderEntry = $view['folderPermissions']->firstWhere('folder.id', $folder->id);
        $this->assertNotNull($folderEntry);
        $this->assertSame(FolderPermissionType::READ, $folderEntry['level']);
        $source = $folderEntry['contributions'][0]['sources'][0];
        $this->assertSame('organization', $source['type']);
        $this->assertFalse($source['via_ancestor']);
        $this->assertSame($organization->id, $source['organization']->id);
    }

    #[Test]
    public function it_reports_an_ancestor_organization_role_grant_as_via_ancestor(): void
    {
        $user = User::factory()->create();
        $parentOrganization = Organization::create(['name' => 'Parent Org', 'org_id' => bin2hex(random_bytes(8))]);
        $childOrganization = Organization::create(['name' => 'Child Org', 'org_id' => bin2hex(random_bytes(8)), 'parent_id' => $parentOrganization->id]);
        $role = Role::create(['name' => 'ancestor-org-role']);
        $folder = Folder::factory()->create();

        $user->organizations()->attach($childOrganization);
        $parentOrganization->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);

        $folderEntry = $view['folderPermissions']->firstWhere('folder.id', $folder->id);
        $this->assertNotNull($folderEntry);
        $source = $folderEntry['contributions'][0]['sources'][0];
        $this->assertSame('organization', $source['type']);
        $this->assertTrue($source['via_ancestor']);
        $this->assertSame($parentOrganization->id, $source['ancestor']->id);
        $this->assertSame($childOrganization->id, $source['organization']->id);
    }

    #[Test]
    public function it_takes_the_highest_level_when_direct_and_organization_roles_both_grant_the_same_folder(): void
    {
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Org', 'org_id' => bin2hex(random_bytes(8))]);
        $directRole = Role::create(['name' => 'direct-read-role']);
        $orgRole = Role::create(['name' => 'org-admin-role']);
        $folder = Folder::factory()->create();

        $user->assignRole($directRole);
        RoleFolderPermission::create([
            'role_id' => $directRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $user->id,
        ]);

        $user->organizations()->attach($organization);
        $organization->assignRole($orgRole);
        RoleFolderPermission::create([
            'role_id' => $orgRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);

        $folderEntry = $view['folderPermissions']->firstWhere('folder.id', $folder->id);
        $this->assertSame(FolderPermissionType::ADMIN, $folderEntry['level']);
        $this->assertCount(2, $folderEntry['contributions']);
    }

    #[Test]
    public function it_expands_folder_permissions_to_descendant_folders(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'parent-role']);
        $parentFolder = Folder::factory()->create();
        $childFolder = Folder::factory()->create(['parent_id' => $parentFolder->id]);

        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $parentFolder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);

        $this->assertNotNull($view['folderPermissions']->firstWhere('folder.id', $parentFolder->id));
        $this->assertNotNull($view['folderPermissions']->firstWhere('folder.id', $childFolder->id));
    }

    #[Test]
    public function it_reports_functional_permissions_with_role_and_direct_sources(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'perm-role']);
        $rolePermission = Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']);
        $directPermission = Permission::firstOrCreate(['name' => 'view_folders', 'guard_name' => 'web']);

        $user->assignRole($role);
        $role->givePermissionTo($rolePermission);
        $user->givePermissionTo($directPermission);

        $view = $this->service->getEffectivePermissionView($user);

        $roleGranted = $view['functionalPermissions']->firstWhere('permission.id', $rolePermission->id);
        $this->assertNotNull($roleGranted);
        $this->assertSame('role', $roleGranted['contributions'][0]['type']);

        $directGranted = $view['functionalPermissions']->firstWhere('permission.id', $directPermission->id);
        $this->assertNotNull($directGranted);
        $this->assertSame('direct_to_user', $directGranted['contributions'][0]['type']);
    }

    #[Test]
    public function it_matches_tenant_access_service_for_accessible_tenants(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'tenant-role']);
        $tenant = $this->getTenant();
        $folder = Folder::factory()->for($tenant)->create();

        $organization = Organization::create(['name' => 'Org', 'org_id' => bin2hex(random_bytes(8))]);
        $user->organizations()->attach($organization);
        $organization->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);
        $expected = app(TenantAccessService::class)->getAccessibleTenants($user);

        $this->assertSame(
            $expected->pluck('id')->sort()->values()->all(),
            $view['accessibleTenants']->pluck('id')->sort()->values()->all(),
        );
        $this->assertTrue($view['accessibleTenants']->contains('id', $tenant->id));
    }

    #[Test]
    public function it_matches_writable_folder_repository_for_manageable_folders(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'manage-role']);
        $folder = Folder::factory()->create();

        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $user->id,
        ]);

        $view = $this->service->getEffectivePermissionView($user);
        $manageableFolderIds = app(WritableFolderRepository::class)->getManageableFolderIds($user);

        $folderEntry = $view['folderPermissions']->firstWhere('folder.id', $folder->id);
        $this->assertSame(FolderPermissionType::ADMIN, $folderEntry['level']);
        $this->assertContains($folder->id, $manageableFolderIds);
    }
}
