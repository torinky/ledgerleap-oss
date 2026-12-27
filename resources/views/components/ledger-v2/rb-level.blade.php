{{-- 本文の表示レベル（概要、詳細、全項目）。行の展開の帯と、全画面の道具の帯で同じ部品を使う（#636 S1）。
      呼び先の Alpine が level と setLevel(n) を持つこと。大きさは開き方・目次と同じ規則（--ll-hit）で動く。
      $off: 使えないときの Alpine の式（既定は常に使える）。 --}}
@props(['off' => 'false'])
<div {{ $attributes->class(['ll-rb-modes', 'll-rb-levels']) }} role="group" aria-label="{{ __('ledger.v2_record.level') }}"
     :class="{{ $off }} && 'is-off'">
    <span class="ll-rb-levels-name">{{ __('ledger.v2_record.level') }}</span>
    @foreach ([1, 2, 3] as $lv)
        <button type="button" class="ll-rb-mode"
                :class="level === {{ $lv }} && ! ({{ $off }}) && 'is-active'"
                :aria-pressed="level === {{ $lv }} ? 'true' : 'false'"
                :disabled="{{ $off }}"
                @click="setLevel({{ $lv }})">{{ __('ledger.v2_record.level_'.$lv) }}</button>
    @endforeach
</div>
