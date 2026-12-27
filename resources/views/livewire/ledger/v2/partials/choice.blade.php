{{-- 選択肢の入力（select と chk）。見せ方は、ラベルの最長の字数と件数で自動で切り替える（モック v1.4、2026-10-10 の決定 1）。
     短い 12 字まで: 12 件以下はボタン（折り返す）、13 件以上は検索つき。
     中くらい 13〜24 字: 6 件以下はカード（1 列）、12 件以下はカード（2 列）、それ以上は検索つき。
     長い 25 字以上: 6 件以下はカード（1 列、全文を折り返す）、それ以上は検索つき。
     旧は 5 件以下がラジオ、6 件以上が標準のセレクトだった。6 件以上は全部が見えるほうが比べやすい（Basis）。
     受け取る変数: $column, $cid, $err, $required, $multi。 --}}
@php
    // 新しく選べるのは廃止していない選択肢だけ。記録が今持っている廃止した選択肢は、見えるように残す（#566）。
    $current = $multi ? \App\Support\CheckboxValue::labels($this->content[$cid] ?? []) : array_filter([(string) ($this->content[$cid] ?? '')], fn ($v) => $v !== '');
    $items = array_values(array_filter(
        $column->choices,
        fn ($choice) => ! $choice['retired'] || in_array($choice['label'], $current, true)
    ));
    $options = array_column($items, 'label');
    $descriptions = array_filter(array_column($items, 'description', 'label'), fn ($d) => $d !== '');
    $retired = array_column(array_filter($items, fn ($choice) => $choice['retired']), 'label');
    $count = count($options);
    $longest = $count ? max(array_map(fn ($o) => mb_strlen((string) $o), $options)) : 0;
    $mode = match (true) {
        $longest <= 12 && $count <= 12 => 'buttons',
        $longest <= 12 => 'search',
        $longest <= 24 && $count <= 6 => 'cards1',
        $longest <= 24 && $count <= 12 => 'cards2',
        $longest <= 24 => 'search',
        $count <= 6 => 'cards1',
        default => 'search',
    };
    $kind = $multi ? 'checkbox' : 'radio';
