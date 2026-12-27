{{--
    マイポータル v2 の一覧の行のリンク（G3-a R6 の磨き直し）。
    節の内側の余白に合わせて左右へ張り出し、指を乗せたときに 1 行が塗られる。
    右端のシェブロンは、行が別の画面へ移ることを示す。行の外にボタンを並べる行（待っている作業）は、
    ボタンが行き先を示すので、シェブロンを外す（行の右端に押せる印を 2 つ並べない）。
--}}
@props(['href', 'chevron' => true])

<a href="{{ $href }}"
   {{ $attributes->class('group -mx-2 flex min-w-0 flex-1 items-start gap-2 rounded-lg px-2 py-2 transition-colors hover:bg-base-200/60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary') }}>
    <span class="min-w-0 flex-1">{{ $slot }}</span>
    @isset($trailing)
        <span class="flex flex-none items-center gap-2">{{ $trailing }}</span>
    @endisset
    @if ($chevron)
        <x-mary-icon name="o-chevron-right" class="mt-1 h-4 w-4 flex-none text-base-content/40 transition-colors group-hover:text-base-content/70" />
    @endif
</a>
