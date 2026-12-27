<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Livewire\Ledger\Import;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Livewire\Ledger\Import テスト（#498 §3 スプリント 3）。
 *
 * 画面は埋め込みで使われ、テストではページのルートを引き継がないため、定義の ID を mount の引数で渡す。
 * 権限ごとのモードの可否は ImportAuthorizationTest（#499）で確かめる。
 */
#[CoversClass(Import::class)]
class ImportTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /**
     * #498: LedgerImport は ShouldQueue + WithChunkReading のため、Excel::import() のチャンクの
     * ジョブはキュー経由で collection() を呼ぶ。既定の Queue::fake() だと実行されず 1 行も
     * 書かれないため、実キュー（QUEUE_CONNECTION=sync）で走らせる。RAG は .env.testing で無効。
     */
    protected bool $fakeQueue = false;

    protected User $user;

    protected Folder $folder;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'Import Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);

        Permission::findOrCreate('create_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        $role = Role::findOrCreate('import-test-role', 'web');
        $role->givePermissionTo(['create_ledgers', 'update_ledgers']);
        $this->user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', $body);
    }

    // ================================================================
    // render / 初期状態
    // ================================================================

    #[Test]
    public function component_renders_with_ledger_define(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertStatus(200);
    }

    #[Test]
    public function initial_state_is_not_importing(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('importing', false)
            ->assertSet('importFinished', false)
            ->assertSet('currentRunId', null)
            ->assertSet('runStatus', null);
    }

    #[Test]
    public function update_import_progress_sets_import_mode_default(): void
    {
        $component = Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id]);

        $this->assertEquals(LedgerImport::MODE_UPDATE, $component->get('importMode'));
    }

    // ================================================================
    // 画面を開き直したときの状態復元（#498 §3）
    // ================================================================

    #[Test]
    public function 画面を開き直すとこの定義の最新の取り込みの状態が分かる(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('currentRunId', $run->id)
            ->assertSet('runStatus', 'running')
            ->assertSet('importing', true)
            ->assertSet('importFinished', false);
    }

    #[Test]
    public function 進行中の定義では新しく取り込みを始められない(): void
    {
        LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"\",\"v\"\n"))
            ->call('importExcelCSV')
            ->assertHasErrors('importFile');

        $this->assertSame(0, Ledger::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 失敗した取り込みは画面にエラーの概要を出す(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::FAILED,
            'error' => 'ダミーの失敗理由',
            'finished_at' => now(),
        ]);

        // 失敗の結果はモーダルの 3 段目に出す（#498 §3 スプリント 3b 設計 3）。
        // 入口のボタンは新しい取り込みを 1 段目から始めるため、失敗の結果は通知のリンク
        // （openImportRun）から開く。一覧の面には積まない。
        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('currentRunId', $run->id)
            ->assertSet('runStatus', 'failed')
            ->assertSet('importFinished', true)
            ->assertSet('importing', false)
            ->assertSet('runError', 'ダミーの失敗理由')
            ->assertSet('step', 3)
            ->assertSee('ダミーの失敗理由');
    }

    #[Test]
    public function 完了した取り込みは分類ごとの結果件数を出す(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::COMPLETED,
            'result' => ['created' => 3, 'updated' => 2, 'rejected' => 1, 'unchanged' => 4],
            'finished_at' => now(),
        ]);

        $component = Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('currentRunId', $run->id)
            ->assertSet('runStatus', 'completed')
            ->assertSet('importFinished', true)
            ->assertSet('rejectedRows', 1);

        $this->assertSame(['created' => 3, 'updated' => 2, 'rejected' => 1, 'unchanged' => 4], $component->get('runResult'));
    }

    // ================================================================
    // 承認済みレコードの値の書き換えの確認（#498 §2.4、§3）
    // ================================================================

    #[Test]
    public function 承認済みの値書き換えが無ければ確認なしで取り込める(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => ''],
            'status' => WorkflowStatus::APPROVED,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"FILLED\"\n"))
            ->call('importExcelCSV')
            ->assertHasNoErrors();

        $this->assertSame('FILLED', $existing->fresh()->content[0]);
    }

    #[Test]
    public function 承認済みの値書き換えは確認するまで取り込まない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::APPROVED,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"NEW\"\n"))
            ->call('importExcelCSV')
            ->assertHasErrors('approvedValueChangeAcknowledged');

        $this->assertSame('OLD', $existing->fresh()->content[0]);
    }

    #[Test]
    public function 承認済みの値書き換えは確認すれば取り込める(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::APPROVED,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"NEW\"\n"))
            ->set('approvedValueChangeAcknowledged', true)
            ->call('importExcelCSV')
            ->assertHasNoErrors();

        $this->assertSame('NEW', $existing->fresh()->content[0]);
    }

    #[Test]
    public function ファイルを変えると承認済みの確認は取り消される(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::APPROVED,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"NEW\"\n"))
            ->set('approvedValueChangeAcknowledged', true)
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"NEW2\"\n"))
            ->assertSet('approvedValueChangeAcknowledged', false);
    }

    // ================================================================
    // CSV 内の ID 重複（#498 §3）
    // ================================================================

    #[Test]
    public function 重複するidを含むcsvは点検で件数を示す(): void
    {
        $existing = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $component = Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv(
                "\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"A\"\n\"{$existing->id}\",\"B\"\n"
            ));

        $this->assertSame(1, $component->get('preflight')['counts']['duplicate_id']);
    }

    #[Test]
    public function 重複するidを含むcsvは取り込めない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE'],
            'version' => 1,
        ]);
        $originalVersion = $existing->version;

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv(
                "\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"A\"\n\"{$existing->id}\",\"B\"\n"
            ))
            ->call('importExcelCSV')
            ->assertHasErrors('importFile');

        // 重複を含む CSV は取り込ませないため、何も書き込まれない（#498 §3）。
        $existing->refresh();
        $this->assertSame('BEFORE', $existing->content[0]);
        $this->assertSame($originalVersion, $existing->version);
    }
}
