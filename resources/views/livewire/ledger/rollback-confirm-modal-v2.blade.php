<div>
    {{-- ロールバックの確認（v2、G2-b1 #634。R4-2 のモック）。2 段階（理由、最終確認）。native の dialog（x-v2.confirm）。Esc とキャンセルで閉じる。 --}}
    <x-v2.confirm id="rollback-dialog" open="$wire.showModal" close="$wire.showModal = false" role="dialog" :ignore-self="true" data-m="ダイアログ: ロールバック">
        <h3 class="mb-3 flex items-center gap-2 text-lg font-bold"><x-mary-icon name="o-arrow-uturn-left" class="h-5 w-5" />{{ __('ledger.rollback.modal_title') }}
            {{-- 段階の印。進んだ段階まで塗る。語は持たず、読み上げとツールチップで「2 段階のうち N 段階目」を伝える。題のすぐ右。 --}}
            <span class="inline-flex items-center gap-1.5 px-1" role="img" aria-label="{{ __('ledger.rollback.step_of', ['step' => $step, 'total' => 2]) }}" title="{{ __('ledger.rollback.step_of', ['step' => $step, 'total' => 2]) }}" data-m="ダイアログ: 段階の印">
                <span class="size-2 rounded-full bg-neutral"></span>
                <span class="size-2 rounded-full {{ $step >= 2 ? 'bg-neutral' : 'bg-base-300' }}"></span>
            </span>
        </h3>
        @if ($ledger && $targetDiff)
            <div class="mb-3 rounded-box bg-base-200 px-3 py-2 text-sm" data-m="ダイアログ: 対象の要約">
                <div class="text-xs text-base-content/60">{{ __('ledger.rollback.target_record') }}</div>
                <div class="font-semibold">Ver.{{ $targetDiff->version }}（{{ $targetDiff->created_at->format('Y-m-d H:i') }}）</div>
                <div class="text-base-content/70">{{ __('ledger.workflow.label.editor') }}: {{ $targetDiff->modifier?->name ?? '?' }}</div>
            </div>

            @if ($step === 1)
                <p class="mb-2 text-sm">{{ __('ledger.rollback.step1_description') }}</p>
                <label class="form-control w-full">
                    <span class="label-text mb-1 text-sm">{{ __('ledger.rollback.reason_label') }}</span>
                    <textarea class="textarea textarea-bordered w-full" rows="5" wire:model.live="comments" style="min-height: 6.5rem" data-m="ダイアログ: 理由欄"
                              placeholder="{{ __('ledger.rollback.reason_placeholder') }}"></textarea>
                    <span class="mt-1 text-xs text-base-content/60">{{ __('ledger.rollback.reason_hint') }}</span>
                </label>
                @error('comments') <span class="mt-1 block text-xs text-error">{{ $message }}</span> @enderror
            @else
                <div class="alert alert-warning mb-3 text-sm" data-m="ダイアログ: 最終確認の警告">
                    <x-mary-icon name="o-exclamation-triangle" class="h-5 w-5" />
                    <div>
                        <div class="font-bold">{{ __('ledger.rollback.warning_title') }}</div>
                        <div class="text-xs">{{ __('ledger.rollback.warning_description') }}</div>
                    </div>
                </div>
                <label class="flex cursor-pointer items-center gap-2 text-sm font-semibold" data-m="ダイアログ: 確認のチェック">
                    <input type="checkbox" class="checkbox checkbox-warning" wire:model.live="understandRisks">
                    {{ __('ledger.rollback.understand_risks') }}
                </label>
                <div class="mt-3 text-sm text-base-content/70">{{ __('ledger.rollback.your_comment') }}:<br>「{{ $comments }}」</div>
            @endif
        @endif

        <x-slot:actions>
            <button type="button" class="btn btn-soft ll-tap-primary" autofocus @click="$wire.showModal = false" data-m="ダイアログ: キャンセル"><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.cancel') }}</button>
            @if ($step === 1)
                <button type="button" class="btn btn-primary ll-tap-primary" wire:click="nextStep" @disabled(empty($comments) || mb_strlen($comments) < 5) data-m="ダイアログ: 次へ">{{ __('ledger.next') }}</button>
            @else
                <button type="button" class="btn btn-soft ll-tap-secondary" wire:click="previousStep" data-m="ダイアログ: 戻る">{{ __('ledger.back') }}</button>
                <button type="button" class="btn btn-error ll-tap-primary" wire:click="executeRollback" wire:loading.attr="disabled" wire:target="executeRollback" @disabled(! $understandRisks) data-m="ダイアログ: ロールバックを実行">{{ __('ledger.rollback.execute_button') }}</button>
            @endif
        </x-slot:actions>
    </x-v2.confirm>
</div>
