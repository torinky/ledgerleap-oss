{{-- 入力画面のプレビュー（#542 X8）。編集の画面の iframe と新しいタブが開く単独の画面。
     台帳フォーム v2 の部品をプレビューモードで描く。上部バーは持たない（帯は部品の中）。
     保存していない定義は、編集の画面が BroadcastChannel とローカルの領域で渡す（ledgerDefinePreview.js）。 --}}
@component('layouts.ledger-list-v2', ['title' => $ledgerDefineRecord->title, 'attributes' => new \Illuminate\View\ComponentAttributeBag()])
    @push('scripts')
        @vite(['resources/js/ledgerEdit.js', 'resources/js/ledgerDefinePreview.js'])
    @endpush
    @push('stylesheets')
        @vite(['resources/sass/ledgerEdit.scss', 'resources/css/ledger-form-v2.css'])
    @endpush

    <div data-ll-define-preview-page data-warm="{{ request()->boolean('warm') ? 1 : 0 }}" data-theme-light="{{ config('daisyui.themes.light') }}" data-theme-dark="{{ config('daisyui.themes.dark') }}" data-key="{{ \App\Support\DefinePreviewChannel::key(tenant()->getTenantKey(), auth()->id(), $ledgerDefineRecord->id) }}" class="contents">
        <livewire:ledger-define.v2.form-preview :ledger-define-id="$ledgerDefineRecord->id" :defer-render="true" />
    </div>
@endcomponent
