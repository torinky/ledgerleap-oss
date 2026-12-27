@props(['evidence', 'updater' => null, 'updatedAt' => ''])
{{-- 詳細の見出しの、ワークフローの 3 段（作成、点検、承認）の文字なしのアイコンと、誰の番か（#636 案 D）。
     済はチェックの円、今は塗りの円、まだは輪、差し戻し中の作成は戻る矢印、承認済みで点検が未了の点検は三角。形だけで読める。
     段のアイコンを押すか乗せるかで、証跡（誰がいつ）を出す。値は WorkflowEvidence が LedgerDiff から作る。 --}}
@php
    $t = fn (string $key, array $replace = []) => __('ledger.v2_detail.'.$key, $replace);
    $stageName = ['create' => $t('stage_create'), 'inspect' => $t('stage_inspect'), 'approve' => $t('stage_approve')];
    $stateWord = ['done' => $t('stage_done'), 'current' => $t('stage_current'), 'todo' => $t('stage_todo'), 'warn' => $t('stage_warn'), 'returned' => $t('stage_returned')];
    $roleIcon = fn (string $stage) => $stage === 'inspect' ? 'o-magnifying-glass' : 'o-check-badge';
    $roleLabel = fn (string $stage) => $stage === 'inspect' ? $t('role_inspector') : $t('role_approver');
    $turn = $evidence['turn'];
    $requested = $evidence['requested'];
    $approved = $evidence['approved'];
    // 依頼した人が見出しの更新者と同じなら、依頼の名前は出さない。承認した人と日時が更新者と更新日時と同じなら、承認の行を出さない（札の「承認済み」で足りる）。
    $requestedSame = $requested && $updater && $requested['by']?->id === $updater->id;
    $approvedDup = $approved && $updater && $approved['by']->id === $updater->id && $approved['at'] === $updatedAt;
    $person = fn ($user) => $user?->name ?? '—';
@endphp
<span class="inline-flex items-center" role="group" aria-label="{{ $t('workflow_steps') }}" data-ll-wf-steps>
    @foreach ($evidence['stages'] as $stage)
        @php $word = $stateWord[$stage['state']]; @endphp
        @unless ($loop->first)<span aria-hidden="true" class="ll-wf-sep"></span>@endunless
        <x-ledger-v2.tip :label="$stageName[$stage['key']].'、'.$word" wire:key="wf-step-{{ $stage['key'] }}" data-ll-wf-step="{{ $stage['key'] }}" data-state="{{ $stage['state'] }}">
            @if ($stage['state'] === 'done')<x-mary-icon name="o-check-circle" class="h-5 w-5" />
            @elseif ($stage['state'] === 'warn')<x-mary-icon name="o-exclamation-triangle" class="h-5 w-5 text-error" />
            @elseif ($stage['state'] === 'returned')<x-mary-icon name="o-arrow-uturn-left" class="h-5 w-5" />
            @elseif ($stage['state'] === 'current')<span class="inline-block size-3.5 rounded-full bg-current"></span>
            @else<span class="inline-block size-3.5 rounded-full border-2 border-current opacity-50"></span>
            @endif
            <x-slot:panel>
                <b class="font-semibold">{{ $stageName[$stage['key']] }}（{{ $word }}）</b>
                <div class="mt-1 space-y-1">
                    @foreach ($stage['rows'] as $row)
                        @switch ($row['kind'])
                            @case('created')
                                <div>{{ $person($row['by']) }}　<span class="font-mono tabular-nums">{{ $t('ev_created', ['at' => $row['at'] ?? '—']) }}</span></div>
                                @break
                            @case('requested')
                                <div>{{ $row['same_as_creator'] ? $t('ev_requested', ['at' => $row['at']]) : $t('ev_requested_by', ['name' => $person($row['by']), 'at' => $row['at']]) }}</div>
                                @break
                            @case('returned')
                                <div class="flex items-start gap-1"><x-mary-icon name="o-arrow-uturn-left" class="mt-0.5 h-4 w-4 flex-none" /><div>{{ $t('ev_returned', ['name' => $person($row['by']), 'at' => $row['at']]) }}@if ($row['reason'] !== '')<div class="whitespace-pre-line break-words text-xs opacity-80">{{ $row['reason'] }}</div>@endif</div></div>
                                @break
                            @case('inspected')
                                <div>@if ($row['role']){{ $row['role'] }}: @endif<span class="inline-flex items-center gap-1"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-70" /><span class="sr-only">{{ $t('role_inspector') }}</span>{{ $person($row['by']) }}</span>　<span class="font-mono tabular-nums">{{ $row['at'] }}</span></div>
                                @break
                            @case('inspect_todo')
                                <div class="opacity-80">{{ $t('ev_inspect_todo', ['role' => $row['role']]) }}</div>
                                @break
                            @case('approved')
                                <div><span class="inline-flex items-center gap-1"><x-mary-icon name="o-check-badge" class="h-4 w-4 opacity-70" /><span class="sr-only">{{ $t('role_approver') }}</span>{{ $person($row['by']) }}</span>　<span class="font-mono tabular-nums">{{ $t('ev_approved', ['at' => $row['at']]) }}</span></div>
                                @break
                            @case('approve_todo')
                                <div class="opacity-80">{{ $row['roles'] !== '' ? $t('ev_approve_todo', ['roles' => $row['roles']]) : $t('ev_approve_todo_plain') }}</div>
                                @break
                        @endswitch
                    @endforeach
                </div>
            </x-slot:panel>
        </x-ledger-v2.tip>
    @endforeach
</span>
@if ($turn)
    <span class="flex flex-wrap items-center gap-x-1 text-sm" data-ll-workflow-next>
        @if ($turn['assignee'])
            <span class="inline-flex items-center gap-1"><x-mary-icon :name="$roleIcon($turn['stage'])" class="h-4 w-4 opacity-70" /><span class="sr-only">{{ $roleLabel($turn['stage']) }}</span>{{ $turn['assignee']->name }}</span>
        @elseif ($turn['roles'] !== '')
            <span class="inline-flex items-center gap-1"><x-mary-icon :name="$roleIcon($turn['stage'])" class="h-4 w-4 opacity-70" />{{ $t($turn['stage'] === 'inspect' ? 'turn_inspect_roles' : 'turn_approve_roles', ['roles' => $turn['roles']]) }}</span>
        @else
            <span class="inline-flex items-center gap-1"><x-mary-icon :name="$roleIcon($turn['stage'])" class="h-4 w-4 opacity-70" />{{ $t('workflow_next_unset') }}</span>
        @endif
        @if ($requested && ! $requestedSame)<span class="opacity-70" data-ll-workflow-requested>{{ $t('turn_requested_by', ['name' => $person($requested['by'])]) }}</span>@endif
    </span>
@elseif ($approved && ! $approvedDup)
    <span class="inline-flex items-center gap-1 text-sm" data-ll-workflow-approved><x-mary-icon name="o-check-badge" class="h-4 w-4 opacity-70" /><span class="sr-only">{{ $t('role_approver') }}</span>{{ $t('approved_line', ['name' => $person($approved['by'])]) }}@if ($approved['at'])<span class="font-mono tabular-nums opacity-70">{{ $approved['at'] }}</span>@endif</span>
@endif
