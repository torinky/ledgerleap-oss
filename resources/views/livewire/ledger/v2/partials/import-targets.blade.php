{{-- 取り込み前の確認の「対象を見る」と、開いた一覧（#633、IM-B06。モック 2026-11-13_r4-import の対象の一覧）。
     $targets: LedgerImportTargetSamples の例（最初の数十件）。tag があれば、行に札を出す。
     $total: 対象の総数。例の件数とは別に、CSV の全行を数えたもの。 --}}
@if ($targets !== [])
    <div class="min-w-0" x-data="{ targetsOpen: false }" data-import="targets">
        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" :aria-expanded="targetsOpen" @click="targetsOpen = ! targetsOpen" data-m="取り込み: 対象を見る">
            <x-mary-icon name="o-list-bullet" class="h-4 w-4" />
            <span x-text="targetsOpen ? @js(__('ledger.import_drawer.targets_hide')) : @js(__('ledger.import_drawer.targets_show'))">{{ __('ledger.import_drawer.targets_show') }}</span>
        </button>
        <div x-show="targetsOpen" x-cloak class="mt-2 rounded-box border border-base-300 bg-base-100 p-3 text-base-content" data-m="取り込み: 対象の一覧">
            <p class="text-xs opacity-70">{{ $total > count($targets) ? __('ledger.import_drawer.targets_shown_partial', ['total' => number_format($total), 'shown' => number_format(count($targets))]) : __('ledger.import_drawer.targets_shown_all', ['total' => number_format($total)]) }}</p>
            @if (collect($targets)->contains(fn (array $target) => ($target['readable'] ?? true) === false))
                <p class="mt-1 text-xs opacity-70">{{ __('ledger.import_drawer.targets_unreadable') }}</p>
            @endif
            <div class="mt-2 max-h-72 overflow-auto" tabindex="0" role="region" aria-label="{{ __('ledger.import_drawer.targets_label') }}">
                <ul class="divide-y divide-base-300 text-sm">
                    @foreach ($targets as $target)
                        <li class="py-2 first:pt-0" wire:key="import-target-{{ $target['line'] }}">
                            {{-- 横並びの箱にすると、狭い幅で行番号と ID がつぶれて途中で折れる。文字の流れで並べる。 --}}
                            <div class="break-words leading-relaxed">
                                <span class="mr-2 whitespace-nowrap font-mono text-xs tabular-nums opacity-70">{{ __('ledger.import_drawer.targets_line', ['line' => number_format($target['line'])]) }}</span>
                                @if (($target['name'] ?? null) !== null)
                                    <b class="mr-2">{{ $target['name'] }}</b>
                                @endif
                                <span class="mr-2 inline-block max-w-full break-words font-mono text-xs tabular-nums opacity-70">ID {{ $target['ledger_id'] ?? $target['id'] }}</span>
                                @if (! empty($target['tag']))
                                    <span class="badge badge-ghost badge-sm whitespace-nowrap">{{ $target['tag'] }}</span>
                                @endif
                            </div>
                            @if (isset($target['reason']))
                                <div class="mt-0.5">{{ $target['reason'] === \App\Services\Ledger\LedgerImportTargetSamples::REASON_INVALID_ID ? __('ledger.import_drawer.targets_rejected_invalid_id') : __('ledger.import_drawer.targets_rejected_not_in_ledger') }}</div>
                            @else
                                <dl class="mt-0.5 space-y-0.5">
                                    @foreach ($target['changes'] as $change)
                                        <div>
                                            <dt class="text-xs opacity-70">{{ $change['name'] }}</dt>
                                            @if ($target['readable'])
                                                <dd class="whitespace-pre-wrap break-words">{{ $change['before'] }} → {{ $change['after'] }}</dd>
                                            @endif
                                        </div>
                                    @endforeach
                                </dl>
                                @if ($target['more_changes'] > 0)
                                    <p class="mt-0.5 text-xs opacity-70">{{ __('ledger.import_drawer.targets_more_changes', ['count' => $target['more_changes']]) }}</p>
                                @endif
                                @if ($target['hidden_changes'] > 0)
                                    <p class="mt-0.5 text-xs opacity-70">{{ __('ledger.import_drawer.targets_hidden_changes', ['count' => $target['hidden_changes']]) }}</p>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
@endif
