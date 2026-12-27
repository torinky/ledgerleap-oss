{{-- v2 部品: access-skeleton（アクセスと権限タブの読み込み待ち）。引数なし。
     状態: 常に、本物と同じ形（広い幅は 2 列。左が情報オーナーの 3 段、右が読める範囲）の骨組みと、読み上げ用の「読み込み中」（sr-only、role=status）を出す。
     表示の設定: 骨組みの高さと色は .ll-skeleton（ledger-list-v2.css）が持ち、操作の大きさと文字の大きさ、明暗の変数に従う。
     使う場面: タブを開いてから common.v2.permission-display が描かれるまでの間。本物が描かれたら置き換わる。
     段の間隔と、番号の丸をつなぐ線は本物（owner-chain の access）と同じ。待ちの間に、並びが動かないようにする。 --}}
<div class="@container" data-ll-access-skeleton aria-busy="true">
    <div class="sr-only" role="status">{{ __('ledger.v2_grid.records_loading') }}</div>
    <div class="grid gap-4 @min-[840px]:grid-cols-2 @min-[840px]:items-start" aria-hidden="true">
        <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4">
            <div class="flex items-center gap-2">
                <div class="ll-skeleton rounded-full" style="width: 1.25rem; height: 1.25rem"></div>
                <div class="ll-skeleton" style="width: 7rem"></div>
                <div class="ll-skeleton rounded-full" style="width: 6rem; height: 1.25rem"></div>
            </div>
            <div class="ll-skeleton mt-3" style="width: 90%; height: .75rem"></div>
            <div class="ll-skeleton mt-2" style="width: 55%; height: .75rem"></div>
            <div class="mt-4">
                @foreach ([2, 1, 3] as $people)
                    <div class="relative grid grid-cols-[1.75rem_minmax(0,1fr)] gap-x-3 pb-9 last:pb-0 after:absolute after:bottom-1 after:left-[0.8125rem] after:top-9 after:w-0.5 after:bg-base-content/30 after:content-[''] last:after:hidden">
                        <div class="ll-skeleton rounded-full" style="width: 1.75rem; height: 1.75rem"></div>
                        <div class="min-w-0">
                            <div class="ll-skeleton" style="width: 60%"></div>
                            <div class="ll-skeleton mt-1" style="width: 80%; height: .75rem"></div>
                            <div class="mt-2 grid gap-2">
                                @for ($i = 0; $i < $people; $i++)
                                    <div class="flex items-center gap-2 rounded-box border border-base-300 px-3 py-2">
                                        <div class="ll-skeleton rounded-full" style="width: 1.75rem; height: 1.75rem"></div>
                                        <div class="min-w-0 grow">
                                            <div class="ll-skeleton" style="width: 40%"></div>
                                            <div class="ll-skeleton mt-1" style="width: 70%; height: .75rem"></div>
                                        </div>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
        <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4">
            <div class="flex items-center gap-2">
                <div class="ll-skeleton rounded-full" style="width: 1.25rem; height: 1.25rem"></div>
                <div class="ll-skeleton" style="width: 6rem"></div>
            </div>
            <div class="ll-skeleton mt-3" style="width: 45%; height: 1.5rem"></div>
            <div class="mt-4 grid gap-3">
                @for ($i = 0; $i < 3; $i++)
                    <div class="flex items-center gap-2">
                        <div class="ll-skeleton" style="width: 5rem"></div>
                        <div class="ll-skeleton rounded-full" style="width: 3.5rem; height: 1.25rem"></div>
                        <div class="ll-skeleton ml-auto" style="width: 5rem; height: 1.75rem"></div>
                    </div>
                @endfor
            </div>
        </section>
    </div>
</div>
