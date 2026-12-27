{{--
    ヒットした台帳レコードの件数バッジ。

    フォルダ → 台帳定義 → タグ → レコード という絞り込みの連なりの終端にあたる
    （ADD-20b / Issue #360）。検索中は検索範囲の共通領域の中へ、検索していないときは
    通常のバッジ行へ置くため、2 箇所から読めるよう partial にしている。

    Alpine の `wire:ignore` で件数を live 更新するため、この構造ごと使い回す必要がある。

    条件が変わってから新しい件数が届くまでは `totalRecordsLoaded` を false へ落とし、
    検索範囲のバッジ 3 つと同じ待機表現を出す（Issue #419）。`wire:ignore` があるため
    サーバ側の値では書き換えられず、合図もイベントで受けるほかない。
--}}

<div
        wire:ignore
        x-data="{
            totalRecords: {{ (int) $totalRecords }},
            totalRecordsLoaded: {{ $totalRecordsLoaded ? 'true' : 'false' }},
        }"
        @ledger-records-count-updated.window="totalRecords = $event.detail.total; totalRecordsLoaded = true"
        @ledger-records-count-settled.window="totalRecords = $event.detail.total; totalRecordsLoaded = true"
        @ledger-records-count-pending.window="totalRecordsLoaded = false"
>
    <div
            class="badge badge-info bg-info/30 tooltip h-8 flex items-stretch min-w-16 shadow-sm border-none"
            data-tip="{{ __('ledger.opened_count') }}"
            x-show="totalRecordsLoaded"
            x-cloak>
        <div class="self-center flex items-center gap-2 text-base-content">
            <i class="fas fa-list opacity-50"></i>
            <span class="font-bold" x-text="totalRecords">{{ $totalRecords }}</span>
        </div>
    </div>
    <div
            class="badge badge-ghost bg-base-300 h-8 flex items-stretch min-w-16 shadow-sm border-none animate-pulse"
            data-tip="{{ __('ledger.opened_count') }}"
            x-show="!totalRecordsLoaded"
            x-cloak>
        <div class="self-center flex items-center gap-2">
            <i class="fas fa-list opacity-30"></i>
            <span class="font-bold opacity-30">...</span>
        </div>
    </div>
</div>
