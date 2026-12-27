@props([
    // layouts.daisyuiNavigation へ渡す引数（listViewSettings、formSettingsOnly、standaloneViewSettings など）。
    // showDrawerButton は v2 の枠では常に false にするので、ここで足す。
    'nav' => [],
])
{{-- v2 部品: topbar（P1 #598）。v2 の画面の上部バー。位置は枠の上端に固定（absolute、z 60。階層は docs/development/ui-z-index-hierarchy.md）。
     中身は既存のナビ（layouts.daisyuiNavigation）。高さは --ll-topbar-h で、枠（v2/page や index-manager）が持つ。
     表示の設定のメニュー（5 段、2 段）はナビの中の ViewSettingsMenu が出し、効くのは .ll-shell の data-density、data-text。 --}}
<header {{ $attributes->class('ll-glass absolute inset-x-0 top-0 z-[60] border-b border-base-300') }} id="ll-topbar">
    @include('layouts.daisyuiNavigation', ['showDrawerButton' => false] + $nav)
</header>
