{{-- 台帳定義とフォルダの単独画面の、利用者メニューの「表示の設定」（DF-H08）。親の無い上部バーの中で、見やすさの 2 項目だけを出す。
     li を ul の直下に並べるため、根の div は display: contents にする。
     プロフィール v2（#671）では同じ設定が本文にもあるので、`ll-view-prefs` を受けて選択をそろえる（保存はしない）。 --}}
<div class="contents" data-ll-view-settings x-data
     @ll-view-prefs.window="if ($wire.density !== $event.detail.density || $wire.textSize !== $event.detail.text) $wire.syncPreferences()">
    @include('layouts.partials.list-view-settings', ['formSettingsOnly' => true, 'menuTitleKey' => 'ledger.view_options.menu_title_screen'])
</div>
