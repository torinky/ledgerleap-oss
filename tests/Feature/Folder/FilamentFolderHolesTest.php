<?php

namespace Tests\Feature\Folder;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\FolderResource\Pages\CreateFolder;
use App\Filament\Resources\FolderResource\Pages\EditFolder;
use App\Filament\Resources\FolderResource\Pages\ListFolders;
use App\Filament\Resources\FolderResource\RelationManagers\ChildrenRelationManager;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Filament のフォルダ管理と列の追加にあった穴の境界（#581）。
 *
 * 木: Root ─┬─ Managed ─┬─ ManagedChild
 *           │           └─ Sibling
 *           └─ Other（権限なし）
 */
class FilamentFolderHolesTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $manager;

    private Role $managerRole;

    private Folder $root;

    private Folder $managed;

    private Folder $managedChild;

    private Folder $sibling;

    private Folder $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = ['view_folders', 'create_folders', 'update_folders', 'delete_folders', 'view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines'];
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->managerRole = Role::findOrCreate('holes-manager', 'web')->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->manager = User::factory()->create()->assignRole($this->managerRole);

        $this->root = $this->makeFolder('Root');
        $this->root->saveAsRoot();
        $this->managed = $this->makeFolder('Managed', $this->root);
        $this->managedChild = $this->makeFolder('ManagedChild', $this->managed);
        $this->sibling = $this->makeFolder('Sibling', $this->managed);
        $this->other = $this->makeFolder('Other', $this->root);

        RoleFolderPermission::create([
            'role_id' => $this->managerRole->id,
            'folder_id' => $this->managed->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $this->manager->id,
        ]);
        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();

        $this->actingAs($this->manager);
    }

    private function makeFolder(string $title, ?Folder $parent = null): Folder
    {
        $folder = Folder::make(['title' => $title, 'tenant_id' => $this->tenant->id, 'creator_id' => 1, 'modifier_id' => 1]);
        if ($parent) {
            $folder->appendToNode($parent)->save();
        }

        return $folder;
    }

    private function childrenManager(Folder $owner)
    {
        return Livewire::test(ChildrenRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditFolder::class]);
    }

    // ================================================================
    // DF-G04 子フォルダーの紐付けと外し
    // ================================================================

    #[Test]
    public function attaching_an_unmanaged_folder_under_a_managed_one_is_refused(): void
    {
        $this->childrenManager($this->managed)
            ->callAction(TestAction::make('attach_children')->table(), ['children_ids' => [$this->other->id]]);

        $this->assertSame($this->root->id, $this->other->fresh()->parent_id);
    }

    #[Test]
    public function attaching_a_managed_folder_keeps_the_nested_set_intact(): void
    {
        $this->childrenManager($this->managedChild)
            ->callAction(TestAction::make('attach_children')->table(), ['children_ids' => [$this->sibling->id]]);

        $this->assertSame($this->managedChild->id, $this->sibling->fresh()->parent_id);
        // モデルを通すので、入れ子の左右の値が新しい親の内側に入る
        $parent = $this->managedChild->fresh();
        $moved = $this->sibling->fresh();
        $this->assertGreaterThan($parent->_lft, $moved->_lft);
        $this->assertLessThan($parent->_rgt, $moved->_rgt);
    }

    #[Test]
    public function attaching_under_an_unmanaged_owner_is_refused(): void
    {
        // 移す先（Other）を管理していない利用者が、管理するフォルダーを Other の下へ移す
        $this->childrenManager($this->other)
            ->callAction(TestAction::make('attach_children')->table(), ['children_ids' => [$this->sibling->id]]);

        $this->assertSame($this->managed->id, $this->sibling->fresh()->parent_id);
    }

    #[Test]
    public function detaching_to_the_root_follows_the_edit_form_rule(): void
    {
        // 編集フォームはルートへの移動を拒む（canPlaceUnder）。外すも同じなので、動かせない操作は出さない
        $this->assertFalse(FolderResource::canPlaceUnder($this->tenant->id, null, $this->managedChild));

        $this->childrenManager($this->managed)
            ->assertActionHidden(TestAction::make('detach_child')->table($this->managedChild));

        $this->assertSame($this->managed->id, $this->managedChild->fresh()->parent_id);
    }

    #[Test]
    public function attaching_several_folders_keeps_the_nested_set_intact(): void
    {
        $extra = $this->makeFolder('Extra', $this->managed);

        $this->childrenManager($this->managedChild)
            ->callAction(TestAction::make('attach_children')->table(), ['children_ids' => [$this->sibling->id, $extra->id]]);

        $parent = $this->managedChild->fresh();
        foreach ([$this->sibling, $extra] as $moved) {
            $moved = $moved->fresh();
            $this->assertSame($parent->id, $moved->parent_id);
            $this->assertGreaterThan($parent->_lft, $moved->_lft);
            $this->assertLessThan($parent->_rgt, $moved->_rgt);
        }
    }

    #[Test]
    public function attaching_a_folder_of_another_space_is_refused(): void
    {
        $foreign = Tenant::create(['name' => 'Foreign Space']);
        $foreignFolder = Folder::make(['title' => 'Foreign', 'tenant_id' => $foreign->id, 'creator_id' => 1, 'modifier_id' => 1]);
        $foreignFolder->saveAsRoot();

        $this->childrenManager($this->managed)
            ->callAction(TestAction::make('attach_children')->table(), ['children_ids' => [$foreignFolder->id]]);

        $this->assertNull(Folder::withoutGlobalScopes()->find($foreignFolder->id)->parent_id);
    }

    // ================================================================
    // DF-G02 削除
    // ================================================================

    #[Test]
    public function a_folder_with_children_cannot_be_deleted_from_filament(): void
    {
        Livewire::test(ListFolders::class)
            ->callAction(TestAction::make('delete')->table($this->managed));

        $this->assertNull($this->managed->fresh()->deleted_at);
    }

    #[Test]
    public function a_folder_with_defines_cannot_be_deleted_from_filament(): void
    {
        LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->sibling->id,
            'title' => 'Held',
            'column_define' => [new ColumnDefine((object) ['id' => 0, 'name' => 'c', 'type' => 'text', 'order' => 1])],
        ]);

        Livewire::test(ListFolders::class)
            ->callAction(TestAction::make('delete')->table($this->sibling));

        $this->assertNull($this->sibling->fresh()->deleted_at);
    }

    #[Test]
    public function a_folder_with_children_cannot_be_bulk_deleted_from_filament(): void
    {
        Livewire::test(ListFolders::class)
            ->selectTableRecords([$this->managed->id])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertNull($this->managed->fresh()->deleted_at);
    }

    #[Test]
    public function an_empty_managed_folder_can_still_be_bulk_deleted_from_filament(): void
    {
        Livewire::test(ListFolders::class)
            ->selectTableRecords([$this->sibling->id])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertNotNull($this->sibling->fresh()->deleted_at);
    }

    #[Test]
    public function an_empty_managed_folder_can_still_be_deleted_from_filament(): void
    {
        Livewire::test(ListFolders::class)
            ->callAction(TestAction::make('delete')->table($this->sibling));

        $this->assertNotNull($this->sibling->fresh()->deleted_at);
    }

    #[Test]
    public function the_list_without_a_space_does_not_show_folders_of_a_space_the_user_cannot_reach(): void
    {
        // #583: スペースが決まらない一覧（テナント未初期化）で、他テナントのフォルダーが出ていた
        $otherTenant = Tenant::create(['id' => 'holes-other-'.uniqid(), 'name' => 'Other']);
        $foreign = Folder::make(['title' => 'Foreign', 'tenant_id' => $otherTenant->id, 'creator_id' => 1, 'modifier_id' => 1]);
        $foreign->saveAsRoot();

        tenancy()->end();
        session()->forget('filament_from_tenant_id');

        Livewire::test(ListFolders::class)
            ->assertCanSeeTableRecords([$this->managed])
            ->assertCanNotSeeTableRecords([$foreign]);
    }

    #[Test]
    public function the_list_without_a_space_shows_every_space_to_a_space_administrator(): void
    {
        // #583: スペースの管理者（manage_tenants）は全スペースを見渡す
        $otherTenant = Tenant::create(['id' => 'holes-other-'.uniqid(), 'name' => 'Other']);
        $foreign = Folder::make(['title' => 'Foreign', 'tenant_id' => $otherTenant->id, 'creator_id' => 1, 'modifier_id' => 1]);
        $foreign->saveAsRoot();

        Permission::findOrCreate('manage_tenants', 'web');
        $this->managerRole->givePermissionTo('manage_tenants');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();

        tenancy()->end();
        session()->forget('filament_from_tenant_id');

        Livewire::test(ListFolders::class)
            ->assertCanSeeTableRecords([$this->managed, $foreign]);
    }

    // ================================================================
    // DF-B07 / DF-G07 木の修復
    // ================================================================

    #[Test]
    public function fixing_the_folder_tree_requires_tenant_administration(): void
    {
        // フォルダー管理者でも、スペースの管理者でなければ呼べない
        Livewire::test(Dashboard::class)->call('fixFolderTree')->assertForbidden();
    }

    #[Test]
    public function a_tenant_administrator_can_fix_the_folder_tree(): void
    {
        Permission::findOrCreate('update_tenants', 'web');
        $this->managerRole->givePermissionTo('update_tenants');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();

        Livewire::test(Dashboard::class)->call('fixFolderTree')->assertNotified(__('common.success'));
    }

    // ================================================================
    // DF-G03 作成フォームのスペース欄
    // ================================================================

    #[Test]
    public function the_space_options_are_limited_to_accessible_spaces(): void
    {
        $foreign = Tenant::create(['name' => 'Foreign Space']);

        $options = FolderResource::tenantOptions();

        $this->assertArrayHasKey($this->tenant->id, $options);
        $this->assertArrayNotHasKey($foreign->id, $options);
    }

    #[Test]
    public function a_folder_cannot_be_created_in_an_inaccessible_space(): void
    {
        $foreign = Tenant::create(['name' => 'Foreign Space']);

        Livewire::test(CreateFolder::class)
            ->fillForm(['title' => 'Into Foreign', 'tenant_id' => $foreign->id])
            ->call('create')
            ->assertHasFormErrors(['tenant_id']);

        $this->assertDatabaseMissing('folders', ['title' => 'Into Foreign']);
    }

    // ================================================================
    // DF-D02 列 ID の再利用
    // ================================================================

    #[Test]
    public function a_column_added_after_removing_the_last_one_does_not_reuse_its_id(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->managed->id,
            'title' => 'Columns',
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2]),
            ],
        ]);

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $define->id])
            ->call('removeColumn', 1)
            ->call('save')
            ->call('addColumn')
            ->call('save');

        $ids = collect($define->fresh()->column_define)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains(1, $ids, 'removed column id 1 was reused; stale values in ledger content would reappear');
    }

    #[Test]
    public function a_column_removed_and_added_before_saving_does_not_reuse_its_id(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->managed->id,
            'title' => 'Columns',
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2]),
            ],
        ]);

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $define->id])
            ->call('removeColumn', 1)
            ->call('addColumn')
            ->call('save');

        $ids = collect($define->fresh()->column_define)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains(1, $ids);
    }

    #[Test]
    public function the_next_column_id_never_decreases_across_saves(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->managed->id,
            'title' => 'Columns',
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2]),
            ],
        ]);
        $this->assertSame(2, $define->fresh()->next_column_id);

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $define->id])
            ->call('removeColumn', 1)
            ->call('save');

        $this->assertSame(2, $define->fresh()->next_column_id);
    }
}
