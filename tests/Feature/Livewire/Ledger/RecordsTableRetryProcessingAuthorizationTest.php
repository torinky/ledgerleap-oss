<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\RecordsTable;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 一覧からの添付の再処理が、対象の記録への更新権限を確かめることを検証する（#632）。
 */
#[CoversClass(RecordsTable::class)]
class RecordsTableRetryProcessingAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected Folder $ownFolder;

    protected Folder $otherFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ownFolder = Folder::factory()->create(['parent_id' => null]);
        $this->otherFolder = Folder::factory()->create(['parent_id' => null]);
    }

    private function grant(FolderPermissionType $type, bool $withUpdate = true): void
    {
        $role = Role::findOrCreate('retry-test-role', 'web');
        foreach (array_filter(['view_ledgers', $withUpdate ? 'update_ledgers' : null]) as $name) {
            Permission::findOrCreate($name, 'web');
            $role->givePermissionTo($name);
        }
        $this->user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->ownFolder->id,
            'permission' => $type,
            'modifier_id' => $this->user->id,
        ]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function failedFileIn(Folder $folder): AttachedFile
    {
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id]);

        return AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'status' => AttachedFileStatus::PROCESSING_FAILED,
            'retry_count' => 0,
        ]);
    }

    private function retry(AttachedFile $file)
    {
        return Livewire::test(RecordsTable::class, [
            'currentFolderId' => $this->ownFolder->id,
            'selectedFolderIds' => [$this->ownFolder->id],
            'selectedLedgerDefineIds' => [],
        ])->call('retryProcessing', $file->id);
    }

    #[Test]
    public function 書き込めないフォルダの添付は再処理できない(): void
    {
        $this->grant(FolderPermissionType::WRITE);
        $file = $this->failedFileIn($this->otherFolder);

        $this->retry($file)->assertDispatched('toast', type: 'error');

        $this->assertSame(0, (int) $file->fresh()->retry_count);
        $this->assertSame(AttachedFileStatus::PROCESSING_FAILED, $file->fresh()->status);
    }

    #[Test]
    public function 読み取りだけのフォルダの添付は再処理できない(): void
    {
        $this->grant(FolderPermissionType::READ);
        $file = $this->failedFileIn($this->ownFolder);

        $this->retry($file)->assertDispatched('toast', type: 'error');

        $this->assertSame(0, (int) $file->fresh()->retry_count);
    }

    #[Test]
    public function 書き込めるフォルダの添付は再処理できる(): void
    {
        $this->grant(FolderPermissionType::WRITE);
        $file = $this->failedFileIn($this->ownFolder);

        $this->retry($file)->assertDispatched('toast', type: 'success');

        $this->assertSame(1, (int) $file->fresh()->retry_count);
    }
}
