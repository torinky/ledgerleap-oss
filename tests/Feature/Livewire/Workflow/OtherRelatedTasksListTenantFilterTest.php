<?php

namespace Tests\Feature\Livewire\Workflow;

use App\Enums\WorkflowStatus;
use App\Livewire\Workflow\OtherRelatedTasksList;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NAV-15: OtherRelatedTasksList の組織既定フィルタ（filterTenantId）とタスク種別フィルタ（filterTaskType）を検証する。
 *
 * 既存 OtherRelatedTasksListTest / OtherRelatedTasksListAdditionalTest との重複を避け、以下のみを対象とする:
 * - mount() の filterTenantId による tenant_id 絞り込み（formatTaskData の tenant_id フィールドを利用）
 * - mount() の filterTaskType='mine' による claimable タスクの除外（fetchClaimableTasks 自体を呼ばない）
 * - mount() の filterTaskType='approval'/'inspection' による status_value 絞り込み
 */
#[CoversClass(OtherRelatedTasksList::class)]
class OtherRelatedTasksListTenantFilterTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->folder = Folder::factory()->create([
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
        ]);
    }

    /**
     * 「自分が申請したが他者が担当」の点検待ちタスクを作成する。
     * tenancy()->initialize($tenant) 済みの状態で呼び出すこと。
     *
     * latestDiff() は belongsTo(LedgerDiff::class, 'latest_diff_id') のため、
     * Ledger::latest_diff_id を明示的に紐付けないと fetchMySubmissionsPendingOthers の
     * whereHas('latestDiff', ...) に一切ヒットしない。
     */
    private function createMySubmissionPendingInspection(Tenant $tenant, LedgerDefine $ledgerDefine): Ledger
    {
        $otherInspector = User::factory()->create();

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);
        $diff = LedgerDiff::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $this->user->id,
            'inspector_id' => $otherInspector->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);
        $ledger->update(['latest_diff_id' => $diff->id]);

        return $ledger->fresh();
    }

    // ================================================================
    // filterTenantId
    // ================================================================

    #[Test]
    public function mount_with_tenant_filter_excludes_other_tenant_tasks(): void
    {
        $tenantA = $this->getTenant();
        $ledgerA = $this->createMySubmissionPendingInspection($tenantA, $this->ledgerDefine);

        tenancy()->end();
        $tenantB = Tenant::factory()->create();
        tenancy()->initialize($tenantB);
        $folderB = Folder::factory()->create([
            'tenant_id' => $tenantB->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $defineB = LedgerDefine::factory()->create([
            'tenant_id' => $tenantB->id,
            'folder_id' => $folderB->id,
            'workflow_enabled' => true,
        ]);
        $ledgerB = $this->createMySubmissionPendingInspection($tenantB, $defineB);
        tenancy()->end();

        $component = Livewire::actingAs($this->user)
            ->test(OtherRelatedTasksList::class, ['filterTenantId' => $tenantA->id]);

        $ids = collect($component->get('tasksData'))->pluck('ledger_id')->all();

        $this->assertContains($ledgerA->id, $ids);
        $this->assertNotContains($ledgerB->id, $ids);
    }

    // ================================================================
    // filterTaskType = mine
    // ================================================================

    #[Test]
    public function mount_with_type_mine_excludes_claimable_tasks_and_skips_fetch(): void
    {
        $mySubmission = $this->createMySubmissionPendingInspection($this->getTenant(), $this->ledgerDefine);

        $claimableLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);

        $userServiceMock = $this->mock(UserService::class);
        // type=mine の場合は引き継ぎ可能タスクの取得自体を行わないこと（無駄なクエリの削減）
        $userServiceMock->shouldReceive('getClaimableTasks')->never();

        $component = Livewire::actingAs($this->user)
            ->test(OtherRelatedTasksList::class, ['filterTaskType' => 'mine']);

        $taskTypes = collect($component->get('tasksData'))->pluck('task_type')->all();
        $ids = collect($component->get('tasksData'))->pluck('ledger_id')->all();

        $this->assertContains($mySubmission->id, $ids);
        $this->assertNotContains($claimableLedger->id, $ids);
        $this->assertNotContains('claimable', $taskTypes);
    }

    #[Test]
    public function mount_without_type_filter_includes_claimable_tasks(): void
    {
        $claimableLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);

        $userServiceMock = $this->mock(UserService::class);
        $userServiceMock->shouldReceive('getClaimableTasks')
            ->once()
            ->andReturn(collect([$claimableLedger]));

        $component = Livewire::actingAs($this->user)
            ->test(OtherRelatedTasksList::class);

        $ids = collect($component->get('tasksData'))->pluck('ledger_id')->all();

        $this->assertContains($claimableLedger->id, $ids);
    }

    // ================================================================
    // filterTaskType = approval / inspection
    // ================================================================

    #[Test]
    public function mount_with_type_inspection_excludes_approval_status_tasks(): void
    {
        $inspectionLedger = $this->createMySubmissionPendingInspection($this->getTenant(), $this->ledgerDefine);

        $approver = User::factory()->create();
        $approvalLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_APPROVAL,
        ]);
        $approvalDiff = LedgerDiff::factory()->create([
            'ledger_id' => $approvalLedger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'inspector_id' => $this->user->id,
            'approver_id' => $approver->id,
            'status' => WorkflowStatus::PENDING_APPROVAL,
        ]);
        $approvalLedger->update(['latest_diff_id' => $approvalDiff->id]);
        $approvalLedger = $approvalLedger->fresh();

        $userServiceMock = $this->mock(UserService::class);
        $userServiceMock->shouldReceive('getClaimableTasks')->andReturn(collect());

        $component = Livewire::actingAs($this->user)
            ->test(OtherRelatedTasksList::class, ['filterTaskType' => 'inspection']);

        $ids = collect($component->get('tasksData'))->pluck('ledger_id')->all();

        $this->assertContains($inspectionLedger->id, $ids);
        $this->assertNotContains($approvalLedger->id, $ids);
    }

    #[Test]
    public function mount_with_unknown_type_falls_back_to_no_filter(): void
    {
        $userServiceMock = $this->mock(UserService::class);
        $userServiceMock->shouldReceive('getClaimableTasks')->andReturn(collect());

        $component = Livewire::actingAs($this->user)
            ->test(OtherRelatedTasksList::class, ['filterTaskType' => 'bogus-type']);

        $component->assertSet('filterTaskType', null);
    }
}
