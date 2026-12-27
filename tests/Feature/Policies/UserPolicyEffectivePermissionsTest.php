<?php

namespace Tests\Feature\Policies;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Policies\UserPolicy;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class UserPolicyEffectivePermissionsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private UserPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->policy = app(UserPolicy::class);
    }

    #[Test]
    public function a_user_can_always_view_their_own_effective_permissions(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($this->policy->viewEffectivePermissions($user, $user));
    }

    #[Test]
    public function a_holder_of_view_users_can_view_any_users_effective_permissions(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $role = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'org-admin-like', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $viewer->assignRole($role);

        $this->assertTrue($this->policy->viewEffectivePermissions($viewer, $target));
    }

    #[Test]
    public function a_project_manager_who_manages_a_shared_folder_can_view_the_target(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'viewer-admin-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $targetRole = Role::create(['name' => 'target-role']);
        $target->assignRole($targetRole);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->assertTrue($this->policy->viewEffectivePermissions($viewer, $target));
    }

    #[Test]
    public function a_project_manager_without_overlapping_manageable_folders_cannot_view_the_target(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $viewerFolder = Folder::factory()->create();
        $targetFolder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'viewer-admin-role-2']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $viewerFolder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $targetRole = Role::create(['name' => 'target-role-2']);
        $target->assignRole($targetRole);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $targetFolder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->assertFalse($this->policy->viewEffectivePermissions($viewer, $target));
    }

    #[Test]
    public function a_project_manager_can_view_a_target_with_multiple_roles_when_only_one_is_reachable(): void
    {
        // managesAnyRoleOf()がRolePolicy::managesRolesViaFolderAdmin()へ委譲した後も、
        // 複数ロールを持つtargetの一部だけが到達可能な場合に許可されることを確認する（#332フォローアップ）。
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'multi-role-viewer-admin-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $unreachableTargetRole = Role::create(['name' => 'multi-role-unreachable-role']);
        $target->assignRole($unreachableTargetRole);

        $reachableTargetRole = Role::create(['name' => 'multi-role-reachable-role']);
        $target->assignRole($reachableTargetRole);
        RoleFolderPermission::create([
            'role_id' => $reachableTargetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->assertTrue($this->policy->viewEffectivePermissions($viewer, $target));
    }

    #[Test]
    public function a_user_with_no_relevant_role_or_permission_cannot_view_another_user(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $this->assertFalse($this->policy->viewEffectivePermissions($viewer, $target));
    }
}
