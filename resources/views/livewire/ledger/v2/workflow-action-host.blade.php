<div>
    {{-- コメントの確認（承認、戻す、承認申請）。v2 の確認ダイアログ（native の dialog）。Esc とキャンセルで閉じる。最初の焦点は安全な側のキャンセル。 --}}
    <x-v2.confirm id="wf-action-dialog" open="$wire.dialogOpen" close="$wire.dialogOpen = false" role="dialog" :ignore-self="true">
        <h3 class="mb-3 flex items-center gap-2 text-lg font-bold" data-m="ダイアログ: 見出し(コメント)"><x-mary-icon name="o-chat-bubble-bottom-center-text" class="h-5 w-5" />{{ $title }}</h3>
        @if ($claim && ! $claim['denied'])
            {{-- 引き受けたあとの役割。押す前の材料。 --}}
            <p class="mb-3 flex items-start gap-1.5 text-sm font-semibold" data-m="ダイアログ: 引き受けたあとの役割"><x-mary-icon name="o-information-circle" class="mt-0.5 h-4 w-4 shrink-0" />{{ $claim['lead'] }}</p>
        @endif
        @if ($dialogOpen && isset($ledgerRecord))
            {{-- 押す前の判断の材料。対象の要約（識別、台帳名、申請者）。 --}}
            <div class="mb-3 rounded-box bg-base-200 px-3 py-2 text-sm" data-m="ダイアログ: 対象の要約">
                <div class="font-semibold"><x-ledger-v2.record-name :name="app(\App\Services\Ledger\RecordDisplayName::class)->describe($ledgerRecord, $ledgerRecord->define->column_define->filter(fn ($c) => ($c->display_level ?? 1) <= 1), (string) $ledgerRecord->define->title)" mode="id" /></div>
                <div class="text-base-content/70">{{ $ledgerRecord->define->title }}　{{ $claim ? __('ledger.workflow.requester').' ' : '' }}{{ $ledgerRecord->creator?->name }}</div>
                @if ($claim)
                    <div class="mt-1.5 grid gap-x-4 gap-y-0.5 border-t border-base-300 pt-1.5 sm:grid-cols-2" data-m="ダイアログ: 引き受けの材料">
                        <span class="inline-flex items-center gap-1"><x-mary-icon name="o-user" class="h-4 w-4 shrink-0" />{{ __('ledger.workflow.claim_current_assignee') }} <b class="font-semibold">{{ $claim['assignee'] ?? __('ledger.workflow.claim_current_assignee_none') }}</b></span>
                        @if ($claim['waiting'])<span class="inline-flex items-center gap-1"><x-mary-icon name="o-clock" class="h-4 w-4 shrink-0" />{{ $claim['waiting'] }}</span>@endif
                    </div>
                    <a class="link mt-1.5 inline-flex min-h-[var(--ll-hit)] items-center gap-1 text-sm" target="_blank" rel="noopener" href="{{ route('ledger.show', ['tenant' => tenant('id'), 'ledgerId' => $ledgerRecord->id]) }}" data-m="ダイアログ: レコードの内容を見る"><x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('ledger.workflow.claim_view_record') }}</a>
                @endif
            </div>
        @endif
        @if ($claim && $claim['denied'])
            {{-- 引き受けられない人。実行ボタンは無効にし、理由を 1 行で出す。コメント欄は出さない。 --}}
            <p class="mb-1 flex items-start gap-1.5 text-sm font-semibold" role="status" id="wf-claim-denied" data-m="ダイアログ: 引き受けられない理由"><x-mary-icon name="o-no-symbol" class="mt-0.5 h-4 w-4 shrink-0" />{{ $claim['denied'] }}</p>
        @else
        <label class="form-control w-full">
            <span class="label-text mb-1 text-sm">{{ $claim ? __('ledger.workflow.claim_reason_label') : __('ledger.workflow.comments') }}</span>
            <textarea class="textarea textarea-bordered w-full" rows="5" wire:model="dialogComment" style="min-height: 6.5rem" data-m="ダイアログ: コメント欄"
                      placeholder="{{ $claim ? __('ledger.workflow.claim_placeholder') : __('ledger.workflow.comment_placeholder') }}"></textarea>
            <span class="mt-1 text-xs text-base-content/60">{{ $claim ? __('ledger.workflow.claim_hint') : ($dialogAction === 'return_to_draft' ? __('ledger.workflow.comment_hint_return_reason_required') : __('ledger.workflow.comment_hint_optional')) }}</span>
        </label>
        @error('dialogComment') <span class="mt-1 block text-xs text-error">{{ $message }}</span> @enderror
        @if ($claim)
            <p class="mt-1 flex items-start gap-1 text-xs text-base-content/70" data-m="ダイアログ: 知らせる相手"><x-mary-icon name="o-bell" class="mt-0.5 h-4 w-4 shrink-0" />{{ $claim['notice'] }}</p>
            <p class="mt-1 flex items-start gap-1 text-xs text-base-content/70" data-m="ダイアログ: 引き受けたあとの操作"><x-mary-icon name="o-arrow-right" class="mt-0.5 h-4 w-4 shrink-0" />{{ $claim['next'] }}</p>
        @endif
        @endif

        <x-slot:actions>
            <button type="button" class="btn btn-soft ll-tap-primary" autofocus @click="$wire.dialogOpen = false" data-m="ダイアログ: キャンセル"><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('Cancel') }}</button>
            <button type="button" class="btn {{ $tone }} ll-tap-primary" wire:click="confirmDialog" wire:loading.attr="disabled" wire:target="confirmDialog" data-m="ダイアログ: 実行" @disabled($claim && $claim['denied']) @if ($claim && $claim['denied']) aria-describedby="wf-claim-denied" @endif>
                <x-mary-icon :name="$icon" class="h-5 w-5" />{{ $title }}
            </button>
        </x-slot:actions>
    </x-v2.confirm>

    {{-- 承認者の選択（承認申請、次の承認者）。v2 のダイアログ（workflow-assignee-modal の v2 の見た目）。 --}}
    <livewire:workflow.workflow-assignee-modal :v2="true" />
</div>
