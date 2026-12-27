<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormCreate;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\UserService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 保存前の確認を、どの保存でも出す（#527 の段階 2、計画 §5.5 と決定 21、決定 25）。
 *
 * - 保存（ワークフローの無い台帳）と作成中に戻る保存は、確認を出す。内容の検証が通ってから開く
 * - 下書き保存は確認を出さない。取り込みの実行中と代理の編集のときだけ出す
 * - 編集の確認は、変更した項目の前と後を載せる。元へ戻した項目は載せない
 * - 代理の下書き保存は、理由が必須で、下書きの履歴に残る
 *
 * できないこと: 承認済みは確認も開かない。確認の種類はクライアントが書き換えられるので、確定のたびに今の状態で確かめる。
 */
class FormSaveConfirmTest extends TestCase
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

    /** 作成者ではない別の利用者（同じロールで、書き込める）に切り替える。 */
    private function actAsAnotherEditor(): User
    {
        $this->other->assignRole($this->role);
        $this->actingAs($this->other);

        return $this->other;
    }

    #[Test]
    public function a_create_save_asks_first_shows_the_summary_and_saves_on_confirm(): void
    {
        $define = $this->makeDefine(workflow: false);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備')
            ->call('openSaveConfirm', 'save')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-create-summary')
            ->assertSeeHtml('data-ll-confirm-values')
            ->assertSeeHtml('data-ll-confirm-after')
            ->assertDontSeeHtml('data-ll-confirm-diff')
            ->assertDontSeeHtml('data-ll-confirm-reason');

        $component->assertSee(__('ledger.form_v2.confirm_after_save_create'))
            ->assertSee(__('ledger.form_v2.confirm_ok_save'))
            ->assertSee('受変電設備');
        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());

        $component->call('runConfirmedSave')->assertSet('confirmingEdit', false);
        $this->assertSame('受変電設備', Ledger::where('ledger_define_id', $define->id)->firstOrFail()->content[0]);
    }

    #[Test]
    public function the_content_is_checked_before_the_confirm_opens(): void
    {
        // モックの `tryAction` と同じ。誤りがあるまま確認を開かず、誤りを画面に出す
        $define = $this->makeDefine(workflow: false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '')
            ->call('openSaveConfirm', 'save')
            ->assertHasErrors(['content.0'])
            ->assertSet('confirmingEdit', false);
    }

    #[Test]
    public function a_draft_save_skips_the_confirm_unless_an_import_runs(): void
    {
        $define = $this->makeDefine(workflow: true);

        // ふだんは確認を出さず、そのまま保存して画面に留まる（決定 21）
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '下書き')
            ->call('openSaveConfirm', 'draft')
            ->assertSet('confirmingEdit', false)
            ->assertNoRedirect();
        $this->assertSame(WorkflowStatus::DRAFT, Ledger::where('ledger_define_id', $define->id)->firstOrFail()->status);

        // 取り込みの実行中は、同じ 1 枚で注意を出す
        LedgerImportRun::create([
            'tenant_id' => $this->tenant->id, 'ledger_define_id' => $define->id, 'user_id' => $this->user->id,
            'mode' => 'overwrite', 'original_filename' => '見本.csv', 'stored_path' => 'tenants/demo/imports/x.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);
        $component->set('content.0', '二度目')
            ->call('openSaveConfirm', 'draft')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-import')
            ->assertSee(__('ledger.form_v2.confirm_ok_draft'));

        $component->call('runConfirmedSave')->assertSet('confirmingEdit', false);
        $this->assertSame('二度目', Ledger::where('ledger_define_id', $define->id)->firstOrFail()->content[0]);
    }

    #[Test]
    public function an_edit_confirm_lists_only_what_changed_and_leaves_out_what_was_put_back(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = app(LedgerService::class)->saveDirectly(null, $define->id, [0 => '初期', 1 => '備考の元'], [], $this->user->id);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->set('content.1', '備考の元')
            ->call('openSaveConfirm', 'save')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-diff')
            ->assertSeeHtml('data-ll-confirm-change="0"')
            ->assertDontSeeHtml('data-ll-confirm-change="1"')
            ->assertSee('初期')
            ->assertSee('直した値');

        // 元へ戻せば、変更はなくなる
        $component->call('cancelSaveConfirm')->set('content.0', '初期')->call('openSaveConfirm', 'save')
            ->assertSeeHtml('data-ll-confirm-no-changes')
            ->assertDontSeeHtml('data-ll-confirm-change="0"');
    }

    #[Test]
    public function a_draft_edit_by_the_creator_saves_without_a_confirm(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', false);

        $this->assertSame('直した値', $ledger->fresh()->content[0]);
    }

    #[Test]
    public function a_proxy_draft_save_asks_for_a_reason_and_the_reason_stays_in_the_history(): void
    {
        // SC4 と決定 25。代理で直した作成中の記録の下書き保存だけ、理由つきの確認を出す
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);
        $leader = $this->actAsAnotherEditor();

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '代理で直した値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-proxy')
            ->assertSeeHtml('data-ll-confirm-reason-required');

        $component->call('runConfirmedSave')->assertHasErrors(['editReason']);
        $this->assertSame('初期', $ledger->fresh()->content[0]);

        $component->set('editReason', '圧力計の読み違いを修正')->call('runConfirmedSave')->assertHasNoErrors();

        $saved = $ledger->fresh();
        $this->assertSame('代理で直した値', $saved->content[0]);
        $this->assertSame(WorkflowStatus::DRAFT, $saved->status);
        $this->assertSame('圧力計の読み違いを修正', $saved->latestDiff()->first()->comments);
        $this->assertSame($leader->id, (int) $saved->modifier_id);
        // 理由は次の保存へ持ち越さない
        $component->assertSet('editReason', null);
    }

    #[Test]
    public function a_save_that_the_current_state_does_not_allow_opens_no_confirm_and_a_forged_kind_is_refused(): void
    {
        $workflowDefine = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($workflowDefine);

        // ワークフローのある台帳の直接保存は、確認も開かない
        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->call('openSaveConfirm', 'save')
            ->assertSet('confirmingEdit', false);

        // クライアントが確認の種類を書き換えても、確定は今の状態で許す種類だけを通す
        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->set('confirmAction', 'pending')
            ->set('confirmingEdit', true)
            ->call('runConfirmedSave')
            ->assertSet('confirmingEdit', false);

        $this->assertSame('初期', $ledger->fresh()->content[0]);
    }

    #[Test]
    public function an_approved_record_opens_no_confirm(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->approvedLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', false);

        $this->assertSame(WorkflowStatus::APPROVED, $ledger->fresh()->status);
    }

    // ---- レビュー（#527）の指摘への対応 ----

    #[Test]
    public function the_draft_shortcut_and_the_confirm_recheck_the_save_permission_every_time(): void
    {
        // 指摘 1。確認を出さない下書き保存の近道も、mount のあとに権限を失った利用者を通さない
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値');

        $this->user->roles()->detach();
        $this->user->unsetRelation('roles')->unsetRelation('organizations');
        app(UserService::class)->flushAllUserPermissionsCache();

        $component->call('openSaveConfirm', 'draft')->assertSet('confirmingEdit', false);

        $this->assertSame('初期', $ledger->fresh()->content[0]);
    }

    #[Test]
    public function a_create_form_rechecks_the_create_permission_when_saving(): void
    {
        $define = $this->makeDefine(workflow: false);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', '受変電設備');

        $this->user->roles()->detach();
        $this->user->unsetRelation('roles')->unsetRelation('organizations');
        app(UserService::class)->flushAllUserPermissionsCache();

        $component->call('openSaveConfirm', 'save')->assertSet('confirmingEdit', false);

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function the_target_definition_cannot_be_rewritten_from_the_browser(): void
    {
        // 指摘 1。保存先の台帳定義を書き換えて、作成権限を確かめていない定義へ向けられない
        $define = $this->makeDefine(workflow: false);
        $other = $this->makeDefine(workflow: false);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->set('ledgerDefineId', $other->id);
    }

    #[Test]
    public function closing_the_confirm_also_drops_its_kind(): void
    {
        // 指摘 3。Esc や背景の押下で閉じたあと、古い種類が、旧の経路が開く次の確認へ残らない
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);
        $this->actAsAnotherEditor();

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '代理で直した値')
            ->call('openSaveConfirm')
            ->assertSet('confirmAction', 'draft')
            ->set('confirmingEdit', false)
            ->assertSet('confirmAction', '');
    }

    #[Test]
    public function the_version_is_announced_only_when_the_content_will_change(): void
    {
        // nit-1。変更が無ければ版は上がらないので、保存後の状態に次の版を予告しない
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);
        $inspector = $this->makeWorkflowUser('f6-confirm-inspector', FolderPermissionType::INSPECT);
        app(WorkflowService::class)->requestInspection($ledger->id, $this->user->id, $inspector->id, '見本');
        $version = (int) $ledger->fresh()->version;

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->call('openSaveConfirm');
        $component->assertSee(__('ledger.form_v2.confirm_after_pending', ['version' => $version]));

        $component->call('cancelSaveConfirm')->set('content.0', '直した値')->call('openSaveConfirm');
        $component->assertSee(__('ledger.form_v2.confirm_after_pending', ['version' => $version + 1]));
    }

    #[Test]
    public function a_reason_the_form_did_not_ask_for_is_not_saved(): void
    {
        // nit-4。理由の欄を出さない本人の下書き保存に、書き換えた理由を載せられない
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->set('editReason', '欄を出していない理由')
            ->call('openSaveConfirm');

        $this->assertSame('直した値', $ledger->fresh()->content[0]);
        // Mroonga は NULL を空文字で返す（開発規約 の Mroonga の注意）
        $this->assertEmpty($ledger->fresh()->latestDiff()->first()->comments);
    }

    #[Test]
    public function the_confirm_submits_on_enter_only_outside_input_fields_and_shows_the_hint(): void
    {
        $define = $this->makeDefine(workflow: false);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'save')
            ->html();

        // Enter は、入力欄、ボタン、リンク、担当者の選択の中では効かない（改行と選択を奪わない）。確定の枠に Enter の合図
        $this->assertStringContainsString('@keydown.enter', $html);
        $this->assertStringContainsString('textarea, input, select, button, a, summary, [data-ll-confirm-assignee]', $html);
        $this->assertMatchesRegularExpression('/data-ll-confirm-submit[^>]*>.*<kbd[^>]*>Enter<\/kbd>/s', $html);
    }

    #[Test]
    public function the_confirm_puts_the_focus_on_the_submit_button_only_when_no_field_needs_it(): void
    {
        $define = $this->makeDefine(workflow: false);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'save')
            ->html();

        // 開いた直後の Enter が「戻る」を押さないように、確定ボタンが先にフォーカスを得る。押しっぱなしの繰り返しは無視する
        $this->assertMatchesRegularExpression('/data-ll-confirm-submit[^>]*autofocus/s', $html);
        $this->assertStringContainsString('@keydown.enter.capture', $html);
        $this->assertStringContainsString('$event.repeat', $html);
    }
}
