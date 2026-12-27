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
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 点検の依頼を、保存前の確認の中で行う（#527 の段階 2b、計画 §5.5）。
 *
 * - 確認に担当者の選択を含め、確定で下書き保存と点検の依頼を 1 回でつなぐ
 * - 担当者は必須で、権限のない人はサーバ側で拒む
 * - 下書き保存が書けなかったときは、依頼しない
 */
class FormRequestInspectionConfirmTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected User $inspector;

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
        $role = Role::findOrCreate('f6-2b-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'F6 2b', 'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);

        $inspectRole = Role::findOrCreate('f6-2b-inspector', 'web');
        $inspectRole->givePermissionTo(['view_ledgers']);
        RoleFolderPermission::create([
            'role_id' => $inspectRole->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::INSPECT, 'modifier_id' => $this->user->id,
        ]);
        $this->inspector = User::factory()->create();
        $this->inspector->assignRole($inspectRole);
    }

    private function define(): LedgerDefine
    {
        $define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $this->folder->id, 'title' => 'F6 2b 流れ',
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
            'column_define' => [
                (object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'required' => true, 'group' => '対象', 'order' => 1, 'options' => [], 'file' => null, 'sort_index' => null],
            ],
        ]);
        DB::table('ledger_defines')->where('id', $define->id)->update(['workflow_enabled' => 1]);

        return $define->fresh();
    }

    private function draft(LedgerDefine $define): Ledger
    {
        return app(WorkflowService::class)->saveDraft(null, $define->id, [0 => '初期'], [], $this->user->id)['ledger'];
    }

    #[Test]
    public function a_new_record_saves_the_draft_and_requests_inspection_in_one_confirm(): void
    {
        $define = $this->define();

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->assertSet('confirmingEdit', true)
            ->assertSet('confirmAction', 'request')
            ->assertSeeHtml('data-ll-confirm-assignee')
            ->set('requestAssigneeId', $this->inspector->id)
            ->set('requestComment', '今日中にお願いします')
            ->call('runConfirmedSave')
            ->assertSet('confirmingEdit', false)
            ->assertHasNoErrors();

        $ledger = Ledger::where('ledger_define_id', $define->id)->firstOrFail();
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $ledger->status);
        $this->assertSame($this->inspector->id, (int) $ledger->latestDiff->inspector_id);
        $this->assertSame('今日中にお願いします', $ledger->latestDiff->comments);
    }

    #[Test]
    public function an_existing_draft_requests_inspection_from_the_confirm(): void
    {
        $ledger = $this->draft($this->define());

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $this->inspector->id)
            ->call('runConfirmedSave');

        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $ledger->fresh()->status);
    }

    #[Test]
    public function the_assignee_is_required_and_nothing_is_saved_without_one(): void
    {
        $define = $this->define();

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->call('runConfirmedSave')
            ->assertHasErrors(['requestAssigneeId'])
            ->assertSet('confirmingEdit', true);

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function a_user_without_inspect_permission_is_refused_on_the_server(): void
    {
        $define = $this->define();
        $outsider = User::factory()->create();

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $outsider->id)
            ->call('runConfirmedSave')
            ->assertHasErrors(['requestAssigneeId']);

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function the_request_confirm_does_not_open_when_the_content_is_invalid(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define()->id])
            ->call('openSaveConfirm', 'request')
            ->assertSet('confirmingEdit', false);
    }

    #[Test]
    public function a_pending_record_cannot_request_inspection_again(): void
    {
        $ledger = $this->draft($this->define());
        app(WorkflowService::class)->requestInspection($ledger->id, $this->user->id, $this->inspector->id, '依頼');

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('confirmAction', 'request')
            ->set('confirmingEdit', true)
            ->set('requestAssigneeId', $this->inspector->id)
            ->call('runConfirmedSave');

        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $ledger->fresh()->status);
    }

    #[Test]
    public function when_only_the_request_fails_the_draft_stays_and_the_screen_says_so(): void
    {
        $define = $this->define();
        $this->partialMock(WorkflowService::class, function ($mock) {
            $mock->shouldReceive('requestInspection')->once()->andThrow(new \RuntimeException('request failed'));
        });

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $this->inspector->id)
            ->call('runConfirmedSave')
            ->assertSet('confirmingEdit', false)
            ->assertSet('ledgerRecord.status', WorkflowStatus::DRAFT);

        // 下書きは 1 件だけ残り、点検待ちにはなっていない（二重に作られない）
        $ledgers = Ledger::where('ledger_define_id', $define->id)->get();
        $this->assertCount(1, $ledgers);
        $this->assertSame(WorkflowStatus::DRAFT, $ledgers->first()->status);
    }

    #[Test]
    public function when_the_draft_save_stops_on_validation_nothing_is_saved_and_no_request_is_made(): void
    {
        $define = $this->define();
        $this->partialMock(WorkflowService::class, function ($mock) {
            $mock->shouldNotReceive('requestInspection');
        });

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $this->inspector->id)
            ->set('content.0', '') // 確認を開いたあとに、必須の値が空になった
            ->call('runConfirmedSave');

        $component->assertHasErrors();
        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function when_the_draft_save_fails_without_writing_no_request_is_made(): void
    {
        $define = $this->define();
        Log::spy();
        $this->partialMock(WorkflowService::class, function ($mock) {
            $mock->shouldReceive('saveDraft')->once()->andThrow(new \RuntimeException('draft failed'));
        });

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content.0', 'ポンプ A')
            ->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $this->inspector->id)
            ->call('runConfirmedSave')
            ->assertSet('confirmingEdit', false);

        $this->assertSame(0, Ledger::where('ledger_define_id', $define->id)->count());
        // 依頼まで進んでいたら、依頼の失敗が記録に出る。下書きが書けていないので、依頼へ進んではいけない
        Log::shouldHaveReceived('error')->with(\Mockery::pattern('/Draft save failed/'))->atLeast()->once();
        Log::shouldNotHaveReceived('error', [\Mockery::pattern('/Inspection request failed after draft save/')]);
    }

    #[Test]
    public function a_conflict_during_the_request_says_the_request_is_not_done_yet(): void
    {
        $ledger = $this->draft($this->define());
        $other = User::factory()->create();

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id]);
        app(WorkflowService::class)->saveDraft($ledger->id, $ledger->ledger_define_id, [0 => '相手の値'], [], $other->id);

        $component->call('openSaveConfirm', 'request')
            ->set('requestAssigneeId', $this->inspector->id)
            ->call('runConfirmedSave')
            ->assertSet('showEditConflict', true)
            ->assertSet('requestDroppedByConflict', true)
            ->assertSeeHtml('edit-conflict-request-not-done');

        $this->assertSame(WorkflowStatus::DRAFT, $ledger->fresh()->status);
    }
}
