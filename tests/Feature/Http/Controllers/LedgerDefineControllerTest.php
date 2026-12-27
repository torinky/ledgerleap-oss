<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class LedgerDefineControllerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $adminUser;

    private User $writerUser;

    private User $viewerUser;

    private LedgerDefine $ledgerDefineInWritableFolder;

    private LedgerDefine $ledgerDefineInReadableFolder;

    private Folder $writableFolder;

    private Folder $readableFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        // 権限・フォルダ権限キャッシュをクリア（最優先）
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();

        // Permissions - tenant DBに作成される
        Permission::findOrCreate('view_ledger_defines', 'web');
        Permission::findOrCreate('create_ledger_defines', 'web');
        Permission::findOrCreate('update_ledger_defines', 'web');
        Permission::findOrCreate('delete_ledger_defines', 'web');

        // Roles - tenant DBに作成される
        $adminRole = Role::findOrCreate('admin', 'web')->givePermissionTo(['view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines', 'delete_ledger_defines']);
        $writerRole = Role::findOrCreate('writer', 'web')->givePermissionTo(['view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines']);
        $viewerRole = Role::findOrCreate('viewer', 'web')->givePermissionTo('view_ledger_defines');

        // 権限付与後、再度キャッシュクリア
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Users - tenant DBに作成される
        $this->adminUser = User::factory()->create()->assignRole($adminRole);
        $this->writerUser = User::factory()->create()->assignRole($writerRole);
        $this->viewerUser = User::factory()->create()->assignRole($viewerRole);

        // ユーザー作成後、各ユーザーのキャッシュをクリア
        $userService->clearUserPermissionsCache($this->adminUser);
        $userService->clearUserPermissionsCache($this->writerUser);
        $userService->clearUserPermissionsCache($this->viewerUser);

        // Folders and Permissions within tenant context
        $this->tenant->run(function () use ($adminRole, $writerRole, $viewerRole) {
            $this->writableFolder = Folder::factory()->create(['title' => 'Writable Folder']);
            $this->readableFolder = Folder::factory()->create(['title' => 'Readable Folder']);

            RoleFolderPermission::create(['role_id' => $adminRole->id, 'folder_id' => $this->writableFolder->id, 'permission' => FolderPermissionType::ADMIN, 'creator_id' => $this->adminUser->id, 'modifier_id' => $this->adminUser->id]);
            RoleFolderPermission::create(['role_id' => $adminRole->id, 'folder_id' => $this->readableFolder->id, 'permission' => FolderPermissionType::ADMIN, 'creator_id' => $this->adminUser->id, 'modifier_id' => $this->adminUser->id]);
            RoleFolderPermission::create(['role_id' => $writerRole->id, 'folder_id' => $this->writableFolder->id, 'permission' => FolderPermissionType::WRITE, 'creator_id' => $this->adminUser->id, 'modifier_id' => $this->adminUser->id]);
            RoleFolderPermission::create(['role_id' => $viewerRole->id, 'folder_id' => $this->readableFolder->id, 'permission' => FolderPermissionType::READ, 'creator_id' => $this->adminUser->id, 'modifier_id' => $this->adminUser->id]);
        });

        // フォルダ権限作成後、WritableFolderRepositoryのキャッシュをクリア
        $writableFolderRepository = app(WritableFolderRepository::class);
        $writableFolderRepository->clearAllCache($this->adminUser);
        $writableFolderRepository->clearAllCache($this->writerUser);
        $writableFolderRepository->clearAllCache($this->viewerUser);

        // Ledger Defines - tenant DBに作成される
        $this->ledgerDefineInWritableFolder = LedgerDefine::factory()->create(['folder_id' => $this->writableFolder->id]);
        $this->ledgerDefineInReadableFolder = LedgerDefine::factory()->create(['folder_id' => $this->readableFolder->id]);
    }

    // --- Test Index Action (ledgerDefine.index) ---

    public function test_admin_can_view_ledger_define_list()
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->actingAs($this->adminUser)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertOk();
    }

    public function test_writer_can_view_ledger_define_list()
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertOk();
    }

    public function test_viewer_can_view_ledger_define_list()
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->actingAs($this->viewerUser)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertOk();
    }

    // --- #670: ledger_v2 が ON のとき、旧の一覧の URL を v2 の入口へ送る ---

    public function test_v2_on_redirects_ledger_define_index_to_the_v2_entry()
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertRedirect($this->tenantRoute('ledgerV2.index'));
    }

    public function test_v2_on_redirects_folder_url_to_the_same_folder_in_v2()
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefinesByFolderId', ['folderId' => $this->writableFolder->id]))
            ->assertRedirect($this->tenantRoute('ledgerV2.byFolder', ['folderId' => $this->writableFolder->id]));
    }

    public function test_v2_on_still_checks_the_permission_before_redirecting()
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $noPerm = User::factory()->create();

        $this->actingAs($noPerm)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertForbidden();
    }

    public function test_v2_off_keeps_the_legacy_list()
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.index'))
            ->assertOk();
    }

    // --- Test Edit Action (ledgerDefine.edit) ---

    public function test_admin_can_access_edit_page_for_any_ledger_define()
    {
        $this->actingAs($this->adminUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $this->ledgerDefineInWritableFolder->id]))
            ->assertOk();

        $this->actingAs($this->adminUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $this->ledgerDefineInReadableFolder->id]))
            ->assertOk();
    }

    public function test_writer_can_access_edit_page_for_ledger_define_in_writable_folder()
    {
        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $this->ledgerDefineInWritableFolder->id]))
            ->assertOk();
    }

    public function test_edit_page_shows_description_editor_even_when_column_define_is_empty()
    {
        $emptyLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->writableFolder->id,
            'column_define' => [],
        ]);

        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $emptyLedgerDefine->id]))
            ->assertOk()
            ->assertSee(__('ledger.define.create_description'));
    }

    public function test_writer_is_forbidden_to_access_edit_page_for_ledger_define_in_non_writable_folder()
    {
        $this->actingAs($this->writerUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $this->ledgerDefineInReadableFolder->id]))
            ->assertForbidden();
    }

    public function test_viewer_is_forbidden_to_access_edit_page()
    {
        $this->actingAs($this->viewerUser)
            ->get($this->tenantRoute('ledgerDefine.edit', ['ledgerDefineId' => $this->ledgerDefineInWritableFolder->id]))
            ->assertForbidden();
    }

    // --- Test Delete Action (ledgerDefine.delete) ---

    public function test_admin_can_delete_ledger_define_in_writable_folder()
    {
        $this->actingAs($this->adminUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => $this->ledgerDefineInWritableFolder->id]))
            ->assertOk();

        $this->assertSoftDeleted('ledger_defines', ['id' => $this->ledgerDefineInWritableFolder->id]);
    }

    public function test_writer_is_forbidden_to_delete_ledger_define(): void
    {
        // writer ロールは delete_ledger_defines 権限を持たない
        $this->actingAs($this->writerUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => $this->ledgerDefineInWritableFolder->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->ledgerDefineInWritableFolder->id]);
    }

    public function test_viewer_is_forbidden_to_delete_ledger_define(): void
    {
        $this->actingAs($this->viewerUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => $this->ledgerDefineInReadableFolder->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->ledgerDefineInReadableFolder->id]);
    }

    public function test_delete_nonexistent_ledger_define_returns_404(): void
    {
        $this->actingAs($this->adminUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => 999999]))
            ->assertNotFound();
    }

    /**
     * Generate a tenant-aware route.
     */
    private function tenantRoute(string $name, array $parameters = []): string
    {
        return route($name, array_merge(['tenant' => tenant('id')], $parameters));
    }
}
