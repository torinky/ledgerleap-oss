@props([
    // `TaskList::groups()` の結果。
    'groups',
    // turn（あなたの番）、claimable（引き受けられる）、submission（自分の申請）。行の主な操作が変わる。
    'kind',
    // true なら、ほかのページに続きがある。台帳ごとの件数が全体と合わないので出さない。
    'partial' => false,
])
{{-- v2 部品: task-groups（2026-12-26）。タスクの行を、台帳リストと同じ形（台帳の見出し、状態、名前のリンク、行の開閉、右端の操作）で出す。
     行を押すと、その場にレコードの中身が開く（ledger-list-v2.js が GET ledgerV2.recordBodies から取る。台帳は 1 つのスペースに属すので、URL は台帳ごとに決まる）。
     操作は、主なもの（引き受ける、承認）だけに語を付け、幅が狭いときはアイコンだけにする。ほかは台帳リストと同じアイコンのボタン。
     狭い幅では、同じ表の行を CSS でカードの形に並べ替える（.ll-task-table）。同じレコードを 2 つ描かない。 --}}
@php
    $age = fn ($at) => str_replace('ヶ月', 'か月', $at->locale('ja')->diffForHumans(['parts' => 1, 'short' => false, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]));
    $iconButton = 'btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-left';
    // 状態と種類から、主な操作の合図、語、アイコン、色を決める
    $main = function (array $row) use ($kind): ?array {
        if ($kind === 'claimable') {
            return ['claim', __('ledger.workflow.claim_action'), 'o-hand-raised', 'btn-outline btn-success', '通知: 行の引き受け'];
        }
        if ($kind === 'turn') {
            return $row['status'] === \App\Enums\WorkflowStatus::PENDING_APPROVAL
                ? ['approve', __('ledger.workflow.approve'), 'o-check-badge', 'btn-success', '通知: 行の承認申請']
                : ['request_approval', __('ledger.workflow.request_approval_short'), 'o-check-badge', 'btn-success', '通知: 行の承認申請'];
        }

        return null;
    };
