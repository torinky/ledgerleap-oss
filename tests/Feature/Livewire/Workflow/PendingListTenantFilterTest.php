<?php

namespace Tests\Feature\Livewire\Workflow;

use App\Enums\WorkflowStatus;
use App\Livewire\Workflow\PendingList;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NAV-15: PendingList の組織既定フィルタ（filterTenantId）とタスク種別フィルタ（filterTaskType）を検証する。
 *
 * 既存 PendingListTest / PendingListAdditionalTest との重複を避け、以下のみを対象とする:
 * - mount() の filterTenantId による tenant_id 絞り込み
 * - mount() の filterTaskType による approval/inspection 絞り込み
 * - 'mine' や不正な type 値は絞り込みなし（従来どおり全件）
 */
#[CoversClass(PendingList::class)]
class PendingListTenantFilterTest extends TestCase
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
     * 点検待ち/承認待ちタスク一式（Ledger + LedgerDiff）を作成し、Ledger::latest_diff_id を紐付けて返す。
     * latestDiff() は belongsTo(LedgerDiff::class, 'latest_diff_id') のため、
     * この紐付けを行わないと WorkflowTaskRepository の whereHas('latestDiff', ...) に一切ヒットしない。
     */
    private function createTaskWithDiff(
        LedgerDefine $ledgerDefine,
        WorkflowStatus $status,
        ?User $inspector = null,
        ?User $approver = null,
        ?Tenant $tenant = null,
    ): Ledger {
        $ledgerAttributes = [
            'ledger_define_id' => $ledgerDefine->id,
            'status' => $status,
        ];
        $diffAttributes = [
            'ledger_define_id' => $ledgerDefine->id,
            'inspector_id' => $inspector?->id,
            'approver_id' => $approver?->id,
            'status' => $status,
        ];
        if ($tenant) {
            $ledgerAttributes['tenant_id'] = $tenant->id;
            $diffAttributes['tenant_id'] = $tenant->id;
        }

        $ledger = Ledger::factory()->create($ledgerAttributes);
        $diff = LedgerDiff::factory()->create(['ledger_id' => $ledger->id, ...$diffAttributes]);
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
        $ledgerA = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_INSPECTION, inspector: $this->user, tenant: $tenantA);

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
        $ledgerB = $this->createTaskWithDiff($defineB, WorkflowStatus::PENDING_INSPECTION, inspector: $this->user, tenant: $tenantB);
        tenancy()->end();

        $component = Livewire::actingAs($this->user)
            ->test(PendingList::class, ['filterTenantId' => $tenantA->id]);

        $ids = collect($component->viewData('pendingTasks')->items())->pluck('id')->all();

        $this->assertContains($ledgerA->id, $ids);
        $this->assertNotContains($ledgerB->id, $ids);
    }

    #[Test]
    public function mount_without_tenant_filter_shows_tasks_across_tenants(): void
    {
        $tenantA = $this->getTenant();
        $ledgerA = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_INSPECTION, inspector: $this->user, tenant: $tenantA);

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
        $ledgerB = $this->createTaskWithDiff($defineB, WorkflowStatus::PENDING_INSPECTION, inspector: $this->user, tenant: $tenantB);
        tenancy()->end();

        $component = Livewire::actingAs($this->user)
            ->test(PendingList::class);

        $ids = collect($component->viewData('pendingTasks')->items())->pluck('id')->all();

        $this->assertContains($ledgerA->id, $ids);
        $this->assertContains($ledgerB->id, $ids);
    }

    // ================================================================
    // filterTaskType
    // ================================================================

    #[Test]
    public function mount_with_type_approval_excludes_inspection_tasks(): void
    {
        $approver = $this->user;
        $inspector = User::factory()->create();

        $inspectionLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_INSPECTION, inspector: $approver);
        $approvalLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_APPROVAL, inspector: $inspector, approver: $approver);

        $component = Livewire::actingAs($approver)
            ->test(PendingList::class, ['filterTaskType' => 'approval']);

        $ids = collect($component->viewData('pendingTasks')->items())->pluck('id')->all();

        $this->assertContains($approvalLedger->id, $ids);
        $this->assertNotContains($inspectionLedger->id, $ids);
    }

    #[Test]
    public function mount_with_type_inspection_excludes_approval_tasks(): void
    {
        $user = $this->user;
        $other = User::factory()->create();

        $inspectionLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_INSPECTION, inspector: $user);
        $approvalLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_APPROVAL, inspector: $other, approver: $user);

        $component = Livewire::actingAs($user)
            ->test(PendingList::class, ['filterTaskType' => 'inspection']);

        $ids = collect($component->viewData('pendingTasks')->items())->pluck('id')->all();

        $this->assertContains($inspectionLedger->id, $ids);
        $this->assertNotContains($approvalLedger->id, $ids);
    }

    #[Test]
    public function mount_with_type_mine_does_not_filter_this_queue(): void
    {
        // PendingList は「自分が担当者」のキューであり type=mine（自分の申請）は対象外。
        // 絞り込みなしで従来どおり両方表示されること。
        $user = $this->user;
        $other = User::factory()->create();

        $inspectionLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_INSPECTION, inspector: $user);
        $approvalLedger = $this->createTaskWithDiff($this->ledgerDefine, WorkflowStatus::PENDING_APPROVAL, inspector: $other, approver: $user);

        $component = Livewire::actingAs($user)
            ->test(PendingList::class, ['filterTaskType' => 'mine']);

        $ids = collect($component->viewData('pendingTasks')->items())->pluck('id')->all();

        $this->assertContains($inspectionLedger->id, $ids);
        $this->assertContains($approvalLedger->id, $ids);
    }

    #[Test]
    public function mount_with_unknown_type_falls_back_to_no_filter(): void
    {
        $component = Livewire::actingAs($this->user)
            ->test(PendingList::class, ['filterTaskType' => 'bogus-type']);

        $component->assertSet('filterTaskType', null);
    }
}
