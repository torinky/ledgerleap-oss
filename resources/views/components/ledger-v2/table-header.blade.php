@props([
    'ledgerDefine',
    'orderBy' => 'default',
    'orderAsc' => true,
    'columns' => [],
    // 既定の並び順（台帳定義の sort_index を持つ列）。優先度の数字と「既定に戻す」に使う。
    'defaultSortColumns' => [],
    // 先頭から固定しているデータ列の数（ユーザー設定 `pin`）。ピンの見本に使う。
    // 実際の固定は ledger-list-v2.js が表の data-pin から行う。
    'pin' => 0,
    // 関連レコード（#668 案 R5）。plain は列の頭を文字だけにする（並べ替え、列メニュー、絞り込み欄、幅の変更なし。関連は理由の順で並ぶ）。
    // related は、最初のデータの列（レコードの名前）のすぐ右に「つながり」の列を足す。
    'plain' => false,
    'related' => false,
])
{{-- 新一覧の列見出し（モック v15 の thead、#514 決定 16）。
     旧一覧と共有の x-ledger.table-header から、見た目だけを新一覧専用に切り出した。
     並び替えと絞り込みの処理は共有の Livewire メソッド（sort / sortColumn / updateFilterFromChild）を呼び、
     権限、AutoLink、添付の挙動は変えない。セルは x-ledger-v2.table-row が同じ並びを出す。 --}}
