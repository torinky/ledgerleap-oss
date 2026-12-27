<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\WorkflowActionHost;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RecordActions;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Services\WorkflowService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 読むドロワーの操作の帯を受けて実行する部品（G2-b1、#634）。
 * 実行は WorkflowService の判定で止まり、担当でない利用者と、状態が替わったあとの古い操作は実行されない。
 */
class WorkflowActionHostTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Ledger $ledger;

    private User $inspector;

    private User $other;

    private User $claimer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('wf-host-reader', 'web');
        $role->givePermissionTo('view_ledgers');

        $this->inspector = User::factory()->create()->assignRole($role);
        $this->other = User::factory()->create()->assignRole($role);
        $this->claimer = User::factory()->create()->assignRole($role);

        $this->tenant->run(function () use ($role) {
            $folder = Folder::factory()->create();
            $define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [
                    ['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []],
                ],
            ]);
            $define->forceFill(['workflow_enabled' => true])->save();
            $this->ledger = Ledger::factory()->create([
                'ledger_define_id' => $define->id,
                'content' => ['ABC-1'],
                'status' => WorkflowStatus::PENDING_INSPECTION,
                'creator_id' => $this->other->id,
            ]);
            $diff = LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id,
                'ledger_define_id' => $define->id,
                'creator_id' => $this->other->id,
                'modifier_id' => $this->other->id,
                'inspector_id' => $this->inspector->id,
                'status' => WorkflowStatus::PENDING_INSPECTION,
                'content' => ['ABC-1'],
                'column_define' => $define->column_define,
            ]);
            $this->ledger->forceFill(['latest_diff_id' => $diff->id])->save();
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ,
                'modifier_id' => $this->inspector->id,
            ]);
            // 戻す実行は、点検者の担当に加えて、フォルダーの点検の権限（INSPECT）も要る（WorkflowService::returnToDraft）。
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::INSPECT,
                'modifier_id' => $this->inspector->id,
            ]);
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    #[Test]
    public function the_assigned_inspector_opens_the_return_dialog_and_needs_a_reason(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->inspector)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'return', $this->ledger->id)
                ->assertSet('dialogOpen', true)
                ->assertSet('dialogAction', 'return_to_draft')
                ->call('confirmDialog')
                ->assertHasErrors(['dialogComment' => 'required']);
        });

        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $this->tenant->run(fn () => $this->ledger->fresh()->status));
    }

    #[Test]
    public function returning_with_a_reason_moves_the_record_back_to_draft(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->inspector)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'return', $this->ledger->id)
                ->set('dialogComment', '数値が基準を外れている')
                ->call('confirmDialog')
                ->assertSet('dialogOpen', false)
                ->assertDispatched('ll-reader-refresh');

            $this->assertSame(WorkflowStatus::DRAFT, $this->ledger->fresh()->status);
        });
    }

    #[Test]
    public function a_user_who_is_not_assigned_cannot_open_the_return_dialog(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->other)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'return', $this->ledger->id)
                ->assertSet('dialogOpen', false);

            $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $this->ledger->fresh()->status);
        });
    }

    #[Test]
    public function a_stale_return_is_stopped_after_the_state_has_changed(): void
    {
        $this->tenant->run(function () {
            $component = Livewire::actingAs($this->inspector)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'return', $this->ledger->id)
                ->set('dialogComment', '理由');

            // ダイアログを開いたあとに、別の人が状態を替えた（承認済みになった）。
            $this->ledger->forceFill(['status' => WorkflowStatus::APPROVED])->save();

            $component->call('confirmDialog');

            $this->assertSame(WorkflowStatus::APPROVED, $this->ledger->fresh()->status);
        });
    }

    #[Test]
    public function a_user_with_the_permission_can_claim_the_task_with_an_optional_comment(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->claimer)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'claim', $this->ledger->id)
                ->assertSet('dialogOpen', true)
                ->assertSet('dialogAction', 'claim')
                ->call('confirmDialog')
                ->assertHasNoErrors()
                ->assertDispatched('ll-reader-refresh');

            $this->assertSame($this->claimer->id, $this->ledger->fresh()->latestDiff->inspector_id);
        });
    }

    #[Test]
    public function the_applicant_sees_the_reason_and_cannot_press_claim(): void
    {
        $this->tenant->run(function () {
            // 申請者（記録の作成者）。ダイアログは開くが、実行は無効で、理由が 1 行出る。コメント欄は出ない。
            Livewire::actingAs($this->other)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'claim', $this->ledger->id)
                ->assertSet('dialogOpen', true)
                ->assertSee('自分が作ったレコードの点検は担当できません。')
                ->assertDontSee('担当になる理由（任意）')
                ->call('confirmDialog')
                ->assertSet('dialogOpen', true)
                ->assertNotDispatched('ll-reader-refresh');

            $this->assertSame($this->inspector->id, $this->ledger->fresh()->latestDiff->inspector_id);
        });
    }

    #[Test]
    public function the_claim_dialog_shows_the_role_notice_next_step_and_current_assignee(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->claimer)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'claim', $this->ledger->id)
                ->assertSee('あなたが点検者になります。')
                ->assertSee('申請者と元の担当者にも知らせます。')
                ->assertSee('担当になるだけでは、点検は終わりません。')
                ->assertSee('いまの担当者')
                ->assertSee($this->inspector->name)
                ->assertSee('担当になる理由（任意）');
        });
    }

    #[Test]
    public function the_current_assignee_is_not_offered_the_claim_dialog_and_the_service_names_the_reason(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->inspector)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'claim', $this->ledger->id)
                ->assertSet('dialogOpen', false);

            $ledger = $this->ledger->fresh();
            $this->assertSame('already_assignee', app(WorkflowService::class)->claimDenial($this->inspector, $ledger));
            $this->assertSame('applicant', app(WorkflowService::class)->claimDenial($this->other, $ledger));
            $this->assertNull(app(WorkflowService::class)->claimDenial($this->claimer, $ledger));
            $this->assertSame($this->inspector->id, $ledger->latestDiff->inspector_id);
        });
    }

    #[Test]
    public function record_actions_offer_claim_to_the_applicant_with_the_permission_but_not_to_a_reader_only(): void
    {
        $this->tenant->run(function () {
            $ledger = $this->ledger->fresh();
            $actions = app(RecordActions::class);

            // 自分が作ったレコードで、点検の権限がある人。引き受けは出る（押すと理由が出る）。
            $this->assertContains('claim', $actions->forUser($this->other, $ledger));
            // 点検の権限が無い閲覧だけの人には、帯に出さない。
            $role = Role::findOrCreate('wf-host-read-only-2', 'web');
            $role->givePermissionTo('view_ledgers');
            RoleFolderPermission::create([
                'role_id' => $role->id, 'folder_id' => $ledger->define->folder_id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->inspector->id,
            ]);
            $reader = User::factory()->create()->assignRole($role);
            app(UserService::class)->flushAllUserPermissionsCache();
            $this->assertSame([], $actions->forUser($reader, $ledger));
            // すでに担当の人には出さない（押す先が無い）。
            $this->assertNotContains('claim', $actions->forUser($this->inspector, $ledger));
        });
    }

    #[Test]
    public function a_reader_only_cannot_open_the_claim_dialog_by_dispatching_the_event(): void
    {
        $this->tenant->run(function () {
            $role = Role::findOrCreate('wf-host-read-only-3', 'web');
            $role->givePermissionTo('view_ledgers');
            RoleFolderPermission::create([
                'role_id' => $role->id, 'folder_id' => $this->ledger->define->folder_id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->inspector->id,
            ]);
            $reader = User::factory()->create()->assignRole($role);
            app(UserService::class)->flushAllUserPermissionsCache();

            Livewire::actingAs($reader)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'claim', $this->ledger->id)
                ->assertSet('dialogOpen', false)
                ->assertDontSee($this->inspector->name);
        });
    }
}
