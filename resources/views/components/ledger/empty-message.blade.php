{{-- 台帳の「データなし」表示。
     アイコンの字形と色、ラベル、文字色をここに集約する。
     並びは呼び出し元の文脈で変わるため、display と幅と文字サイズは呼び出し側が class 属性で渡す。
     包む要素も表組みの文脈で div と span に分かれるため tag で切り替える。 --}}
@props(['tag' => 'div'])

@php
    // 呼び出し側が display を指定していなければ、従来どおり中央寄せの既定を補う。
    // 既定を無条件に併記すると flex と inline-flex が同時に載り、
    // どちらが勝つかが Tailwind の出力順に依存して不定になるため、指定がある場合だけ外す。
    $hasDisplay = (bool) preg_match(
        '/(^|\s)(inline-flex|flex|inline-block|block|grid|contents|hidden)(\s|$)/',
        (string) $attributes->get('class', ''),
    );
@endphp

<{{ $tag }} {{ $attributes->class([
    'text-base-content/60 items-center',
    'flex w-full justify-center' => ! $hasDisplay,
]) }}>
    <i class="fa-solid fa-cube text-info/50 mr-2"></i>
    <span>{{ __('ledger.empty') }}</span>
</{{ $tag }}>
