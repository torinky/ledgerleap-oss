<?php

namespace App\Livewire\Portal\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Portal\V2\Concerns\BuildsRecordRows;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Ledger;
use App\Repositories\WorkflowTaskRepository;
use App\Repositories\WritableFolderRepository;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Lazy;

/**
 * ポータル（v2）の「未処理の申請」。
 *
 * 点検待ち（自分が点検者）、承認待ち（自分が承認者）、差し戻し（自分が作成し、直近の履歴が差し戻し）の 3 種類。
 * 種類ごとの件数を頭に並べ、点検待ちと承認待ちは新しい 1 件、差し戻しは新しい順に出す。
 * 点検待ちと承認待ちの残りは、件数の枠から、通知の画面のタスクへ移って見る。
 *
 * その権限をどのフォルダーにも持たない人には、種類の枠を出さない。1 つも出せない人には、欄ごと出さない。
 * 権限を外された後に残った申請は、件数が 1 以上なら出す。
 */
#[Lazy]
class WaitingTasks extends BaseLivewireComponent
{
    use BuildsRecordRows;
    use InitializesTenantContext;

    /** 差し戻しの行の上限。 */
    private const RETURNED_LIMIT = 20;

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** 種類 => 件数。出さない種類は、鍵ごと無い。 @var array<string, int> */
    public array $counts = [];

    public function mount(WorkflowTaskRepository $tasks, WorkflowService $workflow, WritableFolderRepository $folders): void
    {
        $user = Auth::user();
        $tenantId = (string) $this->resolveTenantId();
        $pending = $workflow->getPendingTaskCountsForUser($user, $tenantId);

        foreach (['inspection', 'approval'] as $type) {
            $ledger = $pending[$type] > 0 ? $tasks->getPendingTasksForUser($user, 1, $tenantId, $type)->items()[0] ?? null : null;
            if ($ledger instanceof Ledger) {
                // 一覧のリポジトリは呼び名に要る列を絞っている。行の組み立ては全列を読む。
                $ledger->load('define', 'latestDiff');
                $this->rows[] = ['kind' => $type] + $this->recordRow($ledger, $tenantId);
            }
        }

        $returned = Ledger::query()
            ->where('creator_id', $user->id)
            ->statusFilter(Ledger::STATUS_RETURNED)
            // 行の札と理由は ReturnReason で決める。ReturnReason はワークフローのある台帳だけを差し戻しとみなすので、
            // 選ぶ側も揃える（揃えないと、差し戻しを選んだのに札が作成中、理由なしで出る）。
            ->whereHas('define', fn ($query) => $query->where('workflow_enabled', true));
        $returnedCount = (clone $returned)->count();
        if ($returnedCount > 0) {
            foreach ($returned->with(['define', 'latestDiff'])->latest('updated_at')->limit(self::RETURNED_LIMIT)->get() as $ledger) {
                $this->rows[] = ['kind' => 'returned'] + $this->recordRow($ledger, $tenantId);
            }
        }

        $kinds = [
            'inspection' => [$pending['inspection'], FolderPermissionType::INSPECT],
            'approval' => [$pending['approval'], FolderPermissionType::APPROVE],
            'returned' => [$returnedCount, FolderPermissionType::WRITE],
        ];
        foreach ($kinds as $kind => [$count, $permission]) {
            if ($count > 0 || $folders->getAccessibleFolderIds($user, $permission) !== []) {
                $this->counts[$kind] = $count;
            }
        }
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.waiting.title'),
            'lines' => 2,
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.waiting-tasks');
    }
}