<tr class="hover" wire:key="ll-v2-header-{{ $ledgerDefine->id }}">
    {{-- 先頭固定: 状態。ワークフローがある台帳だけに出す（#514）。無い台帳は列ごと出さない。 --}}
    @if ($ledgerDefine->workflow_enabled)
        <th scope="col" class="ll-pin-l px-4 py-2 text-center tracking-wider bg-accent/30 bg-opacity-30">
            <div class="flex items-center justify-center gap-1">
                <x-ledger-v2.row-expand-toggle />
                <span class="text-sm font-bold">{{ __('ledger.v2_grid.status') }}</span>
                @php
                    $statusLegend = collect(\App\Enums\WorkflowStatus::cases())
                        ->map(fn ($case) => $case->label())
                        ->implode(' / ');
                @endphp
                <span class="tooltip tooltip-bottom z-50" data-tip="{{ $statusLegend }}" aria-label="{{ $statusLegend }}">
                    <i class="fas fa-circle-info text-xs opacity-70" aria-hidden="true"></i>
                </span>
                @if (! $plain && ! empty($defaultSortColumns) && $orderBy !== 'default')
                    <button type="button" class="btn btn-square btn-xs btn-warning tooltip tooltip-bottom z-50" wire:click.stop="sort('default')"
                        wire:loading.attr="disabled" wire:target="sort" aria-label="{{ __('ledger.actions.reset_sort') }}" data-tip="{{ __('ledger.actions.reset_sort') }}">
                        <i class="fas fa-arrow-rotate-left"></i>
                    </button>
                @endif
            </div>
        </th>
    @endif

    @foreach ($columns as $columnDefine)
        @php
            $columnId = (int) ($columnDefine->id ?? -1);
            $sortIndex = $columnDefine->sort_index ?? null;
            $isSorted = $orderBy === 'content->'.$columnId;
            $priority = ($orderBy === 'default' && $sortIndex !== null) ? (int) $sortIndex : 0;
            // 先頭から固定しているデータ列か。実際の固定は JS が data-pin から行う。
            $isPinned = $loop->index < (int) $pin;
            $canPin = $isPinned || $loop->index < \App\Services\Ledger\LedgerListPreferences::PIN_MAX;
            // ピンの操作は先頭固定の数（pin）で表す。固定済みなら外して手前まで、未固定ならこの列までを固定する。
            $pinTarget = $isPinned ? $loop->index : $loop->index + 1;
            // 状態の列が無い台帳では、並び替えのリセットを最初のデータ列の見出しに出す。
            $showResetHere = ! $plain && $loop->first && ! $ledgerDefine->workflow_enabled && ! empty($defaultSortColumns) && $orderBy !== 'default';
        @endphp
        @if ($plain)
            {{-- 文字だけの列の頭（関連レコード）。先頭の列には、行をすべて展開の矢印を付ける（状態の列が無いとき）。 --}}
            <th scope="col" class="px-4 py-2 text-center align-top relative" data-ll-col="{{ $columnId }}" data-column="{{ $columnId }}"
                wire:key="ll-v2-header-{{ $ledgerDefine->id }}-{{ $columnId }}">
                <div class="flex w-full flex-col items-center gap-1">
                    <div class="flex w-full min-w-0 items-center justify-center gap-1">
                        @if ($loop->first && ! $ledgerDefine->workflow_enabled)
                            <x-ledger-v2.row-expand-toggle />
                        @endif
                        <span class="min-w-0 truncate font-bold" title="{{ $columnDefine->name }}">{{ $columnDefine->name }}</span>
                    </div>
                </div>
            </th>
            @if ($related && $loop->first)
                <th scope="col" class="px-4 py-2 text-center bg-accent/30"><span class="text-sm font-bold">{{ __('ledger.v2_related.reason_column') }}</span></th>
            @endif
            @continue
        @endif
        <th scope="col" class="px-4 py-2 text-center align-top relative"
            data-ll-col="{{ $columnId }}" data-column="{{ $columnId }}"
            wire:key="ll-v2-header-{{ $ledgerDefine->id }}-{{ $columnId }}">
            <div class="flex w-full flex-col items-center gap-1" x-data="{ open: false, showFilter: false }" @keydown.escape.window="open = false">
                <div class="flex w-full min-w-0 items-center justify-center gap-1">
                    @if ($loop->first && ! $ledgerDefine->workflow_enabled)
                        <x-ledger-v2.row-expand-toggle />
                    @endif
                    @if ($showResetHere)
                        <button type="button" class="btn btn-square btn-xs btn-warning tooltip tooltip-bottom z-50" wire:click.stop="sort('default')"
                            wire:loading.attr="disabled" wire:target="sort" aria-label="{{ __('ledger.actions.reset_sort') }}" data-tip="{{ __('ledger.actions.reset_sort') }}">
                            <i class="fas fa-arrow-rotate-left"></i>
                        </button>
                    @endif
                    <span class="min-w-0 truncate font-bold" title="{{ $columnDefine->name }}">{{ $columnDefine->name }}</span>
                    @if ($priority > 0)
                        <span class="text-[10px] font-bold text-primary" title="{{ __('ledger.sort_priority') }}: {{ $priority }}">{{ $priority }}</span>
                    @endif
                    <button type="button" class="btn btn-xs"
                        wire:key="ll-v2-sort-{{ $ledgerDefine->id }}-{{ $columnId }}"
                        wire:click.stop="sort('content->{{ $columnId }}', @js($columnDefine->name))"
                        wire:loading.attr="disabled" wire:target="sort"
                        aria-label="{{ $columnDefine->name }} {{ __('ledger.column.sort') }}">
                        @if ($isSorted)
                            @if ($orderAsc)
                                <i class="fas fa-sort-down" style="pointer-events: none;"></i>
                            @else
                                <i class="fas fa-sort-up" style="pointer-events: none;"></i>
                            @endif
                        @else
                            <i class="fas fa-sort opacity-30" style="pointer-events: none;"></i>
                        @endif
                    </button>
                    @if ($isPinned)
                        <i class="fas fa-thumbtack text-xs text-primary" title="{{ __('ledger.v2_grid.column_menu.pinned') }}" aria-hidden="true"></i>
                    @endif
                    {{-- ⋮ の列メニュー（モック v15 の thmenu）。絞り込み、昇順、降順、左に固定、非表示。 --}}
                    <div class="relative">
                        <button type="button" class="btn btn-ghost btn-xs btn-square ll-icon-btn"
                            @click="open = ! open" :aria-expanded="open" aria-haspopup="true"
                            aria-label="{{ __('ledger.v2_grid.column_menu.button', ['name' => $columnDefine->name]) }}">
                            <i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>
                        </button>
                        <div x-show="open" x-cloak @click.outside="open = false"
                            class="absolute right-0 top-full z-50 mt-1 w-52 rounded-box border border-base-300 bg-base-100 p-1.5 text-left shadow-xl">
                            <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold hover:bg-base-200"
                                @click="open = false; showFilter = true; $nextTick(() => $refs.filter.focus())">
                                <i class="fas fa-filter w-4 text-center" aria-hidden="true"></i> {{ __('ledger.v2_grid.column_menu.filter') }}
                            </button>
                            <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold hover:bg-base-200"
                                wire:click="sortColumn('content->{{ $columnId }}', 'asc', @js($columnDefine->name))" @click="open = false">
                                <i class="fas fa-arrow-up-short-wide w-4 text-center" aria-hidden="true"></i> {{ __('ledger.v2_grid.column_menu.asc') }}
                            </button>
                            <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold hover:bg-base-200"
                                wire:click="sortColumn('content->{{ $columnId }}', 'desc', @js($columnDefine->name))" @click="open = false">
                                <i class="fas fa-arrow-down-wide-short w-4 text-center" aria-hidden="true"></i> {{ __('ledger.v2_grid.column_menu.desc') }}
                            </button>
                            @if ($canPin)
                                <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold hover:bg-base-200"
                                    wire:click="setColumnPin({{ $ledgerDefine->id }}, {{ $pinTarget }})" @click="open = false">
                                    <i class="fas fa-thumbtack w-4 text-center" aria-hidden="true"></i>
                                    {{ $isPinned ? __('ledger.v2_grid.column_menu.unpin') : __('ledger.v2_grid.column_menu.pin') }}
                                </button>
                            @endif
                            <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold hover:bg-base-200"
                                wire:click="toggleColumn({{ $ledgerDefine->id }}, {{ $columnId }})" @click="open = false">
                                <i class="fas fa-eye-slash w-4 text-center" aria-hidden="true"></i> {{ __('ledger.v2_grid.column_menu.hide') }}
                            </button>
                        </div>
                    </div>
                </div>
                <input
                    x-ref="filter"
                    data-ll-colfilter
                    @if (filled($this->filter[$columnId] ?? '')) data-ll-colfilter-on @endif
                    :class="{ 'll-colfilter-forced': showFilter }"
                    x-on:blur="showFilter = $event.target.value !== ''"
                    x-on:input.debounce.500ms="$wire.updateFilterFromChild('{{ $columnId }}', $event.target.value, {{ $ledgerDefine->id }})"
                    value="{{ $this->filter[$columnId] ?? '' }}"
                    wire:key="ll-v2-filter-{{ $ledgerDefine->id }}-{{ $columnId }}"
                    type="search"
                    class="input input-xs w-full max-w-xs"
                    placeholder="{{ __('ledger.filter') }}..." />
            </div>
            <span class="ll-col-resize" data-ll-resize data-define="{{ $ledgerDefine->id }}" data-column="{{ $columnId }}"
                  role="separator" aria-orientation="vertical" aria-label="{{ __('ledger.column_prefs.resize') }}"></span>
        </th>
    @endforeach

    @php
        $isUpdatedAtSorted = $orderBy === 'updated_at';
    @endphp
    <th scope="col" class="px-4 py-2 text-center {{ $isUpdatedAtSorted && ! $plain ? 'bg-primary/40 border-b-2 border-primary' : 'bg-accent/30' }}">
        <span class="text-sm font-bold">{{ __('common.updated_at') }}</span>
        @unless ($plain)
        <button type="button" class="btn btn-xs" wire:click.stop="sort('updated_at', @js(__('common.updated_at')))"
            wire:loading.attr="disabled" wire:target="sort" aria-label="{{ __('common.updated_at') }} {{ __('ledger.column.sort') }}">
            @if ($isUpdatedAtSorted)
                @if ($orderAsc)
                    <i class="fas fa-sort-down" style="pointer-events: none;"></i>
                @else
                    <i class="fas fa-sort-up" style="pointer-events: none;"></i>
                @endif
            @else
                <i class="fas fa-sort opacity-30" style="pointer-events: none;"></i>
            @endif
        </button>
        @endunless
    </th>
    <th scope="col" class="ll-pin-r px-4 py-2 text-center bg-accent/30">
        <span class="text-sm font-bold">{{ __('ledger.v2_grid.actions') }}</span>
    </th>
</tr>
