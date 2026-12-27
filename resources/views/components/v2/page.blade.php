@props(['title', 'documentTitle' => null])
{{-- v2 部品: page（P1 #598、旧の名前 define-v2/page）。v2 の単独画面（台帳定義とフォルダ）の枠。引数は @props の title だけ。
     状態: 表示の設定（data-density、data-text、明暗はテーマ）を .ll-shell に持ち、@ll-view-prefs.window で受けて更新する。
     台帳定義とフォルダ v2（#542）の単独画面の枠。台帳フォーム v2 と同じく ledger-list-v2 のレイアウトに載せる。
     上部バー（z 60。階層は docs/development/ui-z-index-hierarchy.md）と、表示の設定（data-density、data-text）はここが持つ。
     中の部品（Livewire）は上部バーを描かない。 --}}
@php($prefs = app(\App\Services\Ledger\LedgerListPreferences::class)->forUser(auth()->user()))
@component('layouts.ledger-list-v2', ['title' => $title, 'documentTitle' => $documentTitle, 'attributes' => new \Illuminate\View\ComponentAttributeBag()])
    @push('stylesheets')
        @vite(['resources/css/ledger-form-v2.css', 'resources/js/define-v2-sortable.js', 'resources/sass/ledgerDefineEdit.scss', 'resources/js/ledgerDefineEdit.js'])
    @endpush

    <div class="ll-shell ll-form relative flex w-full flex-col overflow-hidden bg-base-200"
         data-density="{{ $prefs['density'] }}" data-text="{{ $prefs['text_size'] }}" data-ll-define-page
         x-data @ll-view-prefs.window="$el.dataset.density = $event.detail.density; $el.dataset.text = $event.detail.text; document.documentElement.style.fontSize = $event.detail.text === 'large' ? '115%' : ''">
        <x-v2.topbar :nav="['listViewSettings' => false, 'standaloneViewSettings' => true]" />
        <div class="flex-none" style="height: var(--ll-topbar-h)" aria-hidden="true"></div>
        <x-v2.announcements />

        {{ $slot }}
    </div>
@endcomponent
