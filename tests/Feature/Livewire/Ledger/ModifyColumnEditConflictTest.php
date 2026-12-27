<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\ModifyColumn;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportRun;
use App\Models\NotificationType;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #501 スプリント 2: 編集画面を開いたあとに版が進んでいたら、保存せず衝突のダイアログを開く。
 *
 * 画面が古い値を持つ場面は、コンポーネントを開いたあとに別の経路（サービス）で保存して作る。
 */
class ModifyColumnEditConflictTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected User $other;

    protected LedgerDefine $plainDefine;

    protected LedgerDefine $workflowDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);
        Notification::fake();
        NotificationType::firstOrCreate(['name' => 'inspection_requested'], ['description' => '']);

        $this->user = User::factory()->create();
        $this->other = User::factory()->create(['name' => '相手 太郎']);

        $role = Role::firstOrCreate(['name' => 'conflict-editor', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']));
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'update_ledgers', 'guard_name' => 'web']));
        $this->user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $folder = Folder::factory()->create();
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);

        $columns = [
            ['id' => 0, 'name' => '品名', 'type' => 'text', 'order' => 1, 'required' => false],
            ['id' => 1, 'name' => '備考', 'type' => 'text', 'order' => 2, 'required' => false],
        ];
        $this->plainDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id,
            'workflow_enabled' => false, 'column_define' => $columns,
        ]);
        $this->workflowDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id,
            'workflow_enabled' => true, 'column_define' => $columns,
        ]);

        $this->actingAs($this->user);
    }

    private function plainLedger(): Ledger
    {
        return app(LedgerService::class)->saveDirectly(
            null, $this->plainDefine->id, [0 => '初期', 1 => '備考'], [], $this->user->id
        );
    }

    private function draftLedger(): Ledger
    {
        return app(WorkflowService::class)->saveDraft(
            null, $this->workflowDefine->id, [0 => '初期', 1 => '備考'], [], $this->user->id
        )['ledger'];
    }

    /** 別の経路が先に保存した状態を作る。 */
    private function otherSavesPlain(Ledger $ledger, string $text): void
    {
        app(LedgerService::class)->saveDirectly(
            $ledger->id, $this->plainDefine->id, [0 => $text, 1 => '備考'], [], $this->other->id
        );
    }

    private function activities(string $event)
    {
        return Activity::query()->where('event', $event)->get();
    }

    #[Test]
    public function 開いたあとに版が進んでいたら保存せずダイアログを開く(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値');
        $diffs = LedgerDiff::where('ledger_id', $ledger->id)->count();

        $component->set('content.0', '自分の値')->call('saveDirectly');

        $component->assertSet('showEditConflict', true)
            ->assertSet('editConflict.modifier_name', '相手 太郎')
            ->assertSee(__('ledger.edit_conflict.title'));
        $this->assertSame($diffs, LedgerDiff::where('ledger_id', $ledger->id)->count());
        $this->assertSame('相手の値', Ledger::find($ledger->id)->content[0]);
        $this->assertCount(0, $this->activities('ledger_edit_conflict_overridden'));
    }

    #[Test]
    public function 列ごとに相手が変えた自分が変えた両方が変えたに分ける(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        app(LedgerService::class)->saveDirectly($ledger->id, $this->plainDefine->id, [0 => '相手の品名', 1 => '相手の備考'], [], $this->other->id);

        // 品名は相手だけ、備考は両方が変えた
        $component->set('content.1', '自分の備考')->call('saveDirectly');

        $kinds = collect($component->get('editConflict')['columns'])->pluck('kind', 'id')->all();
        $this->assertSame('theirs', $kinds[0]);
        $this->assertSame('both', $kinds[1]);
    }

    #[Test]
    public function 上書きして保存すると今の版を期待値に保存し_warning_の活動記録が1件残る(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値');
        $overwritten = (int) Ledger::find($ledger->id)->latest_diff_id;
        $base = (int) $ledger->latest_diff_id;

        $component->set('content.0', '自分の値')->call('saveDirectly')->call('overrideConflict');

        $component->assertSet('showEditConflict', false);
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('自分の値', $fresh->content[0]);
        $logs = $this->activities('ledger_edit_conflict_overridden');
        $this->assertCount(1, $logs);
        $props = $logs->first()->properties;
        $this->assertSame('warning', $props['severity']);
        $this->assertSame($base, $props['base_diff_id']);
        $this->assertSame($overwritten, $props['overwritten_diff_id']);
        $this->assertSame('edit', $props['overwritten_change_source']);
        $this->assertContains(0, $props['column_ids']);
        $this->assertSame($ledger->id, (int) $logs->first()->subject_id);
        $this->assertSame($this->user->id, (int) $logs->first()->causer_id);
    }

    #[Test]
    public function 上書きの後の取り込み中の確認を閉じても_次の保存で上書きの_warning_を残す(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値');
        $component->set('content.0', '自分の値')->call('saveDirectly')->assertSet('showEditConflict', true);

        // 上書きを選んだが、取り込みの実行中の確認で止まり、それを閉じる。
        $run = $this->makeRun($this->plainDefine);
        $component->call('overrideConflict')->assertSet('showImportConfirm', true)->call('cancelImportConfirm');
        $this->assertSame('相手の値', Ledger::find($ledger->id)->content[0]);

        // 取り込みが終わってから保存すると、相手の変更を上書きした記録が残る（黙って上書きしない）。
        $run->update(['status' => LedgerImportStatus::COMPLETED]);
        $component->set('content.0', '自分の値')->call('saveDirectly');

        $this->assertSame('自分の値', Ledger::find($ledger->id)->content[0]);
        $this->assertCount(1, $this->activities('ledger_edit_conflict_overridden'));
    }

    #[Test]
    public function 上書きを待つ間にさらに進んでいたらもう一度ダイアログを出して書かない(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値1');
        $component->set('content.0', '自分の値')->call('saveDirectly');
        $this->otherSavesPlain($ledger, '相手の値2');

        $component->call('overrideConflict');

        $component->assertSet('showEditConflict', true);
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('相手の値2', $fresh->content[0]);
        $this->assertCount(0, $this->activities('ledger_edit_conflict_overridden'));
    }

    #[Test]
    public function 読み直すと今の内容で画面を組み直す(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値');
        $component->set('content.0', '自分の値')->call('saveDirectly');

        $component->call('reloadAfterConflict');

        $component->assertSet('showEditConflict', false)
            ->assertSet('content.0', '相手の値')
            ->assertSet('baseLatestDiffId', (int) Ledger::find($ledger->id)->latest_diff_id);
        // 読み直したあとの保存は衝突にならない
        $component->set('content.0', '三度目')->call('saveDirectly')->assertSet('showEditConflict', false);
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('三度目', $fresh->content[0]);
    }

    #[Test]
    public function 閉じると何も書かず自分の変更は画面に残る(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $this->otherSavesPlain($ledger, '相手の値');
        $component->set('content.0', '自分の値')->call('saveDirectly')->call('closeConflict');

        $component->assertSet('showEditConflict', false)->assertSet('content.0', '自分の値');
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('相手の値', $fresh->content[0]);
    }

    #[Test]
    public function 自分の保存を続けても衝突にならない(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);

        $component->set('content.0', '1回目')->call('saveDirectly')->assertSet('showEditConflict', false);
        $component->set('content.0', '2回目')->call('saveDirectly')->assertSet('showEditConflict', false);

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('2回目', $fresh->content[0]);
    }

    #[Test]
    public function 下書き保存と点検依頼のあとに続けて保存しても衝突にならない(): void
    {
        $inspector = User::factory()->create();
        $ledger = $this->draftLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);

        $component->set('content.0', '下書き2')->call('saveDraft')->assertSet('showEditConflict', false);
        $component->set('tempSelectedInspectorId', $inspector->id)
            ->call('handleRequestInspectionWithComment', 'request_inspection_with_comment', $ledger->id, '依頼');
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);

        // 遷移で版が進んでいても、自分の操作なので衝突にならない
        $component->set('content.0', '依頼後の編集')->call('saveChangesAndReturnToDraft');

        $component->assertSet('showEditConflict', false);
        $this->assertSame(WorkflowStatus::DRAFT, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function 別の人が点検依頼したあとの下書き保存は衝突になる(): void
    {
        $inspector = User::factory()->create();
        $ledger = $this->draftLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        app(WorkflowService::class)->requestInspection($ledger->id, $this->other->id, $inspector->id, '依頼');

        $component->set('content.0', '自分')->call('saveDraft');

        $component->assertSet('showEditConflict', true);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function 別の人が点検依頼したあとに上書きを選ぶと点検中の編集の確認を経てから作成中に戻す(): void
    {
        $inspector = User::factory()->create();
        $ledger = $this->draftLedger();
        $base = (int) $ledger->latest_diff_id;
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        // 相手の下書き保存で衝突し（止めた関数は saveDraft）、ダイアログを開いている間に相手が点検依頼をする。
        app(WorkflowService::class)->saveDraft($ledger->id, $this->workflowDefine->id, [0 => '相手', 1 => '備考'], [], $this->other->id);
        $component->set('content.0', '自分')->call('saveChanges')->assertSet('showEditConflict', true);
        app(WorkflowService::class)->requestInspection($ledger->id, $this->other->id, $inspector->id, '依頼');
        $afterInspection = (int) Ledger::find($ledger->id)->latest_diff_id;

        // 上書きは saveDraft を直接呼ばず、状態の振り分け（saveChanges）へ戻す。点検中なので確認が開き、まだ書かない。
        // saveDraft を直接呼ぶと、点検中のレコードを理由なしに黙って作成中へ戻してしまう。
        $component->call('overrideConflict')->assertSet('confirmingEdit', true);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);
        $this->assertCount(0, $this->activities('ledger_edit_conflict_overridden'));

        // 確認の後の保存は、ダイアログを開いた後の点検依頼に対してもう一度衝突を知らせ、上書きを選んでから書く。
        $component->set('content.0', '自分')->set('editReason', '直し')->call('saveChangesAndReturnToDraft')
            ->assertSet('showEditConflict', true);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);
        $component->call('overrideConflict');

        $fresh = Ledger::find($ledger->id);
        $this->assertSame(WorkflowStatus::DRAFT, $fresh->status);
        $this->assertSame('自分', $fresh->content[0]);
        $logs = $this->activities('ledger_edit_conflict_overridden');
        $this->assertCount(1, $logs);
        // 2 回の上書きを 1 件にまとめる。基準は画面を開いた時点の版、列は相手が変えた品名、上書きした版は最新。
        $props = $logs->first()->properties;
        $this->assertSame($base, $props['base_diff_id']);
        $this->assertContains(0, $props['column_ids']);
        $this->assertSame($afterInspection, $props['overwritten_diff_id']);
    }

    #[Test]
    public function 承認済みになったレコードは上書きでも保存できない(): void
    {
        $ledger = $this->draftLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        app(WorkflowService::class)->saveDraft($ledger->id, $this->workflowDefine->id, [0 => '相手', 1 => '備考'], [], $this->other->id);
        $component->set('content.0', '自分')->call('saveDraft')->assertSet('showEditConflict', true);

        Ledger::whereKey($ledger->id)->update(['status' => WorkflowStatus::APPROVED]);
        $component->call('overrideConflict');

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('相手', $fresh->content[0]);
        $this->assertCount(0, $this->activities('ledger_edit_conflict_overridden'));
    }

    #[Test]
    public function 取り込みの実行中は画面上部に注意を出し_保存は確認を経て行い_warning_が残る(): void
    {
        $ledger = $this->plainLedger();
        $run = $this->makeRun($this->plainDefine);
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);

        $component->assertSet('activeImportId', $run->id)
            ->assertSee(__('ledger.import_edit.banner', ['id' => $run->id]));

        $component->set('content.0', '取り込み中の編集')->call('saveDirectly');
        $component->assertSet('showImportConfirm', true);
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('初期', $fresh->content[0]);
        $this->assertCount(0, $this->activities('ledger_edited_during_import'));

        $component->call('confirmImportSave');

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('取り込み中の編集', $fresh->content[0]);
        $logs = $this->activities('ledger_edited_during_import');
        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs->first()->properties['severity']);
        $this->assertSame($run->id, $logs->first()->properties['ledger_import_id']);
    }

    #[Test]
    public function 画面を開いたあとに取り込みが始まっても保存の時点で確認を求める(): void
    {
        $ledger = $this->plainLedger();
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);
        $component->assertSet('activeImportId', null);
        $this->makeRun($this->plainDefine);

        $component->set('content.0', '後から')->call('saveDirectly');

        $component->assertSet('showImportConfirm', true);
        $fresh = Ledger::find($ledger->id);
        $this->assertSame('初期', $fresh->content[0]);
    }

    #[Test]
    public function 取り込みが無ければ確認も記録も出ない(): void
    {
        $ledger = $this->plainLedger();
        $this->makeRun($this->plainDefine, LedgerImportStatus::COMPLETED);
        $component = Livewire::test(ModifyColumn::class, ['ledgerId' => $ledger->id]);

        $component->set('content.0', '通常')->call('saveDirectly')->assertSet('showImportConfirm', false);

        $this->assertCount(0, $this->activities('ledger_edited_during_import'));
    }

    private function makeRun(LedgerDefine $define, LedgerImportStatus $status = LedgerImportStatus::RUNNING): LedgerImportRun
    {
        return LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $define->id,
            'user_id' => $this->other->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => $status,
            'started_at' => now(),
        ]);
    }
}
