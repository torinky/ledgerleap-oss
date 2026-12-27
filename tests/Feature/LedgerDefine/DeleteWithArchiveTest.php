<?php

namespace Tests\Feature\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Jobs\Ledger\ArchiveLedgersForDefineJob;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * 台帳定義の削除がアーカイブ経由になったことの統合テスト（IMP-12 / #438）。
 *
 * ledgers を作成・削除するため DatabaseMigrationsOnce を使う。
 */
#[Group('database-migrations')]
class DeleteWithArchiveTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    private User $adminUser;

    private User $writerUser;

    private Role $adminRole;

    private Folder $writableFolder;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('delete_ledger_defines', 'web');

        $this->adminRole = Role::findOrCreate('imp12-admin', 'web')->givePermissionTo('delete_ledger_defines');
        $writerRole = Role::findOrCreate('imp12-writer', 'web');

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->adminUser = User::factory()->create()->assignRole($this->adminRole);
        $this->writerUser = User::factory()->create()->assignRole($writerRole);

        $this->writableFolder = Folder::factory()->create(['tenant_id' => $this->tenant->id]);

        RoleFolderPermission::create([
            'role_id' => $this->adminRole->id,
            'folder_id' => $this->writableFolder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $this->adminUser->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $writerRole->id,
            'folder_id' => $this->writableFolder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->adminUser->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->writableFolder->id,
        ]);
    }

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

    private function tenantRoute(string $name, array $parameters = []): string
    {
        return route($name, array_merge(['tenant' => $this->tenant->id], $parameters));
    }

    #[Test]
    public function 定義削除で全レコードがアーカイブされる(): void
    {
        $ledgers = Ledger::factory()->count(3)->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $this->actingAs($this->adminUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => $this->ledgerDefine->id]))
            ->assertOk();

        $this->assertSoftDeleted('ledger_defines', ['id' => $this->ledgerDefine->id]);

        Queue::assertPushed(ArchiveLedgersForDefineJob::class, function (ArchiveLedgersForDefineJob $job) {
            return $job->ledgerDefineId === $this->ledgerDefine->id;
        });

        // Queue::fake() はジョブを実行しないため、ここで手動で走らせる。
        // handle() の依存はコンテナに解決させる（署名変更に追随させないため）。
        app()->call([new ArchiveLedgersForDefineJob($this->ledgerDefine->id), 'handle']);

        foreach ($ledgers as $ledger) {
            $this->assertDatabaseHas('ledger_deletions', [
                'ledger_id' => $ledger->id,
                'ledger_define_id' => $this->ledgerDefine->id,
                'deleted_reason' => 'define_cascade',
            ]);
        }
        $this->assertDatabaseCount('ledger_deletions', 3);
    }

    #[Test]
    public function 中断後の再実行では残りだけがアーカイブされる(): void
    {
        $ledgers = Ledger::factory()->count(3)->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $this->ledgerDefine->delete();

        // 1 件だけ処理したところでジョブが中断した状態を模す。
        // chunkById は毎回 ledgers を引き直すため、既に消えた行は次の実行の対象に入らない
        // （設計書 §2.7 / 計画書 §2.7）。
        app(LedgerArchiveService::class)->archiveAndDelete($ledgers[0], 'define_cascade');
        $this->assertDatabaseCount('ledger_deletions', 1);
        $this->assertDatabaseHas('ledgers', ['id' => $ledgers[1]->id]);
        $this->assertDatabaseHas('ledgers', ['id' => $ledgers[2]->id]);

        // 再実行。既に消えた 1 件目は対象に入らず、残り 2 件だけが処理される。
        app()->call([new ArchiveLedgersForDefineJob($this->ledgerDefine->id), 'handle']);

        foreach ($ledgers as $ledger) {
            $this->assertDatabaseMissing('ledgers', ['id' => $ledger->id]);
            // 1 件ずつちょうど 1 行だけアーカイブされていること。
            // chunkById が既に消えた 1 件目を再訪しても二重に処理されない。
            $this->assertSame(
                1,
                DB::table('ledger_deletions')->where('ledger_id', $ledger->id)->count(),
                "ledger_id={$ledger->id} のアーカイブ行が重複、または欠落している"
            );
        }
        $this->assertDatabaseCount('ledger_deletions', 3);
    }

    #[Test]
    public function 権限がないと削除できない(): void
    {
        $this->actingAs($this->writerUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => $this->ledgerDefine->id]))
            ->assertForbidden();

        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->ledgerDefine->id]);
        Queue::assertNotPushed(ArchiveLedgersForDefineJob::class);
    }

    #[Test]
    public function 存在しない定義idは404(): void
    {
        $this->actingAs($this->adminUser)
            ->delete($this->tenantRoute('ledgerDefine.delete', ['ledgerDefineId' => 999999]))
            ->assertNotFound();
    }
}
