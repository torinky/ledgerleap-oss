{{-- 通知とタスク（v2）の「あなたの番」（G2-b2 #635。台帳ごとの表 2026-12-26）。行の見せ方は x-v2.task-groups。 --}}
<section class="relative space-y-3" data-m="通知: 未処理タスク">
    <x-element.loading-overlay tier="2" />
    <x-v2.task-heading kind="tasks" :title="__('ledger.workflow.tasks_turn_title')" :count="$tasks->total()"
        :note="$tasks->total() === 0 ? __('ledger.workflow.tasks_turn_none') : null" />
    <x-v2.task-groups :groups="$groups" kind="turn" :partial="$tasks->lastPage() > 1" />
    @if ($tasks->hasPages())<div data-ll-focus-dim>{{ $tasks->links() }}</div>@endif
</section>
