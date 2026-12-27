<?php

namespace App\Livewire\Notifications\V2;

use App\Livewire\Workflow\OtherRelatedTasksList;
use App\Models\Ledger;
use App\Services\Workflow\TaskList;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\On;

/**
 * 通知とタスク（v2）の「引き受けられるタスク」と「自分の申請」（G2-b2、#635）。
 *
 * 取得は旧の `Workflow\OtherRelatedTasksList` のまま使い、描画だけ v2（台帳ごとの表）にする。旧の画面は変えない。
 */
class OtherTasks extends OtherRelatedTasksList
{
    public int $perPage = 25;

    #[On('tasks-sort')]
    public function sortByAge(string $direction): void
    {
        // 画面に出す滞留時間は最終更新からの長さなので、並べ替えも同じ日時を使う
        $this->sortField = 'ledger_updated_at';
        $this->sortDirection = $direction === 'asc' ? 'asc' : 'desc';
        $this->resetPage('related_task_page');
        $this->loadTasks();
    }

    /** はじめて開いたタブの読み込み待ち。記録の詳細のタブと同じ骨組み。 */
    public function placeholder(): View
    {
        return view('components.v2.tab-skeleton');
    }

    /** 操作の実行（WorkflowActionHost）のあと、一覧とタブの件数を取り直す。 */
    #[On('workflowUpdated')]
    public function reloadAfterAction(): void
    {
        $this->loadTasks();
        $this->dispatch('update-task-counts', counts: app(TaskList::class)->counts(Auth::user(), $this->filterTenantId));
    }

    public function render()
    {
        // 種類ごとにまとめてからページに分ける
        [$claimable, $submissions] = $this->tasksData->partition(fn (array $task) => $task['task_type'] === 'claimable');
        $ordered = $claimable->concat($submissions)->values();
        $page = $this->getPage('related_task_page');
        $tasks = new LengthAwarePaginator(
            $ordered->forPage($page, $this->perPage),
            $ordered->count(),
            $this->perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query(), 'pageName' => 'related_task_page']
        );

        // 名前（RecordDisplayName）は記録の本文を読むので、このページの記録だけを読み込む。
        $ledgers = Ledger::query()->whereIn('id', $tasks->getCollection()->pluck('ledger_id')->all())->get()->keyBy('id');
        $section = function (string $kind, $all) use ($tasks, $ledgers): array {
            $rows = collect($tasks->items())
                ->filter(fn (array $task) => ($task['task_type'] === 'claimable') === ($kind === TaskList::CLAIMABLE))
                ->map(fn (array $task) => $ledgers->get($task['ledger_id']))->filter()->values();

            return [
                'count' => $all->count(),
                'groups' => app(TaskList::class)->groups($rows, $kind, $all->countBy('ledger_define_id')->all()),
            ];
        };

        return view('livewire.notifications.v2.other-tasks', [
            'tasks' => $tasks,
            'claimable' => $section(TaskList::CLAIMABLE, $claimable),
            'submissions' => $section(TaskList::SUBMISSION, $submissions),
        ]);
    }
}
