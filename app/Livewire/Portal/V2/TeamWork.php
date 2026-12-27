<?php

namespace App\Livewire\Portal\V2;

use App\Enums\WorkflowStatus;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Portal\V2\Concerns\BuildsRecordRows;
use App\Livewire\Traits\InitializesTenantContext;
use App\Repositories\WorkflowTaskRepository;
use App\Services\UserService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Lazy;

/**
 * ポータル（v2）の「ほかの人の点検待ち、承認待ち」と「自分の申請」。
 *
 * 前者は、担当はほかの人だが、自分も権限を持つ申請の件数と、そのうち 2 週間以上動いていない件数。
 * 数える範囲は、押した先の通知の画面と同じ（UserService::getClaimableTasks）。
 * 後者は、自分が申請したか点検を終えた申請のうち、ほかの人の点検か承認を待つもの。新しい 3 件と件数を出す。
 * 条件は通知の画面の「自分の申請」と同じで、行にはいまの担当者を出す。
 * どちらも 0 件なら出さない。点検か承認の権限が無い人の前者は、いつも 0 件になる。
 */
#[Lazy]
class TeamWork extends BaseLivewireComponent
{
    use BuildsRecordRows;
    use InitializesTenantContext;

    /** 自分の申請に出す行の数。 */
    private const TOP = 3;

    /** この日数より長く動いていない申請を、滞留として数える。 */
    private const STALE_DAYS = 14;

    public int $total = 0;

    public int $stale = 0;

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public int $submissionTotal = 0;

    public function mount(UserService $users, WorkflowTaskRepository $tasks): void
    {
        $user = Auth::user();
        $tenantId = (string) $this->resolveTenantId();

        $claimable = $users->getClaimableTasks($user);
        $this->total = $claimable->count();
        $this->stale = $claimable->where('updated_at', '<=', Carbon::now()->subDays(self::STALE_DAYS))->count();

        $submissions = $tasks->submissionsAwaitingInspection($user)->withNeededRelations()->with('define')->get()
            ->concat($tasks->submissionsAwaitingApproval($user)->withNeededRelations()->with('define')->get())
            ->sortByDesc('updated_at');
        $this->submissionTotal = $submissions->count();

        foreach ($submissions->take(self::TOP) as $ledger) {
            $row = $this->recordRow($ledger, $tenantId);
            $holder = $ledger->status === WorkflowStatus::PENDING_APPROVAL
                ? $ledger->latestDiff?->approver?->name
                : $ledger->latestDiff?->inspector?->name;
            $row['current'] = $holder ?? __('ledger.portal_v2.team.unassigned');
            $this->rows[] = $row;
        }
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.team.title'),
            'lines' => 3,
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.team-work');
    }
}
