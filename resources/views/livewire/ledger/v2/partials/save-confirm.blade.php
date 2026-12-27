{{-- 保存前の確認 1 枚（#527 の N1 と段階 2、計画 §5.5）。
     保存、作成中に戻る保存、取り込み中か代理の下書き保存を、同じ 1 枚で確かめる。
     載せるもの: 保存後の状態、変更した項目の前と後（編集）、入力した値（作成）、取り込みと代理の注意、理由の欄。
     旧画面の確認（modify-column.blade.php:274-288 の編集理由、取り込みの showImportConfirm）は、この 1 枚に統合した。
     別々に出すと 2 枚同時に開き、計画 §5.5 の「確認が 2 枚続けない」に反する。

     版の衝突（#501）は統合の対象ではない。あれは上書きか読み直しかを選ぶ別の判断で、
     この 1 枚とは別の選択を返すため、edit-conflict-dialogs のまま残す。

     状態は ModifyColumn の公開プロパティ（confirmingEdit / editReason / confirmAction）が持つ。
     衝突のダイアログから上書きを選んだとき（HandlesEditConflict::overrideConflict が保存をやり直す）にも
     同じフラグが立つので、Livewire の束縛にする（Alpine へ写すと二重持ちになる）。

     Esc と背景の押下で閉じる（モックの `#confirm` と、v2 の他のダイアログと同じ）。閉じても何も保存されない。
     閉じるボタンの並びは折り返す（幅 375px で左のボタンが枠の外へ出た。#527 の実機確認）。
     理由は代理の編集のときだけ必須（`RendersLedgerForm::isProxyEdit`）。この確認の確定で、サーバ側でも確かめる。
     Esc と背景の押下は入力を残す（開き直したとき、書きかけの理由が消えない）。

     z は担当者の選択と版の衝突と同じ段（docs/development/ui-z-index-hierarchy.md「モーダル系の補足」）。 --}}
@php
    // 確認が開いている間だけ組む（表示のためだけで、何も書かない）。閉じている間は、ほかの描画を重くしない。
    $c = $confirmingEdit ? $this->confirmSummary() : null;
