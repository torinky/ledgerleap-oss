@props([
    // true: xl 以上でドロワーが常設サイドバー化する画面（appWithDrawer 系）向け。
    //       xl 以上では閉じるボタンを隠す（元々不要なため）。
    // false: オーバーレイ専用画面（app.blade.php 系）向け。常にオーバーレイなので
    //        閉じるボタンは常に表示する。
    'persistentAtXl' => true,
])
{{--
    daisyUI drawer-side（フォルダツリーサイドバー）共通部品。
    NAV-05: appWithDrawer.blade.php（台帳一覧・台帳定義、xl 以上常設）と
    app.blade.php（その他画面、常にオーバーレイ）の両方から利用する。

    親要素は input#app-drawer（checkbox, drawer-toggle）と兄弟関係である必要がある
    （daisyUI drawer は checked ~ .drawer-side の隣接兄弟セレクタで開閉制御するため）。

    position:fixed をインラインスタイルで強制することでビューポートに完全固定する。
    top: ナビバー高さ(64px)分下げ、height: calc(100vh-64px) でビューポートに収める。
    overflow-y:auto でツリーが独立スクロールできるようにする。
--}}
<div class="drawer-side z-40 fixed top-16 h-[calc(100vh-4rem)] w-full md:w-80 xl:w-64 2xl:w-72 overflow-y-auto overflow-x-clip">
    <label for="app-drawer" class="drawer-overlay w-full" aria-label="Close sidebar"></label>
    {{--
        overflow-x は hidden から clip に変更。clip は overflow-y: auto との組み合わせで
        縦スクロールを妨げない。子の .tree-scroll-container (overflow-x: auto) はスクロール
        コンテナとして独立しているため、clip によってクリップされず横スクロールが正常に機能する。
    --}}
    <ul class="menu overflow-y-auto h-full w-full md:w-80 xl:w-64 2xl:w-72 p-2 bg-base-100 text-base-content overflow-x-clip">
        <li class="{{ $persistentAtXl ? 'xl:hidden ' : '' }}flex justify-end mb-1">
            <label for="app-drawer" class="btn btn-ghost btn-sm btn-square" aria-label="{{ __('ledger.navigation.close_drawer') }}">
                <x-mary-icon name="o-x-mark" class="w-5 h-5" />
            </label>
        </li>
        {{ $slot }}
    </ul>
</div>
