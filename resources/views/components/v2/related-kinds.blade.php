{{-- v2 部品: related-kinds。何でつながっているかを 3 つの種類で示し、押すとその群へ送る。
     0 件の種類も、探したことが分かるように残して薄くする。 --}}
@props([
    // `RelatedEvidence::summarize()`
    'summary',
    'ragAvailable' => false,
    // 番号と名前の群を通しで送るときの、1 ページの件数。
    'perPage' => 20,
])
@php
    $cards = [
        'num' => ['o-hashtag', __('ledger.v2_related.kind.num'), $summary['num']['values'] === [] ? __('ledger.v2_related.kind.num_none') : implode('、', $summary['num']['values'])],
        'name' => ['o-tag', $summary['name']['column'] !== null ? __('ledger.v2_related.kind.name_column', ['column' => $summary['name']['column']]) : __('ledger.v2_related.kind.name'), $summary['name']['values'] === [] ? __('ledger.v2_related.kind.name_none') : implode('、', $summary['name']['values'])],
        'similar' => ['o-sparkles', __('ledger.v2_related.kind.similar'), $ragAvailable ? __('ledger.v2_related.kind.similar_by_meaning') : __('ledger.v2_related.kind.similar_by_words')],
    ];
    // その群の最初の行があるページ。いまのページに群が無いときは、そこへ送ってから見せる
    $pages = ['num' => 1, 'name' => intdiv($summary['num']['count'], $perPage) + 1, 'similar' => 1];
@endphp
<div class="grid gap-2 @min-[640px]:grid-cols-3" data-m="関連: 種類のカード" data-ll-focus-dim>
    @foreach ($cards as $kind => [$icon, $label, $sub])
        @php $count = $summary[$kind]['count']; @endphp
        <button type="button" class="ll-kind" @disabled($count === 0) data-ll-related-kind="{{ $kind }}"
                x-data="{ show() { const el = document.getElementById('ll-related-{{ $kind }}'); el?.scrollIntoView({ block: 'start', behavior: 'smooth' }); return !! el; } }"
                @click="show() || $wire.setPage({{ $pages[$kind] }}, 'related_page').then(() => $nextTick(() => show()))">
            <x-mary-icon :name="$icon" class="h-5 w-5 shrink-0" />
            <span class="min-w-0 flex-1">
                <span class="block font-bold">{{ $label }}</span>
                <span class="block truncate text-sm opacity-70" title="{{ $sub }}">{{ $sub }}</span>
            </span>
            <span class="font-mono text-xl font-bold tabular-nums" aria-hidden="true">{{ number_format($count) }}</span>
            <span class="sr-only">{{ __('ledger.v2_related.section_count', ['count' => number_format($count)]) }}</span>
        </button>
    @endforeach
</div>
