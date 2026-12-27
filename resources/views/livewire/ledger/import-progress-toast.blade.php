@php
    $currentTenantId = tenant()?->getTenantKey();
@endphp
<div
    data-m="外枠: 取り込みのトースト" style="top: calc(6rem + var(--admin-announcement-banner-offset, 0px))" class="fixed right-4 z-[55] flex flex-col items-end gap-3 pointer-events-none"
    @if ($shouldPoll) wire:poll.3s="checkProgress" @endif
>
    @foreach ($activeRuns as $run)
        <div wire:key="import-toast-active-{{ $run->id }}" class="alert bg-base-100 shadow-lg w-96 items-start border border-base-300 pointer-events-auto" style="max-width: calc(100vw - 2rem)">
            <span class="loading loading-spinner loading-sm text-primary shrink-0 mt-0.5"></span>
            <div class="w-full min-w-0">
                <div class="font-semibold text-sm truncate">
                    {{ __('ledger.import_toast.in_progress', ['name' => $ledgerDefineTitles[$run->ledger_define_id] ?? '?']) }}
                </div>
                @if ($run->total_rows > 0)
                    @php
                        $percent = $run->estimatedProgressPercent() ?? 0;
                    @endphp
                    <div class="w-full h-2 rounded-full bg-base-300 overflow-hidden mt-1" role="progressbar" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-full rounded-full transition-[width] duration-1000 ease-out" style="width: {{ $percent }}%; background-color: light-dark(var(--color-primary-content), var(--color-primary))"></div>
                    </div>
                    <div class="text-xs opacity-70 flex justify-between">
                        <span>{{ __('ledger.import_toast.rows_progress', ['processed' => number_format($run->estimatedProcessedRows()), 'total' => number_format($run->total_rows)]) }}</span>
                        <a class="link link-primary" style="color: light-dark(var(--color-primary-content), var(--color-primary))" href="{{ \App\Support\LedgerListUrl::byDefine($run->ledger_define_id, $currentTenantId, ['openImportRun' => $run->id]) }}">{{ __('ledger.import_toast.open') }}</a>
                    </div>
                @else
                    <div class="text-xs opacity-70 flex justify-between">
                        <span>{{ __('ledger.import_progress.queued') }}</span>
                        <a class="link link-primary" style="color: light-dark(var(--color-primary-content), var(--color-primary))" href="{{ \App\Support\LedgerListUrl::byDefine($run->ledger_define_id, $currentTenantId, ['openImportRun' => $run->id]) }}">{{ __('ledger.import_toast.open') }}</a>
                    </div>
                @endif
            </div>
        </div>
    @endforeach

    @foreach ($finishedRuns as $run)
        <div wire:key="import-toast-finished-{{ $run->id }}"
             class="alert shadow-lg w-96 items-start pointer-events-auto {{ $run->status?->value === 'failed' ? 'alert-error' : 'alert-success' }}" style="max-width: calc(100vw - 2rem)">
            <x-mary-icon :name="$run->status?->value === 'failed' ? 'o-exclamation-triangle' : 'o-check-circle'" class="w-5 h-5 shrink-0 mt-0.5" />
            <div class="w-full min-w-0 text-sm">
                <div class="font-semibold truncate">
                    {{ $run->status?->value === 'failed'
                        ? __('ledger.import_toast.failed', ['name' => $ledgerDefineTitles[$run->ledger_define_id] ?? '?'])
                        : __('ledger.import_toast.completed', ['name' => $ledgerDefineTitles[$run->ledger_define_id] ?? '?']) }}
                </div>
                @if ($run->status?->value === 'completed' && $run->ragIndexState() === 'running')
                    <div class="text-xs opacity-70">{{ __('ledger.import_modal.rag_indexing_short') }}</div>
                @elseif ($run->status?->value === 'completed' && $run->ragIndexState() === 'completed')
                    <div class="text-xs text-success flex items-center gap-1">
                        <x-mary-icon name="o-check-circle" class="w-3.5 h-3.5" />
                        {{ __('ledger.import_modal.rag_indexed') }}
                    </div>
                @elseif ($run->status?->value === 'completed' && $run->ragIndexState() === 'failed')
                    <div class="text-xs text-warning flex items-center gap-1">
                        <x-mary-icon name="o-exclamation-triangle" class="w-3.5 h-3.5" />
                        {{ __('ledger.import_modal.rag_failed') }}
                    </div>
                @endif
                <a class="link" href="{{ \App\Support\LedgerListUrl::byDefine($run->ledger_define_id, $currentTenantId, ['openImportRun' => $run->id]) }}">
                    {{ __('ledger.import_toast.view_result') }}
                </a>
            </div>
            <button type="button" wire:click="dismiss({{ $run->id }})" class="btn btn-ghost btn-xs btn-circle" aria-label="{{ __('ledger.close') }}">
                <x-mary-icon name="o-x-mark" class="w-4 h-4" />
            </button>
        </div>
    @endforeach
</div>