@endphp
<div class="ll-related-list ll-task-list">
@foreach ($groups as $group)
    @php $gid = $kind.'-'.$group['define_id']; @endphp
    <section class="ll-define-section" wire:key="task-group-{{ $gid }}" x-data="{ folded: false }" :data-folded="folded ? '' : null" data-ll-task-group="{{ $group['define_id'] }}">
        <header class="ll-define-head">
            <div class="flex items-center gap-2 px-3 py-1" style="min-height: 3rem">
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="folded = ! folded"
                        aria-expanded="true" :aria-expanded="folded ? 'false' : 'true'" aria-controls="ll-task-body-{{ $gid }}"
                        aria-label="{{ __('ledger.fold.toggle', ['title' => $group['title']]) }}" title="{{ __('ledger.fold.tip') }}">
                    <x-mary-icon name="o-chevron-down" class="ll-fold-chevron h-4 w-4" />
                </button>
                <x-mary-icon name="o-book-open" class="h-5 w-5 shrink-0 text-base-content/60" />
                <a class="ll-hit-link min-w-0 truncate font-bold hover:underline" title="{{ $group['title'] }}"
                   href="{{ \App\Support\LedgerListUrl::byDefine($group['define_id'], $group['tenant_id']) }}">{{ $group['title'] }}</a>
                @unless ($partial)
                    <x-v2.count icon="o-document-text" :value="$group['count']" :label="__('ledger.workflow.tasks_count', ['count' => number_format($group['count'])])" />
                @endunless
            </div>
        </header>
        <div id="ll-task-body-{{ $gid }}" x-show="! folded" x-collapse.duration.200ms>
            <table class="ll-table ll-task-table table table-sm" data-ll-related data-pin="0" data-has-status="1"
                   data-ll-record-bodies-url="{{ route('ledgerV2.recordBodies', ['tenant' => $group['tenant_id']]) }}"
                   data-ll-record-body-loading="{{ __('ledger.v2_grid.records_loading') }}"
                   data-ll-record-body-failed="{{ __('ledger.v2_grid.records_load_failed') }}"
                   data-ll-record-body-retry="{{ __('ledger.v2_grid.records_retry') }}"
                   data-ll-record-body-highlight=""
                   x-data="{ openIds: [], lastOpenId: null,
                       toggleRow(id) {
                           const i = this.openIds.indexOf(id);
                           if (i >= 0) { this.openIds.splice(i, 1); } else { this.openIds.push(id); window.llFetchRecordBody && window.llFetchRecordBody(id); }
                           this.lastOpenId = this.openIds.length ? this.openIds[this.openIds.length - 1] : null;
                       } }">
                <colgroup>
                    <col class="ll-task-col-status"><col class="ll-task-col-name"><col class="ll-task-col-summary"><col class="ll-task-col-who"><col class="ll-task-col-age"><col class="ll-task-col-ops">
                </colgroup>
                <thead><tr>
                    <th scope="col"><span>{{ __('ledger.workflow.task_status') }}</span></th>
                    <th scope="col"><span>{{ __('ledger.workflow.task_record') }}</span></th>
                    <th scope="col" class="ll-task-summary"><span>{{ __('ledger.workflow.task_summary') }}</span></th>
                    <th scope="col"><span>{{ __('ledger.workflow.requester') }}</span></th>
                    <th scope="col"><span>{{ __('ledger.workflow.age') }}</span></th>
                    <th scope="col"><span>{{ __('ledger.workflow.task_operation') }}</span></th>
                </tr></thead>
                <tbody>
                @foreach ($group['rows'] as $row)
                    @php
                        $id = $row['id'];
                        $signal = "ledgerId: {$id}, tenantId: ".\Illuminate\Support\Js::from($row['tenant_id']);
                        $action = $main($row);
                    @endphp
                    <tr class="ll-data-row hover cursor-pointer focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                        id="ledger-row-{{ $id }}" tabindex="0" wire:key="task-{{ $kind }}-{{ $id }}"
                        @click="if (! $event.target.closest('a, button, input, select, textarea, label')) toggleRow({{ $id }})"
                        @keydown.enter.self.prevent="toggleRow({{ $id }})" @keydown.space.self.prevent="toggleRow({{ $id }})"
                        :class="{ 'll-data-row--open': openIds.includes({{ $id }}) }">
                        <td class="ll-task-status"><div class="flex items-center gap-1">
                            <x-ledger-v2.row-toggle :id="$id" />
                            <span class="ll-task-badge inline-flex items-center gap-1">
                                <span class="badge ll-tag badge-soft badge-sm gap-1 whitespace-nowrap {{ $row['status']->colorClass() }}" data-m="通知: 状態の札"><x-mary-icon :name="$row['status']->heroicon()" class="h-3.5 w-3.5" />{{ $row['status']->label() }}</span>
                                @if ($r = $row['roles'])<x-ledger-v2.roles-progress :approval="$r['approval']" :done="$r['done']" :total="$r['total']" :pending="$r['pending']" />@endif
                            </span>
                        </div></td>
                        <td class="ll-task-name font-mono text-xs" data-m="通知: タスクのレコード名">
                            <a class="ll-name-link" data-ll-record-link href="{{ route('ledger.show', ['tenant' => $row['tenant_id'], 'ledgerId' => $id]) }}"><x-ledger-v2.record-name :name="$row['name']" mode="id" /></a>
                        </td>
                        <td class="ll-task-summary" data-m="通知: 中身の要約"><div class="truncate">@foreach ($row['summary'] as $part)<span class="ll-task-part"><span class="opacity-60">{{ $part['column'] }}</span> {{ $part['value'] }}</span>@endforeach</div></td>
                        <td class="ll-task-who">{{ $row['applicant'] }}<span class="ll-task-age-inline"> {{ $age($row['updated_at']) }}</span></td>
                        <td class="ll-task-age" title="{{ $row['updated_at']->format('Y-m-d H:i') }}">{{ $age($row['updated_at']) }}</td>
                        <td class="ll-task-ops">
                            <div class="flex items-center gap-1">
                                @if ($action)
                                    <button type="button" class="btn btn-sm {{ $action[3] }} ll-tap-secondary ll-task-main" title="{{ $action[1] }}" aria-label="{{ $action[1] }}"
                                            @click="$dispatch('ll-reader-action', { action: '{{ $action[0] }}', {{ $signal }} })" data-m="{{ $action[4] }}">
                                        <x-mary-icon :name="$action[2]" class="h-4 w-4" /><span class="ll-task-main-label">{{ $action[1] }}</span>
                                    </button>
                                @endif
                                @if ($kind === 'turn')
                                    <button type="button" class="{{ $iconButton }}" data-tip="{{ __('ledger.workflow.return_to_draft') }}" aria-label="{{ __('ledger.workflow.return_to_draft') }}"
                                            @click="$dispatch('ll-reader-action', { action: 'return', {{ $signal }} })" data-m="通知: 行の戻す"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" /></button>
                                @endif
                                @if ($row['editable'])
                                    <a class="{{ $iconButton }}" data-tip="{{ __('common.edit') }}" aria-label="{{ __('common.edit') }}"
                                       href="{{ route('ledger.edit', ['tenant' => $row['tenant_id'], 'ledgerId' => $id]) }}"><i class="fas fa-pencil" aria-hidden="true"></i></a>
                                @endif
                                <button type="button" class="{{ $iconButton }}" data-tip="{{ __('ledger.v2_record.read_pane') }}" aria-label="{{ __('ledger.v2_record.read_pane') }}"
                                        @click="$dispatch('ll-open-reader', { columnId: null, {{ $signal }} })" data-m="通知: 行の詳細"><x-mary-icon name="o-book-open" class="h-4 w-4" /></button>
                                <a class="{{ $iconButton }}" target="_blank" rel="noopener" data-tip="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}" aria-label="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}"
                                   href="{{ route('ledger.show', ['tenant' => $row['tenant_id'], 'ledgerId' => $id, 'opened' => 'tab']) }}" data-ll-open-detail><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                            </div>
                        </td>
                    </tr>
                    {{-- レコードの中身の入れ物。読むドロワーの前後の送りも、この行の ID、版、スペースを読む。 --}}
                    <tr id="ll-detail-{{ $id }}" class="ll-detail-row" data-ll-detail-row wire:key="task-detail-{{ $kind }}-{{ $id }}"
                        data-ll-record-id="{{ $id }}" data-ll-record-version="{{ $row['version'] }}" data-ll-record-tenant="{{ $row['tenant_id'] }}">
                        <td colspan="6" class="p-0">
                            <div class="ll-detail-body" wire:ignore x-show="openIds.includes(Number($el.closest('tr').dataset.llRecordId))" x-collapse.duration.200ms x-cloak></div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endforeach
</div>
