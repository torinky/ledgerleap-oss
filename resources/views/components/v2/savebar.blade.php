{{-- v2 部品: savebar（P1 #598）。台帳フォームの下部バーの枠。
     枠（すりガラス、上の罫線、中の並び .ll-sb）だけを持つ。中身（インジケータ、主ボタン）は呼ぶ側がスロットで渡す。
     引数なし。広い幅と狭い幅の 2 本立ては、呼ぶ側が class に ll-savebar-wide、ll-savebar-narrow を渡して分ける（form.blade.php の sbFitRun が幅を測る）。
     data-*、Alpine の :data-fit（Blade の部品の中では ::data-fit と書く）は $attributes で渡る。
     表示の設定: .ll-form-savebar と .ll-sb（ledger-form-v2.css）が、操作の大きさ 5 段、文字の大きさ 2 段、明暗の変数に従う。
     台帳定義の .ll-define-savebar とフォルダの下部の操作行は、すりガラスでなく bg-base-100 の別の見た目なので、この部品には含めない。 --}}
<footer {{ $attributes->class('ll-glass ll-form-savebar ll-sb border-t border-base-300') }}>
    {{ $slot }}
</footer>
