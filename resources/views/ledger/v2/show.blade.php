{{-- 記録の詳細（全画面）の v2 の入れ物（G2-b3、#636）。URL とコントローラの判定は旧と同じ（フラグ ledger_v2 で出し分け）。
     中身は livewire.ledger.v2.show。旧は ledger/show.blade.php。 --}}
@php
    // 題は記録の呼び名から始める（呼び名が無ければ「台帳名 #ID」）。閲覧の権限が無い人には呼び名を出さず固定の語にする。
    $documentTitle = \Illuminate\Support\Facades\Gate::allows('view', $ledger)
        ? app(\App\Services\Ledger\RecordBody::class)->recordName($ledger)->tabTitle()
        : __('ledger.details');
@endphp
<x-v2.page :title="__('ledger.details')" :documentTitle="$documentTitle">
    <livewire:ledger.show :ledgerId="$ledger->id" />
</x-v2.page>
