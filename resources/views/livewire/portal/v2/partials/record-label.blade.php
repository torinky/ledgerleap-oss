{{-- 記録の呼び名。呼び名が無い記録は # とレコード ID だけを出す（x-ledger-v2.record-name の id の出し方に揃える）。 --}}
@if (! empty($identifier))
    <span class="truncate font-mono text-xs tabular-nums" data-ll-record-identifier>{{ $identifier }}</span>
@else
    <span class="inline-flex flex-none items-center gap-1 font-mono text-xs tabular-nums"><x-mary-icon name="o-hashtag" class="h-3.5 w-3.5 shrink-0" /><span class="sr-only">{{ __('ledger.v2_grid.record_id') }}</span>{{ $id }}</span>
@endif
