@props([
    // 機密区分の値（public、internal、confidential、secret のいずれか）。色は .ll-conf--{level}（ledger-list-v2.css）が決める。
    'level',
    // 札に出す文字（区分の名前）。
    'label',
    // 値があれば <a> にして、区分の編集へ送る（.ll-conf--link）。無ければ <span>。
    'href' => null,
    // 条件つきで足す属性（例: wire:click.prevent）。コンポーネントの開きタグの中では @if が使えないので、配列で渡す。
    'extra' => [],
])
{{-- v2 部品: confidentiality（P1 #598）。機密区分の札（シールドのアイコン + 区分名）。
     状態: href の有無で、押せる札と読むだけの札に分かれる。title、data-*、wire:click などは $attributes でそのまま渡る。
     表示の設定: 文字と余白は .ll-conf に従い、操作の大きさと文字の大きさ、明暗に追従する。
     旧と共用の x-ledger.confidentiality-stamp（出どころ、継承、スコープを持つ）とは別の部品で、v2 の札だけをここに寄せた。 --}}
@if ($href)
    <a {{ $attributes->merge($extra)->class(['ll-conf', 'll-conf--'.$level, 'll-conf--link']) }} href="{{ $href }}">
        <x-mary-icon name="o-shield-check" class="h-3.5 w-3.5" />{{ $label }}
    </a>
@else
    <span {{ $attributes->merge($extra)->class(['ll-conf', 'll-conf--'.$level]) }}>
        <x-mary-icon name="o-shield-check" class="h-3.5 w-3.5" />{{ $label }}
    </span>
@endif
