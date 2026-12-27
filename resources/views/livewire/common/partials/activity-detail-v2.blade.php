{{-- 活動履歴 v2 の詳細の中身（#667）。右の面と、狭いときのシートで同じ。選んだ行の 1 つだけを x-show で出す。
     $row は ActivityHistoryV2::rowFor() の 1 行分。内容層を読めない行は、変更とコメントが空で渡る。 --}}
<div x-show="sel === {{ $row['id'] }}" x-cloak class="grid gap-3 text-sm" data-ll-activity-detail="{{ $row['id'] }}">
    <dl class="grid grid-cols-[5rem_1fr] gap-x-3 gap-y-1">
        <dt class="opacity-70">{{ __('ledger.activity_v2.detail_when') }}</dt>
        <dd class="font-mono tabular-nums">{{ $row['datetime'] }}</dd>
        <dt class="opacity-70">{{ __('ledger.activity_v2.col_who') }}</dt>
        <dd>{{ $row['causer']['name'] ?? ($row['causerMissing'] ? __('ledger.activity_v2.unknown_user') : __('ledger.activity_v2.system')) }}</dd>
        <dt class="opacity-70">{{ __('ledger.activity_v2.filter_channel') }}</dt>
        <dd>{{ __('ledger.activity.filter.channel.'.$row['via']) }}</dd>
        <dt class="opacity-70">{{ __('ledger.activity_v2.filter_event') }}</dt>
        <dd>{{ $row['operation'] }}</dd>
        <dt class="opacity-70">{{ __('ledger.activity_v2.detail_target') }}</dt>
        <dd class="min-w-0 break-words"><span>{{ $row['target'] }}</span>@if ($row['sub'])<span class="ml-2 text-xs opacity-70">{{ $row['sub'] }}</span>@endif</dd>
    </dl>
    @if ($row['restricted'])
        <div class="flex items-center gap-1 text-xs opacity-70"><x-mary-icon name="o-lock-closed" class="w-3.5 h-3.5" />{{ __('ledger.activity_v2.restricted') }}</div>
    @else
        @if ($row['mode'] !== 'none')
            <div class="grid gap-2 rounded-box border border-base-300 bg-base-200/40 p-3" data-m="活動: 詳細の変更">
                @foreach ($row['changes'] as $change)
                    <div class="grid grid-cols-[6rem_1fr] gap-x-3 gap-y-0.5">
                        <dt class="font-semibold opacity-80">{{ $change['label'] }}</dt>
                        <dd class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5">
                            @if ($change['kind'] === 'opaque')
                                <span class="min-w-0 text-success">{{ __('ledger.activity_v2.content_changed') }}</span>
                            @else
                                @if ($change['kind'] !== 'added')<span class="whitespace-pre-line break-words text-error line-through">{{ $change['old'] }}</span>@endif
                                @if ($change['kind'] === 'changed')<x-mary-icon name="o-arrow-right" class="w-4 h-4 shrink-0 opacity-60" />@endif
                                @if ($change['kind'] !== 'removed')<span class="min-w-0 whitespace-pre-line break-words text-success">{{ $change['new'] }}</span>@endif
                            @endif
                        </dd>
                    </div>
                @endforeach
            </div>
        @endif
        @if ($row['comment'] !== '')
            <p class="flex items-start gap-1.5"><x-mary-icon name="o-chat-bubble-left-ellipsis" class="mt-0.5 w-4 h-4 shrink-0 opacity-70" /><span><span class="font-semibold">{{ __('ledger.activity_v2.comment') }}</span><span class="ml-2">{{ $row['comment'] }}</span></span></p>
        @endif
        @if ($row['mode'] === 'none' && $row['comment'] === '')
            <p class="text-xs opacity-70">{{ __('ledger.activity_v2.detail_none') }}</p>
        @endif
    @endif
</div>
