@props([
    'paginator',
    'total' => 0,
    'totalLoaded' => false,
    'lastPage' => 1,
    // 台帳定義 ID => 件数（流れの順）と、たたみ中の台帳定義 ID。初めの描画の値で、以降は $wire から読み直す。
    'defineHits' => [],
    'foldedIds' => [],
])
{{-- 新一覧のページャ（デスクトップ。モック v15 の .pager）。一覧の上に浮くガラスの帯で、下端の中央に置く。
     台帳数、件数の範囲、たたみ中、1 ページの件数、先頭と前後と末尾、番号と省略記号を出す（実装計画 決定 9、15）。
     台帳数とたたみ中は、たたむ操作（描画なしで保存する）に追従するよう、Alpine が $wire.listDefineCounts と
     $wire.columnPrefs から数える。Blade の値を Alpine の式へ焼き込むと再描画で更新されない（blade-alpine）。
     件数が未確定のあいだは 0 でなく「…」を出す（design-detail §10）。モバイルは段階読み込みにするので出さない（決定 10）。 --}}
@php
    $current = $paginator->currentPage();
    $last = max(1, (int) $lastPage, $current);
    $pageName = $paginator->getPageName();
    $from = $paginator->firstItem() ?? 0;
    // 末尾はこのページに載った件数から求める。使い回した件数が古くても、始まりより小さくならない。
    $to = $paginator->count() > 0 ? $from + $paginator->count() - 1 : 0;
    // 番号は先頭、末尾、今のページの前後だけを出す。末尾までを回さない（件数がいくら大きくても 5 個まで）。
    $pageNumbers = collect([1, $current - 1, $current, $current + 1, $last])
        ->filter(fn ($p) => $p >= 1 && $p <= $last)->unique()->sort()->values();
    $shownDefines = count(array_diff(array_keys($defineHits), $foldedIds));
    $foldedRows = array_sum(array_intersect_key($defineHits, array_flip($foldedIds)));
    $navButton = 'btn btn-ghost btn-sm btn-square ll-tap-secondary';
@endphp

