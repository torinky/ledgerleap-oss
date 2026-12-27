{{-- 秘密区分を下げる警告のダイアログ（#575）。フォルダーのシートと定義の編集が同じ部品を使う。
     見た目と語はここだけが持つ（X13 D2）。画面ごとに違うのは、開く条件と、押したときの動き（式で渡す）。
       - フォルダー: 保存の往復で決まる。Livewire の公開プロパティを見て、確認は $wire で返す（partials/confidentiality-lowering-modal）。
       - 定義の編集: 画面の中（Alpine）で決める。確認の次の段へ進む。
     native の <dialog>（showModal）。最前面の層で、Esc はこのダイアログだけを閉じる（R8b）。戻り先は呼ぶ側の onClose が持つ。
     中身は Alpine が描くので wire:ignore。

     @props open: 開いている間 true になる Alpine の式 / summary: { before, after, cascades? } を返す式
            onClose: 閉じたときの式 / onBack: 「戻る」の式 / onOk: 警告のうえで進む式 / okLabel: 進むボタンの文言 / okAttrs: 進むボタンへ足す属性 --}}
@props(['id', 'open', 'summary', 'onClose', 'onBack', 'onOk', 'okLabel', 'okAttrs' => []])
<x-mary-modal :id="$id" without-trap-focus persistent wire:ignore role="alertdialog" class="backdrop-blur" title="{{ __('ledger.confidentiality.lowering.title') }}"
              x-effect="({{ $open }}) ? ($el.open || $el.showModal()) : ($el.open && $el.close())" @close="{{ $onClose }}" {{ $attributes }}>
    <div class="space-y-2 text-sm">
        <p x-text="({{ $summary }}) ? @js(__('ledger.confidentiality.lowering.body')).replace(':before', ({{ $summary }}).before).replace(':after', ({{ $summary }}).after) : ''"></p>
        <p class="hidden" :class="({{ $summary }})?.cascades ? '!block' : ''">{{ __('ledger.confidentiality.lowering.cascades') }}</p>
        <p>{{ __('ledger.confidentiality.lowering.recorded') }}</p>
    </div>
    <x-slot:actions>
        <button type="button" class="btn btn-ghost" @click="{{ $onBack }}" autofocus><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.confidentiality.lowering.back') }}</button>
        <button type="button" class="btn btn-warning" @click="{{ $onOk }}" wire:loading.attr="disabled" wire:target="confirmConfidentialityLowering" {{ new \Illuminate\View\ComponentAttributeBag($okAttrs) }}>
            <span class="loading loading-spinner loading-xs" wire:loading wire:target="confirmConfidentialityLowering"></span>
            <x-mary-icon name="o-arrow-down-circle" class="h-4 w-4" wire:loading.remove wire:target="confirmConfidentialityLowering"/>{{ $okLabel }}
        </button>
    </x-slot:actions>
</x-mary-modal>
