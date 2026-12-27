<?php

namespace Tests\Feature\Filament;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\AdministeredRoles;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class AdministeredRolesPageTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function a_project_manager_sees_only_roles_tied_to_their_manageable_folders(): void
    {
        $viewer = User::factory()->create();
        $manageableFolder = Folder::factory()->create();
        $otherFolder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'manager-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $manageableFolder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $inScopeRole = Role::create(['name' => 'in-scope-role']);
        RoleFolderPermission::create([
            'role_id' => $inScopeRole->id,
            'folder_id' => $manageableFolder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $outOfScopeRole = Role::create(['name' => 'out-of-scope-role']);
        RoleFolderPermission::create([
            'role_id' => $outOfScopeRole->id,
            'folder_id' => $otherFolder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->actingAs($viewer);

        $this->assertTrue(AdministeredRoles::shouldRegisterNavigation());

        $this->get(AdministeredRoles::getUrl())
            ->assertOk()
            ->assertSee('in-scope-role')
            ->assertDontSee('out-of-scope-role');
    }

    #[Test]
    public function a_holder_of_view_users_still_sees_the_navigation_item_for_support_purposes(): void
    {
        // 問い合わせ対応時にこの画面を開けないと状況を確認できないため、
        // UserResource等の既存導線と重複しても隠さない(#332フォローアップ)。
        $viewer = User::factory()->create();
        $viewerRole = Role::firstOrCreate(['name' => 'central-admin', 'guard_name' => 'web']);
        $viewerRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $viewer->assignRole($viewerRole);

        $this->actingAs($viewer);

        $this->assertTrue(AdministeredRoles::shouldRegisterNavigation());

        $this->get(AdministeredRoles::getUrl())->assertOk();
    }

    #[Test]
    public function a_view_users_only_holder_with_no_manageable_folders_sees_all_roles_not_an_empty_table(): void
    {
        // レビューで発覚した回帰: canAccess()はview_usersだけで入室を許可するが、
        // table()の絞り込みがview_roles/manage_rolesのみを見ていたため、
        // view_usersだけを持つ閲覧者は画面に入れても一覧が常に空だった。
        // #332が解決したかった「問い合わせ対応時に画面を確認できない」問題そのものの再発。
        $viewer = User::factory()->create();
        $viewerRole = Role::firstOrCreate(['name' => 'support-agent', 'guard_name' => 'web']);
        $viewerRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $viewer->assignRole($viewerRole);

        $unrelatedRole = Role::create(['name' => 'unrelated-role-for-support-agent']);

        $this->actingAs($viewer);

        $this->assertTrue(AdministeredRoles::canAccess());

        $this->get(AdministeredRoles::getUrl())
            ->assertOk()
            ->assertSee('unrelated-role-for-support-agent');
    }

    #[Test]
    public function a_user_with_no_manageable_folders_cannot_access_the_page(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer);

        $this->assertFalse(AdministeredRoles::shouldRegisterNavigation());

        $this->get(AdministeredRoles::getUrl())
            ->assertForbidden();
    }
}
