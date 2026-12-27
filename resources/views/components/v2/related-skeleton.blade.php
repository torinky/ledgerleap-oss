{{-- v2 部品: related-skeleton（関連レコードタブの読み込み待ち）。引数なし。
     状態: 常に、本物と同じ形（面で囲んだ群が 2 つ。群の中に、台帳の見出しと、列名の行が濃い表）の骨組みと、読み上げ用の「読み込み中」を出す。
     表示の設定: 骨組みの色と脈動は .ll-skeleton（ledger-list-v2.css）。群の面と列名の行の濃さは本物（related-ledgers）と同じ。
     使う場面: タブを開いてから関連レコードが描かれるまでの間。アクセスと権限の骨組み（access-skeleton）と同じ部品の組み合わせで描く。 --}}
<div data-ll-related-skeleton aria-busy="true">
    <div class="sr-only" role="status">{{ __('ledger.v2_grid.records_loading') }}</div>
    <div aria-hidden="true">
        @foreach ([3, 1] as $rows)
            <div class="mb-3 grid gap-2 rounded-box border border-base-300 bg-base-200 p-4">
                <div class="flex items-center gap-2">
                    <div class="ll-skeleton rounded-full" style="width: 1.25rem; height: 1.25rem"></div>
                    <div class="ll-skeleton" style="width: 9rem; height: 1.25rem"></div>
                    <div class="ll-skeleton rounded-full" style="width: 1.75rem; height: 1.25rem"></div>
                </div>
                <div class="ll-skeleton" style="width: 40%; height: .75rem"></div>
                <div class="mt-1 flex items-center gap-2">
                    <div class="ll-skeleton" style="width: 1.5rem; height: 1.5rem"></div>
                    <div class="ll-skeleton" style="width: 1.25rem; height: 1.25rem"></div>
                    <div class="ll-skeleton" style="width: 10rem"></div>
                </div>
                <div class="overflow-hidden">
                    <div class="flex items-center gap-4 bg-base-300 px-4 py-3">
                        @for ($c = 0; $c < 4; $c++)
                            <div class="ll-skeleton" style="flex: 1; height: .875rem"></div>
                        @endfor
                    </div>
                    @for ($r = 0; $r < $rows; $r++)
                        <div class="flex items-center gap-4 border-b border-base-300 px-4 py-3">
                            @for ($c = 0; $c < 4; $c++)
                                <div class="ll-skeleton" style="flex: 1"></div>
                            @endfor
                        </div>
                    @endfor
                </div>
            </div>
        @endforeach
    </div>
</div>
