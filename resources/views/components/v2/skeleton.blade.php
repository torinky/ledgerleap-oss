{{-- v2 部品: skeleton（P1 #598）。引数なし。
     状態: 常に 8 行の骨組みと、読み上げ用の「読み込み中」（sr-only、role=status）を出す。
     表示の設定: 行の高さと余白は .ll-skeleton-row と .ll-skeleton（ledger-list-v2.css）が持ち、操作の大きさ 5 段、文字の大きさ 2 段、明暗の変数に従う。
     使う場面: 一覧が形（表かカードか）を決める前の待ち。呼ぶ側は @include でなく <x-v2.skeleton /> で使う。 --}}
{{-- 一覧の形が auto のときの骨組み（スケルトン）。ブラウザの pointer 判定が済むまでの間、誤った形を描かない。
     「読み込み中」の文字は出さない（骨組みで伝える）。読み上げには残す。 --}}
<div class="sr-only" role="status" data-ll-loading-note>{{ __('ledger.v2_grid.records_loading') }}</div>
@for ($i = 0; $i < 8; $i++)
    <div class="ll-skeleton-row">
        <div class="ll-skeleton" style="width: 4rem"></div>
        <div class="ll-skeleton" style="flex: 1"></div>
        <div class="ll-skeleton" style="width: 6rem"></div>
    </div>
@endfor
