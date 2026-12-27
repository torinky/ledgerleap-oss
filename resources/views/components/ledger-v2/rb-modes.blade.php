{{-- 区切りの開き方（すべて開く、すべて折りたたむ）。行の展開の帯と全画面の道具の帯で同じ部品を使う（#636 S1）。
      呼び先の Alpine が openMode と setMode(mode) を持つこと。 $off: 使えないときの Alpine の式。 --}}
@props(['off' => 'false'])
<div {{ $attributes->class(['ll-rb-modes']) }} role="group" aria-label="{{ __('ledger.v2_record.open_mode') }}"
     :class="{{ $off }} && 'is-off'">
    @foreach ([['all', __('ledger.form_v2.mode_all'), 'o-chevron-double-down'], ['none', __('ledger.form_v2.mode_none'), 'o-chevron-double-up']] as [$mode, $modeLabel, $modeIcon])
        <button type="button" class="ll-rb-mode"
                :class="openMode === '{{ $mode }}' && ! ({{ $off }}) && 'is-active'"
                :aria-pressed="openMode === '{{ $mode }}' ? 'true' : 'false'"
                :disabled="{{ $off }}"
                @click="setMode('{{ $mode }}')"
                title="{{ $modeLabel }}" aria-label="{{ $modeLabel }}">
            <x-mary-icon name="{{ $modeIcon }}" class="h-4 w-4" />
            <span class="ll-rb-mode-label">{{ $modeLabel }}</span>
        </button>
    @endforeach
</div>
