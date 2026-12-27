{{-- 通知とタスク（v2）の「引き受けられるタスク」と「自分の申請」（G2-b2 #635。台帳ごとの表 2026-12-26）。このページに行が無い種類は出さない。 --}}
@php $partial = $tasks->hasPages(); @endphp
<div class="relative space-y-8" data-m="通知: その他の関連タスク">
    <x-element.loading-overlay tier="2" />
    @if ($claimable['groups']->isNotEmpty())
        <section class="space-y-3" data-m="通知: 引き受けられるタスク">
            <x-v2.task-heading kind="others-tasks" :title="__('ledger.workflow.tasks_claimable_title')" :count="$claimable['count']" :note="__('ledger.workflow.tasks_claimable_note')" />
            <x-v2.task-groups :groups="$claimable['groups']" kind="claimable" :partial="$partial" />
        </section>
    @endif
    @if ($submissions['groups']->isNotEmpty() || ($submissions['count'] === 0 && $filterTaskType === 'mine'))
        <section class="space-y-3" data-m="通知: 自分の申請">
            <x-v2.task-heading kind="submissions" :title="__('ledger.workflow.tasks_submission_title')" :count="$submissions['count']"
                :note="$submissions['count'] > 0 ? __('ledger.workflow.tasks_submission_note') : __('ledger.workflow.tasks_submission_none')" />
            <x-v2.task-groups :groups="$submissions['groups']" kind="submission" :partial="$partial" />
        </section>
    @endif
    @if ($tasks->hasPages())<div data-ll-focus-dim>{{ $tasks->links() }}</div>@endif
</div>
