{{-- v2 部品: related-band（#676 U4、モック 内部の設計メモ の「探し方の帯」）。
     1 段目は切り替え（識別番号と名前、語、意味の 3 つのトグルと、並びの ll-seg）、2 段目はこの記録から使った値（手がかり）、3 段目は注記。
     詳細のタブと右のパネルで同じ部品を使う。切替の状態は呼ぶ側の Livewire の部品が持つ
     （showIdentifier、showWords、showSemantic、order）。手がかりが無いときは、トグルと並びを押せなくする。 --}}
@props([
    // `RelatedLedgerService::discover()['clues']`。
    'clues',
    // 意味検索を使えるか。
    'ragAvailable' => false,
    // 並びの今の値（relevance か recent）。
    'order' => 'relevance',
])
@php
    $none = count($clues) === 0;
    $hasNum = collect($clues)->contains(fn ($c) => $c['kind'] === 'num');
    $hasName = collect($clues)->contains(fn ($c) => $c['kind'] === 'name');
    $note = $none ? __('ledger.v2_related.note_none')
        : (! $hasNum && ! $hasName ? __('ledger.v2_related.note_few')
        : (! $hasNum ? __('ledger.v2_related.note_no_number') : null));
    $icons = ['num' => 'o-hashtag', 'name' => 'o-tag', 'word' => 'o-chat-bubble-left', 'sem' => 'o-sparkles'];
    // 出どころ。列の名前があればそれを、無ければ（題、タグ）種類の名前を出す。
    $from = fn (array $c) => match ($c['source'] ?? '') {
        'title' => __('ledger.v2_related.clue_source_title'),
        'tag' => __('ledger.v2_related.clue_source_tag'),
        default => ($c['column'] ?? '') !== '' ? $c['column'] : __('ledger.v2_related.clue_source_body'),
    };
    $toggles = [
        ['key' => 'identifier', 'model' => 'showIdentifier', 'icon' => $icons['num'], 'label' => __('ledger.v2_related.toggle_nn'), 'off' => $none, 'tip' => null],
        ['key' => 'words', 'model' => 'showWords', 'icon' => $icons['word'], 'label' => __('ledger.v2_related.toggle_word'), 'off' => $none, 'tip' => null],
        ['key' => 'semantic', 'model' => 'showSemantic', 'icon' => $icons['sem'], 'label' => __('ledger.v2_related.toggle_sem'), 'off' => $none || ! $ragAvailable, 'tip' => $ragAvailable ? null : __('ledger.related.rag_unavailable_tooltip')],
    ];
    $uid = 'll-rel-band-'.\Illuminate\Support\Str::random(6);
@endphp
<section {{ $attributes->class(['grid gap-2 rounded-box border border-base-300 bg-base-200/50 px-3 py-2']) }} aria-labelledby="{{ $uid }}" data-ll-related-tools data-m="関連: 探し方の帯">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2" data-m="関連: 探し方の切り替え">
        <h3 id="{{ $uid }}" class="inline-flex items-center gap-1.5 text-sm font-semibold"><x-mary-icon name="o-adjustments-horizontal" class="h-4 w-4" />{{ __('ledger.v2_related.how_heading') }}</h3>
        @foreach ($toggles as $t)
            <label class="inline-flex items-center gap-2 text-sm {{ $t['off'] ? 'opacity-60' : 'cursor-pointer' }}" @if ($t['tip']) title="{{ $t['tip'] }}" @endif>
                <input type="checkbox" class="toggle toggle-sm" wire:model.live="{{ $t['model'] }}" @disabled($t['off']) data-ll-related-toggle="{{ $t['key'] }}" aria-label="{{ $t['label'] }}" />
                <x-mary-icon :name="$t['icon']" class="h-4 w-4" /><span>{{ $t['label'] }}</span>
            </label>
        @endforeach
        <span class="hidden h-5 w-px bg-base-content/30 sm:inline-block" aria-hidden="true"></span>
        <div class="ll-seg" role="group" aria-label="{{ __('ledger.v2_related.order_label') }}" data-ll-related-order>
            <span class="ll-seg-name" aria-hidden="true">{{ __('ledger.v2_related.order_label') }}</span>
            @foreach (['relevance' => 'order_relevance', 'recent' => 'order_recent'] as $value => $key)
                <button type="button" class="ll-seg-btn {{ $order === $value ? 'is-active' : '' }}" aria-pressed="{{ $order === $value ? 'true' : 'false' }}" wire:click="$set('order', '{{ $value }}')" @disabled($none) data-ll-related-order-btn="{{ $value }}">{{ __('ledger.v2_related.'.$key) }}</button>
            @endforeach
        </div>
    </div>
    @if (! $none)
        <div class="flex flex-wrap items-center gap-1.5" data-m="関連: 使った値">
            <span class="text-xs opacity-70">{{ __('ledger.v2_related.used_values') }}</span>
            @foreach ($clues as $c)
                <span class="badge ll-tag badge-ghost badge-sm h-auto gap-1.5 py-0.5" data-ll-clue="{{ $c['kind'] }}" title="{{ __('ledger.v2_related.clue_kind.'.$c['kind']) }}">
                    <x-mary-icon :name="$icons[$c['kind']] ?? 'o-tag'" class="h-3.5 w-3.5" />
                    <span class="font-mono">{{ $c['value'] }}</span>
                    <span class="text-xs opacity-70">{{ $from($c) }}</span>
                </span>
            @endforeach
        </div>
    @endif
    @if ($note)
        <p class="flex items-start gap-1.5 text-xs opacity-70" data-ll-related-note><x-mary-icon name="o-information-circle" class="mt-0.5 h-4 w-4 shrink-0" />{{ $note }}</p>
    @endif
</section>
