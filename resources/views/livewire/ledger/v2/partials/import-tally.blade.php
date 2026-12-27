{{-- 取り込みの件数の行（確認と結果。モック 2026-11-13_r4-import の件数の「一覧」）。
     $rows: list<array{label: string, value: int, desc?: string, icon: string, tone?: string, bar?: bool, targets?: list<array>}>
     targets があれば、行の下に対象のレコードの例を開くボタンを出す（import-targets）。
     行ごとに色つきでない丸のアイコン、語、補足、棒（全体に対する比。0 でない件は 1.5% を下限にして見えるようにする）。件数の札は語のすぐ右。
     色は注意が要る行（tone=warning）だけに使う。 --}}
@php
    $barTotal = max(1, (int) collect($rows)->where('bar', '!==', false)->sum('value'));
@endphp
<dl class="divide-y divide-base-300 rounded-box border border-base-300 bg-base-100" @if (! empty($dm)) data-m="{{ $dm }}" @endif>
    @foreach ($rows as $row)
        @php $warn = ($row['tone'] ?? '') === 'warning' && $row['value'] > 0; @endphp
        <div class="flex items-start gap-3 px-3 py-2.5" wire:key="import-tally-{{ $loop->index }}-{{ $row['label'] }}">
            <span class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-full bg-base-200"><x-mary-icon :name="$row['icon']" :class="'h-4 w-4 '.($warn ? 'll-warn-text' : 'opacity-70')" /></span>
            <div class="min-w-0 grow">
                <div class="flex flex-wrap items-center gap-2">
                    <dt class="font-medium">{{ $row['label'] }}</dt>
                    <dd class="shrink-0"><span @class(['badge font-mono tabular-nums', 'badge-warning' => $warn, 'border-base-300 bg-base-300 text-base-content' => ! $warn])>{{ number_format($row['value']) }}</span></dd>
                </div>
                @if (! empty($row['desc']))
                    <span class="block text-xs opacity-60">{{ $row['desc'] }}</span>
                @endif
                @if (($row['bar'] ?? true) !== false)
                    @php $width = $row['value'] > 0 ? max($row['value'] / $barTotal * 100, 1.5) : 0; @endphp
                    <div class="mt-1.5 h-1 w-full max-w-xs overflow-hidden rounded-full bg-base-300" aria-hidden="true"><div @class(['h-full rounded-full', 'bg-warning' => $warn, 'bg-base-content/45' => ! $warn]) style="width: {{ round($width, 2) }}%"></div></div>
                @endif
                @if (! empty($row['targets']))
                    @include('livewire.ledger.v2.partials.import-targets', ['targets' => $row['targets'], 'total' => $row['value']])
                @endif
            </div>
        </div>
    @endforeach
</dl>
