{{-- フォルダの作成と編集の単独画面（旧）。ルートは routes/tenant.php の folder.create、folder.edit。 --}}
<x-app-layout :title="__('ledger.folder.settings')">
    <livewire:folder.folder-form :folder-id="$folder?->id" :parent-id="$parentId" />
</x-app-layout>
