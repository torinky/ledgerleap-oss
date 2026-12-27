{{-- 台帳フォーム再設計（#521）の単独画面の入れ物（編集）。URL とコントローラの判定は旧と同じ（フラグ ledger_v2 で出し分け）。
     中身は livewire.ledger.v2.form で、サイドシート（F8）と共有する。 --}}
@component('layouts.ledger-list-v2', ['title' => $ledgerDefineRecord->title, 'attributes' => new \Illuminate\View\ComponentAttributeBag()])
    @push('scripts')
        @vite(['resources/js/ledgerEdit.js'])
    @endpush
    @push('stylesheets')
        @vite(['resources/sass/ledgerEdit.scss', 'resources/css/ledger-form-v2.css'])
    @endpush

    <livewire:ledger.v2.form-edit :ledger-id="$ledger->id" />
@endcomponent
