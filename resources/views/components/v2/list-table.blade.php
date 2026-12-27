{{--
    v2 部品: list-table。カードの中の、列のある短い一覧。
    名前、件数、日付、操作を列にそろえ、カードの幅を使い切る。1 列の一覧を右端のシェブロンで伸ばさない。
    head は [見出し, 列のクラス] の並び。行（tr）はスロットに書く。scroll なら、長い一覧を中で送り、見出しを残す。
--}}
@props(['head', 'scroll' => false])
<div {{ $attributes->class(['max-h-96 overflow-y-auto' => $scroll]) }}>
    <table class="table table-sm [&_td]:px-1.5 [&_td]:py-1.5 [&_th]:px-1.5 [&_th]:py-1 [&_.tooltip]:flex [&_.tooltip]:w-fit [&_tbody_tr:hover]:bg-base-200">
        <thead @class(['sticky top-0 z-1 bg-base-100' => $scroll])>
            <tr class="text-xs">
                @foreach ($head as $column)
                    <th scope="col" class="font-medium text-base-content/70 {{ $column[1] ?? '' }}">{{ $column[0] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>{{ $slot }}</tbody>
    </table>
</div>
