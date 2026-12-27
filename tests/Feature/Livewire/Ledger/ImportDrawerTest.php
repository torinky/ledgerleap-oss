<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Jobs\Ledger\RunImportPreflightJob;
use App\Livewire\Ledger\Import;
use App\Livewire\Ledger\V2\ImportDrawer;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportPreflightStore;
use App\Services\UserService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * CSV の取り込みを新一覧の右のドロワーにした部品（G2-b4、#637）。
 *
 * 判断、認可、同時実行の鍵は親の Import と同じ実装を通る。ここは、ドロワーの文言と段、
 * 閉じても続くこと、確認が終わらなかったときの扱い、旧との同値、旧 URL の転送を見る。
 */
#[CoversClass(ImportDrawer::class)]
class ImportDrawerTest extends TestCase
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
        // 確認結果の CSV を、実際の置き場に残さない。
        Storage::fake(LedgerImportCheckCsv::DISK);
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'Import Drawer Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'title' => 'Drawer Define',
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $this->grant(['create_ledgers', 'update_ledgers', 'delete_ledgers']);
    }

    /** @param  list<string>  $permissions */
    private function grant(array $permissions): void
    {
        $role = Role::findOrCreate('import-drawer-role', 'web');
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $role->givePermissionTo($permission);
        }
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

    private function csv(string $body = "\"[[[id]]]\",\"test_field\"\n\"\",\"v\"\n"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', $body);
    }

    private function runningRun(array $overrides = []): LedgerImportRun
    {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'running.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 100,
            'processed_rows' => 40,
            'started_at' => now()->subMinute(),
        ], $overrides));
    }

    private function completedRun(array $result = []): LedgerImportRun
    {
        return LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'done.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::COMPLETED,
            'result' => $result + ['created' => 1, 'updated' => 2, 'unchanged' => 3, 'rejected' => 0],
            'started_at' => now()->subMinutes(3),
            'finished_at' => now(),
        ]);
    }

    #[Test]
    public function ドロワーは確認の語で段を出し点検の語を使わない(): void
    {
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee(__('ledger.import_entry.button'))
            ->call('openModal')
            ->assertSet('showModal', true)
            ->assertSee(__('ledger.import_modal.title', ['name' => 'Drawer Define']))
            ->assertSee(__('ledger.import_modal.step2'))
            ->assertSee(__('ledger.import_drawer.dropzone_limit'))
            ->assertSee(__('ledger.import_edit.import_page_notice'))
            ->assertDontSee('点検');

        $this->assertStringNotContainsString('点検', __('ledger.import_modal.step2'));
        $this->assertStringNotContainsString('点検', __('ledger.import_modal.other_results'));
        $this->assertStringContainsString('10万行', __('ledger.import_modal.dropzone_hint'));
    }

    #[Test]
    public function 編集が止まる注意は1段目だけに出る(): void
    {
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSee(__('ledger.import_edit.import_page_notice'))
            ->set('importFile', $this->csv())
            ->call('goToPreflightStep')
            ->assertSet('step', 2)
            ->assertDontSee(__('ledger.import_edit.import_page_notice'));
    }

    #[Test]
    public function そのほかの確認結果は中身が無ければカードごと出さない(): void
    {
        // 新規の行だけ: 日付、日時、アーカイブ、状態の内訳がどれも 0 になる。
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv())
            ->call('goToPreflightStep')
            ->assertSet('step', 2)
            ->assertDontSeeHtml('data-import="other-results"')
            ->assertDontSee(__('ledger.import_modal.other_results'));

        // 既存の記録を更新する行: 状態の内訳が出るので、カードを出す。
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::DRAFT,
        ]);
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"{$existing->id}\",\"NEW\"\n"))
            ->call('goToPreflightStep')
            ->assertSet('step', 2)
            ->assertSeeHtml('data-import="other-results"')
            ->assertSee(__('ledger.import_modal.other_results'));
    }

    #[Test]
    public function idの重複はどのidが何行目にあるかを出す(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::DRAFT,
        ]);
        $id = $existing->id;
        // 見出しが 1 行目。データの 1 件目（2 行目）と 3 件目（4 行目）が同じ ID。
        $body = "\"[[[id]]]\",\"test_field\"\n\"{$id}\",\"a\"\n\"\",\"b\"\n\"{$id}\",\"c\"\n";

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv($body));

        $this->assertSame([['id' => $id, 'lines' => [2, 4]]], $component->get('preflight')['duplicate_samples']);
        $component->call('goToPreflightStep')
            ->assertSee(__('ledger.import_drawer.duplicate_title'))
            ->assertSee(__('ledger.import_drawer.duplicate_item', ['id' => $id, 'lines' => '2、4']))
            ->assertDontSee(__('ledger.import_drawer.duplicate_more', ['count' => 1]));
    }

    #[Test]
    public function 作成の権限が無い利用者は開けない(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertForbidden();
    }

    #[Test]
    public function 作成の権限だけでは上書きを選べず新規のみから始まる(): void
    {
        $limited = User::factory()->create();
        $role = Role::findOrCreate('import-drawer-create-only', 'web');
        Permission::findOrCreate('create_ledgers', 'web');
        $role->givePermissionTo('create_ledgers');
        $limited->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $limited->id,
        ]);
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->actingAs($limited);

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSee(__('ledger.import_modal.mode_not_allowed'));
    }

    #[Test]
    public function 実行中に閉じても取り込みは続き見出しに進み具合が出る(): void
    {
        $run = $this->runningRun();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->assertSet('step', 3)
            ->assertSee(__('ledger.import_progress.running'))
            ->call('closeModal')
            ->assertSet('showModal', false)
            ->assertSet('importing', true);

        $percent = $component->get('runProgressPercent');
        $this->assertNotNull($percent);
        $component->assertSee(__('ledger.import_entry.badge_percent', ['percent' => $percent]));
        $this->assertSame(LedgerImportStatus::RUNNING, $run->fresh()->status);
    }

    #[Test]
    public function 同じ台帳で同時に2つ取り込めない(): void
    {
        $this->runningRun();

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->call('importExcelCSV')
            ->assertHasErrors('importFile')
            ->assertSet('step', 1);

        $this->assertSame(1, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 取り込みを始めると3段目へ進み行が書かれる(): void
    {
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->call('importExcelCSV')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSet('importing', true);

        $this->assertSame(1, Ledger::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 旧と新は同じ確認の結果と同じ記録を返す(): void
    {
        $body = "\"[[[id]]]\",\"test_field\"\n\"\",\"a\"\n\"\",\"b\"\n\"999999\",\"c\"\n";
        $old = Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv($body));
        $new = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv($body));

        $this->assertNotSame([], $old->get('preflight'));
        $this->assertEquals($old->get('preflight'), $new->get('preflight'));

        // 同じ取り込みの記録を、旧と新が同じ状態として読む。
        $run = $this->completedRun(['attachment_pending' => 0]);
        $oldRun = Livewire::withQueryParams(['openImportRun' => $run->id])->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id]);
        $newRun = Livewire::withQueryParams(['openImportRun' => $run->id])->test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id]);
        foreach (['currentRunId', 'runStatus', 'runResult', 'rejectedRows', 'runFilename', 'runStartedAt', 'importFinished', 'step', 'showModal'] as $prop) {
            $this->assertEquals($oldRun->get($prop), $newRun->get($prop), $prop);
        }
        $newRun->assertSee(__('ledger.import_progress.completed'))->assertSee(__('ledger.import_modal.stat_updated'));
    }

    #[Test]
    public function 通知のリンクと旧urlのクエリはドロワーを開く(): void
    {
        $run = $this->completedRun();

        Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 3)
            ->assertSee(__('ledger.import_progress.completed'));

        Livewire::withQueryParams(['openImport' => $this->ledgerDefine->id])
            ->test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('showModal', true)
            ->assertSet('step', 1);
    }

    #[Test]
    public function 履歴は1件ずつのカードで0件のときは文だけ(): void
    {
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->call('switchTab', 'history')
            ->assertSee(__('ledger.import_history.empty'));

        $this->completedRun();
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->call('switchTab', 'history')
            ->assertSee(__('ledger.import_history.status.completed'))
            ->assertSee(now()->format('Y-m-d'));
    }

    #[Test]
    public function 索引の作成中は灰色の行で失敗だけ帯にする(): void
    {
        $run = $this->completedRun();
        $component = Livewire::withQueryParams(['openImportRun' => $run->id])
            ->test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id]);
        $component->set('ragState', 'running')
            ->assertSee(__('ledger.import_modal.rag_indexing'))
            ->assertDontSeeHtml('alert-info');
        $component->set('ragState', 'failed')
            ->assertSee(__('ledger.import_modal.rag_failed'))
            ->assertSeeHtml('alert-warning');
    }

    #[Test]
    public function 上限の10万行を超えるファイルは確認せずに断りファイルを選び直させる(): void
    {
        $body = "\"[[[id]]]\",\"test_field\"\n".str_repeat("\"\",\"v\"\n", ImportDrawer::MAX_ROWS + 1);

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv($body))
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'too_many_rows')
            ->assertSet('preflight', [])
            ->assertSet('importFile', null)
            ->assertSee(__('ledger.import_drawer.check_failed_too_many'))
            ->call('goToPreflightStep')
            ->assertSet('step', 1)
            ->call('resetFile')
            ->assertSet('checkFailed', false);
    }

    #[Test]
    public function 上限以内のファイルは断らない(): void
    {
        $body = "\"[[[id]]]\",\"test_field\"\n".str_repeat("\"\",\"v\"\n", 2);

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv($body))
            ->assertSet('checkFailed', false)
            ->assertSet('preflight.row_count', 2);
    }

    #[Test]
    public function 確認が例外で終わったら確認できなかった表示にして選び直せる(): void
    {
        Excel::shouldReceive('import')->once()->andThrow(new \RuntimeException('boom'));

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv())
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'unreadable')
            ->assertSet('preflight', [])
            ->assertSee(__('ledger.import_drawer.check_failed_title'))
            ->assertSee(__('ledger.import_drawer.check_failed_body'))
            ->call('goToPreflightStep')
            ->assertSet('step', 1);
    }

    #[Test]
    public function 確認が失敗したファイルは直に呼んでも取り込まず待ち行列にも積まない(): void
    {
        Excel::shouldReceive('import')->once()->andThrow(new \RuntimeException('boom'));
        Excel::shouldReceive('queueImport')->never();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->assertSet('checkFailed', true);

        // 確認は裏の処理（ここでは同期）で終えた。取り込みを呼んだあとのキューだけを見る。
        Queue::fake();

        $component
            ->call('importExcelCSV')
            ->assertHasErrors('importFile')
            ->assertSet('step', 1)
            ->assertSet('currentRunId', null);

        $this->assertSame(0, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function 旧の取り込みは確認が空のとき従来どおり確認をやり直して取り込む(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->call('importExcelCSV')
            ->assertHasNoErrors()
            ->assertSet('step', 3);
    }

    #[Test]
    public function 検証の誤りはその文言をそのまま出す(): void
    {
        $message = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->create('big.csv', 20000, 'text/csv'))
            ->assertHasErrors('importFile')
            ->errors()->first('importFile');

        $this->assertNotSame('', $message);
        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->create('big.csv', 20000, 'text/csv'))
            ->assertSee(e($message), false)
            ->assertDontSee(__('ledger.import_drawer.check_failed_body'));
    }

    #[Test]
    public function 確認中と確認できなかった表示は時間の約束をしない(): void
    {
        foreach (['checking_hint', 'check_failed_body'] as $key) {
            $text = __('ledger.import_drawer.'.$key);
            $this->assertStringNotContainsString('数分', $text);
            $this->assertStringNotContainsString('時間内', $text);
        }
    }

    #[Test]
    public function 旧urlはフラグがオンなら新一覧へ転送する(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->get(route('ledger.import.show', ['tenant' => $this->tenant->id, 'ledgerDefineId' => $this->ledgerDefine->id]))
            ->assertRedirect(route('ledgerV2.byDefine', [
                'tenant' => $this->tenant->id,
                'defineId' => $this->ledgerDefine->id,
                'openImport' => $this->ledgerDefine->id,
            ]));
    }

    /**
     * 確認を実キュー（Redis）へ積む構成にして、積まれたジョブを試験が自分で動かす。
     * 本番と同じく、画面は依頼のあとジョブの完了を待つ。
     */
    private function queuePreflight(): void
    {
        config(['ledgerleap.import.preflight_connection' => 'redis-long-running']);
        Queue::fake();
    }

    private function runPushedPreflight(int $index = 0): void
    {
        $job = Queue::pushed(RunImportPreflightJob::class)->values()->get($index);
        $this->assertNotNull($job, '確認のジョブが積まれていません。');
        $job->handle(app(LedgerImportPreflightStore::class));
    }

    #[Test]
    public function 確認は専用キューに積まれ確認中から確認済みへ移る(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv())
            ->assertSet('preflight', [])
            ->assertSet('checkFailed', false)
            ->assertSeeHtml('wire:poll.1s="pollCheck"')
            ->call('goToPreflightStep')
            ->assertSet('step', 1);

        Queue::assertPushedOn('import-preflight', RunImportPreflightJob::class);

        // ジョブが終わる前に呼んでも、確認は終わらない。
        $component->call('pollCheck')->assertSet('preflight', []);

        $this->runPushedPreflight();

        $component->call('pollCheck')
            ->assertSet('preflight.row_count', 1)
            ->assertSet('preflight.counts.created', 1)
            ->assertDontSeeHtml('wire:poll.1s="pollCheck"')
            ->call('goToPreflightStep')
            ->assertSet('step', 2);
    }

    #[Test]
    public function 確認のジョブが失敗したら確認できなかった表示にして選び直せる(): void
    {
        $this->queuePreflight();
        Excel::shouldReceive('import')->once()->andThrow(new \RuntimeException('boom'));

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv())
            ->assertSet('checkFailed', false);

        $this->runPushedPreflight();

        $component->call('pollCheck')
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'unreadable')
            ->assertSet('preflight', [])
            ->assertSee(__('ledger.import_drawer.check_failed_title'))
            ->call('resetFile')
            ->assertSet('checkFailed', false);
    }

    #[Test]
    public function 順番待ちの間は期限が進まず_始まってからの期限と待ちの上限で確認できなかった表示にする(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv());
        $job = Queue::pushed(RunImportPreflightJob::class)->first();

        // まだワーカーが取っていない。始まってからの期限（600 秒）を過ぎても、順番待ちの間は失敗にしない。
        Carbon::setTestNow(now()->addSeconds(ImportDrawer::CHECK_RUN_TIMEOUT_SECONDS + 100));
        $component->call('pollCheck')->assertSet('checkFailed', false);

        // ワーカーが取った。期限はここから数える。
        app(LedgerImportPreflightStore::class)->running($job->checkId, $job->binding);
        Carbon::setTestNow(now()->addSeconds(ImportDrawer::CHECK_RUN_TIMEOUT_SECONDS - 1));
        $component->call('pollCheck')->assertSet('checkFailed', false);

        Carbon::setTestNow(now()->addSeconds(2));
        $component->call('pollCheck')
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'timeout')
            ->assertSee(__('ledger.import_drawer.check_failed_timeout'))
            ->assertDontSee(__('ledger.import_drawer.check_failed_body'));

        Carbon::setTestNow();
    }

    #[Test]
    public function ワーカーが止まっていて順番待ちが上限を超えたら確認できなかった表示にする(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv());

        Carbon::setTestNow(now()->addSeconds(ImportDrawer::CHECK_QUEUE_WAIT_TIMEOUT_SECONDS - 1));
        $component->call('pollCheck')->assertSet('checkFailed', false);

        Carbon::setTestNow(now()->addSeconds(2));
        $component->call('pollCheck')
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'timeout');

        Carbon::setTestNow();
    }

    #[Test]
    public function ジョブが数えた行数が上限を超えていたらファイルを外して上限の表示にする(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', $this->csv());

        // 画面側の数え方をすり抜けた想定。ジョブの側の上限を 0 行にして、必ず超えさせる。
        config(['ledgerleap.import.max_rows' => 0]);
        $this->runPushedPreflight();

        $component->call('pollCheck')
            ->assertSet('checkFailed', true)
            ->assertSet('checkFailedReason', 'too_many_rows')
            ->assertSet('importFile', null)
            ->assertSet('preflight', [])
            ->assertSee(__('ledger.import_drawer.check_failed_too_many'));
    }

    #[Test]
    public function 確認中や選び直した後は前の確認の結果を使わず取り込めない(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv());

        // 確認中は取り込めない（直に呼ばれても）。
        $component->call('importExcelCSV')->assertHasErrors('importFile')->assertSet('currentRunId', null);

        // 1 つ目のファイルの確認が終わり、結果を受け取る。
        $this->runPushedPreflight(0);
        $component->call('pollCheck')->assertSet('preflight.row_count', 1);

        // ファイルを選び直す。前の結果は捨てられ、新しい確認を待つ。
        $component->set('importFile', $this->csv("\"[[[id]]]\",\"test_field\"\n\"\",\"a\"\n\"\",\"b\"\n"))
            ->assertSet('preflight', [])
            ->call('goToPreflightStep')->assertSet('step', 1);
        Queue::assertPushed(RunImportPreflightJob::class, 2);

        // 1 つ目のジョブが遅れて終わっても、2 つ目の確認の結果にはならない。
        $this->runPushedPreflight(0);
        $component->call('pollCheck')->assertSet('preflight', []);

        // 取り込み方を変えても、前の確認は使わない。
        $this->runPushedPreflight(1);
        $component->call('pollCheck')->assertSet('preflight.row_count', 2);
        $component->set('importMode', LedgerImport::MODE_INSERT)
            ->assertSet('preflight', [])
            ->call('importExcelCSV')
            ->assertHasErrors('importFile');

        $this->assertSame(0, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 確認の後でファイルの中身が変わったら取り込まない(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv());
        $this->runPushedPreflight();
        $component->call('pollCheck')->assertSet('preflight.row_count', 1);

        // 確認のあとで、一時ファイルの中身だけが差し替わった。
        file_put_contents($component->get('importFile')->getRealPath(), "\"[[[id]]]\",\"test_field\"\n\"\",\"x\"\n\"\",\"y\"\n");

        $component->call('importExcelCSV')
            ->assertHasErrors('importFile')
            ->assertSet('currentRunId', null);
        $this->assertSame(0, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 確認の後で同じ長さの別の中身に変わっても取り込まない(): void
    {
        $this->queuePreflight();

        $body = "\"[[[id]]]\",\"test_field\"\n\"\",\"v\"\n";
        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv($body));
        $this->runPushedPreflight();
        $component->call('pollCheck')->assertSet('preflight.row_count', 1);

        // 長さも行数も同じで、中身の 1 文字だけが違う。大きさや行数の照合では見つからない。
        $path = $component->get('importFile')->getRealPath();
        file_put_contents($path, str_replace('"v"', '"w"', $body));
        $this->assertSame(strlen($body), filesize($path));

        $component->call('importExcelCSV')
            ->assertHasErrors('importFile')
            ->assertSet('currentRunId', null);
        $this->assertSame(0, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 確認の結果は同じ選択のときだけ使い取り込みへ進める(): void
    {
        $this->queuePreflight();

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv());
        $this->runPushedPreflight();

        $component->call('pollCheck')
            ->call('importExcelCSV')
            ->assertHasNoErrors()
            ->assertSet('step', 3);

        $this->assertSame(1, LedgerImportRun::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 確認の状態と結びつきの値はクライアントから書き換えられない(): void
    {
        foreach (['checkId', 'checkRequestedAt', 'checkedFileHash', 'checkedMode', 'preflight'] as $property) {
            $attributes = (new \ReflectionProperty(ImportDrawer::class, $property))->getAttributes(Locked::class);
            $this->assertNotEmpty($attributes, "{$property} は #[Locked] のままにします。");
        }
    }
}