@endphp
<x-mary-modal wire:model="confirmingEdit" box-class="max-w-2xl" data-ll-save-confirm role="dialog" aria-modal="true" aria-label="{{ __('ledger.form_v2.confirm_title') }}"
    @keydown.enter.capture="if ($event.repeat) { $event.preventDefault(); $event.stopPropagation(); }"
    @keydown.enter="if (! $event.isComposing && ! $event.ctrlKey && ! $event.metaKey && ! $event.target.closest('textarea, input, select, button, a, summary, [data-ll-confirm-assignee]')) { $event.preventDefault(); $el.querySelector('[data-ll-confirm-submit]')?.click() }"
    title="{{ __('ledger.form_v2.confirm_title') }}" icon="o-clipboard-document-check">

    @if ($c)
        <div class="grid gap-3" data-ll-confirm-action="{{ $c['action'] }}">
            {{-- 採番が重なって振り直したとき（#527 の決定 20）。確かめてから、もう一度確定する。 --}}
            @if ($autoNumberNotice)
                <div class="alert alert-warning alert-soft items-start whitespace-pre-line text-sm" role="alert" data-ll-confirm-autonumber>
                    <x-mary-icon name="o-exclamation-triangle" class="h-5 w-5 shrink-0" />
                    <span>{{ $autoNumberNotice }}</span>
                </div>
            @endif

            {{-- 保存後の状態。 --}}
            <div class="flex items-start gap-2 rounded-box bg-base-200 p-3 text-sm" data-ll-confirm-after>
                <x-mary-icon name="o-arrow-right-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                <div>{{ __('ledger.form_v2.confirm_after') }}: <b>{{ $c['after'] }}</b></div>
            </div>

            {{-- 点検待ちと承認待ち: 保存すると作成中に戻る。 --}}
            @if ($c['returnsToDraft'])
                <div class="alert alert-warning alert-soft items-start text-sm" data-ll-confirm-pending>
                    <x-mary-icon name="o-exclamation-triangle" class="h-5 w-5 shrink-0" />
                    <span>{{ __('ledger.form_v2.confirm_pending', ['status' => $ledgerRecord->status->label()]) }}</span>
                </div>
            @endif

            {{-- 取り込みの実行中: 同じ 1 枚に重ねる。activeImportId は開くときに引き直す（openSaveConfirm）。 --}}
            @if ($activeImportId)
                <div class="alert alert-info alert-soft items-start text-sm" data-ll-confirm-import>
                    <x-mary-icon name="o-arrow-down-on-square-stack" class="h-5 w-5 shrink-0" />
                    <span><b>{{ __('ledger.form_v2.confirm_import_title') }}</b>{{ __('ledger.form_v2.confirm_import_body', ['id' => $activeImportId]) }}</span>
                </div>
            @endif

            {{-- 代理の編集: 履歴は自分の名前で残る（SC4。本人の名前にはできない）。 --}}
            @if ($c['proxy'])
                <div class="flex items-start gap-2 rounded-box border border-base-300 p-3 text-sm" data-ll-confirm-proxy>
                    <x-mary-icon name="o-user-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                    <span>{{ __('ledger.form_v2.confirm_proxy') }}</span>
                </div>
            @endif

            @if ($c['edit'])
                {{-- 編集: 変更した項目の前と後。元へ戻した項目は出ない。添付は件数と、足す名前と外す名前。 --}}
                <div class="rounded-box border border-base-300 p-2" data-ll-confirm-diff>
                    <div class="mb-1 text-sm font-medium">{{ __('ledger.form_v2.confirm_changes', ['count' => count($c['changes'])]) }}</div>
                    @if ($c['changes'] === [])
                        <p class="text-sm opacity-70" data-ll-confirm-no-changes>{{ __('ledger.form_v2.confirm_no_changes') }}</p>
                    @else
                        <div class="max-h-64 overflow-y-auto">
                            <table class="table table-xs">
                                <thead>
                                    <tr>
                                        <th>{{ __('ledger.form_v2.confirm_col_field') }}</th>
                                        <th>{{ __('ledger.form_v2.confirm_col_before') }}</th>
                                        <th>{{ __('ledger.form_v2.confirm_col_after') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($c['changes'] as $row)
                                        <tr wire:key="confirm-diff-{{ $row['id'] }}" data-ll-confirm-change="{{ $row['id'] }}">
                                            <td class="break-words">{{ $row['name'] }}</td>
                                            <td class="break-words opacity-70">{{ $row['before'] }}</td>
                                            <td class="break-words font-medium">{{ $row['after'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @else
                {{-- 作成: 必須の進みと添付の件数、入力した値（開閉）。 --}}
                <ul class="space-y-1 text-sm" data-ll-confirm-create-summary>
                    <li class="flex items-center gap-2">
                        <x-mary-icon name="o-check-circle" class="h-4 w-4 text-success" />
                        {{ __('ledger.form_v2.confirm_required_progress', ['total' => $c['requiredTotal'], 'done' => $c['requiredDone']]) }}
                    </li>
                    <li class="flex items-center gap-2">
                        <x-mary-icon name="o-paper-clip" class="h-4 w-4" />
                        {{ __('ledger.form_v2.confirm_files', ['count' => $c['fileCount']]) }}
                    </li>
                </ul>
                <details class="rounded-box border border-base-300 p-2" data-ll-confirm-values>
                    <summary class="cursor-pointer text-sm font-medium leading-[2.75rem]">{{ __('ledger.form_v2.confirm_values', ['count' => count($c['filled'])]) }}</summary>
                    <dl class="mt-2 grid max-h-64 gap-x-3 gap-y-1 overflow-y-auto text-sm @[600px]:grid-cols-[14rem_1fr]">
                        @foreach ($c['filled'] as $row)
                            <div class="contents" wire:key="confirm-filled-{{ $row['id'] }}">
                                <dt class="break-words opacity-70">{{ $row['name'] }}</dt>
                                <dd class="break-words">{{ $row['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </details>
            @endif

            {{-- 点検の依頼: 担当者の選択を確認の中に置く（旧の別ダイアログをやめる）。候補は WorkflowAssigneeSelect が権限で絞る。
                 候補の一覧は下へ開き、下のコメント欄に重なる。必須で、サーバ側でも確かめる（runConfirmedSave）。 --}}
            @if ($c['assigneeShown'])
                <div data-ll-confirm-assignee>
                    <div class="mb-1 text-sm font-medium">
                        {{ __('ledger.workflow.select_next_inspector') }}
                        <span class="badge badge-error badge-outline badge-sm">{{ __('ledger.form_v2.required') }}</span>
                    </div>
                    @livewire('workflow.workflow-assignee-select', [
                        'ledgerDefineId' => $ledgerDefineId,
                        'folderId' => $ledgerDefineRecord->folder_id,
                        'roleType' => 'inspector',
                        'ledgerId' => $ledgerId,
                        'wire:model.live' => 'requestAssigneeId',
                    ], key('confirm-assignee-'.($ledgerId ?? 'new')))
                    @error('requestAssigneeId')
                        <div class="mt-1 text-xs text-error" data-ll-confirm-assignee-error>{{ $message }}</div>
                    @enderror
                </div>
                <x-mary-textarea wire:model="requestComment" rows="2" data-ll-confirm-comment
                    :label="__('ledger.form_v2.request_comment_label')" :hint="__('ledger.form_v2.request_comment_hint')" />
            @endif

            {{-- 理由。点検待ちと承認待ちの保存と、代理の下書き保存だけ。代理のときは必須。 --}}
            @if ($c['reasonShown'])
                <div>
                    <x-mary-textarea wire:model="editReason" rows="3" autofocus data-ll-confirm-reason
                        :hint="__('ledger.form_v2.reason_hint')">
                        <x-slot:label>
                            @if ($c['reasonRequired'])
                                {{ __('ledger.form_v2.reason_label_proxy') }}
                                <span class="badge badge-error badge-outline badge-sm" data-ll-confirm-reason-required>{{ __('ledger.form_v2.required') }}</span>
                            @else
                                {{ __('ledger.form_v2.reason_label') }}
                            @endif
                        </x-slot:label>
                    </x-mary-textarea>
                </div>
            @endif
        </div>
    @endif

    <x-slot:actions>
        <div class="flex w-full flex-col gap-2 @[600px]:flex-row @[600px]:flex-wrap @[600px]:justify-end">
            <x-mary-button label="{{ __('ledger.form_v2.confirm_back') }}" icon="o-arrow-left"
                class="w-full ll-tap-secondary @[600px]:w-auto" wire:click="cancelSaveConfirm" data-ll-confirm-back />
            {{-- 狭い幅では、保存バーに「保存して続けて作成」を置けない。確認の中に置く（決定 15）。 --}}
            @if ($c['canContinue'] ?? false)
                <x-mary-button label="{{ __('ledger.form_v2.confirm_ok_continue') }}" icon="o-plus"
                    class="btn-outline w-full ll-tap-secondary @[600px]:hidden" wire:click="continueFromConfirm"
                    spinner="continueFromConfirm" data-ll-confirm-continue />
            @endif
            <x-mary-button icon="{{ $c['icon'] ?? 'o-check' }}"
                class="{{ ($c['returnsToDraft'] ?? false) ? 'btn-warning' : 'btn-primary' }} w-full ll-tap-primary @[600px]:w-auto" wire:click="runConfirmedSave"
                spinner="runConfirmedSave" data-ll-confirm-submit
                :autofocus="(! ($c['reasonShown'] ?? false) && ! ($c['assigneeShown'] ?? false)) ? 'autofocus' : null"><span>{{ $c['label'] ?? __('ledger.form_v2.confirm_ok_save') }}</span><kbd class="kbd kbd-xs ms-2 hidden @[600px]:inline-flex" aria-hidden="true">Enter</kbd></x-mary-button>
        </div>
    </x-slot:actions>
</x-mary-modal>
