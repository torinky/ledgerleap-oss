<?php

namespace Tests\Feature\Folder;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\FolderResource\Pages\CreateFolder;
use App\Filament\Resources\FolderResource\Pages\EditFolder;
use App\Livewire\Folder\V2\FolderFormV2 as FolderForm;
use App\Livewire\LedgerDefine\Create;
use App\Livewire\LedgerDefine\Edit;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 定義とフォルダの置き場所が、利用者の段を越えない（#561）。
 *
 * 定義の作成と移動は書き込みの段、フォルダの作成、編集、移動、削除は管理の段で判定する
 * （内部の設計メモ §8、§10）。
 * 候補を絞るだけでなく、保存の側でも判定し直すことを固定する。
 *
 * 木: Root ─┬─ Managed ── ManagedChild
 *           └─ Other（権限なし）
 */
class FolderPlacementBoundaryTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $manager;

    private User $editor;

    private Role $editorRole;

    private Folder $root;

    private Folder $managed;

    private Folder $managedChild;

    private Folder $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $folderPermissions = ['view_folders', 'create_folders', 'update_folders', 'delete_folders'];
        $definePermissions = ['view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines'];
        foreach ([...$folderPermissions, ...$definePermissions] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        // Project Manager 相当: Managed の配下だけを管理する
        $managerRole = Role::findOrCreate('placement-manager', 'web')->givePermissionTo([...$folderPermissions, ...$definePermissions]);
        // Editor 相当: Managed の配下だけに書き込める。フォルダの更新の機能権限も持たせ、段の判定だけで止まることを見る
        $this->editorRole = Role::findOrCreate('placement-editor', 'web')->givePermissionTo([...$definePermissions, 'view_folders', 'update_folders']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->manager = User::factory()->create()->assignRole($managerRole);
        $this->editor = User::factory()->create()->assignRole($this->editorRole);

        $this->root = Folder::make(['title' => 'Root', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->manager->id, 'modifier_id' => $this->manager->id]);
        $this->root->saveAsRoot();
        $this->managed = Folder::make(['title' => 'Managed', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->manager->id, 'modifier_id' => $this->manager->id]);
        $this->managed->appendToNode($this->root)->save();
        $this->managedChild = Folder::make(['title' => 'ManagedChild', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->manager->id, 'modifier_id' => $this->manager->id]);
        $this->managedChild->appendToNode($this->managed)->save();
        $this->other = Folder::make(['title' => 'Other', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->manager->id, 'modifier_id' => $this->manager->id]);
        $this->other->appendToNode($this->root)->save();

        $this->grant($managerRole, $this->managed, FolderPermissionType::ADMIN);
        $this->grant($this->editorRole, $this->managed, FolderPermissionType::WRITE);

        // store() の route() にテナントのドメインが要る
        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->tenant->domains()->where('domain', 'localhost')->exists()) {
            $this->tenant->domains()->create(['domain' => 'localhost']);
        }
    }

    private function grant(Role $role, Folder $folder, FolderPermissionType $permission): void
    {
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => $permission->value,
            'modifier_id' => $this->manager->id,
        ]);
        $this->flushPermissions();
    }

    private function flushPermissions(): void
    {
        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();
    }

    private function defineIn(Folder $folder): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
            'title' => 'Placed',
            'column_define' => [new ColumnDefine((object) ['id' => 0, 'name' => 'Column 1', 'type' => 'text', 'order' => 1])],
        ]);
    }

    /** @return array{selectable: array<int, int>, disabled: array<int, int>} */
    private function splitOptions(iterable $options): array
    {
        $options = collect($options)->filter(fn ($option) => $option['id'] !== null);

        return [
            'selectable' => $options->reject(fn ($option) => $option['disabled'] ?? false)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'disabled' => $options->filter(fn ($option) => $option['disabled'] ?? false)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        ];
    }

    // ================================================================
    // 定義の作成（書き込みの段）
    // ================================================================

    #[Test]
    public function the_define_folder_candidates_are_the_writable_folders_with_their_ancestors_disabled(): void
    {
        $this->actingAs($this->editor);

        $options = $this->splitOptions(Livewire::test(Create::class)->get('folderIdNameMap'));

        $this->assertSame([$this->managed->id, $this->managedChild->id], $options['selectable']);
        $this->assertSame([$this->root->id], $options['disabled']);
    }

    #[Test]
    public function a_define_create_page_opened_on_an_unwritable_folder_selects_nothing(): void
    {
        $this->actingAs($this->editor);

        Livewire::withQueryParams(['folder_id' => $this->other->id])
            ->test(Create::class)
            ->assertSet('parentFolderId', null);
    }

    #[Test]
    public function a_define_cannot_be_created_in_an_unwritable_folder(): void
    {
        $this->actingAs($this->editor);

        Livewire::test(Create::class)
            ->set('title', 'Into Other')
            ->set('parentFolderId', $this->other->id)
            ->call('store')
            ->assertHasErrors('parentFolderId');

        $this->assertDatabaseMissing('ledger_defines', ['title' => 'Into Other']);
    }

    #[Test]
    public function a_define_can_be_created_in_a_writable_folder(): void
    {
        $this->actingAs($this->editor);

        try {
            Livewire::test(Create::class)
                ->set('title', 'Into Child')
                ->set('parentFolderId', $this->managedChild->id)
                ->call('store');
        } catch (\Exception $e) {
            // route() のテナントの束縛の問題は無視（CreateTest と同じ）
        }

        $this->assertDatabaseHas('ledger_defines', ['title' => 'Into Child', 'folder_id' => $this->managedChild->id]);
    }

    // ================================================================
    // 定義の編集（移す元と移す先の両方に書き込みの段）
    // ================================================================

    private function editComponent(LedgerDefine $define)
    {
        return Livewire::test(Edit::class, ['ledgerDefineId' => $define->id]);
    }

    #[Test]
    public function a_define_cannot_be_moved_to_an_unwritable_folder(): void
    {
        $this->actingAs($this->editor);
        $define = $this->defineIn($this->managed);

        $this->editComponent($define)
            ->set('parentFolderId', $this->other->id)
            ->call('store')
            ->assertHasErrors('parentFolderId');

        $this->assertSame($this->managed->id, $define->fresh()->folder_id);
    }

    #[Test]
    public function a_define_can_be_moved_between_writable_folders(): void
    {
        $this->actingAs($this->editor);
        $define = $this->defineIn($this->managed);

        $this->editComponent($define)
            ->set('parentFolderId', $this->managedChild->id)
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame($this->managedChild->id, $define->fresh()->folder_id);
    }

    #[Test]
    public function a_define_in_an_unwritable_folder_cannot_be_saved_from_an_open_page(): void
    {
        $this->actingAs($this->editor);
        $define = $this->defineIn($this->other);

        $this->editComponent($define)
            ->set('title', 'Renamed')
            ->call('store')
            ->assertForbidden();

        $this->assertSame('Placed', $define->fresh()->title);
    }

    #[Test]
    public function the_column_editor_rechecks_write_permission_on_every_write(): void
    {
        $this->actingAs($this->editor);
        $define = $this->defineIn($this->managed);
        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $define->id]);

        // 画面を開いたあとで書き込みの権限が外れた
        RoleFolderPermission::query()->where('role_id', $this->editorRole->id)->delete();
        $this->flushPermissions();

        $component->call('addColumn')->assertForbidden();
        $this->assertCount(1, $define->fresh()->column_define);
    }

    // ================================================================
    // フォルダ（管理の段）
    // ================================================================

    #[Test]
    public function the_parent_candidates_are_the_manageable_folders_without_a_root_choice(): void
    {
        $this->actingAs($this->manager);

        $component = Livewire::test(FolderForm::class, ['tenantId' => $this->tenant->id]);
        $options = $this->splitOptions($component->get('availableParentFolders'));

        $this->assertSame([$this->managed->id, $this->managedChild->id], $options['selectable']);
        $this->assertSame([$this->root->id], $options['disabled']);
        $this->assertFalse(collect($component->get('availableParentFolders'))->contains(fn ($option) => $option['id'] === null));
        // 既定の親（ルート）は管理できないので、選ばずに開く
        $component->assertSet('parentId', null);
    }

    #[Test]
    public function a_folder_cannot_be_created_under_an_unmanaged_parent(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(FolderForm::class, ['tenantId' => $this->tenant->id])
            ->set('parentId', $this->other->id)
            ->set('title', 'Under Other')
            ->call('save')
            ->assertHasErrors('parentId');

        $this->assertDatabaseMissing('folders', ['title' => 'Under Other']);
    }

    #[Test]
    public function a_folder_can_be_created_under_a_managed_parent(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(FolderForm::class, ['tenantId' => $this->tenant->id])
            ->set('parentId', $this->managedChild->id)
            ->set('title', 'Under Child')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('folders', ['title' => 'Under Child', 'parent_id' => $this->managedChild->id]);
    }

    #[Test]
    public function a_folder_cannot_be_moved_under_an_unmanaged_parent(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(FolderForm::class, ['folderId' => $this->managedChild->id, 'tenantId' => $this->tenant->id])
            ->set('parentId', $this->other->id)
            ->call('save')
            ->assertHasErrors('parentId');

        $this->assertSame($this->managed->id, $this->managedChild->fresh()->parent_id);
    }

    #[Test]
    public function a_managed_folder_keeps_its_unmanaged_parent_when_saved_in_place(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(FolderForm::class, ['folderId' => $this->managed->id, 'tenantId' => $this->tenant->id])
            ->set('title', 'Managed Renamed')
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $this->managed->fresh();
        $this->assertSame('Managed Renamed', $fresh->title);
        $this->assertSame($this->root->id, $fresh->parent_id);
    }

    #[Test]
    public function editing_a_folder_needs_the_manage_level_not_write(): void
    {
        $this->actingAs($this->editor);

        Livewire::test(FolderForm::class, ['folderId' => $this->managed->id, 'tenantId' => $this->tenant->id])
            ->assertForbidden();
    }

    #[Test]
    public function the_folder_id_and_mode_cannot_be_changed_from_the_client(): void
    {
        $this->actingAs($this->manager);
        $component = Livewire::test(FolderForm::class, ['folderId' => $this->managedChild->id, 'tenantId' => $this->tenant->id]);

        foreach (['folderId' => $this->other->id, 'isCreating' => true] as $property => $value) {
            try {
                $component->set($property, $value);
                $this->fail("{$property} は書き換えられてはならない");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function a_folder_cannot_be_deleted_without_the_delete_permission(): void
    {
        $this->manager->roles->first()->revokePermissionTo('delete_folders');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->flushPermissions();
        $this->actingAs($this->manager->fresh());

        Livewire::test(FolderForm::class, ['folderId' => $this->managedChild->id, 'tenantId' => $this->tenant->id])
            ->call('deleteFolder');

        $this->assertNotSoftDeleted('folders', ['id' => $this->managedChild->id]);
    }

    // ================================================================
    // Filament の FolderResource
    // ================================================================

    #[Test]
    public function the_filament_parent_tree_disables_unmanaged_folders(): void
    {
        $this->actingAs($this->manager);

        $disabled = FolderResource::unselectableParentIds($this->tenant->id, null);
        sort($disabled);

        $this->assertSame([$this->root->id, $this->other->id], $disabled);
    }

    #[Test]
    public function the_filament_create_page_does_not_save_a_folder_under_an_unmanaged_parent(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(CreateFolder::class)
            ->fillForm(['title' => 'Filament Under Other', 'tenant_id' => $this->tenant->id, 'parent_id' => $this->other->id])
            ->call('create')
            ->assertHasFormErrors(['parent_id']);
        $this->assertDatabaseMissing('folders', ['title' => 'Filament Under Other']);

        // 親を空にしても、ルートに作れない（フォルダが既にある）
        Livewire::test(CreateFolder::class)
            ->fillForm(['title' => 'Filament Rootless', 'tenant_id' => $this->tenant->id, 'parent_id' => null])
            ->call('create')
            ->assertHasFormErrors(['parent_id']);
        $this->assertDatabaseMissing('folders', ['title' => 'Filament Rootless']);

        Livewire::test(CreateFolder::class)
            ->fillForm(['title' => 'Filament Under Child', 'tenant_id' => $this->tenant->id, 'parent_id' => $this->managedChild->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('folders', ['title' => 'Filament Under Child', 'parent_id' => $this->managedChild->id]);
    }

    #[Test]
    public function the_filament_edit_page_does_not_move_a_folder_to_the_root_or_under_an_unmanaged_parent(): void
    {
        $this->actingAs($this->manager);

        foreach ([null, $this->other->id] as $parentId) {
            Livewire::test(EditFolder::class, ['record' => $this->managedChild->getRouteKey()])
                ->fillForm(['parent_id' => $parentId])
                ->call('save')
                ->assertHasFormErrors(['parent_id']);
            $this->assertSame($this->managed->id, $this->managedChild->fresh()->parent_id);
        }
    }

    #[Test]
    public function the_candidate_permission_check_agrees_with_the_policy_check(): void
    {
        $folders = Folder::orderBy('_lft')->get();
        $userService = app(UserService::class);

        foreach ([$this->manager, $this->editor] as $user) {
            foreach ([FolderPermissionType::WRITE, FolderPermissionType::ADMIN] as $permission) {
                $expected = $folders->filter(fn (Folder $folder) => $userService->hasFolderPermission($user, $folder, $permission))->pluck('id')->values()->all();
                $this->assertSame($expected, $userService->folderIdsWithPermission($user, $folders, $permission));
            }
        }
    }

    #[Test]
    public function the_filament_form_rejects_an_unmanaged_parent_and_an_unrooted_folder(): void
    {
        $this->actingAs($this->manager);

        $this->assertFalse(FolderResource::canPlaceUnder($this->tenant->id, $this->other->id, null));
        $this->assertFalse(FolderResource::canPlaceUnder($this->tenant->id, null, null));
        $this->assertTrue(FolderResource::canPlaceUnder($this->tenant->id, $this->managedChild->id, null));
        // 移動: 今の親のままなら通り、管理できない親へは移せない
        $this->assertTrue(FolderResource::canPlaceUnder($this->tenant->id, $this->root->id, $this->managed));
        $this->assertFalse(FolderResource::canPlaceUnder($this->tenant->id, $this->other->id, $this->managedChild));
    }
}
