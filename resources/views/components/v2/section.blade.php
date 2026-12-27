{{--
    v2 部品: section。画面の節（カード）の枠。
    見出しは、アイコン、題、件数、操作を続けて置く（information-groups.md の 9）。
    アイコンは種類（kind）から App\Support\SectionIcon の辞書で決める。
    件数は節の見出しに 1 回だけ出し、下に並ぶものの数と合わせる。
--}}
@props([
    'kind',
    'title',
    // 見出しの段。列の見出しの下に置くカードは 3。
    'level' => 2,
    'headingId' => null,
    // 数、または「1/10」のような割合の文字。null なら出さない。
    'count' => null,
    // 件数が何の数かを示す文。見て分かるときは省く。
    'countLabel' => null,
    // 枠の色。既定は控えめな線。
    'border' => 'border-base-300',
])
<section {{ $attributes->class(['rounded-box border bg-base-100 p-4', $border]) }}>
    <header class="mb-3 flex flex-wrap items-center gap-2">
        <span class="grid size-7 flex-none place-items-center rounded-lg bg-base-200 text-base-content/70"><x-mary-icon :name="\App\Support\SectionIcon::of($kind)" class="h-4 w-4" /></span>
        <h{{ $level }} @if ($headingId) id="{{ $headingId }}" @endif class="min-w-0 text-base font-semibold leading-tight">{{ $title }}</h{{ $level }}>
        @if ($count !== null)
            <x-v2.count native :label="$countLabel">{{ is_numeric($count) ? number_format((int) $count) : $count }}</x-v2.count>
        @endif
        {{ $actions ?? '' }}
    </header>

    {{ $slot }}
</section>
