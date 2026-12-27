<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Livewire\Ledger\ImportProgressToast;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * どの画面でも右下に出る取り込みの進行トーストを検証する（#498 §3 スプリント 3b）。
 *
 * 出すのは本人の取り込みだけ。進行中だけ 3 秒ごとに問い合わせ、完了・失敗は
 * 進行中から移ったのを見届けたときだけトーストを出す（見逃した分はベルの通知が受け持つ）。
 */
#[CoversClass(ImportProgressToast::class)]
class ImportProgressToastTest extends TestCase
{
    use RefreshDatabaseWithTenant;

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
            'title' => 'Toast Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'title' => 'Toast Define',
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    private function makeRun(
        LedgerImportStatus $status,
        ?User $user = null,
        array $overrides = []
    ): LedgerImportRun {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => ($user ?? $this->user)->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'toast.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => $status,
        ], $overrides));
    }

    #[Test]
    public function 進行中だけ問い合わせる(): void
    {
        $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['total_rows' => 10, 'processed_rows' => 4, 'started_at' => now()->subMinute()]);

        Livewire::test(ImportProgressToast::class)
            ->assertSeeHtml('wire:poll.3s="checkProgress"')
            ->assertSee(__('ledger.import_toast.rows_progress', ['processed' => '4', 'total' => '10']));
    }

    #[Test]
    public function 結果を開くリンクは_v2_が_on_のとき新一覧へ向く(): void
    {
        // G1-b（#629）: 外枠から旧の一覧へ落ちる道を 0 にする。取り込みのダイアログは新一覧の台帳定義の節にある。
        $run = $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['total_rows' => 10, 'processed_rows' => 4, 'started_at' => now()->subMinute()]);
        $new = route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => $this->ledgerDefine->id, 'openImportRun' => $run->id]);
        $old = route('ledgersByDefineId', ['tenant' => $this->tenant->id, 'defineId' => $this->ledgerDefine->id, 'openImportRun' => $run->id]);

        config()->set('ledgerleap.features.ledger_v2', true);
        Livewire::test(ImportProgressToast::class)
            ->assertSeeHtml('href="'.e($new).'"')
            ->assertDontSeeHtml('href="'.e($old).'"');

        config()->set('ledgerleap.features.ledger_v2', false);
        Livewire::test(ImportProgressToast::class)
            ->assertSeeHtml('href="'.e($old).'"')
            ->assertDontSeeHtml('href="'.e($new).'"');
    }

    #[Test]
    public function トーストの位置はお知らせの帯の高さに追従する(): void
    {
        $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['started_at' => now()->subMinute()]);

        Livewire::test(ImportProgressToast::class)
            ->assertSeeHtml('top: calc(6rem + var(--admin-announcement-banner-offset, 0px))');
    }

    #[Test]
    public function 進行中が無ければ問い合わせない(): void
    {
        $this->makeRun(LedgerImportStatus::COMPLETED, overrides: ['finished_at' => now()]);

        Livewire::test(ImportProgressToast::class)
            ->assertDontSeeHtml('wire:poll.3s="checkProgress"');
    }

    #[Test]
    public function 本人の取り込みだけを出す(): void
    {
        $other = User::factory()->create();
        $mine = $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['started_at' => now()->subMinute()]);
        $theirs = $this->makeRun(LedgerImportStatus::RUNNING, $other, ['started_at' => now()->subMinute()]);

        Livewire::test(ImportProgressToast::class)
            ->assertSeeHtml('import-toast-active-'.$mine->id)
            ->assertDontSeeHtml('import-toast-active-'.$theirs->id);
    }

    #[Test]
    public function 完了へ移ったのを見届けると結果のトーストを出す(): void
    {
        $run = $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['started_at' => now()->subMinute()]);

        $component = Livewire::test(ImportProgressToast::class);

        // 進行中から完了へ移す。次の問い合わせで遷移を見届ける。
        $run->update(['status' => LedgerImportStatus::COMPLETED, 'finished_at' => now()]);

        $component->call('checkProgress')
            ->assertSet('notifiedRunIds', [$run->id])
            ->assertSee(__('ledger.import_toast.completed', ['name' => $this->ledgerDefine->title]))
            ->assertSee(__('ledger.import_toast.view_result'));

        // 閉じると同じ画面では出し直さない。
        $component->call('dismiss', $run->id)
            ->assertDontSee(__('ledger.import_toast.view_result'));
    }

    #[Test]
    public function 失敗へ移ったのを見届けると失敗のトーストを出す(): void
    {
        $run = $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['started_at' => now()->subMinute()]);

        $component = Livewire::test(ImportProgressToast::class);

        $run->update(['status' => LedgerImportStatus::FAILED, 'error' => 'だめでした', 'finished_at' => now()]);

        $component->call('checkProgress')
            ->assertSet('notifiedRunIds', [$run->id])
            ->assertSee(__('ledger.import_toast.failed', ['name' => $this->ledgerDefine->title]));
    }

    #[Test]
    public function 開いた時点で終わっていた取り込みのトーストは出さない(): void
    {
        $run = $this->makeRun(LedgerImportStatus::COMPLETED, overrides: ['finished_at' => now()]);

        Livewire::test(ImportProgressToast::class)
            ->assertSet('notifiedRunIds', [])
            ->assertDontSee(__('ledger.import_toast.view_result'));
    }

    #[Test]
    public function 索引の作成中はトーストに別で出し問い合わせを続ける(): void
    {
        $run = $this->makeRun(LedgerImportStatus::RUNNING, overrides: ['started_at' => now()->subMinute()]);

        $component = Livewire::test(ImportProgressToast::class);
        $run->update(['status' => LedgerImportStatus::COMPLETED, 'finished_at' => now()]);
        $component->call('checkProgress')->assertSeeHtml('import-toast-finished-'.$run->id);

        // 索引のバッチが実行中。取り込みの完了とは別に文言を出し、終わるまで問い合わせる。
        $this->insertBatch('rag-batch-1', finished: false);
        $run->update(['rag_batch_id' => 'rag-batch-1']);

        $component->call('checkProgress')
            ->assertSee(__('ledger.import_modal.rag_indexing_short'))
            ->assertSeeHtml('wire:poll.3s="checkProgress"');

        $this->insertBatchFinished('rag-batch-1');

        $component->call('checkProgress')
            ->assertSee(__('ledger.import_modal.rag_indexed'))
            ->assertDontSeeHtml('wire:poll.3s="checkProgress"');
    }

    private function insertBatch(string $id, bool $finished): void
    {
        DB::table('job_batches')->insert([
            'id' => $id,
            'name' => 'ledger-import-rag-1',
            'total_jobs' => 1,
            'pending_jobs' => $finished ? 0 : 1,
            'failed_jobs' => 0,
            'failed_job_ids' => json_encode([]),
            'options' => json_encode([]),
            'created_at' => now()->timestamp,
            'cancelled_at' => null,
            'finished_at' => $finished ? now()->timestamp : null,
        ]);
    }

    private function insertBatchFinished(string $id): void
    {
        DB::table('job_batches')->where('id', $id)->update(['pending_jobs' => 0, 'finished_at' => now()->timestamp]);
    }

    #[Test]
    public function 進行中の取り込みを起こすとすぐ読み直す(): void
    {
        Livewire::test(ImportProgressToast::class)
            ->assertDontSeeHtml('wire:poll.3s="checkProgress"');

        $run = $this->makeRun(LedgerImportStatus::QUEUED);

        Livewire::test(ImportProgressToast::class)
            ->call('checkProgress')
            ->assertSeeHtml('import-toast-active-'.$run->id);
    }
}
