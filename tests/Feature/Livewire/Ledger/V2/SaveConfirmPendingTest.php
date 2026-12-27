<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * F6 の N1（#527）。点検待ちと承認待ちの記録を編集画面から保存できるようにする。
 *
 * 照合（`内部の設計メモ` の B1）で、v2 に `confirmingEdit` の束縛が無く、
 * 「上書きする」を押しても画面が何も出ないことを確かめた。旧画面にはモーダルがある
 * （`modify-column.blade.php:274-288`）。この試験はその抜けを塞ぐ。
 *
 * できないこと（negative-boundaries P1 UC1、P2 UC1）:
 * - 承認済みの記録を編集できない（`WorkflowStatus::APPROVED` は対象外）
 * - 代理の操作を本人名義で残さない（`causer` は実行者）
 */
class SaveConfirmPendingTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Role $role;

    protected User $user;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        $this->role = Role::findOrCreate('f6-save-confirm-editor', 'web');
        $this->role->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($this->role);
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'F6 保存の確認', 'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $this->role->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
    }

    // 点検と承認はフォルダ権限で見る（WorkflowService::requestApproval の hasFolderPermission）。
    private function makeWorkflowUser(string $roleName, FolderPermissionType $permission): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo(['view_ledgers']);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => $permission,
            'modifier_id' => $this->user->id,
        ]);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * 実際にワークフローを進めて、检查待ちか承認待ちにする。
     * 状態を直接書くと版の履歴が無く、後続の保存が失われるため、正本の経路を通す。
     */
    private function makePendingLedger(WorkflowStatus $status): Ledger
    {
        $define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'title' => 'F6 保存の確認の見本',
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                (object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'required' => true, 'group' => '対象設備', 'order' => 1, 'options' => [], 'file' => null, 'sort_index' => null],
            ],
        ]);
        // workflow_enabled は fillable に無いので DB を直接書く
        DB::table('ledger_defines')->where('id', $define->id)->update(['workflow_enabled' => 1]);

        $inspector = $this->makeWorkflowUser('f6-inspector', FolderPermissionType::INSPECT);
        $approver = $this->makeWorkflowUser('f6-approver', FolderPermissionType::APPROVE);

        $ledger = app(WorkflowService::class)->saveDraft(
            null, $define->id, [0 => '受変電設備'], [], $this->user->id
        )['ledger'];

        $workflow = app(WorkflowService::class);
        $workflow->requestInspection($ledger->id, $this->user->id, $inspector->id, '見本: 点検依頼');

        if ($status === WorkflowStatus::PENDING_APPROVAL) {
            $workflow->requestApproval($ledger->id, $approver->id, $inspector->id, '見本: 点検完了');
        }

        if ($status === WorkflowStatus::APPROVED) {
            $workflow->requestApproval($ledger->id, $approver->id, $inspector->id, '見本: 点検完了');
            $workflow->approve($ledger->id, $approver->id, '見本: 承認');
        }

        return $ledger->fresh();
    }

    #[Test]
    public function a_pending_record_asks_before_saving_instead_of_going_silent(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveChanges');

        // サーバ側の状態は立つ（ModifyColumn::saveChanges がそうする）
        $component->assertSet('confirmingEdit', true);

        // だが v2 の HTML にその束縛が無いので、利用者には何も見えない（B1 の再现）
        $component->assertSeeHtml('data-ll-save-confirm');
        $component->assertSeeHtml('wire:model="editReason"');
        $component->assertSeeHtml('runConfirmedSave');
    }

    #[Test]
    public function confirming_saves_back_to_draft_with_the_reason(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveChanges')
            ->set('editReason', '点検の誤り')
            ->call('saveChangesAndReturnToDraft');

        $saved = Ledger::find($ledger->id);

        $this->assertSame(WorkflowStatus::DRAFT, $saved->status);
        $this->assertSame('直した値', $saved->content[0]);
    }

    #[Test]
    public function the_reason_reaches_the_diff_for_the_next_reviewer(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveChanges')
            ->set('editReason', '点検の誤り')
            ->call('saveChangesAndReturnToDraft');

        $diff = Ledger::find($ledger->id)->latestDiff()->first();

        $this->assertNotNull($diff);
        $this->assertSame('点検の誤り', $diff->comments);
    }

    #[Test]
    public function pending_approval_behaves_the_same_as_pending_inspection(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_APPROVAL);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveChanges')
            ->assertSet('confirmingEdit', true)
            ->set('editReason', '承認前の誤り')
            ->call('saveChangesAndReturnToDraft');

        $this->assertSame(WorkflowStatus::DRAFT, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function an_approved_record_still_cannot_be_saved(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::APPROVED);
        $before = Ledger::find($ledger->id)->content;

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->call('saveChanges')
            ->assertSet('confirmingEdit', false);

        $this->assertSame($before, Ledger::find($ledger->id)->content);
        $this->assertSame(WorkflowStatus::APPROVED, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function one_confirm_is_shown_and_the_run_import_notice_rides_along(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        // 取り込みの実行中を作る
        LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'user_id' => $this->user->id,
            'mode' => 'overwrite',
            'original_filename' => '見本.csv',
            'stored_path' => 'tenants/demo/imports/showcase.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm');

        // 確認は 1 枚。取り込みの注意は同じ 1 枚の中に出る（計画 §5.5 の「2 枚続けない」）
        $component->assertSet('confirmingEdit', true)
            ->assertSet('showImportConfirm', false)
            ->assertSeeHtml('data-ll-save-confirm')
            ->assertSeeHtml('data-ll-confirm-import');

        // 確定すると 2 枚目を出さずに保存し、確認は閉じる
        $component->set('editReason', '点検の誤り')->call('runConfirmedSave')
            ->assertSet('confirmingEdit', false)
            ->assertSet('showImportConfirm', false);

        $this->assertSame(WorkflowStatus::DRAFT, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function cancelling_the_confirm_saves_nothing_and_asks_again_next_time(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('saveChanges')
            ->call('cancelSaveConfirm');

        $component->assertSet('confirmingEdit', false);
        $this->assertSame('受変電設備', Ledger::find($ledger->id)->content[0]);

        // 次回の保存でまた確認を出す（取り込みの確認が残っていないことも見る）
        $component->call('saveChanges')->assertSet('confirmingEdit', true);
    }

    #[Test]
    public function an_import_that_starts_after_open_is_shown_before_the_save(): void
    {
        // コードレビュー #527 の F1。mount のあとに始まった取り込みを、
        // 見ていないまま確認を済ませて終わらせない。
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm');

        // 開いた時点では取り込みが無いので、確認は作業中のみ
        $component->assertSet('confirmingEdit', true)->assertSet('activeImportId', null);

        // ここで他人が取り込みを始める
        LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'user_id' => $this->user->id,
            'mode' => 'overwrite',
            'original_filename' => '後から始まった.csv',
            'stored_path' => 'tenants/demo/imports/late.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);

        // 確定を試す: 注意を出し直すだけで、保存はしない
        $component->call('runConfirmedSave')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-import');
        $this->assertNotNull($component->get('activeImportId'), '注意を出し直したあと、取込 ID は入っている');

        $this->assertSame('受変電設備', Ledger::find($ledger->id)->content[0]);

        // 注意を見たうえで確定すれば、保存される
        $component->call('runConfirmedSave')->assertSet('confirmingEdit', false);
        $this->assertSame('直した値', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function confirming_without_edit_permission_saves_nothing(): void
    {
        // コードレビュー #527 の F2。公開プロパティはクライアントから書き換えられるので、
        // 保存の資格は runConfirmedSave のなかで確かめる（mount の検査は /livewire/update を通らない）。
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', true);

        // 開いたあとに書き込み権限を外す（ロールの付け替えに相当する）。
        // 権限はキャッシュされるので、開発規約 に従って明示的に捨てる。
        $this->user->roles()->detach();
        $this->user->unsetRelation('roles')->unsetRelation('organizations');
        app(UserService::class)->flushAllUserPermissionsCache();

        $component->call('runConfirmedSave');

        $this->assertSame('受変電設備', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);
    }

    // 以下は、ペルソナとシナリオで決めた動き（SC3 の事務は本人の誤記直し、SC4 の現場リーダーは代理）。

    /** 作成者ではない別の利用者（同じロールで、書き込める）に切り替える。 */
    private function actAsAnotherEditor(): User
    {
        $other = User::factory()->create();
        $other->assignRole($this->role);
        $this->actingAs($other);

        return $other;
    }

    #[Test]
    public function the_reason_stays_optional_for_the_creator_fixing_their_own_typo(): void
    {
        // SC3。1 項目の誤記直しを、理由の入力で止めない（正本 WorkFlow.md §3 は「任意推奨」）
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm')
            ->assertSeeHtml('data-ll-confirm-reason')
            ->assertDontSeeHtml('data-ll-confirm-proxy')
            ->assertDontSeeHtml('data-ll-confirm-reason-required')
            ->call('runConfirmedSave')
            ->assertHasNoErrors();

        $this->assertSame(WorkflowStatus::DRAFT, Ledger::find($ledger->id)->status);
        $this->assertSame('直した値', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function a_proxy_edit_needs_a_reason_and_says_the_history_carries_the_editors_name(): void
    {
        // SC4。修正の理由が次の確認者に伝わることが大事で、作成者ではない人が直すときは必須にする。
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);
        $leader = $this->actAsAnotherEditor();

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '代理で直した値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-proxy')
            ->assertSeeHtml('data-ll-confirm-reason-required');

        // 理由なしでは保存されない。サーバ側で止め、画面には理由の欄の下にエラーが出る
        $component->call('runConfirmedSave')->assertHasErrors(['editReason']);
        $this->assertSame('受変電設備', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);

        // 空白だけも理由にならない
        $component->set('editReason', '   ')->call('runConfirmedSave')->assertHasErrors(['editReason']);

        // 理由を書けば保存でき、履歴は代理で直した人の名前で残る（本人名義にはならない）
        $component->set('editReason', '圧力計の読み違いを修正')->call('runConfirmedSave')->assertHasNoErrors();

        $saved = Ledger::find($ledger->id);
        $this->assertSame(WorkflowStatus::DRAFT, $saved->status);
        $this->assertSame('代理で直した値', $saved->content[0]);
        $this->assertSame('圧力計の読み違いを修正', $saved->latestDiff()->first()->comments);
        $this->assertSame($leader->id, (int) $saved->modifier_id);
        $this->assertNotSame((int) $saved->creator_id, (int) $saved->modifier_id);
    }

    #[Test]
    public function closing_with_escape_or_the_backdrop_is_allowed_and_cancels_nothing_but_the_save(): void
    {
        // モックの `#confirm` と v2 の他のダイアログと同じ。閉じても何も保存されない。
        // 閉じられない作り（persistent）だと、背景の押下も Esc も効かず、戻る手段がボタンだけになる。
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm');

        // 確認の dialog の中だけを取り出す（隣の dialog に当たらないよう、確認の印から前へ遡る）
        $html = $component->html();
        $mark = (int) strpos($html, 'data-ll-save-confirm');
        $start = (int) strrpos(substr($html, 0, $mark), '<dialog');
        $dialog = substr($html, $start, (int) strpos($html, '</dialog>', $mark) - $start);

        $this->assertStringContainsString('modal-backdrop', $dialog);
        $this->assertStringContainsString('@keydown.escape.window', $dialog);
        $this->assertStringContainsString('$wire.confirmingEdit = false', $dialog);
    }

    #[Test]
    public function a_state_change_while_the_confirm_is_open_is_told_not_swallowed(): void
    {
        // 確認を開いている間に、別の人が承認した。押しても何も起きず、確認が開いたままになるのは、
        // 利用者から見て壊れている。閉じて、状態が変わったと伝える。
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_APPROVAL);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '変えようとした値')
            ->call('openSaveConfirm')
            ->assertSet('confirmingEdit', true);

        $approver = User::where('id', '!=', $this->user->id)->orderByDesc('id')->first();
        app(WorkflowService::class)->approve($ledger->id, $approver->id, '別の人が承認');

        $component->call('runConfirmedSave')->assertSet('confirmingEdit', false);

        // 伝えたことは Toast（JS の呼び出し）として画面へ返る。呼び出しの中の文字は `\uXXXX` で入る
        $expressions = implode('', array_column($component->effects['xjs'] ?? [], 'expression'));
        $this->assertStringContainsString(trim(json_encode('状態が変わりました'), '"'), $expressions);

        $saved = Ledger::find($ledger->id);
        $this->assertSame(WorkflowStatus::APPROVED, $saved->status);
        $this->assertSame('受変電設備', $saved->content[0]);
    }

    #[Test]
    public function the_confirm_tells_the_after_state_and_the_current_status_in_the_words_of_the_screen(): void
    {
        $ledger = $this->makePendingLedger(WorkflowStatus::PENDING_INSPECTION);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '直した値')
            ->call('openSaveConfirm')
            ->assertSeeHtml('data-ll-confirm-after')
            ->assertSee(__('ledger.form_v2.confirm_back'))
            ->assertSee('点検待ち')
            ->assertDontSee('再度申請')
            ->assertDontSee('続行しますか');
    }
}
