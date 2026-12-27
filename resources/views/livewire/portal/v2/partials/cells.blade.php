{{--
    横に並ぶ枠。流れ（前から後ろ）を持つものは、間に矢印を置く。
    items: [アイコン, 語, ツールチップ, 件数（無ければ null）, 押した先（無ければ null）, 前の枠から続くか]
--}}
<div class="flex items-stretch gap-1">
    @foreach ($items as [$icon, $label, $tip, $count, $url, $follows])
        @if ($follows && ! $loop->first)
            <span class="flex flex-none items-center" aria-hidden="true"><x-mary-icon name="o-arrow-right" class="h-4 w-4 text-base-content/40" /></span>
        @endif
        <span class="tooltip {{ $loop->last ? 'tooltip-left' : ($loop->first ? 'tooltip-right' : 'tooltip-bottom') }} flex min-w-0 flex-1" data-tip="{{ $tip }}" @unless ($url) tabindex="0" @endunless>
            <{{ $url ? 'a' : 'span' }} @if ($url) href="{{ $url }}" @endif
                @class([
                    'flex w-full flex-col items-center gap-1 rounded-lg border border-base-300 bg-base-200 px-1 py-2 text-center text-xs',
                    'text-base-content/60' => $count === 0,
                    'font-semibold' => $count !== 0,
                    'underline decoration-base-content/30 underline-offset-4 transition-colors hover:border-base-content/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary' => $url,
                ])>
                <x-mary-icon :name="$icon" class="h-5 w-5 flex-none" />
                <span>{{ $label }}</span>
                @if ($count !== null)
                    <span class="text-lg leading-none tabular-nums">{{ number_format($count) }}</span>
                @endif
            </{{ $url ? 'a' : 'span' }}>
        </span>
    @endforeach
</div>
