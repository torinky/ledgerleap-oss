<?php

namespace Tests\Feature\Filament;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\RelationManagers\FolderPermissionRelationManager;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(FolderPermissionRelationManager::class)]
class RoleResourceFolderPermissionRelationManagerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $adminUser;

    private const PERMISSIONS = [
        'view_roles', 'create_roles', 'update_roles',
        'delete_roles', 'manage_roles',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::create();
        $this->tenant->domains()->create(['domain' => 'role-folder-permission-test.localhost']);
        tenancy()->initialize($this->tenant);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::all());

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($adminRole);
        $this->actingAs($this->adminUser);
    }

    #[Test]
    public function edit_action_prefills_and_saves_permissions(): void
    {
        $role = Role::firstOrCreate(['name' => 'RolePermissionTest', 'guard_name' => 'web']);
        $folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);

        $permission = RoleFolderPermission::query()->create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->adminUser->id,
        ]);

        Livewire::test(FolderPermissionRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->mountTableAction('edit', $permission)
            ->assertTableActionDataSet([
                'permissions' => [FolderPermissionType::READ->value],
            ])
            ->setTableActionData([
                'permissions' => [
                    FolderPermissionType::READ->value,
                    FolderPermissionType::WRITE->value,
                ],
            ])
            ->callMountedTableAction();

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
        ]);

        $this->assertDatabaseHas('role_folder_permissions', [
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE->value,
        ]);

        $this->assertSame(
            2,
            RoleFolderPermission::where('role_id', $role->id)
                ->where('folder_id', $folder->id)
                ->count()
        );
    }

    // ================================================================
    // 認可チェック: 管理可能フォルダでの絞り込み (#327)
    // ================================================================

    #[Test]
    public function manageable_folder_ids_excludes_non_admin_folders(): void
    {
        $role = Role::firstOrCreate(['name' => 'ManageableFolderTestRole', 'guard_name' => 'web']);
        $adminUser = User::factory()->create();
        $adminUser->assignRole($role);

        $tenant = Tenant::create();
        $tenant->domains()->create(['domain' => 'manageable-test.localhost']);

        $managedFolder = Folder::factory()->create([
            'tenant_id' => $tenant->id,
            'creator_id' => $adminUser->id,
            'modifier_id' => $adminUser->id,
        ]);
        $unmanagedFolder = Folder::factory()->create([
            'tenant_id' => $tenant->id,
            'creator_id' => $adminUser->id,
            'modifier_id' => $adminUser->id,
        ]);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $role->id,
            'folder_id' => $managedFolder->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $adminUser->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        Cache::forget("user_{$adminUser->id}_manageable_folder_ids");

        $adminUser->refresh();
        $manageableIds = tenancy()->central(function () use ($adminUser) {
            return app(WritableFolderRepository::class)->getManageableFolderIds($adminUser);
        });

        $this->assertContains($managedFolder->id, $manageableIds);
        $this->assertNotContains($unmanagedFolder->id, $manageableIds);
    }

    #[Test]
    public function non_admin_user_cannot_attach_outside_manageable_folders(): void
    {
        $tenant = Tenant::create();
        $tenant->domains()->create(['domain' => 'folder-restrict-test.localhost']);

        $managedFolder = Folder::factory()->create([
            'tenant_id' => $tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);
        $unmanagedFolder = Folder::factory()->create([
            'tenant_id' => $tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $operatorRole = Role::firstOrCreate(['name' => 'FolderRestrictedOperator', 'guard_name' => 'web']);
        $operatorRole->givePermissionTo(Permission::all());

        DB::table('role_folder_permissions')->insert([
            'role_id' => $operatorRole->id,
            'folder_id' => $managedFolder->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $this->adminUser->id,
        ]);

        $operatorUser = User::factory()->create();
        $operatorUser->assignRole($operatorRole);
        app(UserService::class)->flushAllUserPermissionsCache();
        Cache::forget("user_{$operatorUser->id}_manageable_folder_ids");

        $operatorUser->refresh();
        $manageableIds = tenancy()->central(function () use ($operatorUser) {
            return app(WritableFolderRepository::class)->getManageableFolderIds($operatorUser);
        });

        $this->assertContains($managedFolder->id, $manageableIds);
        $this->assertNotContains($unmanagedFolder->id, $manageableIds);
    }

    /**
     * 同名フォルダを判別できるよう、フォルダ列に祖先パスが常時表示されることを確認する（#338）。
     */
    #[Test]
    public function folder_column_shows_ancestor_path_for_disambiguation(): void
    {
        $role = Role::firstOrCreate(['name' => 'PathTestRole', 'guard_name' => 'web']);

        $root = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'title' => 'PathRoot',
        ]);
        $dept = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'title' => 'PathDept',
        ]);
        $dept->appendToNode($root)->save();
        $daily = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'title' => 'PathDaily',
        ]);
        $daily->appendToNode($dept)->save();

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $daily->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->adminUser->id,
        ]);

        Livewire::test(FolderPermissionRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->assertSee('PathDaily')
            ->assertSee('PathDept');
    }

    /**
     * フォルダ名のキーワード検索で行が絞り込まれることを確認する（#338）。
     */
    #[Test]
    public function folder_search_filters_rows_by_title(): void
    {
        $role = Role::firstOrCreate(['name' => 'SearchTestRole', 'guard_name' => 'web']);

        $matching = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'title' => 'SearchTargetFolder',
        ]);
        $other = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'title' => 'UnrelatedFolder',
        ]);

        $permissions = [];
        foreach ([$matching, $other] as $folder) {
            $permissions[$folder->id] = RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $this->adminUser->id,
            ]);
        }

        Livewire::test(FolderPermissionRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->searchTable('SearchTarget')
            ->assertCanSeeTableRecords([$permissions[$matching->id]])
            ->assertCanNotSeeTableRecords([$permissions[$other->id]]);
    }
}
