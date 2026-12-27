{{-- v2 部品: tab-skeleton（ワークフロー履歴と活動履歴タブの読み込み待ち）。引数なし。
     状態: 常に、上に道具の行、下に表（列名の行は濃い）の骨組みと、読み上げ用の「読み込み中」を出す。
     表示の設定: .ll-skeleton（ledger-list-v2.css）。アクセスと権限（access-skeleton）、関連レコード（related-skeleton）と同じ部品の組み合わせ。
     使う場面: タブを開いてから中身が描かれるまでの間。 --}}
<div data-ll-tab-skeleton aria-busy="true">
    <div class="sr-only" role="status">{{ __('ledger.v2_grid.records_loading') }}</div>
    <div class="grid gap-2" aria-hidden="true">
        <div class="flex items-center gap-2">
            <div class="ll-skeleton rounded-full" style="width: 5rem; height: 1.75rem"></div>
            <div class="ll-skeleton rounded-full" style="width: 5rem; height: 1.75rem"></div>
            <div class="ll-skeleton ml-auto" style="width: 8rem; height: 1.75rem"></div>
        </div>
        <div class="overflow-hidden rounded-box border border-base-300">
            <div class="flex items-center gap-4 bg-base-300 px-4 py-3">
                @for ($c = 0; $c < 4; $c++)
                    <div class="ll-skeleton" style="flex: 1; height: .875rem"></div>
                @endfor
            </div>
            @for ($r = 0; $r < 5; $r++)
                <div class="flex items-center gap-4 border-b border-base-300 px-4 py-3 last:border-b-0">
                    @for ($c = 0; $c < 4; $c++)
                        <div class="ll-skeleton" style="flex: 1"></div>
                    @endfor
                </div>
            @endfor
        </div>
    </div>
</div>
