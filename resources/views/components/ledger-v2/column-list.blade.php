{{-- 列の表示の一覧（台帳ヘッダのポップオーバーと検索バンドのパネルで共有）。
     チェックで出し入れ、つまみのドラッグで並べ替え（wire:sort）。利用者が既定から変えた列は行の色を変える。 --}}
@props(['defineId', 'allColumns', 'columnPref' => []])
@php
    $hiddenIds = $columnPref['hidden'] ?? [];
    $hasOrder = ! empty($columnPref['order'] ?? []);
    // 並びを変えた列は、定義の order 順の位置と画面の位置が違う列。
    $defaultPositions = collect($allColumns)->sortBy('order')->values()->pluck('id')->map(fn ($id) => (int) $id)->flip();
@endphp
<ul class="max-h-64 space-y-1 overflow-y-auto" wire:sort="moveColumn" data-ll-column-list="{{ $defineId }}">
    @foreach ($allColumns as $col)
        @php
            $isHidden = in_array((int) $col->id, $hiddenIds, true);
            $isMoved = $hasOrder && ($defaultPositions[(int) $col->id] ?? $loop->index) !== $loop->index;
        @endphp
        <li wire:key="colpref-{{ $defineId }}-{{ $col->id }}" wire:sort:item="{{ $defineId }}:{{ (int) $col->id }}"
            class="flex items-center gap-2 rounded px-1 {{ $isHidden || $isMoved ? 'bg-warning/20' : '' }}"
            @if ($isHidden || $isMoved) data-ll-col-changed @endif>
            <span class="cursor-grab text-base-content/50" wire:sort:handle aria-label="{{ __('ledger.column_prefs.drag') }}" title="{{ __('ledger.column_prefs.drag') }}">
                <x-mary-icon name="o-bars-3" class="h-4 w-4" />
            </span>
            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-sm">
                <input type="checkbox" class="checkbox checkbox-sm"
                       @checked(! $isHidden)
                       wire:click="toggleColumn({{ $defineId }}, {{ (int) $col->id }})">
                <span class="min-w-0 flex-1 truncate">{{ $col->name }}</span>
                <span class="badge badge-ghost badge-sm shrink-0 font-mono">Lv{{ (int) ($col->display_level ?? 3) }}</span>
            </label>
        </li>
    @endforeach
</ul>