@endphp
<div data-ll-choice="{{ $mode }}" data-ll-choice-longest="{{ $longest }}" data-ll-choice-count="{{ $count }}">
    @if ($mode === 'search')
        <div class="relative" x-data="llChoice({ id: {{ $cid }}, multi: @js($multi), required: @js($required), options: @js($options), desc: @js((object) $descriptions), retired: @js($retired) })"
             @click.outside="open = false" @keydown.escape="open = false">
            {{-- 選んだものを入力欄の上に札で並べる。押して外せる。長い文は 2 行で切り、全文はツールチップ。 --}}
            <div class="mb-2 flex flex-wrap gap-1.5" x-show="cur.length > 0" x-cloak data-ll-choice-selected>
                <template x-for="o in cur" :key="o">
                    <button type="button" class="badge badge-primary badge-outline h-auto max-w-full gap-1 py-1 text-left ll-tap-secondary" :title="o" @click="pick(o)">
                        <span class="line-clamp-2 whitespace-normal break-words" x-text="o"></span>
                        <x-mary-icon name="o-x-mark" class="h-4 w-4 shrink-0" />
                    </button>
                </template>
                <button type="button" class="btn btn-ghost btn-xs" x-show="multi && cur.length > 1" @click="clearAll()">{{ __('ledger.form_v2.choice_clear_all') }}</button>
            </div>
            <div class="join w-full">
                <input id="ll-in-{{ $cid }}" type="text" autocomplete="off" role="combobox" aria-expanded="false" :aria-expanded="open"
                       class="input join-item w-full ll-tap-secondary {{ $err ? 'input-error' : '' }}"
                       placeholder="{{ __('ledger.form_v2.choice_search') }}" x-model="q"
                       aria-required="{{ $required ? 'true' : 'false' }}" aria-invalid="{{ $err ? 'true' : 'false' }}"
                       @focus="open = true" @input="open = true; hl = 0"
                       @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                       @keydown.enter.prevent="shown[hl] !== undefined && pick(shown[hl])">
                <span class="btn btn-ghost join-item pointer-events-none border-base-300 tabular-nums" x-text="`${shown.length}/${opts.length}`"></span>
            </div>
            <ul class="menu absolute z-30 mt-1 max-h-72 w-full flex-nowrap overflow-y-auto rounded-box border border-base-300 bg-base-100 p-1 shadow-lg" x-show="open" x-cloak role="listbox" data-ll-choice-list>
                <template x-for="(o, i) in shown" :key="o">
                    <li role="option" :aria-selected="has(o)">
                        <button type="button" class="ll-tap-secondary h-auto items-start gap-2 whitespace-normal text-left" :class="[i === hl && 'menu-active', has(o) && 'font-bold']" @click="pick(o)">
                            <x-mary-icon name="s-check-circle" class="h-5 w-5 shrink-0 text-primary" x-show="has(o)" />
                            <span class="min-w-0 break-words">
                                <span x-html="mark(o)"></span>
                                <span class="badge badge-ghost badge-sm ml-1" x-show="retired.includes(o)" x-cloak>{{ __('ledger.form_v2.choice_retired') }}</span>
                                <span class="block text-sm font-normal text-base-content/70" x-show="desc[o]" x-text="desc[o]" x-cloak></span>
                            </span>
                        </button>
                    </li>
                </template>
                <li class="px-3 py-2 text-sm text-base-content/60" x-show="shown.length === 0">{{ __('ledger.form_v2.choice_none') }}</li>
            </ul>
        </div>
    @else
        <div @class([
                'gap-2',
                'flex flex-wrap' => $mode === 'buttons',
                'grid grid-cols-1' => $mode === 'cards1',
                'grid grid-cols-1 @[600px]:grid-cols-2' => $mode === 'cards2',
             ]) role="{{ $multi ? 'group' : 'radiogroup' }}" aria-labelledby="ll-in-{{ $cid }}">
            @foreach ($items as $item)
                @php($option = $item['label'])
                <label @if (($descriptions[$option] ?? '') !== '' && $mode === 'buttons') title="{{ $descriptions[$option] }}" @endif @class([
                    'ui-choice ll-tap-secondary cursor-pointer',
                    'btn btn-outline' => $mode === 'buttons',
                    'flex items-start gap-3 rounded-box border border-base-300 bg-base-100 p-3' => $mode !== 'buttons',
                ])>
                    <input type="{{ $kind }}" class="{{ $multi ? 'checkbox checkbox-sm checkbox-primary' : 'radio radio-sm radio-primary' }} {{ $mode !== 'buttons' ? 'mt-0.5 shrink-0' : '' }}"
                           value="{{ $option }}" @if (! $multi) name="ll-radio-{{ $cid }}" @endif
                           {{ $this->wireModelFor($kind) }}="content.{{ $cid }}">
                    <span class="{{ $mode !== 'buttons' ? 'min-w-0 break-words' : '' }}">
                        {{ $option }}
                        @if ($item['retired'])
                            <span class="badge badge-ghost badge-sm ml-1">{{ __('ledger.form_v2.choice_retired') }}</span>
                        @endif
                        @if (($descriptions[$option] ?? '') !== '' && $mode !== 'buttons')
                            <span class="block text-sm font-normal text-base-content/70">{{ $descriptions[$option] }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>
        @if (! $multi && ! $required)
            <button type="button" class="btn btn-ghost btn-xs mt-1" x-show="filled({{ $cid }})" x-cloak
                    @click="$wire.set('content.{{ $cid }}', '')" data-ll-choice-unset>{{ __('ledger.form_v2.choice_unset') }}</button>
        @endif
    @endif
</div>
