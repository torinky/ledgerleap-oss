{{-- ほかの人の点検待ち、承認待ちと、自分の申請。どちらも 0 件なら欄ごと出さない（hidden）。根は contents にし、2 つの欄を列に並べる。 --}}
@php
    $t = 'ledger.portal_v2.team.';
    $tasksUrl = fn (array $query = []) => route('notifications.index', ['tenant' => $this->resolveTenantId(), 'tab' => 'tasks'] + $query);
@endphp
<div @if ($total === 0 && $rows === []) hidden @else class="contents" @endif>
    @if ($total > 0)
        <x-v2.section kind="others-tasks" :title="__($t.'title')" :level="3" :count="$total" data-m="ポータル: ほかの人の点検待ち、承認待ち">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm">
                @if ($stale > 0)
                    <span class="tooltip tooltip-bottom" data-tip="{{ __($t.'stale_tip') }}" tabindex="0"><span class="flex items-center gap-1.5"><x-mary-icon name="o-clock" class="h-4 w-4 flex-none" />{{ __($t.'stale') }}<x-v2.count tone="warning" show-zero :value="$stale" /></span></span>
                @endif
                <a href="{{ $tasksUrl() }}" class="btn btn-soft btn-sm" data-m="ポータル: ほかの人の申請の一覧"><x-mary-icon name="o-list-bullet" class="h-4 w-4 flex-none" />{{ __($t.'list') }}</a>
            </div>
        </x-v2.section>
    @endif
    @if ($rows !== [])
        <x-v2.section kind="submissions" :title="__('ledger.workflow.tasks_submission_title')" :level="3" :count="$submissionTotal" data-m="ポータル: 自分の申請">
            <x-v2.list-table :head="[[__($t.'column_name')], [__($t.'column_status')], [__($t.'column_holder')], [__($t.'column_date'), 'text-right']]">
                @foreach ($rows as $row)
                    <tr wire:key="portal-team-{{ $row['ledger_id'] }}" data-ll-record-id="{{ $row['ledger_id'] }}">
                        <td><x-v2.text-link :href="$row['url']">{{ filled($row['identifier']) ? $row['identifier'] : '#'.$row['ledger_id'] }} {{ $row['title'] }}</x-v2.text-link></td>
                        <td class="whitespace-nowrap text-xs">{{ $row['status_label'] }}</td>
                        <td class="whitespace-nowrap text-xs">{{ $row['current'] }}</td>
                        <td class="text-right"><x-v2.date :at="$row['date']" /></td>
                    </tr>
                @endforeach
            </x-v2.list-table>
            @if ($submissionTotal > count($rows))
                <x-v2.text-link :href="$tasksUrl(['type' => 'mine'])" arrow class="mt-1 px-1.5 text-sm">{{ __($t.'all', ['count' => number_format($submissionTotal)]) }}</x-v2.text-link>
            @endif
        </x-v2.section>
    @endif
</div>
