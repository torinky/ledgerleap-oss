{{-- v2 部品: text-link。押せる名前。薄い下線で、押せない文字と分ける。href が無ければボタンにする。arrow なら直後に山形を付ける。 --}}
@props(['href' => null, 'arrow' => false])
@php($class = 'inline-flex min-w-0 cursor-pointer items-center gap-1 rounded text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary')
@if ($href)<a href="{{ $href }}" {{ $attributes->class($class) }}>@else<button type="button" {{ $attributes->class($class) }}>@endif<span class="min-w-0 break-words underline decoration-base-content/30 underline-offset-4 hover:decoration-base-content">{{ $slot }}</span>@if ($arrow)<x-mary-icon name="o-chevron-right" class="h-3.5 w-3.5 flex-none text-base-content/50" />@endif @if ($href)</a>@else</button>@endif
