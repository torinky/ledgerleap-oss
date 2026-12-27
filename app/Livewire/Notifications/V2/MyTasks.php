<?php

namespace App\Livewire\Notifications\V2;

use App\Repositories\WorkflowTaskRepository;
use App\Services\Workflow\TaskList;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 通知とタスク（v2）の「あなたの番」（G2-b2、#635）。
 *
 * 旧の `Workflow\PendingList` と同じ問い合わせ（`WorkflowTaskRepository::getPendingTasksForUser`）で、行を 25 行ずつ、台帳ごとに出す。
 * 並べ替えは滞留時間（最終更新）の新しい順と古い順。行の操作（承認申請、承認、戻す）は、画面に載せた
 * 読むドロワーと操作の実行の部品（`x-ledger-v2.read-pane`、`Ledger\V2\WorkflowActionHost`）へ、window の合図で渡す。
 * `/notifications` はスペースの外のルートなので、行はスペース（tenant_id）を持ち、合図で渡す。
 * タブと絞り込みの件数は {@see TaskList::counts()} が数える。
 */
class MyTasks extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Locked]
    public ?string $filterTenantId = null;

    #[Locked]
    public ?string $filterTaskType = null;

    /** 'desc' は最近更新した順（旧の既定）、'asc' は滞留の長い順。 */
    public string $direction = 'desc';

    public function mount(?string $filterTenantId = null, ?string $filterTaskType = null): void
    {
        $this->filterTenantId = $filterTenantId;
        $this->filterTaskType = in_array($filterTaskType, ['approval', 'inspection', 'mine'], true) ? $filterTaskType : null;
    }

    /** 画面の上の並べ替え。「引き受けられるタスク」と同時に替える。 */
    #[On('tasks-sort')]
    public function sortByAge(string $direction): void
    {
        $this->direction = $direction === 'asc' ? 'asc' : 'desc';
        $this->resetPage('task_page');
    }

    /** はじめて開いたタブの読み込み待ち。記録の詳細のタブと同じ骨組み。 */
    public function placeholder(): View
    {
        return view('components.v2.tab-skeleton');
    }

    /** 操作の実行（WorkflowActionHost）のあと、一覧を描き直す。 */
    #[On('workflowUpdated')]
    public function refreshTasks(): void {}

    public function render()
    {
        $tasks = app(WorkflowTaskRepository::class)->getPendingTasksForUser(
            Auth::user(),
            self::PER_PAGE,
            $this->filterTenantId,
            $this->filterTaskType,
            $this->direction,
        );

        return view('livewire.notifications.v2.my-tasks', [
            'tasks' => $tasks,
            'groups' => app(TaskList::class)->groups($tasks->getCollection(), TaskList::TURN),
        ]);
    }
}
