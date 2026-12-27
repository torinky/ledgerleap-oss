<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormCreate;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 保存前の確認の残り（#527 の段階 4）。
 *
 * - 保存して続けて作成（決定 4、15）: 保存してから、同じ台帳の空の作成画面へ移る。編集では許さない
 * - 採番の振り直し（決定 20）: 重なったら保存せず、次の番号へ振り直して確認の中で知らせる
 * - 点検の依頼だけが失敗したときの文言（N7）
 * - 削除（決定 19）: 権限があれば出す。承認済みでも出す
 */
class FormStage4Test extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        foreach (['view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('f6-s4-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'F6 s4', 'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
    }

    private function define(bool $workflow, bool $autoNumber = false): LedgerDefine
    {
        $columns = [
            (object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'required' => true, 'group' => '対象', 'order' => 1, 'options' => [], 'file' => null, 'sort_index' => null],
        ];
        if ($autoNumber) {
            $columns[] = (object) ['id' => 1, 'name' => '管理番号', 'type' => 'auto_number', 'required' => false, 'unique' => true, 'group' => '対象', 'order' => 2, 'options' => ['prefix' => 'INSP-', 'digits' => 3, 'revision' => ''], 'file' => null, 'sort_index' => null];
        }
        $define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $this->folder->id, 'title' => 'F6 s4 流れ',
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id, 'column_define' => $columns,
        ]);
        DB::table('ledger_defines')->where('id', $define->id)->update(['workflow_enabled' => $workflow ? 1 : 0]);

        return $define->fresh();
    }

    #[Test]
    public function save_and_continue_saves_then_goes_to_an_empty_create_screen(): void
    {
        $define = $this->define(false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'continue')
            ->assertSet('confirmAction', 'continue')
            ->call('runConfirmedSave')
            ->assertRedirect(route('ledger.create', ['tenant' => $this->tenant->id, 'ledgerDefineId' => $define->id]));

        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function save_and_continue_with_a_workflow_keeps_the_record_as_a_draft(): void
    {
        $define = $this->define(true);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'continue')
            ->call('runConfirmedSave')
            ->assertRedirect(route('ledger.create', ['tenant' => $this->tenant->id, 'ledgerDefineId' => $define->id]));

        $this->assertSame(WorkflowStatus::DRAFT, Ledger::where('ledger_define_id', $define->id)->firstOrFail()->status);
    }

    #[Test]
    public function save_and_continue_is_not_offered_when_editing(): void
    {
        $define = $this->define(false);
        $ledger = app(WorkflowService::class)->saveDraft(null, $define->id, [0 => '初期'], [], $this->user->id)['ledger'];

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->call('openSaveConfirm', 'continue')
            ->assertSet('confirmingEdit', false)
            ->call('continueFromConfirm')
            ->assertSet('confirmingEdit', false);
    }

    #[Test]
    public function a_duplicate_auto_number_is_reassigned_and_announced_before_saving(): void
    {
        $define = $this->define(false, autoNumber: true);
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id]);
        $first = $component->get('content.1');

        // 画面を開いたあとに、別の人が同じ番号で保存した
        app(WorkflowService::class)->saveDraft(null, $define->id, [0 => '先に保存', 1 => $first], [], $this->user->id);

        $component->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'save')
            ->assertSet('confirmingEdit', true)
            ->assertSeeHtml('data-ll-confirm-autonumber');

        $this->assertNotSame($first, $component->get('content.1'));
        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());

        $component->call('runConfirmedSave')->assertSet('confirmingEdit', false);
        $this->assertSame(2, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function the_delete_button_is_shown_to_a_user_who_may_delete(): void
    {
        $define = $this->define(false);
        $ledger = app(WorkflowService::class)->saveDraft(null, $define->id, [0 => '初期'], [], $this->user->id)['ledger'];

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->assertSeeHtml('data-ll-form-delete')
            ->assertSeeHtml('data-ll-form-delete-submit');

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->assertDontSeeHtml('data-ll-form-delete');
    }

    #[Test]
    public function the_local_draft_scope_is_built_from_tenant_user_mode_and_target(): void
    {
        $define = $this->define(false);
        $ledger = app(WorkflowService::class)->saveDraft(null, $define->id, [0 => '初期'], [], $this->user->id)['ledger'];

        $create = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();
        $edit = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->html();

        $this->assertStringContainsString('data-ll-restore', $create);
        $this->assertStringContainsString('data-ll-leave-keep', $create);
        // 鍵の材料（利用者、作成か編集か、対象）が、画面に渡っている。別の利用者と別のテナントの鍵は読まない（JS の試験）
        $this->assertStringContainsString('\\u0022userId\\u0022:\\u0022'.$this->user->id.'\\u0022', $create);
        $this->assertStringContainsString('\\u0022mode\\u0022:\\u0022create\\u0022,\\u0022targetId\\u0022:\\u0022'.$define->id.'\\u0022', $create);
        $this->assertStringContainsString('\\u0022mode\\u0022:\\u0022edit\\u0022,\\u0022targetId\\u0022:\\u0022'.$ledger->id.'\\u0022', $edit);
    }
}
