{{-- 台帳定義とフォルダ v2（#542）の定義の編集。URL とコントローラの判定は旧と同じ（フラグ ledger_v2 で出し分け）。 --}}
<x-v2.page :title="$ledgerDefineRecord->title">
    <livewire:ledger-define.v2.define-edit />
</x-v2.page>
