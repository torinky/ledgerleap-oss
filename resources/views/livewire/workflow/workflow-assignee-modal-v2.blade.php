<div>
    {{-- 担当者を選ぶ（v2、G2-b1 #634）。native の dialog（x-v2.confirm）。Esc とキャンセルで閉じる。最初の焦点はキャンセル。 --}}
    <x-v2.confirm id="wf-assignee-dialog" open="$wire.showModal" close="$wire.showModal = false" role="dialog" :ignore-self="true"
                  >
        <h3 class="mb-3 flex items-center gap-2 text-lg font-bold" data-m="ダイアログ: 見出し(担当者)"><x-mary-icon name="o-user" class="h-5 w-5" />{{ ($roleType ?? 'approver') === 'inspector' ? __('ledger.workflow.select_next_inspector') : __('ledger.workflow.select_next_approver') }}</h3>
        @if ($showModal)
            @livewire('workflow.workflow-assignee-select', [
                'ledgerDefineId' => $ledgerDefineId,
                'folderId' => $folderId,
                'roleType' => $roleType,
                'ledgerId' => $ledgerId,
                'initialUserId' => $selectedUserId,
                'v2' => true,
                'wire:model.live' => 'selectedUserId',
            ], key('modal-assignee-select-v2-'.$roleType.'-'.($ledgerId ?? 'new')))

            {{-- 凡例。理由のアイコンの意味。ツールチップだけでは、タッチで気づけないので、一覧の下に残す。 --}}
            <div class="mt-3 grid grid-cols-2 gap-x-4 gap-y-1 border-t border-base-300 pt-3 text-xs" data-m="ダイアログ: 凡例">
                @foreach (App\Livewire\Workflow\WorkflowAssigneeSelect::getAllReasonPresentations() as $legend)
                    @if ($legend['icon'] && $legend['legend_key'])
                        <span class="flex items-center gap-1"><x-mary-icon :name="$legend['icon']" class="h-4 w-4 opacity-70" />{{ __($legend['legend_key']) }}</span>
                    @endif
                @endforeach
            </div>
        @endif

        <x-slot:actions>
            <button type="button" class="btn btn-soft ll-tap-primary" autofocus @click="$wire.showModal = false" data-m="ダイアログ: キャンセル"><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('Cancel') }}</button>
            <button type="button" class="btn btn-primary ll-tap-primary" wire:click="selectAssignee" wire:loading.attr="disabled" wire:target="selectAssignee" @disabled(! $selectedUserId) data-m="ダイアログ: 実行(担当者)">
                <x-mary-icon name="o-paper-airplane" class="h-5 w-5" />{{ __('ledger.workflow.select_assignee') }}
            </button>
        </x-slot:actions>
    </x-v2.confirm>
</div>
