{{-- 列見出しの先頭列の「行をすべて展開 / たたむ」（#514、モック v15 の thead 先頭列の chevron、data-act="rowexpand"）。
     この台帳の表の全 detail-row をまとめて開閉する。状態は表の Alpine（openIds）を読む（morph でサーバ描画の
     クラスが戻って勝手に閉じるのを避ける）。行ごとの開閉（表の行の @click で toggleRow）と同じ openIds を共有する。 --}}
<button type="button"
        class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn"
        @click="allOpen ? collapseAll() : expandAll()"
        :aria-expanded="allOpen"
        :title="allOpen ? @js(__('ledger.v2_grid.expand_all_collapse')) : @js(__('ledger.v2_grid.expand_all'))"
        :aria-label="allOpen ? @js(__('ledger.v2_grid.expand_all_collapse')) : @js(__('ledger.v2_grid.expand_all'))">
    <x-mary-icon name="o-chevron-down" class="h-4 w-4 transition-transform duration-200" ::class="allOpen ? 'rotate-180' : ''" />
</button>
