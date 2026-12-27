{{-- CSV 取り込みの実行中に編集ボタンを押したときの確認（#501 §2.6）。
     ページに 1 つだけ置く（レイアウト）。編集ボタン（x-ledger.edit-link）が window へ
     open-import-edit-confirm {href, target, runId} を送り、これが受けて開く。 --}}
<div x-data="{ open: false, href: '#', target: null, runId: null }"
    x-on:open-import-edit-confirm.window="href = $event.detail.href; target = $event.detail.target || null; runId = $event.detail.runId; open = true"
    x-on:keydown.escape.window="open = false">
    <dialog class="modal" :class="{ 'modal-open': open }" data-testid="import-edit-confirm-dialog">
        <div class="modal-box">
            <h3 class="flex items-center gap-2 text-lg font-bold">
                <x-mary-icon name="o-exclamation-triangle" class="h-6 w-6 shrink-0 text-warning" />{{ __('ledger.import_edit.confirm_title') }}
            </h3>
            <p class="py-4" x-text="@js(__('ledger.import_edit.edit_confirm_text', ['id' => ':id'])).replace(':id', runId)"></p>
            <div class="modal-action">
                <button type="button" class="btn gap-1" @click="open = false">
                    <x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.edit_conflict.close') }}
                </button>
                <a :href="href" :target="target" class="btn btn-warning gap-1" @click="open = false">
                    <x-mary-icon name="o-pencil-square" class="h-5 w-5" />{{ __('ledger.import_edit.edit_anyway') }}
                </a>
            </div>
        </div>
        <div class="modal-backdrop" @click="open = false"></div>
    </dialog>
</div>
