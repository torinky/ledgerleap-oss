<?php

namespace Tests\Feature\Filament;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\FolderResource\Pages\EditFolder;
use App\Filament\Resources\FolderResource\RelationManagers\RoleFolderPermissionRelationManager;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * FolderResource「フォルダー権限」タブの管理範囲ベース認可のテスト（#337）。
 *
 * タブ表示（canViewForRecord）、アタッチ、デタッチ、インライン編集の
 * 2 層検証（フォルダ管理範囲 + ロール完全包含）を対象とする。
 */
#[CoversClass(RoleFolderPermissionRelationManager::class)]
class FolderResourceRoleFolderPermissionRelationManagerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private const PERMISSIONS = [
        'view_roles', 'manage_roles',
        'view_folders', 'update_folders',
    ];

    protected Tenant $tenant;

    protected User $superAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::create();
        $this->tenant->domains()->create(['domain' => 'folder-role-permission-test.localhost']);
        tenancy()->initialize($this->tenant);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::all());

        $this->superAdminUser = User::factory()->create();
        $this->superAdminUser->assignRole($adminRole);
    }

    /**
     * 対象フォルダに ADMIN 権限を持つロールへ所属する A4 相当のユーザーを作る。
     */
    private function createA4User(Folder $adminFolder): array
    {
        $pmRole = Role::firstOrCreate(['name' => 'PM Role '.$adminFolder->id, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($pmRole);

        RoleFolderPermission::create([
            'role_id' => $pmRole->id,
            'folder_id' => $adminFolder->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $user->id,
        ]);

        return [$user, $pmRole];
    }

    private function createFolder(): Folder
    {
        return Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->superAdminUser->id,
            'modifier_id' => $this->superAdminUser->id,
        ]);
    }

    private function createViewRolesUser(): User
    {
        $oaRole = Role::firstOrCreate(['name' => 'OA Role', 'guard_name' => 'web']);
        $oaRole->givePermissionTo('view_roles');
        $user = User::factory()->create();
        $user->assignRole($oaRole);

        return $user;
    }

    // ================================================================
    // タブ表示（canViewForRecord）
    // ================================================================

    #[Test]
    public function tab_is_visible_for_a4_on_admin_folder(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $this->actingAs($a4User);

        $this->assertTrue(
            RoleFolderPermissionRelationManager::canViewForRecord($folder, EditFolder::class)
        );
    }

    #[Test]
    public function tab_is_hidden_for_a4_on_write_only_folder(): void
    {
        $adminFolder = $this->createFolder();
        $writeOnlyFolder = $this->createFolder();
        [$a4User, $pmRole] = $this->createA4User($adminFolder);

        RoleFolderPermission::create([
            'role_id' => $pmRole->id,
            'folder_id' => $writeOnlyFolder->id,
            'permission' => FolderPermissionType::WRITE->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        $this->assertFalse(
            RoleFolderPermissionRelationManager::canViewForRecord($writeOnlyFolder, EditFolder::class)
        );
    }

    #[Test]
    public function tab_is_hidden_for_user_without_manageable_folders(): void
    {
        $folder = $this->createFolder();
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->assertFalse(
            RoleFolderPermissionRelationManager::canViewForRecord($folder, EditFolder::class)
        );
    }

    #[Test]
    public function tab_remains_visible_for_view_roles_holder(): void
    {
        $folder = $this->createFolder();
        $this->actingAs($this->createViewRolesUser());

        $this->assertTrue(
            RoleFolderPermissionRelationManager::canViewForRecord($folder, EditFolder::class)
        );
    }

    // ================================================================
    // アタッチ（第 1 層: フォルダ管理範囲、第 2 層: 完全包含）
    // ================================================================

    #[Test]
    public function a4_can_attach_role_without_folder_permissions(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $freshRole = Role::firstOrCreate(['name' => 'Fresh Role', 'guard_name' => 'web']);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('attach', data: [
                'recordId' => $freshRole->id,
                'permission' => FolderPermissionType::READ->value,
            ]);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $freshRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
        ]);
    }

    #[Test]
    public function a4_can_attach_role_fully_contained_in_management_scope(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $containedRole = Role::firstOrCreate(['name' => 'Contained Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::NOTIFY_ON->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('attach', data: [
                'recordId' => $containedRole->id,
                'permission' => FolderPermissionType::WRITE->value,
            ]);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
        ]);
    }

    #[Test]
    public function a4_cannot_attach_role_with_permissions_outside_scope(): void
    {
        $folder = $this->createFolder();
        $otherFolder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);

        $outsideRole = Role::firstOrCreate(['name' => 'Outside Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $otherFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('attach', data: [
                'recordId' => $outsideRole->id,
                'permission' => FolderPermissionType::ADMIN->value,
            ]);

        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function a4_cannot_attach_role_with_cross_tenant_permissions(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);

        $otherTenant = Tenant::create();
        $otherTenantFolder = Folder::factory()->create([
            'tenant_id' => $otherTenant->id,
            'creator_id' => $this->superAdminUser->id,
            'modifier_id' => $this->superAdminUser->id,
        ]);
        $crossTenantRole = Role::firstOrCreate(['name' => 'Cross Tenant Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $crossTenantRole->id,
            'folder_id' => $otherTenantFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('attach', data: [
                'recordId' => $crossTenantRole->id,
                'permission' => FolderPermissionType::READ->value,
            ]);

        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $crossTenantRole->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function a4_cannot_attach_to_folder_outside_management_scope(): void
    {
        $adminFolder = $this->createFolder();
        $unmanagedFolder = $this->createFolder();
        [$a4User] = $this->createA4User($adminFolder);
        $freshRole = Role::firstOrCreate(['name' => 'Fresh Role', 'guard_name' => 'web']);
        $this->actingAs($a4User);

        // タブを見られない利用者には、部品そのものが 403 になる（Filament の CanAuthorizeAccess が canViewForRecord で判定する）
        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $unmanagedFolder,
            'pageClass' => EditFolder::class,
        ])
            ->assertForbidden();

        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $freshRole->id,
            'folder_id' => $unmanagedFolder->id,
        ]);
    }

    #[Test]
    public function view_roles_holder_cannot_attach_to_folder_outside_management_scope(): void
    {
        $folder = $this->createFolder();
        $freshRole = Role::firstOrCreate(['name' => 'Fresh Role', 'guard_name' => 'web']);
        $this->actingAs($this->createViewRolesUser());

        // 非表示のアクションは Filament がサーバ側でも実行を拒否する
        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->assertTableActionHidden('attach');

        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $freshRole->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function super_admin_can_attach_any_role_to_any_folder(): void
    {
        $folder = $this->createFolder();
        $otherFolder = $this->createFolder();

        $outsideRole = Role::firstOrCreate(['name' => 'Outside Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $otherFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->superAdminUser->id,
        ]);
        $this->actingAs($this->superAdminUser);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('attach', data: [
                'recordId' => $outsideRole->id,
                'permission' => FolderPermissionType::WRITE->value,
            ]);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
        ]);
    }

    // ================================================================
    // インライン編集（SelectColumn）
    // ================================================================

    #[Test]
    public function a4_can_inline_update_contained_role_permission(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $containedRole = Role::firstOrCreate(['name' => 'Contained Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->call('updateTableColumnState', 'permission', (string) $containedRole->id, FolderPermissionType::WRITE->value);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
        ]);
    }

    #[Test]
    public function a4_cannot_inline_update_out_of_scope_role_permission(): void
    {
        $folder = $this->createFolder();
        $otherFolder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);

        $outsideRole = Role::firstOrCreate(['name' => 'Outside Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $otherFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->call('updateTableColumnState', 'permission', (string) $outsideRole->id, FolderPermissionType::ADMIN->value);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
        ]);
        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN->value,
        ]);
    }

    /**
     * 通知行（NOTIFY_ON）とアクセス権限行が共存するロールのインライン編集で、
     * アクセス権限行だけが更新され通知行が破壊されないことを確認する（コードレビュー指摘 #337）。
     */
    #[Test]
    public function inline_update_does_not_overwrite_notification_rows(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $role = Role::firstOrCreate(['name' => 'Notify Coexist Role', 'guard_name' => 'web']);

        // 通知行を先に作成し、主キー順で first() が通知行を返しうるデータ形状を再現する
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::NOTIFY_ON->value,
            'modifier_id' => $a4User->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->call('updateTableColumnState', 'permission', (string) $role->id, FolderPermissionType::WRITE->value);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::NOTIFY_ON->value,
        ]);
        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
        ]);
        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
        ]);
    }

    // ================================================================
    // デタッチ
    // ================================================================

    #[Test]
    public function a4_can_detach_contained_role(): void
    {
        $folder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);
        $containedRole = Role::firstOrCreate(['name' => 'Contained Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->callTableAction('detach', $containedRole);

        $this->assertDatabaseMissing('role_folder_permissions', [
            'role_id' => $containedRole->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function a4_cannot_detach_out_of_scope_role(): void
    {
        $folder = $this->createFolder();
        $otherFolder = $this->createFolder();
        [$a4User] = $this->createA4User($folder);

        $outsideRole = Role::firstOrCreate(['name' => 'Outside Role', 'guard_name' => 'web']);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $outsideRole->id,
            'folder_id' => $otherFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $a4User->id,
        ]);
        $this->actingAs($a4User);

        // 非表示のアクションは Filament がサーバ側でも実行を拒否する
        Livewire::test(RoleFolderPermissionRelationManager::class, [
            'ownerRecord' => $folder,
            'pageClass' => EditFolder::class,
        ])
            ->assertTableActionHidden('detach', $outsideRole);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $outsideRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
        ]);
    }
}
