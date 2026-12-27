<?php

namespace Tests\Feature\Policies;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Policies\RolePolicy;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class RolePolicyEffectivePermissionsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private RolePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->policy = app(RolePolicy::class);
    }

    #[Test]
    public function a_holder_of_view_roles_can_view_any_roles_participants(): void
    {
        $viewer = User::factory()->create();
        $role = Role::create(['name' => 'unrelated-role']);

        $viewerAdminRole = Role::firstOrCreate(['name' => 'org-admin-like', 'guard_name' => 'web']);
        $viewerAdminRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_roles', 'guard_name' => 'web']));
        $viewer->assignRole($viewerAdminRole);

        $this->assertTrue($this->policy->viewParticipants($viewer, $role));
    }

    #[Test]
    public function a_project_manager_who_manages_a_folder_shared_with_the_role_can_view_its_participants(): void
    {
        $viewer = User::factory()->create();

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
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->assertTrue($this->policy->viewParticipants($viewer, $targetRole));
    }

    #[Test]
    public function a_project_manager_without_overlapping_manageable_folders_cannot_view_the_roles_participants(): void
    {
        $viewer = User::factory()->create();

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
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $targetFolder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->assertFalse($this->policy->viewParticipants($viewer, $targetRole));
    }

    #[Test]
    public function a_user_with_no_relevant_role_or_permission_cannot_view_a_roles_participants(): void
    {
        $viewer = User::factory()->create();
        $role = Role::create(['name' => 'some-role']);

        $this->assertFalse($this->policy->viewParticipants($viewer, $role));
    }

    #[Test]
    public function manages_roles_via_folder_admin_is_true_when_any_of_the_given_roles_is_reachable(): void
    {
        // viewParticipants()/UserPolicy::managesAnyRoleOf()が共通で使う判定の直接テスト（#332フォローアップ）。
        $viewer = User::factory()->create();
        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'shared-predicate-viewer-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $reachableRole = Role::create(['name' => 'shared-predicate-reachable-role']);
        RoleFolderPermission::create([
            'role_id' => $reachableRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $unreachableRole = Role::create(['name' => 'shared-predicate-unreachable-role']);

        $this->assertTrue($this->policy->managesRolesViaFolderAdmin($viewer, [$unreachableRole->id, $reachableRole->id]));
    }

    #[Test]
    public function manages_roles_via_folder_admin_is_false_for_an_empty_role_list(): void
    {
        $viewer = User::factory()->create();

        $this->assertFalse($this->policy->managesRolesViaFolderAdmin($viewer, []));
    }

    #[Test]
    public function has_unrestricted_role_visibility_is_true_for_view_users_holders_not_just_view_roles_holders(): void
    {
        // AdministeredRoles/MyPortalの共通判定として抽出したメソッド。
        // 元々2箇所で別々にview_roles/manage_rolesのみを見ていたバグの回帰テスト。
        $viewer = User::factory()->create();
        $supportRole = Role::firstOrCreate(['name' => 'support-agent', 'guard_name' => 'web']);
        $supportRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $viewer->assignRole($supportRole);

        $this->assertTrue($this->policy->hasUnrestrictedRoleVisibility($viewer));
    }

    #[Test]
    public function has_unrestricted_role_visibility_is_false_for_a_plain_project_manager(): void
    {
        $viewer = User::factory()->create();

        $this->assertFalse($this->policy->hasUnrestrictedRoleVisibility($viewer));
    }

    #[Test]
    public function visible_roles_query_returns_all_roles_for_an_unrestricted_viewer(): void
    {
        $viewer = User::factory()->create();
        $adminRole = Role::firstOrCreate(['name' => 'central-admin', 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $viewer->assignRole($adminRole);

        $unrelatedRole = Role::create(['name' => 'totally-unrelated-role']);

        $visibleIds = $this->policy->visibleRolesQuery($viewer)->pluck('id');

        $this->assertTrue($visibleIds->contains($unrelatedRole->id));
    }

    #[Test]
    public function visible_roles_query_is_scoped_to_manageable_folders_for_a_restricted_viewer(): void
    {
        $viewer = User::factory()->create();
        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'scoped-viewer-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $inScopeRole = Role::create(['name' => 'in-scope-role-for-query-test']);
        RoleFolderPermission::create([
            'role_id' => $inScopeRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $outOfScopeRole = Role::create(['name' => 'out-of-scope-role-for-query-test']);

        $visibleIds = $this->policy->visibleRolesQuery($viewer)->pluck('id');

        $this->assertTrue($visibleIds->contains($inScopeRole->id));
        $this->assertFalse($visibleIds->contains($outOfScopeRole->id));
    }
}
