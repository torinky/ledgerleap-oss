@props([
    // 動詞のアイコン（Heroicons の名前。例 o-plus、o-exclamation-triangle、o-no-symbol）。
    'icon',
    // 状態の名詞（例「新規」「承認済みの書き換え」）。動詞の終止形にしない（ボタンに見えるため）。
    'term',
    'value',
    // 色は、ふつうの件数の plain と、意味色（success、warning、error）だけ。
    'tone' => 'plain',
    // 数える対象。製品全体でアイコンを固定する（folder、define、record）。
    'entity' => 'record',
    // ツールチップと読み上げの完全な文。元の文（「3件は…です」）をここに渡す。
    'label' => null,
])
@php
    // 対象のアイコンと名前。キーは静的に書く（翻訳の検査が動的なキーを読めない）。
    $entities = [
        'folder' => ['o-folder', __('ledger.entity.folder')],
        'define' => ['o-book-open', __('ledger.entity.define')],
        'record' => ['o-document-text', __('ledger.entity.record')],
    ];
    [$entityIcon, $entityName] = $entities[$entity] ?? $entities['record'];
    $text = $label ?? ($term.': '.$entityName.number_format((int) $value).'件');
@endphp
{{-- 行の文法（ui-writing-ja）: 動詞のアイコンと状態の名詞に、対象のバッジ（アイコンと数字）を続ける。<dl> の中に置く。
     押せる形（枠、ホバー）は付けない。0 の行は出さない。完全な文は、バッジのツールチップと読み上げに持つ。 --}}
@if ((int) $value > 0)
    <div {{ $attributes->class(['flex items-center gap-2 py-0.5']) }} data-ll-tally>
        <dt class="inline-flex items-center gap-1.5 font-semibold">
            <x-mary-icon :name="$icon" class="h-4 w-4" aria-hidden="true" />
            <span>{{ $term }}</span>
        </dt>
        <dd><x-v2.count :icon="$entityIcon" :tone="$tone" :value="$value" :label="$text" /></dd>
    </div>
@endif
