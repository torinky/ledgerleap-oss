<?php

namespace Tests\Feature\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の書き換え・削除の経路が、権限と テナントの境界を越えない。
 *
 * PUT /ledgerDefine/{id} には認可が無く、Viewer でも本文の id で台帳定義の
 * 列定義・タイトル・置き場所を上書きできた。画面は使っていないため経路ごと外した。
 * 削除は authorize('delete') が守るので、フォルダの書き込み権限の枝と他テナントも固定する。
 */
class LedgerDefineWriteBoundaryTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $viewer;

    private User $readOnlyEditor;

    private User $userB;

    private Folder $folder;

    private Folder $otherFolder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenantA = $this->getTenant();
        $this->tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['view_ledger_defines', 'update_ledger_defines', 'delete_ledger_defines'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $viewerRole = Role::findOrCreate('viewer', 'web')->givePermissionTo('view_ledger_defines');
        // 定義の更新・削除の権限は持つが、対象フォルダには READ しか無い Editor。
        $editorRole = Role::findOrCreate('read-only-editor', 'web')
            ->givePermissionTo(['view_ledger_defines', 'update_ledger_defines', 'delete_ledger_defines']);
        $roleB = Role::findOrCreate('tenant-b-editor', 'web')
            ->givePermissionTo(['view_ledger_defines', 'update_ledger_defines', 'delete_ledger_defines']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->viewer = User::factory()->create()->assignRole($viewerRole);
        $this->readOnlyEditor = User::factory()->create()->assignRole($editorRole);
        $this->userB = User::factory()->create()->assignRole($roleB);

        $this->tenantA->run(function () use ($viewerRole, $editorRole): void {
            $this->folder = Folder::factory()->create(['title' => 'A folder']);
            $this->otherFolder = Folder::factory()->create(['title' => 'A other folder']);
            foreach ([$viewerRole, $editorRole] as $role) {
                RoleFolderPermission::create([
                    'role_id' => $role->id,
                    'folder_id' => $this->folder->id,
                    'permission' => FolderPermissionType::READ,
                    'modifier_id' => $this->viewer->id,
                ]);
            }
            $this->define = LedgerDefine::factory()->create([
                'folder_id' => $this->folder->id,
                'title' => 'ORIGINAL',
                'column_define' => [['id' => 1, 'name' => 'keep', 'order' => 1, 'type' => 'text']],
            ]);
        });

        $this->tenantB->run(function () use ($roleB): void {
            $folderB = Folder::factory()->create(['title' => 'B folder']);
            RoleFolderPermission::create([
                'role_id' => $roleB->id,
                'folder_id' => $folderB->id,
                'permission' => FolderPermissionType::ADMIN,
                'modifier_id' => $this->userB->id,
            ]);
        });

        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        foreach ([$this->viewer, $this->readOnlyEditor, $this->userB] as $user) {
            app(WritableFolderRepository::class)->clearAllCache($user);
        }
    }

    #[Test]
    public function the_put_route_for_ledger_define_update_no_longer_exists(): void
    {
        $this->assertFalse(Route::has('ledgerDefine.update'));
    }

    #[Test]
    public function the_post_route_for_ledger_define_store_no_longer_exists(): void
    {
        $this->assertFalse(Route::has('ledgerDefine.store'));

        // 同じ URL に GET の経路（作成の画面）が残るので、POST は 405。404 のこともある。どちらも画面が書く経路ではない。
        $before = LedgerDefine::query()->count();
        $response = $this->actingAs($this->readOnlyEditor)->post('/'.$this->tenantA->id.'/ledgerDefine/create', ['title' => 'NEW', 'folder_id' => $this->folder->id]);
        $this->assertContains($response->getStatusCode(), [404, 405]);
        $this->assertSame($before, LedgerDefine::query()->count());
    }

    #[Test]
    public function a_viewer_and_a_read_only_editor_cannot_overwrite_a_ledger_define_with_put(): void
    {
        foreach ([$this->viewer, $this->readOnlyEditor] as $user) {
            $response = $this->actingAs($user)->put(
                '/'.$this->tenantA->id.'/ledgerDefine/'.$this->define->id,
                ['id' => $this->define->id, 'title' => 'HACKED', 'folder_id' => $this->otherFolder->id, 'column_define' => []],
            );
            $this->assertContains($response->getStatusCode(), [403, 404, 405]);
        }
        $this->tenantA->run(function (): void {
            $fresh = LedgerDefine::findOrFail($this->define->id);
            $this->assertSame('ORIGINAL', $fresh->title);
            $this->assertSame($this->folder->id, $fresh->folder_id);
            $this->assertCount(1, $fresh->column_define);
        });
    }

    #[Test]
    public function an_editor_without_write_permission_on_the_folder_cannot_delete_a_ledger_define(): void
    {
        $this->actingAs($this->readOnlyEditor)
            ->delete(route('ledgerDefine.delete', ['tenant' => $this->tenantA, 'ledgerDefineId' => $this->define->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->define->id]);
    }

    #[Test]
    public function a_viewer_cannot_delete_a_ledger_define(): void
    {
        $this->actingAs($this->viewer)
            ->delete(route('ledgerDefine.delete', ['tenant' => $this->tenantA, 'ledgerDefineId' => $this->define->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->define->id]);
    }

    #[Test]
    public function a_user_of_another_tenant_cannot_delete_a_ledger_define_through_either_tenant_path(): void
    {
        // 自分のテナントのパスで他テナントの ID を指す。テナント DB が別なので記録は見つからない。
        $this->actingAs($this->userB)
            ->delete(route('ledgerDefine.delete', ['tenant' => $this->tenantB, 'ledgerDefineId' => $this->define->id]))
            ->assertNotFound();

        // 他テナントのパスそのものは、テナントの境界のミドルウェアが止める。
        $this->actingAs($this->userB)
            ->delete(route('ledgerDefine.delete', ['tenant' => $this->tenantA, 'ledgerDefineId' => $this->define->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->define->id]);
    }
}
