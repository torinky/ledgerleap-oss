@props(['id'])
{{-- 行頭の開閉ボタン（K4、収束点検 C6 の決定 H）。行全体のクリックと Enter / Space は残し、
     「この行は開く」という予告と、支援技術に伝える開閉の状態をこのボタンが持つ。
     aria-expanded は tr ではなくここに置く（WAI-ARIA 1.2 の row は、treegrid 以外の下では aria-expanded を禁じる）。
     aria-controls の相手は展開部の行（id="ll-detail-{id}"）。状態は表の Alpine（openIds）を読み、
     名前（aria-label）は状態で入れ替えず固定にする（aria-expanded と二重に読み上げられるため）。見た目の回転は行の .ll-data-row--open から CSS で決める。表の行の @click は button を除外するので二重に切り替わらない。 --}}
<button type="button"
        class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn ll-row-toggle"
        @click="toggleRow({{ (int) $id }})"
        :aria-expanded="openIds.includes({{ (int) $id }}) ? 'true' : 'false'"
        aria-controls="ll-detail-{{ (int) $id }}"
        :title="openIds.includes({{ (int) $id }}) ? @js(__('ledger.v2_grid.row_collapse')) : @js(__('ledger.v2_grid.row_open'))"
        aria-label="{{ __('ledger.v2_grid.row_toggle') }}">
    <x-mary-icon name="o-chevron-right" class="ll-row-chevron h-4 w-4" />
</button>
