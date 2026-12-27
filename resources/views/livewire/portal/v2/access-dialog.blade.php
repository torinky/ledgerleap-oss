{{-- アクセスと権限。台帳リストのダイアログと同じ部品を、同じ見出しで開く。 --}}
<div>
    <x-mary-modal wire:model="show" boxClass="w-full max-w-3xl p-4 sm:w-11/12 sm:p-6 max-sm:h-full max-sm:max-h-full max-sm:rounded-none sm:my-4" data-m="アクセス: ダイアログ">
        @if ($show && $folderId !== null)
            @php($title = $folderName.' '.__('ledger.access_and_permissions.title'))
            <div tabindex="0" role="group" aria-label="{{ $title }}" class="mb-4 flex items-center gap-2 border-b border-base-300 pb-3 pr-8 focus-visible:outline-2 focus-visible:outline-primary" data-ll-modal-focus>
                <x-mary-icon name="o-shield-check" class="h-5 w-5 shrink-0" />
                <h2 class="min-w-0 grow truncate text-lg font-semibold" data-gap-ok="閉じるは見出しの右端">{{ $title }}</h2>
            </div>
            <livewire:common.v2.permission-display :resource-id="$folderId" resource-type="Folder" surface="dialog" :tenant-id="$this->resolveTenantId()" :key="'portal-access-'.$folderId" />
        @endif
    </x-mary-modal>
</div>
