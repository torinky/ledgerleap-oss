<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RecordActions;
use App\Services\TenantAccessService;
use App\Services\UserService;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の全画面の操作の帯の出し分け（G2-b3、#636）。
 *
 * 下書きの作成者、点検者、承認者、閲覧だけの者の 4 人について、`RecordActions::forUser` の結果と、
 * 画面の帯に出る操作のボタン（data-ll-detail-action）が、状態ごとに一致する。編集の入口は作成者（書ける者）だけに出る。
 */
class RecordActionsBarTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /** @var array<string, User> */
    private array $users = [];

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        config(['ledgerleap.features.ledger_v2' => true]);

        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        $folderPermissions = [
            'creator' => [FolderPermissionType::READ, FolderPermissionType::WRITE],
            'inspector' => [FolderPermissionType::READ, FolderPermissionType::INSPECT],
            'approver' => [FolderPermissionType::READ, FolderPermissionType::APPROVE],
            'viewer' => [FolderPermissionType::READ],
        ];
        $roles = [];
        foreach ($folderPermissions as $key => $_) {
            $role = Role::findOrCreate("bar-{$key}", 'web');
            $role->givePermissionTo($key === 'creator' ? ['view_ledgers', 'update_ledgers'] : ['view_ledgers']);
            $roles[$key] = $role;
            $this->users[$key] = User::factory()->create()->assignRole($role);
        }

        $this->tenant->run(function () use ($roles, $folderPermissions) {
            $folder = Folder::factory()->create();
            $this->define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [['id' => 0, 'name' => 'Title', 'type' => 'text', 'order' => 1, 'options' => []]],
            ]);
            $this->define->forceFill(['workflow_enabled' => true])->save();
            foreach ($folderPermissions as $key => $types) {
                foreach ($types as $type) {
                    RoleFolderPermission::create([
                        'role_id' => $roles[$key]->id, 'folder_id' => $folder->id,
                        'permission' => $type, 'modifier_id' => $this->users['creator']->id,
                    ]);
                }
            }
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function makeRecord(WorkflowStatus $status, ?LedgerDefine $define = null): Ledger
    {
        $define ??= $this->define;

        return $this->tenant->run(function () use ($status, $define) {
            $ledger = Ledger::factory()->create([
                'ledger_define_id' => $define->id, 'content' => ['発注'], 'status' => $status,
                'creator_id' => $this->users['creator']->id, 'modifier_id' => $this->users['creator']->id,
            ]);
            $diff = LedgerDiff::factory()->create([
                'ledger_id' => $ledger->id, 'ledger_define_id' => $define->id,
                'creator_id' => $this->users['creator']->id, 'modifier_id' => $this->users['creator']->id,
                'inspector_id' => $this->users['inspector']->id, 'approver_id' => $this->users['approver']->id,
                'status' => $status, 'content' => ['発注'], 'column_define' => $define->column_define,
            ]);
            $ledger->forceFill(['latest_diff_id' => $diff->id])->save();

            return $ledger->fresh();
        });
    }

    /** 画面の帯に出ている操作（data-ll-detail-action の値）を、出た順に返す。 */
    private function renderedActions(User $user, Ledger $ledger): array
    {
        $html = $this->actingAs($user)
            ->get(route('ledger.show', ['tenant' => $this->tenant, 'ledgerId' => $ledger->id]))
            ->assertOk()->assertSee('data-ll-detail-bar', false)->getContent();
        preg_match_all('/data-ll-detail-action="([a-z_]+)"/', $html, $m);

        return [$m[1], str_contains($html, '/ledger/edit/'), str_contains($html, 'data-ll-edit-locked')];
    }

    /** ワークフローのない台帳定義（同じフォルダー）。 */
    private function makeDefineWithoutWorkflow(): LedgerDefine
    {
        return $this->tenant->run(fn () => LedgerDefine::factory()->create([
            'folder_id' => $this->define->folder_id,
            'column_define' => $this->define->column_define,
            'workflow_enabled' => false,
        ]));
    }

    #[Test]
    public function the_bar_matches_record_actions_for_each_person_in_each_state(): void
    {
        $noWorkflow = $this->makeDefineWithoutWorkflow();
        $cases = [
            [WorkflowStatus::DRAFT, null],
            [WorkflowStatus::PENDING_INSPECTION, null],
            [WorkflowStatus::PENDING_APPROVAL, null],
            [WorkflowStatus::APPROVED, null],
            [WorkflowStatus::NONE, $noWorkflow],
        ];
        foreach ($cases as [$status, $define]) {
            $ledger = $this->makeRecord($status, $define);
            // 承認済みは編集できない（鍵つきの印だけが、書ける者に出る）。それ以外は書ける者に編集の入口が出る。
            $locked = $status === WorkflowStatus::APPROVED;
            foreach ($this->users as $key => $user) {
                $expected = $this->tenant->run(fn () => app(RecordActions::class)->forUser($user, $ledger));
                [$shown, $hasEdit, $hasLocked] = $this->renderedActions($user, $ledger);
                $label = "{$status->value} / {$key}";

                $this->assertSame($expected, $shown, "{$label}: 帯の操作が RecordActions と違う");
                $this->assertSame($key === 'creator' && ! $locked, $hasEdit, "{$label}: 編集の入口の出し分け");
                $this->assertSame($key === 'creator' && $locked, $hasLocked, "{$label}: 編集できない印の出し分け");
            }
            // 閲覧だけの者には、どの状態でも操作がなく、編集の入口も印もない。
            [$viewerShown, $viewerEdit, $viewerLocked] = $this->renderedActions($this->users['viewer'], $ledger);
            $this->assertSame([], $viewerShown, "{$status->value} / viewer: 操作が出ている");
            $this->assertFalse($viewerEdit || $viewerLocked, "{$status->value} / viewer: 編集の入口が出ている");
        }
    }

    #[Test]
    public function the_assigned_person_sees_their_step_and_the_viewer_sees_none(): void
    {
        $inspection = $this->makeRecord(WorkflowStatus::PENDING_INSPECTION);
        $approval = $this->makeRecord(WorkflowStatus::PENDING_APPROVAL);

        $this->assertSame(['return'], array_values(array_intersect(['return'], $this->renderedActions($this->users['inspector'], $inspection)[0])));
        $this->assertContains('approve', $this->renderedActions($this->users['approver'], $approval)[0]);
        $this->assertSame([], $this->renderedActions($this->users['viewer'], $inspection)[0]);
        $this->assertSame([], $this->renderedActions($this->users['viewer'], $approval)[0]);
    }
}