<nav class="ll-glass ll-pager-float" aria-label="{{ __('ledger.pager.label') }}" data-ll-pager
     x-data="{
         get ids() { return Object.keys($wire.listDefineCounts || {}) },
         isFolded(id) { return !! ($wire.columnPrefs?.[id]?.folded) },
         get shown() { return this.ids.filter(id => ! this.isFolded(id)).length },
         get foldedIds() { return this.ids.filter(id => this.isFolded(id)) },
         get foldedRows() { return this.foldedIds.reduce((sum, id) => sum + ($wire.listDefineCounts[id]?.hits || 0), 0) },
     }">
    <span class="ll-pg" data-ll-pager-defines>
        <span class="badge border-base-300 bg-base-300 text-base-content ll-tag badge-sm gap-1 font-mono tabular-nums" data-ll-count
              title="{{ __('ledger.pager.defines', ['count' => $shownDefines]) }}"
              :title="@js(__('ledger.pager.defines', ['count' => '__N__'])).replace('__N__', shown)">
            <x-mary-icon name="o-book-open" class="h-3.5 w-3.5" aria-hidden="true" />
            <span aria-hidden="true" x-text="shown">{{ $shownDefines }}</span>
            <span class="sr-only" x-text="@js(__('ledger.pager.defines', ['count' => '__N__'])).replace('__N__', shown)">{{ __('ledger.pager.defines', ['count' => $shownDefines]) }}</span>
        </span>
    </span>
    <span class="ll-pg-sep" aria-hidden="true"></span>
    <span class="ll-pg font-mono" data-ll-pager-range>
        @if ($totalLoaded)
            <x-v2.count native icon="o-document-text" :label="__('ledger.pager.range', ['total' => number_format($total), 'from' => number_format($from), 'to' => number_format($to)])">{{ number_format($from) }}〜{{ number_format($to) }}/{{ number_format($total) }}</x-v2.count>
        @else
            <x-mary-icon name="o-bars-3" class="h-4 w-4 text-base-content/60" />
            <span class="animate-pulse" aria-label="{{ __('ledger.pager.counting') }}">…</span>
        @endif
    </span>
    {{-- 折りたたんだ台帳があるとき。押すと、折りたたんだ台帳をすべて開く（台帳ごとの注記のボタンと同じ操作）。 --}}
    <button type="button" class="btn btn-ghost btn-xs gap-1 ll-tap-secondary" data-ll-pager-folded x-show="foldedIds.length > 0" @if ($foldedIds === []) style="display: none" @endif
            @click="foldedIds.forEach(id => $dispatch('ll-unfold', { id: Number(id) }))"
            title="{{ __('ledger.pager.folded', ['count' => count($foldedIds), 'rows' => $foldedRows]) }}"
            :title="@js(__('ledger.pager.folded', ['count' => '__N__', 'rows' => '__R__'])).replace('__N__', foldedIds.length).replace('__R__', foldedRows)">
        <x-mary-icon name="o-bars-3" class="h-4 w-4" aria-hidden="true" />
        {{ __('ledger.pager.folded_action') }}
        <span class="badge border-base-300 bg-base-300 text-base-content ll-tag badge-sm font-mono tabular-nums" x-text="foldedRows">{{ $foldedRows }}</span>
    </button>
    <span class="ll-pg-sep" aria-hidden="true"></span>
    <label class="ll-pg ll-pg-muted" title="{{ __('ledger.pager.per_page') }}">
        <x-mary-icon name="o-queue-list" class="h-4 w-4" aria-hidden="true" />
        <span class="sr-only">{{ __('ledger.pager.per_page') }}</span>
        <select wire:model.live="perPage" class="select select-xs w-auto font-bold">
            @foreach (\App\Livewire\Ledger\V2\IndexManager::PER_PAGE_OPTIONS as $option)
                <option value="{{ $option }}">{{ __('ledger.pager.per_page_option', ['count' => $option]) }}</option>
            @endforeach
        </select>
    </label>
    @if ($last > 1)
        <span class="ll-pg-sep" aria-hidden="true"></span>
        <div class="flex items-center gap-0.5">
            <button type="button" class="{{ $navButton }}" wire:click="gotoPage(1, '{{ $pageName }}')" @disabled($current <= 1)
                    aria-label="{{ __('ledger.pager.first') }}" title="{{ __('ledger.pager.first') }}">
                <x-mary-icon name="o-chevron-double-left" class="h-4 w-4" />
            </button>
            <button type="button" class="{{ $navButton }}" wire:click="previousPage('{{ $pageName }}')" @disabled($current <= 1)
                    aria-label="{{ __('ledger.pager.previous') }}" title="{{ __('ledger.pager.previous') }}">
                <x-mary-icon name="o-chevron-left" class="h-4 w-4" />
            </button>
            @foreach ($pageNumbers as $i => $p)
                @if ($i > 0 && $p - $pageNumbers[$i - 1] > 1)
                    <span class="px-1 text-base-content/50" aria-hidden="true">…</span>
                @endif
                <button type="button" wire:key="ll-pager-{{ $p }}"
                        class="btn btn-sm min-w-8 px-2 ll-tap-secondary {{ $p === $current ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="gotoPage({{ $p }}, '{{ $pageName }}')"
                        aria-label="{{ __('ledger.pager.page', ['page' => $p]) }}"
                        @if ($p === $current) aria-current="page" @endif>{{ $p }}</button>
            @endforeach
            <button type="button" class="{{ $navButton }}" wire:click="nextPage('{{ $pageName }}')" @disabled(! $paginator->hasMorePages())
                    aria-label="{{ __('ledger.pager.next') }}" title="{{ __('ledger.pager.next') }}">
                <x-mary-icon name="o-chevron-right" class="h-4 w-4" />
            </button>
            <button type="button" class="{{ $navButton }}" wire:click="gotoPage({{ $last }}, '{{ $pageName }}')" @disabled($current >= $last)
                    aria-label="{{ __('ledger.pager.last') }}" title="{{ __('ledger.pager.last') }}">
                <x-mary-icon name="o-chevron-double-right" class="h-4 w-4" />
            </button>
        </div>
    @endif
</nav>
