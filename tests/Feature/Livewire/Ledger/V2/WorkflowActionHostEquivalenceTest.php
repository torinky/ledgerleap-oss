<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\WorkflowActionHost;
use App\Livewire\Ledger\WorkflowActionButtons;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WorkflowTaskRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 旧と新が同じ記録、同じ結果を返すことの同値テスト（G2-b1、#634）。
 *
 * 1. 操作の実行: 旧の `WorkflowActionButtons`（記録の詳細の操作の帯）と、新の `WorkflowActionHost`（読むドロワーの帯）で、
 *    同じ状態の記録を同じ利用者が戻すと、記録の状態、最新の版のコメント、版の数が同じになる。
 * 2. 未処理タスク: 旧の一覧（`WorkflowTaskRepository::getPendingTasksForUser`）と、新の試作の一覧が、同じ記録の ID を同じ数だけ返す。
 */
class WorkflowActionHostEquivalenceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $inspector;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('wf-equiv', 'web');
        $role->givePermissionTo('view_ledgers');
        $this->inspector = User::factory()->create()->assignRole($role);

        $this->tenant->run(function () use ($role) {
            $folder = Folder::factory()->create();
            $this->define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []]],
            ]);
            $this->define->forceFill(['workflow_enabled' => true])->save();
            foreach ([FolderPermissionType::READ, FolderPermissionType::INSPECT] as $permission) {
                RoleFolderPermission::create([
                    'role_id' => $role->id,
                    'folder_id' => $folder->id,
                    'permission' => $permission,
                    'modifier_id' => $this->inspector->id,
                ]);
            }
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function makePendingInspection(): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => ['ABC-1'],
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);
        $diff = LedgerDiff::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->define->id,
            'inspector_id' => $this->inspector->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'content' => ['ABC-1'],
            'column_define' => $this->define->column_define,
        ]);
        $ledger->forceFill(['latest_diff_id' => $diff->id])->save();

        return $ledger;
    }

    #[Test]
    public function returning_through_the_old_buttons_and_the_new_host_gives_the_same_result(): void
    {
        $this->tenant->run(function () {
            $old = $this->makePendingInspection();
            $new = $this->makePendingInspection();
            $comment = '数値が基準を外れている';

            Livewire::actingAs($this->inspector)
                ->test(WorkflowActionButtons::class, ['ledgerRecord' => $old])
                ->call('handleActionWithComment', 'return_to_draft', $old->id, $comment);

            Livewire::actingAs($this->inspector)
                ->test(WorkflowActionHost::class)
                ->call('begin', 'return', $new->id)
                ->set('dialogComment', $comment)
                ->call('confirmDialog');

            $old = $old->fresh();
            $new = $new->fresh();

            $this->assertSame(WorkflowStatus::DRAFT, $old->status);
            $this->assertSame($old->status, $new->status);
            $this->assertSame($old->latestDiff->comments, $new->latestDiff->comments);
            $this->assertSame($old->latestDiff->status, $new->latestDiff->status);
            $this->assertSame($old->ledgerDiff()->count(), $new->ledgerDiff()->count());
        });
    }

    #[Test]
    public function the_new_task_list_returns_the_same_records_as_the_old_pending_list(): void
    {
        $this->tenant->run(function () {
            $ids = collect([$this->makePendingInspection(), $this->makePendingInspection(), $this->makePendingInspection()])->pluck('id')->sort()->values()->all();

            $oldIds = app(WorkflowTaskRepository::class)
                ->getPendingTasksForUser($this->inspector, 100, $this->tenant->id)
                ->getCollection()->pluck('id')->sort()->values()->all();

            // 新の一覧は、画面（試作の通知とタスク）を開いて、行の data-ll-record-id から読む。
            config(['ledgerleap.features.ledger_v2' => true]);
            $html = $this->actingAs($this->inspector)
                ->get(route('ledgerV2.approvalPrototype', ['tenant' => $this->tenant]))
                ->assertOk()
                ->getContent();
            preg_match_all('/<tr[^>]*data-ll-record-id="(\d+)"/', $html, $matches);
            $newIds = collect($matches[1])->map(fn ($id) => (int) $id)->sort()->values()->all();

            $this->assertSame($ids, $oldIds);
            $this->assertSame($oldIds, $newIds);
        });
    }
}
