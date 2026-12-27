{{-- アクセスと権限と活動履歴のモーダル（#514、モック v15 の台帳の管理ボタン）。
     旧一覧の records-table.blade.php と同じ見た目と中身を使う。旧一覧は自前のモーダルを持ち、この部分には依存しない。
     開閉は V2\IndexManager の showPermissionModal / showActivityModal が持つ。 --}}
<x-mary-modal wire:model="showPermissionModal" class="backdrop-blur" data-m="アクセス: ダイアログ" boxClass="w-full max-w-3xl p-4 sm:w-11/12 sm:p-6 max-sm:h-full max-sm:max-h-full max-sm:rounded-none sm:my-4">
    {{-- 見出しはモック r4-access-related のとおり（アイコン、題 1 行、下の罫線）。閉じるボタンは枠の × を使う。
         x-trap の自動フォーカスが絞り込みの欄を開かないよう、見出しがフォーカスを受け止める（375px のキー操作の総点検、2026-11-07）。 --}}
    <div tabindex="0" role="group" aria-label="{{ $modalTitle }}" class="mb-4 flex items-center gap-2 border-b border-base-300 pb-3 pr-8 focus-visible:rounded-box focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" data-m="アクセス: ダイアログの見出し" data-ll-modal-focus>
        <x-mary-icon name="o-shield-check" class="w-5 h-5 shrink-0" />
        <h2 class="min-w-0 grow truncate text-lg font-semibold" data-gap-ok="閉じるは見出しの右端">{{ $modalTitle }}</h2>
    </div>
    @if ($showPermissionModal && $modalResourceId !== null)
        @livewire('common.v2.permission-display', [
            'resourceId' => $modalResourceId,
            'resourceType' => $modalResourceType,
            'surface' => 'dialog',
        ])
    @endif
</x-mary-modal>

<x-mary-modal wire:model="showActivityModal" class="backdrop-blur" boxClass="w-11/12 max-w-5xl my-4">
    {{-- 見出しはモック v6 のとおり（アイコン、題 1 行、下の罫線）。閉じるボタンは枠の × を使う。 --}}
    <div tabindex="0" role="group" aria-label="{{ $modalTitle }}" class="mb-4 flex items-center gap-2 border-b border-base-300 pb-3 pr-8 focus-visible:rounded-box focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" data-m="活動: ダイアログの見出し" data-ll-modal-focus>
        <x-mary-icon name="o-clock" class="w-5 h-5 shrink-0" />
        <h2 class="min-w-0 grow truncate text-lg font-semibold" data-gap-ok="閉じるは見出しの右端">{{ $modalTitle }}</h2>
    </div>
    @if ($showActivityModal && $modalResourceId !== null)
        @livewire('common.activity-history-v2', [
            'resourceId' => $modalResourceId,
            'resourceType' => $modalResourceType,
            'includeRelatedResources' => $modalResourceType === 'LedgerDefine',
        ])
    @endif
</x-mary-modal>

{{-- 変更を頼む人だけの層（読めない台帳向け、SC6）。情報オーナー（台帳の枠組みを作った人から、フォルダーの管理まで）だけを出す。
     人数、ロール、決めている場所、役割の権限と活動履歴は出さない（モック r4-access-related の「アクセス 読めない台帳」）。 --}}
<x-mary-modal wire:model="showChangeContactsModal" class="backdrop-blur" boxClass="w-full max-w-3xl p-4 sm:w-11/12 sm:p-6 max-sm:h-full max-sm:max-h-full max-sm:rounded-none sm:my-4">
    <div tabindex="0" role="group" aria-label="{{ $modalTitle }}" class="mb-4 flex items-center gap-2 border-b border-base-300 pb-3 pr-8 focus-visible:rounded-box focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" data-ll-modal-focus>
        <x-mary-icon name="o-shield-check" class="w-5 h-5 shrink-0" />
        <h2 class="min-w-0 grow truncate text-lg font-semibold" data-gap-ok="閉じるは見出しの右端">{{ $modalTitle }}</h2>
    </div>
    @if ($showChangeContactsModal && ($contactOwners = $this->changeContactOwnersForModal()))
        <div class="@container" data-pd-contacts>
            <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4" data-ll-access-owners data-m="アクセス: 情報オーナー">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <x-mary-icon name="o-user-group" class="h-5 w-5" />
                    <h3 class="text-base font-semibold">{{ __('ledger.access_v2.owner_title') }}</h3>
                </div>
                <p class="mt-1 text-sm opacity-70">{{ __('ledger.access_v2.owner_lead_define') }}</p>
                <p class="mt-1 text-xs opacity-70">{{ __('ledger.access_v2.owner_next') }}</p>
                <x-v2.owner-chain variant="access" :units="$contactOwners['units']" :abouts="$contactOwners['abouts']" :show-hint="false" holder-scope="write" />
                <p class="mt-4 flex items-start gap-2 border-t border-base-300 pt-3 text-xs opacity-80" data-m="アクセス: 頼む先だけ"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ __('ledger.access_v2.owners_only_note') }}</span></p>
            </section>
        </div>
    @endif
</x-mary-modal>
