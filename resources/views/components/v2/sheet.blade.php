@props([
    // <dialog> の id。同じ画面に 2 つ置くなら、呼ぶ側で分ける。
    'id',
    // 開く条件の Alpine / Livewire の式（例: pv、$wire.showFolderSheet）。真になると showModal、偽になると close。
    'open',
    // 閉じたあとに実行する式（例: pv = false; refocusOpener()）。Esc でも実行される。
    'close' => null,
    // true なら、背景の押下と枠の × で閉じない（入力を持つシート）。false なら背景の押下で閉じる。
    'persistent' => false,
    // true なら wire:ignore.self、false なら wire:ignore。中の Livewire 部品をシートの中で更新するときは true。
    'ignoreSelf' => false,
    // シートの枠（modal-box）に足す Tailwind のクラス。幅（sm:w-[32rem] など）、地の色（bg-base-100）、overflow はここで渡す。
    'boxClass' => '',
])
{{-- v2 部品: sheet（P1 #598）。右から重ねる、高さ全体のシート。native の <dialog>（showModal）で出す。
     囲い込み、背後の inert、閉じたあとの戻り先はブラウザが持つ。あとから開いた面が一番上になり、Esc は最前面だけを閉じる。
     状態: open の式で開閉する。幅は boxClass で決める。狭い幅は全幅（w-full）。
     表示の設定: 枠の中身は呼ぶ側が持ち、操作の大きさと文字の大きさは中のボタン（ll-tap-*）が決める。明暗は daisyUI のテーマに従う。
     重ねの順序は docs/development/ui-z-index-hierarchy.md。native の <dialog> は最上位の層（top layer）に出るので z-index には従わない。
     呼ぶ側が追加で渡せる属性: @cancel.prevent=""（Esc を止める）、::style、aria-label、data-*。
     シートを開く側の Livewire の例: livewire/partials/folder-sheet-dialog。台帳フォームの form-sheet-host は別の作り（aside + x-show）で、この部品には含めない。 --}}
<x-mary-modal :id="$id" without-trap-focus :persistent="$persistent"
              box-class="h-dvh max-h-none w-full max-w-none rounded-none p-0 [&>div]:flex [&>div]:h-full [&>div]:flex-col {{ $boxClass }}"
              {{ $attributes->class(['modal-end backdrop-blur'])->merge(array_filter([$ignoreSelf ? 'wire:ignore.self' : 'wire:ignore' => true, 'x-effect' => $open.' ? ($el.open || $el.showModal()) : ($el.open && $el.close())', '@close' => $close])) }}>
    {{ $slot }}
</x-mary-modal>
