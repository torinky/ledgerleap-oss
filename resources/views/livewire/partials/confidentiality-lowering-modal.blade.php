{{-- 秘密区分を下げる保存の前の確認（#562）。ConfirmsConfidentialityLowering を使う部品から include する。
     ダイアログ本体は定義の編集と共通の部品（components/confidentiality-lowering-dialog、#575）。ここは開く条件と押したときの動きだけを渡す。 --}}
<x-confidentiality-lowering-dialog id="ll-lowering" data-ll="lowering"
    open="$wire.confirmingConfidentialityLowering" summary="$wire.confidentialityLoweringSummary"
    on-close="$wire.confirmingConfidentialityLowering = false" on-back="$wire.confirmingConfidentialityLowering = false"
    on-ok="$wire.confirmConfidentialityLowering()" :ok-label="__('ledger.confidentiality.lowering.confirm')" :ok-attrs="['data-ll' => 'lowering-ok']"/>
