<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormCreate;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportAttachment;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * F6 の「継承で動く」行に、v2 での証拠を付ける（#527、段階 1。照合 `内部の設計メモ`）。
 *
 * v2 のフォーム（`FormCreate`、`FormEdit`）は旧の `CreateColumn`、`ModifyColumn` を継承し、保存の処理を
 * 上書きしていない。旧の試験は旧のクラスに当たっているので、ここでは次の 2 つで v2 の側を押さえる。
 *
 * 1. 保存の流れを、v2 のクラスに当てて通す（直接保存、下書き、点検の依頼の入口、ロック、衝突、取り下げ）。
 * 2. 保存の処理が旧のクラスの定義のままであること（上書きされていないこと）。上書きされたら、この試験が落ちて、
 *    その処理に v2 の証拠を足すことを求める。
 *
 * できないこと（negative-boundaries P1 UC1、P2 UC1）: 承認済みの記録は、画面でもサーバでも編集できない。
 */
class FormSaveFlowTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Role $role;

    protected User $user;

    protected User $other;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        foreach (['view_ledgers', 'create_ledgers', 'update_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->role = Role::findOrCreate('f6-save-flow-editor', 'web');
        $this->role->givePermissionTo(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($this->role);
        $this->other = User::factory()->create(['name' => '相手 太郎']);
        $this->other->assignRole($this->role);
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'F6 保存の流れ', 'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $this->role->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
    }

    private function makeDefine(bool $workflow): LedgerDefine
    {
        $define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'title' => $workflow ? 'F6 流れ（承認あり）' : 'F6 流れ（承認なし）',
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                (object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'required' => true, 'group' => '対象', 'order' => 1, 'options' => [], 'file' => null, 'sort_index' => null],
                (object) ['id' => 1, 'name' => '備考', 'type' => 'text', 'required' => false, 'group' => '対象', 'order' => 2, 'options' => [], 'file' => null, 'sort_index' => null],
            ],
        ]);
        // workflow_enabled は fillable に無いので DB を直接書く
        DB::table('ledger_defines')->where('id', $define->id)->update(['workflow_enabled' => $workflow ? 1 : 0]);

        return $define->fresh();
    }

    private function draftLedger(LedgerDefine $define): Ledger
    {
        return app(WorkflowService::class)->saveDraft(
            null, $define->id, [0 => '初期', 1 => '備考'], [], $this->user->id
        )['ledger'];
    }

    /** 承認済みの記録を、正本の経路で作る（状態を直接書くと版の履歴が無く、後の保存が失われる）。 */
    private function approvedLedger(LedgerDefine $define): Ledger
    {
        $inspector = $this->makeWorkflowUser('f6-flow-inspector', FolderPermissionType::INSPECT);
        $approver = $this->makeWorkflowUser('f6-flow-approver', FolderPermissionType::APPROVE);
        $ledger = $this->draftLedger($define);
        $workflow = app(WorkflowService::class);
        $workflow->requestInspection($ledger->id, $this->user->id, $inspector->id, '見本: 点検依頼');
        $workflow->requestApproval($ledger->id, $approver->id, $inspector->id, '見本: 点検完了');
        $workflow->approve($ledger->id, $approver->id, '見本: 承認');

        return $ledger->fresh();
    }

    private function makeWorkflowUser(string $roleName, FolderPermissionType $permission): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo(['view_ledgers']);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $this->folder->id,
            'permission' => $permission, 'modifier_id' => $this->user->id,
        ]);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    // ---- H01 直接保存、H12 保存後に詳細画面へ ----

    #[Test]
    public function a_direct_save_creates_the_record_and_goes_to_the_detail_screen(): void
    {
        $define = $this->makeDefine(workflow: false);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備')
            ->call('saveDirectly')
            ->assertHasNoErrors()
            ->assertDispatched('mary-toast');

        $saved = Ledger::where('ledger_define_id', $define->id)->firstOrFail();
        $this->assertSame('受変電設備', $saved->content[0]);
        // 保存後は詳細画面へ移る（`refresh=true`。計画 §7 の決定 5）
        $this->assertStringContainsString('refresh', json_encode($component->effects['redirect'] ?? ($component->effects['xjs'] ?? []), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_direct_save_is_refused_for_a_definition_with_a_workflow(): void
    {
        $define = $this->makeDefine(workflow: true);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備')
            ->call('saveDirectly');

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function a_required_column_left_empty_stops_the_save(): void
    {
        $define = $this->makeDefine(workflow: false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '')
            ->call('saveDirectly')
            ->assertHasErrors(['content.0']);

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    // ---- H02 下書き保存 ----

    #[Test]
    public function a_draft_save_keeps_the_screen_and_the_next_save_updates_the_same_record(): void
    {
        $define = $this->makeDefine(workflow: true);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '一度目')
            ->call('saveDraft')
            ->assertNoRedirect();

        $first = Ledger::where('ledger_define_id', $define->id)->firstOrFail();
        $this->assertSame(WorkflowStatus::DRAFT, $first->status);

        $component->set('content.0', '二度目')->call('saveDraft')->assertNoRedirect();

        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());
        $this->assertSame('二度目', $first->fresh()->content[0]);
    }

    #[Test]
    public function an_edit_of_a_draft_saves_as_a_draft_and_stays_on_the_screen(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertSame('直した値', $ledger->fresh()->content[0]);
        $this->assertSame(WorkflowStatus::DRAFT, $ledger->fresh()->status);
    }

    // ---- H03 点検の依頼、H04 担当者の選択、H05 コメント ----

    #[Test]
    public function requesting_inspection_needs_a_saved_draft_and_then_opens_the_assignee_modal(): void
    {
        $define = $this->makeDefine(workflow: true);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備');

        // 保存のないまま開こうとしても、担当者の選択は開かない
        $component->call('openAssigneeModal', 'inspector')->assertNotDispatched('open-assignee-modal');

        $component->call('saveDraft')->call('openAssigneeModal', 'inspector')->assertDispatched('open-assignee-modal');

        // 画面は、担当者の選択とコメントのダイアログを持っている
        $component->assertSeeHtml('workflow-assignee-modal');
        $component->assertSeeHtml('workflow-comment-modal');
    }

    // ---- H10 承認済みの編集ロック（B2 の直し） ----

    #[Test]
    public function an_approved_record_is_locked_on_the_screen_and_on_the_server(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->approvedLedger($define);
        $before = $ledger->content;

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id]);

        // 画面: 理由と次の手を先に示し、入力部品の入れ物を inert にする（モックの `#bn-locked`）
        $component->assertSeeHtml('data-ll-form-locked');
        $component->assertSee(__('ledger.workflow.cannot_edit_approved'));
        $component->assertSee(__('ledger.form_v2.locked_body'));
        $html = $component->html();
        $this->assertSame(2, preg_match_all('/data-ll-field-body/', $html));
        $this->assertSame(2, preg_match_all('/inert aria-disabled="true"\s+data-ll-field-body/', $html));

        // サーバ: どの保存の入口も、承認済みの内容を変えない
        foreach (['saveDraft', 'saveChanges', 'saveDirectly', 'saveChangesAndReturnToDraft'] as $action) {
            $component->set('content.0', '変えようとした値')->call($action);
            $this->assertSame($before, Ledger::find($ledger->id)->content, "{$action} が承認済みの内容を変えた");
            $this->assertSame(WorkflowStatus::APPROVED, Ledger::find($ledger->id)->status);
        }
    }

    #[Test]
    public function a_record_that_can_be_edited_shows_neither_the_lock_banner_nor_inert_fields(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        $html = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->html();

        // `x-bind:inert` はモーダル部品の属性で、ここで見るのは項目の入れ物に付く `inert aria-disabled` だけ
        $this->assertStringNotContainsString('data-ll-form-locked', $html);
        $this->assertSame(0, preg_match_all('/inert aria-disabled="true"/', $html));
        $this->assertSame(2, preg_match_all('/data-ll-field-body/', $html));

        $create = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();
        $this->assertSame(0, preg_match_all('/inert aria-disabled="true"/', $create));
    }

    // ---- E08 追加したばかりの添付を外す ----

    #[Test]
    public function removing_a_just_added_file_from_a_create_form_does_not_fail(): void
    {
        $define = $this->makeDefine(workflow: false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->call('handleNewFileRemoval', 0)
            ->assertHasNoErrors();
    }

    // ---- E12 準備中の添付の取り下げ ----

    #[Test]
    public function a_pending_attachment_is_cancelled_from_the_v2_edit_form_and_leaves_an_activity(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = app(LedgerService::class)->saveDirectly(null, $define->id, [0 => '初期', 1 => ''], [], $this->user->id);
        $pending = LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'column_id' => 0,
            'filename' => '写真1.jpg',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->call('cancelPendingAttachment', $pending->id)
            ->assertHasNoErrors();

        $this->assertSame(LedgerImportAttachmentStatus::CANCELLED, $pending->fresh()->status);
        $this->assertDatabaseHas('activity_log', ['event' => 'pending_attachment_cancelled', 'subject_id' => $ledger->id]);
    }

    // ---- 他テナントの記録（保存と削除） ----

    #[Test]
    public function a_record_of_a_tenant_the_user_cannot_enter_can_be_neither_opened_for_saving_nor_deleted(): void
    {
        $tenantB = Tenant::create(['id' => 'f6-other-tenant']);
        // 利用者にテナント B のフォルダの書き込みの権限を与える。拒むのはテナントの検査だけになる（権限の検査では拒まれない）
        $folderB = Folder::withoutTenancy()->create([
            'title' => 'F6 他テナント', 'tenant_id' => $tenantB->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $this->role->id, 'folder_id' => $folderB->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
        $defineB = LedgerDefine::factory()->create(['tenant_id' => $tenantB->id, 'folder_id' => $folderB->id, 'workflow_enabled' => false]);
        $ledgerB = Ledger::factory()->create(['tenant_id' => $tenantB->id, 'ledger_define_id' => $defineB->id, 'content' => [0 => '他社の記録']]);

        // 保存の入口（編集画面）は、入れないテナントの記録を開かない
        Livewire::test(FormEdit::class, ['ledgerId' => $ledgerB->id])->assertForbidden();

        // 削除も、自分のテナントの経路からも、他テナントの経路からも通らない
        $own = $this->delete(route('ledger.destroy', ['tenant' => $this->tenant->id, 'ledger' => $ledgerB->id]));
        $other = $this->delete(route('ledger.destroy', ['tenant' => $tenantB->id, 'ledger' => $ledgerB->id]));
        $this->assertContains($own->getStatusCode(), [403, 404]);
        $this->assertContains($other->getStatusCode(), [403, 404]);
        $this->assertNotNull(Ledger::withoutTenancy()->find($ledgerB->id), '記録は残っている');
    }

    // ---- H15 失敗のトースト ----

    #[Test]
    public function an_unexpected_failure_toast_says_the_input_stays_on_this_device(): void
    {
        $define = $this->makeDefine(workflow: false);
        $instance = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->instance();

        $instance->error(__('messages.error.generic'));
        $this->assertSame(__('ledger.form_v2.save_failed_kept'), session('mary.toast.title'));
        $this->assertStringContainsString('入力はこの端末に残っています', session('mary.toast.title'));

        // 理由のある失敗の文は、置き換えない
        $instance->error(__('messages.error.unauthorized'));
        $this->assertSame(__('messages.error.unauthorized'), session('mary.toast.title'));
    }

    // ---- I01 版の照合、I02 衝突のダイアログ ----

    #[Test]
    public function a_save_after_someone_else_saved_opens_the_conflict_dialog_and_writes_nothing(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = app(LedgerService::class)->saveDirectly(null, $define->id, [0 => '初期', 1 => ''], [], $this->user->id);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id]);
        app(LedgerService::class)->saveDirectly($ledger->id, $define->id, [0 => '相手の値', 1 => ''], [], $this->other->id);
        $diffs = LedgerDiff::where('ledger_id', $ledger->id)->count();

        $component->set('content.0', '自分の値')->call('saveDirectly');

        $component->assertSet('showEditConflict', true)
            ->assertSet('editConflict.modifier_name', '相手 太郎')
            ->assertSee(__('ledger.edit_conflict.title'));
        $this->assertSame($diffs, LedgerDiff::where('ledger_id', $ledger->id)->count());
        $this->assertSame('相手の値', Ledger::find($ledger->id)->content[0]);

        // 上書きを選べば保存でき、読み直しを選べば相手の値に更新される
        $component->call('overrideConflict')->assertSet('showEditConflict', false);
        $this->assertSame('自分の値', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function choosing_reload_in_the_conflict_dialog_brings_in_the_other_value_and_closes_it(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = app(LedgerService::class)->saveDirectly(null, $define->id, [0 => '初期', 1 => ''], [], $this->user->id);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id]);
        app(LedgerService::class)->saveDirectly($ledger->id, $define->id, [0 => '相手の値', 1 => ''], [], $this->other->id);

        $component->set('content.0', '自分の値')->call('saveDirectly')->assertSet('showEditConflict', true);
        $component->call('reloadAfterConflict')->assertSet('showEditConflict', false);

        // 自分の値は捨てられ、相手の値が画面に入る。保存は 1 件も増えない
        $this->assertSame('相手の値', $component->get('content.0'));
        $this->assertSame('相手の値', Ledger::find($ledger->id)->content[0]);
    }

    // ---- I01/I02 作成中の下書きの衝突（#533。旧 CreateColumnWorkflowTest の同名の組と同じ扱いか） ----

    #[Test]
    public function a_create_form_that_saved_a_draft_detects_a_conflict_on_the_next_draft_save(): void
    {
        $define = $this->makeDefine(workflow: true);
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id]);

        // 最初の保存は照合しない。続けての保存は、自分の保存で進んだ版を基準にするので衝突しない
        $component->set('content.0', '最初')->call('saveDraft')->assertSet('showEditConflict', false);
        $ledgerId = (int) $component->get('ledgerId');
        $this->assertGreaterThan(0, $ledgerId);
        $component->set('content.0', '二度目')->call('saveDraft')->assertSet('showEditConflict', false);

        // 別の経路が版を進めたあとの保存は、止まって何も書かない
        app(WorkflowService::class)->saveDraft($ledgerId, $define->id, [0 => '相手', 1 => ''], [], $this->other->id);
        $diffs = LedgerDiff::where('ledger_id', $ledgerId)->count();
        $component->set('content.0', '自分')->call('saveDraft')
            ->assertSet('showEditConflict', true)
            ->assertSet('editConflict.modifier_name', '相手 太郎');
        $this->assertSame($diffs, LedgerDiff::where('ledger_id', $ledgerId)->count());
        $this->assertSame('相手', Ledger::find($ledgerId)->content[0]);

        // 読み直しは、保存済みの記録の編集画面へ移す（作成の URL にはレコードが無い）
        $component->call('reloadAfterConflict')
            ->assertRedirect(route('ledger.edit', ['tenant' => $define->tenant_id, 'ledgerId' => $ledgerId]));
    }

    #[Test]
    public function overriding_a_conflict_on_a_create_form_draft_saves_the_own_value(): void
    {
        $define = $this->makeDefine(workflow: true);
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id]);
        $component->set('content.0', '最初')->call('saveDraft');
        $ledgerId = (int) $component->get('ledgerId');

        app(WorkflowService::class)->saveDraft($ledgerId, $define->id, [0 => '相手', 1 => ''], [], $this->other->id);
        $component->set('content.0', '自分')->call('saveDraft')->assertSet('showEditConflict', true);
        $component->call('overrideConflict')->assertSet('showEditConflict', false);

        $this->assertSame('自分', Ledger::find($ledgerId)->content[0]);
    }

    // ---- 段階 3 アップロード中の保存を、サーバ側でも拒む（計画 §5.6） ----

    #[Test]
    public function every_save_is_refused_while_an_upload_is_in_progress_and_works_once_it_is_done(): void
    {
        // 画面のボタンの無効をすり抜けた保存（二重押し、将来のキーボード操作）を、サーバ側で止める
        $define = $this->makeDefine(workflow: false);

        $create = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備')
            ->set('uploadingCount', 2)
            ->call('saveDirectly');
        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
        $this->assertStringContainsString(
            trim(json_encode('アップロード中の添付が2件あります'), '"'),
            implode('', array_column($create->effects['xjs'] ?? [], 'expression'))
        );

        // 終われば（件数が 0 に戻れば）同じ画面から保存できる
        $create->set('uploadingCount', 0)->call('saveDirectly');
        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function a_draft_and_a_pending_confirm_are_refused_too_while_uploading(): void
    {
        $workflowDefine = $this->makeDefine(workflow: true);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $workflowDefine->id])
            ->set('content.0', '下書き')
            ->set('uploadingCount', 1)
            ->call('saveDraft');
        $this->assertSame(0, Ledger::where('ledger_define_id', $workflowDefine->id)->count());

        // 点検待ちの保存は、確認を開く前に止まる。確認も開かず、状態も内容も変わらない
        $ledger = $this->draftLedger($workflowDefine);
        $inspector = $this->makeWorkflowUser('f6-flow-inspector2', FolderPermissionType::INSPECT);
        app(WorkflowService::class)->requestInspection($ledger->id, $this->user->id, $inspector->id, '見本');

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->set('uploadingCount', 1)
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', false);
        $this->assertSame('初期', $ledger->fresh()->content[0]);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $ledger->fresh()->status);
    }

    #[Test]
    public function the_uploading_count_is_sent_with_the_next_call_by_the_form_not_with_a_round_trip_of_its_own(): void
    {
        // 件数を Livewire へ渡す配線が、画面の送信中のイベントについている（往復を足さない `false`）
        $define = $this->makeDefine(workflow: false);
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringContainsString("\$wire.\$set('uploadingCount', uploadingTotal(), false)", $html);
    }

    // ---- 継承の守り ----

    /**
     * v2 は保存の処理を旧のクラスから継承しており、上書きしていない。
     * 上書きされたら落ちる。その処理に、v2 の側の証拠（上の試験の足し）を求める。
     */
    #[Test]
    public function the_save_methods_are_inherited_from_the_old_components_not_overridden(): void
    {
        $createInherited = [
            'saveDirectly', 'saveDraft', 'requestInspection', 'openAssigneeModal', 'handleNewFileRemoval',
            'mergeFilesForSave', 'processFilesForSave', 'addAttachedFileRecordIfNecessary',
        ];
        foreach ($createInherited as $method) {
            $declaring = (new ReflectionMethod(FormCreate::class, $method))->getDeclaringClass()->getName();
            $this->assertNotSame(FormCreate::class, $declaring, "FormCreate::{$method} が上書きされている");
            $this->assertTrue(is_a(FormCreate::class, $declaring, true), "FormCreate::{$method} の定義元 {$declaring} が親にない");
        }

        $editInherited = [
            'saveDirectly', 'saveDraft', 'requestInspection', 'saveChanges', 'saveChangesAndReturnToDraft',
            'handleFileRemoval', 'cancelPendingAttachment', 'mergeFilesForSave', 'processFilesForSave',
            'overrideConflict', 'reloadAfterConflict', 'closeConflict',
        ];
        foreach ($editInherited as $method) {
            $declaring = (new ReflectionMethod(FormEdit::class, $method))->getDeclaringClass()->getName();
            $this->assertNotSame(FormEdit::class, $declaring, "FormEdit::{$method} が上書きされている");
            $this->assertTrue(is_a(FormEdit::class, $declaring, true), "FormEdit::{$method} の定義元 {$declaring} が親にない");
        }
    }
}
