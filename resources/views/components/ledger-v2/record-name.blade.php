@props([
    'name',
    // full: 呼び名が無い記録に、台帳名とレコード ID を出す（詳細の見出し）。
    // id: 呼び名が無い記録に、レコード ID だけを出す（同じ画面に台帳名がある場所）。
    'mode' => 'id',
])
{{-- 記録の呼び名の出し方（#636 S3、モック 2026-11-15_r4-detail-v2 の見出し）。呼び名がある記録は、どの場所でも呼び名の文字。
     呼び名が無い記録だけ、場所に合わせて本の絵と台帳名、# の絵とレコード ID を出す。# の絵は読み上げでは「レコード ID」と言う。
     呼び名の有無は文字の比べ合わせでなく RecordName::isUnnamed() で見分ける。色は足さない。 --}}
@if (! $name->isUnnamed())
    {{ $name->label }}
@else
    <span class="inline-flex flex-wrap items-center gap-x-2" data-ll-record-name-unnamed>
        @if ($mode === 'full')
            <span class="inline-flex items-center gap-1.5"><x-mary-icon name="o-book-open" class="h-5 w-5 shrink-0" />{{ $name->defineTitle }}</span>
        @endif
        <span class="inline-flex items-center gap-1 font-mono tabular-nums {{ $mode === 'full' ? 'text-base opacity-80' : '' }}"><x-mary-icon name="o-hashtag" class="h-4 w-4 shrink-0" /><span class="sr-only">{{ __('ledger.v2_grid.record_id') }}</span>{{ $name->recordId }}</span>
    </span>
@endif
