{{-- 履歴のタブ（v2、G2-b3 #636。R4-1 のモック「履歴: 比べる領域」）。LedgerHistoryManager が v2 のときに返す。旧は ledger-history-manager.blade.php。
     左に版の一覧（チェックで 2 つ選ぶ）、右に差分の面。選び方の状態は旧と同じ（baseDiffId、targetDiffId、toggleSelection）。
     差分の描画は今の部品（ledger-diff-viewer）をそのまま載せる。 --}}
@php
    use App\Enums\WorkflowStatus;
    $selected = collect([$baseDiffId, $targetDiffId])->filter()->count();
    $latestVersion = $ledgerRecord->version;
@endphp
<div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,19rem)_minmax(0,1fr)]" data-ll-history-v2 data-m="履歴: 比べる領域">
    <div class="min-w-0 rounded-box border border-base-300 bg-base-100" data-m="履歴: 版の一覧">
        <div class="flex flex-wrap items-center gap-2 border-b border-base-300 px-3 py-2">
            <b>{{ __('ledger.v2_detail.history_versions') }}</b>
            <span class="badge border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ count($history) }}</span>
            <button type="button" class="btn btn-soft btn-xs ll-tap-secondary" wire:click="comparePrevious" data-m="履歴: 前と比べる" @disabled(count($history) < 2)>
                <x-mary-icon name="o-arrows-right-left" class="h-4 w-4" />{{ __('ledger.v2_detail.history_compare_previous') }}
            </button>
        </div>
        <ul class="divide-y divide-base-300" role="list" aria-label="{{ __('ledger.history_list') }}">
            @forelse ($history as $diff)
                @php($isSelected = $baseDiffId === $diff->id || $targetDiffId === $diff->id)
                <li class="flex items-start gap-2 p-3 {{ $isSelected ? 'bg-base-200' : '' }}" wire:key="hist-{{ $diff->id }}" data-ll-history-row="{{ $diff->version }}">
                    <input type="checkbox" class="checkbox checkbox-sm ll-tap-secondary" wire:click="toggleSelection({{ $diff->id }})" @checked($isSelected)
                           aria-label="{{ __('ledger.v2_detail.history_pick', ['version' => $diff->version]) }}" data-m="履歴: 選ぶチェック">
                    <div class="min-w-0 grow">
                        <div class="flex flex-wrap items-center gap-2">
                            <b class="font-mono">Ver.{{ $diff->version }}</b>
                            @if ($diff->version === $latestVersion)
                                <span class="badge badge-neutral badge-sm">{{ __('ledger.v2_detail.history_current') }}</span>
                            @endif
                            @if ($diff->status)
                                <span class="badge ll-tag badge-soft badge-sm gap-1 {{ $diff->status->colorClass() }}"><x-mary-icon :name="$diff->status->heroicon()" class="h-3 w-3" />{{ $diff->status->label() }}</span>
                            @endif
                            @if ($diff->change_source?->isImport())
                                <span class="badge badge-ghost badge-sm gap-1"><x-mary-icon name="o-arrow-up-tray" class="h-3 w-3" />{{ __($diff->change_source->labelKey()) }}@if ($diff->ledger_import_id > 0) #{{ $diff->ledger_import_id }}@endif</span>
                            @endif
                        </div>
                        {{-- 編集者の名前は連絡先の札（メール、所属、チャット）。旧の履歴と同じ部品。 --}}
                        <div class="flex flex-wrap items-center gap-x-2 text-xs opacity-80">
                            @if ($diff->modifier)
                                <span class="inline-flex items-center gap-1" title="{{ __('ledger.workflow.label.editor') }}"><span class="sr-only">{{ __('ledger.workflow.label.editor') }}:</span><x-ledger.user-card-popover :user="$diff->modifier" /></span>
                            @else
                                <span>{{ __('ledger.unknown_user') }}</span>
                            @endif
                            <span class="font-mono tabular-nums">{{ $diff->created_at->format('Y-m-d H:i') }}</span>
                            @if ($diff->change_source?->isImport() && $diff->importRun?->user)
                                <span class="inline-flex items-center gap-1" title="{{ __('ledger.diff.imported_by') }}"><x-mary-icon name="o-arrow-up-tray" class="h-3 w-3" /><span class="sr-only">{{ __('ledger.diff.imported_by') }}:</span><x-ledger.user-card-popover :user="$diff->importRun->user" /></span>
                            @endif
                        </div>
                        @if ($diff->status === WorkflowStatus::APPROVED && $diff->approver)
                            <div class="flex items-center gap-1 text-xs opacity-80" title="{{ __('ledger.workflow.approved_by') }}"><x-mary-icon name="o-check-circle" class="h-3 w-3" /><span class="sr-only">{{ __('ledger.workflow.approved_by') }}:</span><x-ledger.user-card-popover :user="$diff->approver" /></div>
                        @endif
                        @if ($diff->comments)
                            @php($userComment = explode("\n--- system-info ---\n", $diff->comments)[0])
                            @if (trim($userComment) !== '')
                                <div class="mt-1 line-clamp-2 break-all text-sm opacity-80" title="{{ $userComment }}">{{ $userComment }}</div>
                            @endif
                        @endif
                        @if ($isSelected && $targetDiffId === $diff->id && $canRollback && $diff->version !== $latestVersion)
                            @if ($isContentIdentical ?? false)
                                <span class="badge badge-ghost badge-sm mt-1 gap-1" title="{{ __('ledger.diff.identical_content_hint') }}"><x-mary-icon name="o-check" class="h-3 w-3" />{{ __('ledger.diff.identical_content') }}</span>
                            @else
                                <button type="button" class="btn btn-soft btn-xs ll-tap-secondary mt-1" data-m="履歴: ロールバック"
                                        @click.stop="$dispatch('ledger.rollback.open-modal', { ledgerId: {{ (int) $ledgerId }}, targetDiffId: {{ (int) $diff->id }}, expectedVersion: {{ (int) $latestVersion }} })">
                                    <x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" />{{ __('ledger.rollback.button_label') }}
                                </button>
                            @endif
                        @endif
                    </div>
                </li>
            @empty
                <li class="p-6 text-center text-sm opacity-70">{{ __('ledger.history_empty') }}</li>
            @endforelse
        </ul>
        @if ($hasMore)
            <div class="border-t border-base-300 p-2">
                <button type="button" class="btn btn-soft btn-sm ll-tap-secondary w-full" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore" data-m="履歴: さらに読み込む">{{ __('ledger.v2_detail.history_load_more') }}</button>
            </div>
        @else
            <div class="border-t border-base-300 p-2 text-center text-xs opacity-70">{{ __('ledger.v2_detail.history_end') }}</div>
        @endif
    </div>

    <div class="min-w-0 rounded-box border border-base-300 bg-base-100" data-m="履歴: 差分の面">
        <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
            <b data-ll-history-title>
                @if ($baseDiff && $targetDiff)
                    {{ __('ledger.v2_detail.history_compare_range', ['base' => $baseDiff->version, 'target' => $targetDiff->version]) }}
                @else
                    {{ __('ledger.v2_detail.history_compare_face') }}
                @endif
            </b>
        </div>
        <div class="min-w-0 overflow-x-auto" wire:loading.class="opacity-50" wire:target="toggleSelection,comparePrevious">
            @if ($baseDiff && $targetDiff)
                <livewire:ledger.ledger-diff-viewer :ledgerRecord="$ledgerRecord" :comparisonTargetDiff="$targetDiff" :displayLevel="$historyDisplayLevel" :levelNote="true"
                    :showChanges="true" :canView="true" :highlight="$highlight" :baseMeta="$baseMeta" :targetMeta="$targetMeta"
                    :baseDiffId="$baseDiffId" :targetDiffId="$targetDiffId" :useFallback="false" :showInduction="false"
                    :allAttachments="$allAttachments"
                    wire:key="history-v2-viewer-{{ $baseDiffId }}-{{ $targetDiffId }}" />
            @else
                <div class="p-6 text-center text-sm opacity-70" data-ll-history-empty>
                    <x-mary-icon name="o-arrows-right-left" class="me-1 h-5 w-5" />{{ $baseDiff ? __('ledger.v2_detail.history_hint_one') : __('ledger.v2_detail.history_empty_face') }}
                </div>
            @endif
        </div>
    </div>
</div>
