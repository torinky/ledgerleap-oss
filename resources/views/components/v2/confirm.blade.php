@props([
    // <dialog> の id。同じ画面に同じ確認を複数置くなら、呼ぶ側で分ける。
    'id',
    // 開く条件の Alpine / Livewire の式（例: leaveOpen、$wire.confirmingFolderDeletion）。真になると showModal、偽になると close。
    'open',
    // 閉じたあとに実行する式（例: leaveOpen = false）。Esc でも実行される。呼ぶ側の状態を偽に戻す役目。
    'close',
    'title' => null,
    // 破壊的な確認の既定は alertdialog。確認というより入力の画面（変更の一覧など）は null を渡す。
    'role' => 'alertdialog',
    // true なら wire:ignore.self（Livewire が子の中身は更新し、dialog 自身の open は触らない）。false なら wire:ignore。
    'ignoreSelf' => false,
])
{{-- v2 部品: confirm（P1 #598）。native の <dialog>（showModal）で出す確認。囲い込み、背後の inert、閉じたあとの戻り先はブラウザが持つ。
     状態: open の式で開閉する。persistent なので、背景の押下と枠の × では閉じない。Esc は dialog 自身が閉じる = 「安全な側（戻る）」と同じ。
     ボタン: 名前つきスロット actions に置く。安全な側のボタンに autofocus を付ける。破壊的なボタンには autofocus を付けない。
     表示の設定: 枠は x-mary-modal（daisyUI の modal）で、操作の大きさと文字の大きさは中のボタン（ll-tap-*）が決める。明暗は daisyUI のテーマに従う。
     使い方: <x-v2.confirm id="..." open="leaveOpen" close="leaveOpen = false" title="..."> 本文 <x-slot:actions>…</x-slot:actions> </x-v2.confirm>
     シートを閉じる前の確認は livewire/partials/sheet-discard-dialog、保存前の確認は save-confirm（wire:model で開く別の形）。 --}}
<x-mary-modal :id="$id" without-trap-focus persistent :title="$title"
              {{ $attributes->merge(['role' => $role ?: null, $ignoreSelf ? 'wire:ignore.self' : 'wire:ignore' => true, 'x-effect' => $open.' ? ($el.open || $el.showModal()) : ($el.open && $el.close())', '@close' => $close]) }}>
    {{ $slot }}
    @isset($actions)
        <x-slot:actions>{{ $actions }}</x-slot:actions>
    @endisset
</x-mary-modal>
