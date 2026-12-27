{{-- v2 部品: related-heading。関連レコードの群の見出し（詳細のタブと右のパネルで共有）。
     何を根拠に集めた群かを、値の名前で言う。値が 1 つに決まらないときは、種類の名前にする。 --}}
@props([
    // num、name、similar
    'kind',
    // `RelatedEvidence::summarize()` のこの種類の分。
    'summary',
    // 内容が似ている群で、いま出している件数。
    'shown' => null,
    'order' => 'relevance',
    // 右のパネル（460px）では小さくする。
    'compact' => false,
])
@php
    $icon = ['num' => 'o-hashtag', 'name' => 'o-tag', 'similar' => 'o-sparkles'][$kind];
    $value = $summary['value'];
    $title = $value !== null
        ? __('ledger.v2_related.section.'.$kind.'_value', ['value' => $value])
        : __('ledger.v2_related.section.'.$kind);
    $note = match (true) {
        $kind !== 'similar' && $shown !== null && $shown < $summary['count'] => __('ledger.v2_related.section.part', ['count' => $shown]),
        $kind === 'similar' && $shown !== null && $shown < $summary['count'] => __('ledger.v2_related.section.'.($order === 'recent' ? 'similar_note_recent' : 'similar_note_part'), ['count' => $shown]),
        $kind === 'similar' => __('ledger.v2_related.section.similar_note'),
        $kind === 'name' && $summary['column'] !== null => __('ledger.v2_related.section.name_note_column', ['column' => $summary['column']]),
        default => __('ledger.v2_related.section.'.$kind.'_note'),
    };
@endphp
<div data-m="関連: 群の見出し" data-ll-focus-dim>
    <h3 class="flex items-center gap-1.5 font-bold {{ $compact ? 'text-sm' : 'text-lg' }}">
        <x-mary-icon :name="$icon" class="{{ $compact ? 'h-4 w-4' : 'h-5 w-5' }} shrink-0" /><span class="min-w-0 break-words">{{ $title }}</span>
        <x-v2.count :value="$summary['count']" icon="o-document-text" :label="__('ledger.v2_related.section_count', ['count' => number_format($summary['count'])])" data-ll-relgroup-count />
    </h3>
    <p class="mt-0.5 opacity-70 {{ $compact ? 'text-xs' : 'text-sm' }}">{{ $note }}</p>
</div>
