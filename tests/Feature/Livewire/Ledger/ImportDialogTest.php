<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\Import;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * CSV 取り込みの入口とモーダルの段の遷移を検証する（#498 §3 スプリント 3b）。
 *
 * 権限ごとのモードの可否は ImportAuthorizationTest（#499）、確認のゲートは ImportTest が持つ。
 * ここは入口のボタン、モーダルを開く導線、3 段の移動、履歴タブ、旧 URL のリダイレクトを見る。
 */
#[CoversClass(Import::class)]
class ImportDialogTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /** LedgerImport は ShouldQueue のため、取り込みの実行は実キュー（sync）で流す。 */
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
            'title' => 'Import Dialog Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'title' => 'Dialog Define',
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $this->grant(['create_ledgers', 'update_ledgers', 'delete_ledgers']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function grant(array $permissions, FolderPermissionType $folderPermission = FolderPermissionType::WRITE): void
    {
        $role = Role::findOrCreate('import-dialog-role', 'web');
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $role->givePermissionTo($permission);
        }
        $this->user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => $folderPermission,
            'modifier_id' => $this->user->id,
        ]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function csv(string $body = "\"[[[id]]]\",\"test_field\"\n\"\",\"v\"\n"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', $body);
    }

    private function completedRun(array $overrides = []): LedgerImportRun
    {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'dialog.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::COMPLETED,
            'result' => ['created' => 1, 'updated' => 2, 'unchanged' => 3, 'rejected' => 0],
            'started_at' => now()->subMinutes(3),
            'finished_at' => now(),
        ], $overrides));
    }

    #[Test]
    public function 入口のボタンを出す(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertStatus(200)
            ->assertSee(__('ledger.import_entry.button'));
    }

    #[Test]
    public function 権限が無ければ取り込みの入口を開けない(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertForbidden();
    }

    #[Test]
    public function ファイルを選ぶまで点検の段へ進めない(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSet('showModal', true)
            ->assertSet('step', 1)
            ->call('goToPreflightStep')
            ->assertSet('step', 1)
            ->set('importFile', $this->csv())
            ->call('goToPreflightStep')
            ->assertSet('step', 2)
            ->call('backToFileStep')
            ->assertSet('step', 1);
    }

    #[Test]
    public function ファイルを選び直すと点検と確認を捨てる(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->set('ownerChangeAcknowledged', true)
            ->set('approvedValueChangeAcknowledged', true)
            ->set('step', 2)
            ->call('resetFile')
            ->assertSet('importFile', null)
            ->assertSet('preflight', [])
            ->assertSet('ownerChangeAcknowledged', false)
            ->assertSet('approvedValueChangeAcknowledged', false)
            ->assertSet('step', 1);
    }

    #[Test]
    public function 取り込みを始めると進行の段へ進み結果まで出る(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->call('importExcelCSV')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            // チャンクは sync で走り、締めのジョブは redis-long-running に載るため、
            // この時点では進行中のまま。完了の検知は別のテスト（トースト・通知）が見る。
            ->assertSet('runStatus', LedgerImportStatus::RUNNING->value)
            ->assertSet('importing', true);

        // 進行の段へ進むだけでなく、実際に行が書かれたことまで見る。
        $this->assertSame(1, Ledger::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 入口は新しい取り込みを1段目から開く(): void
    {
        $this->completedRun();

        // 終わった取り込みがあっても、入口のボタンは新しい取り込みを 1 段目から始める。
        // 直近の状態は持ったままだが、結果の段は通知のリンクから開く（#498 §3 スプリント 3b 設計 2、5）。
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSet('showModal', true)
            ->assertSet('step', 1)
            ->assertSet('runStatus', LedgerImportStatus::COMPLETED->value);
    }

    #[Test]
    public function 進行中の入口は進行の段を開く(): void
    {
        LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'running.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSet('step', 3);
    }

    #[Test]
    public function 進行中は別のcsvへ進めない(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'running.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        // 同じ台帳への取り込みは同時に 1 つまで（§2.7）。進行中は状態を戻さず、次の取り込みへ進めない。
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('importing', true)
            ->call('startAnother')
            ->assertSet('importing', true)
            ->assertSet('currentRunId', $run->id);
    }

    #[Test]
    public function 取り込みの作成は定義ごとに排他される(): void
    {
        // 他の要求がロックを保持している間は作らない（存在の確認と作成の間を直列化する）。
        $lock = Cache::lock("ledger-import:{$this->ledgerDefine->id}", 30);
        $this->assertTrue($lock->get());

        try {
            Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
                ->set('importFile', $this->csv())
                ->call('importExcelCSV')
                ->assertHasErrors('importFile');

            $this->assertSame(0, LedgerImportRun::count());
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function 鍵だけが残っているときは進行中とは別の文言で断る(): void
    {
        // 取り込みは無いのに鍵が取れない（添付のコマンドの実行中、または強制終了で鍵が残った）。
        $lock = Cache::lock("ledger-import:{$this->ledgerDefine->id}", 30);
        $this->assertTrue($lock->get());

        try {
            Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
                ->set('importFile', $this->csv())
                ->call('importExcelCSV')
                ->assertHasErrors('importFile')
                ->assertSee(__('ledger.import_preflight.busy_by_lock'))
                ->assertDontSee(__('ledger.import_preflight.already_running'));
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function 進行中の取り込みがあるときは進行中の文言で断る(): void
    {
        $this->completedRun(['status' => LedgerImportStatus::RUNNING, 'result' => null]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->call('importExcelCSV')
            ->assertHasErrors('importFile')
            ->assertSee(__('ledger.import_preflight.already_running'))
            ->assertDontSee(__('ledger.import_preflight.busy_by_lock'));
    }

    #[Test]
    public function 結果の段から別のcsvへ進める(): void
    {
        $run = $this->completedRun();

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('step', 3)
            ->call('startAnother')
            ->assertSet('step', 1)
            ->assertSet('currentRunId', null)
            ->assertSet('importFinished', false);
    }

    #[Test]
    public function 点検は作成中へ戻る件数を出す(): void
    {
        $define = LedgerDefine::factory()->create([
            'title' => 'Workflow Define',
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => true,
        ]);
        $draft = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::DRAFT,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $define->id])
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$draft->id}\",\"NEW\"\n"))
            ->assertSet('preflight.counts.updated', 1)
            ->assertSet('preflight.counts.returns_to_draft', 1);
    }

    #[Test]
    public function 履歴タブはこの定義の直近の取り込みを出す(): void
    {
        $run = $this->completedRun();

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('switchTab', 'history')
            ->assertSet('activeTab', 'history')
            ->assertSee(__('ledger.import_history.mode.overwrite'))
            ->assertSee(__('ledger.import_history.status.completed'))
            ->assertSee($this->user->name)
            ->assertSeeHtml('import-history-'.$run->id);
    }

    #[Test]
    public function 添付待ちのある取り込みは履歴と結果の段に取り込みの番号を出す(): void
    {
        $run = $this->completedRun([
            'result' => ['created' => 1, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0, 'attachment_pending' => 2],
        ]);
        $number = __('ledger.import_attach.import_number', ['id' => $run->id]);
        // 件数は今の残り（ledger_import_attachments）で数える。
        LedgerImportAttachment::create([
            'tenant_id' => $this->tenant->id,
            'ledger_import_id' => $run->id,
            'ledger_id' => 1,
            'column_id' => 0,
            'filename' => 'left.pdf',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'attached_file_id' => 0,
        ]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('switchTab', 'history')
            ->assertSee($number);

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee(__('ledger.import_preflight.attachment_guidance'))
            ->assertSee($number);
    }

    #[Test]
    public function 添付待ちが無い取り込みには番号を出さない(): void
    {
        $run = $this->completedRun();

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('switchTab', 'history')
            ->assertDontSee(__('ledger.import_attach.import_number', ['id' => $run->id]));
    }

    #[Test]
    public function 旧urlのクエリはモーダルを1段目で開く(): void
    {
        Livewire::withQueryParams(['openImport' => $this->ledgerDefine->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 1);
    }

    #[Test]
    public function 通知のリンクは結果の段でモーダルを開く(): void
    {
        $run = $this->completedRun();

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 3)
            ->assertSet('currentRunId', $run->id)
            ->assertSet('runStatus', LedgerImportStatus::COMPLETED->value);
    }

    #[Test]
    public function 別の定義の取り込みを指すリンクは開かない(): void
    {
        $otherDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);
        $run = $this->completedRun(['ledger_define_id' => $otherDefine->id]);

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', false)
            ->assertSet('currentRunId', null);
    }

    #[Test]
    public function ページのクエリは更新要求のrefererから読む(): void
    {
        // 実機ではこのコンポーネントはページの初回描画ではマウントされず、その後の Livewire の
        // 更新要求でマウントされる。更新要求の Request には元のクエリが無いため、Referer から読む
        // （#498 §3 スプリント 3b の実機確認で発覚）。通知のリンクと旧 URL のどちらも同じ経路を通る。
        $run = $this->completedRun();

        Livewire::withHeaders(['referer' => 'http://localhost/demo-tenant/ledger/define/'.$this->ledgerDefine->id.'?openImportRun='.$run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 3)
            ->assertSet('currentRunId', $run->id);

        Livewire::withHeaders(['referer' => 'http://localhost/demo-tenant/ledger/define/'.$this->ledgerDefine->id.'?openImport='.$this->ledgerDefine->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 1);
    }

    #[Test]
    public function 索引の作成中と作成済みを別に出す(): void
    {
        // 索引は取り込みより桁違いに長いため、取り込みの完了と同じ表現にしない（#498 §11.2）。
        $run = $this->completedRun();
        DB::table('job_batches')->insert([
            'id' => 'batch-rag-1',
            'name' => 'ledger-import-rag-'.$run->id,
            'total_jobs' => 2,
            'pending_jobs' => 1,
            'failed_jobs' => 0,
            'failed_job_ids' => json_encode([]),
            'options' => json_encode([]),
            'created_at' => now()->timestamp,
            'cancelled_at' => null,
            'finished_at' => null,
        ]);
        $run->update(['rag_batch_id' => 'batch-rag-1']);

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('ragState', 'running')
            ->assertSee(__('ledger.import_modal.rag_indexing'));

        DB::table('job_batches')->where('id', 'batch-rag-1')->update(['finished_at' => now()->timestamp]);

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('ragState', 'completed')
            ->assertSee(__('ledger.import_modal.rag_indexed'));

        // バッチは 1 つ失敗すると finished になる。完了と混同しない。
        DB::table('job_batches')->where('id', 'batch-rag-1')->update(['failed_jobs' => 1]);

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('ragState', 'failed')
            ->assertSee(__('ledger.import_modal.rag_failed'));
    }

    #[Test]
    public function 旧urlは一覧へリダイレクトする(): void
    {
        $response = $this->get(route('ledger.import.show', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $this->ledgerDefine->id,
        ]));

        $response->assertRedirect(route('ledgerV2.byDefine', [
            'tenant' => $this->tenant->id,
            'defineId' => $this->ledgerDefine->id,
            'openImport' => $this->ledgerDefine->id,
        ]));
    }
}
