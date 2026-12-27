<?php

namespace Tests\Feature\Ledger;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * IMP-12 完了条件 5 の検証: 定義の論理削除からレコードのアーカイブ物理削除までの
 * キュー待機時間帯（設計書 §2.7 / 計画書 §7 リスク）に、権限を持つ利用者へ
 * 全文検索経由でレコードが見えてしまわないことを確かめる。
 *
 * `LedgerService::searchLedgersForApi()` は `whereHas('define.folder', ...)` を通すため、
 * define が論理削除されると `SoftDeletingScope` により自動的に除外される
 * （define 自体のスキーマは変更していない）。
 */
#[Group('database-migrations')]
class DeletionQueueWindowSearchVisibilityTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return [
            'ledgers',
            'ledger_diffs',
            'ledger_deletions',
            'ledger_chunks',
            'attached_files',
            'activity_log',
            'taggables',
            'tags',
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    #[Test]
    public function 定義が論理削除された直後はアーカイブジョブが未実行でも検索に出ない(): void
    {
        Queue::fake();
        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('imp12-reader', 'web')->givePermissionTo('view_ledgers');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create()->assignRole($role);

        $folder = Folder::factory()->create(['tenant_id' => $this->tenant->id]);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $user->id,
        ]);

        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
        ]);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => [0 => 'QueueWindowKeyword999'],
        ]);

        // 権限がある状態でまず検索にヒットすることを確かめる（前提の確認）。
        $service = app(LedgerService::class);
        $before = $service->searchLedgersForApi($user, ['q' => 'QueueWindowKeyword999']);
        $this->assertSame(1, $before['total']);

        // 定義だけを論理削除する。UpdateController::delete() 同様、
        // レコードのアーカイブ・物理削除はまだキューに積まれただけで実行していない。
        $define->delete();
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);

        $after = $service->searchLedgersForApi($user, ['q' => 'QueueWindowKeyword999']);
        $this->assertSame(0, $after['total'], '定義削除直後、アーカイブジョブ未実行の台帳が全文検索に出てはならない');
    }
}
