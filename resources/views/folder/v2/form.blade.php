{{-- 台帳定義とフォルダ v2（#542）のフォルダの作成と編集。URL を直接開いたときの全画面。中身は FolderFormV2（X11）で、一覧の上のシートと同じ部品。 --}}
<x-v2.page :title="__('ledger.folder.settings')">
    <main class="min-h-0 flex-1 overflow-y-auto bg-base-200/40 p-4">
        <div class="mx-auto max-w-3xl">
            <livewire:folder.v2.folder-form-v2 :folder-id="$folder?->id" :parent-id="$parentId" />
        </div>
    </main>
</x-v2.page>
