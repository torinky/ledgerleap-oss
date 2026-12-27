{{-- v2 部品: count（P1 #598、旧の置き場所 components/ledger-v2/count）。引数は下の @props のとおり。
     状態: value が 0 なら出さない（show-zero で出す）。native が true なら title、false ならツールチップ（tooltip）。
     表示の設定: badge-sm と tabular-nums で、操作の大きさと文字の大きさに従う。色は daisyUI の意味色（tone）で、明暗に追従する。 --}}
@props([
    // ツールチップと読み上げの名前になる完全な文（単位つき。例「台帳レコード23件中1〜10件目」）。
    // 名前のすぐ右に置き、何の数か見て分かるときは省く（ツールチップも出さない）。
    'label' => null,
    // 先頭のアイコン（Heroicons の名前）。対象のアイコンは製品全体で固定する（ui-writing-ja）。
    // フォルダ o-folder、台帳 o-book-open、台帳レコード o-document-text。飾りなので読み上げない。
    'icon' => null,
    // 既定の plain は、明るいテーマでも地と見分けられる濃さの札。
    // ほかは daisyUI の意味色（neutral、success、warning、error）。地に溶ける ghost は使わない。
    'tone' => 'plain',
    // 数だけを出すときの値。0 は出さず（showZero で出す）、max を超えたら「9,999+」にする。範囲などの文字は、スロットで渡す。
    'value' => null,
    'max' => 9999,
    'showZero' => false,
    // true なら、ツールチップを title にする。overflow で切れる帯（ページ送りの帯）の中で使う。
    'native' => false,
])
@php
    $toneClass = $tone === 'plain' ? 'border-base-300 bg-base-300 text-base-content' : 'badge-'.$tone;
    $hidden = $value !== null && ! $showZero && (int) $value === 0;
    $display = $value === null ? null : ((int) $value > $max ? number_format($max).'+' : number_format((int) $value));
@endphp
{{-- 件数のバッジ（ui-writing-ja）。単独の件数は、アイコンと数字だけで見せ、単位と完全な文は label に持たせる。
     読み上げは、見えない文字（sr-only）で持つ。ツールチップは、hover とキーボードの focus とタッチ（タップで focus）で出る
     （daisyUI の tooltip）。数字は等幅にして桁をそろえる。 --}}
@unless ($hidden)
    @if ($native || ! $label)
        <span {{ $attributes->class(['badge ll-tag badge-sm gap-1 font-mono tabular-nums', $toneClass]) }} @if ($label) title="{{ $label }}" @endif data-ll-count>
            @if ($icon)<x-mary-icon :name="$icon" class="h-3.5 w-3.5" aria-hidden="true" />@endif
            <span @if ($label) aria-hidden="true" @endif>{{ $display ?? $slot }}</span>
            @if ($label)<span class="sr-only">{{ $label }}</span>@endif
        </span>
    @else
        <span {{ $attributes->class(['tooltip tooltip-top inline-block']) }} data-tip="{{ $label }}" tabindex="0" data-ll-count>
            <span class="{{ 'badge ll-tag badge-sm gap-1 font-mono tabular-nums '.$toneClass }}">
                @if ($icon)<x-mary-icon :name="$icon" class="h-3.5 w-3.5" aria-hidden="true" />@endif
                <span aria-hidden="true">{{ $display ?? $slot }}</span>
                <span class="sr-only">{{ $label }}</span>
            </span>
        </span>
    @endif
@endunless
