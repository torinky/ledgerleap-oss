<div class="w-full min-w-0">
    {{--
        ツリーカード（Sprint 7 修正）:
        - root div に w-full + min-w-0 を付与することで、ul.menu（flex column コンテナ）の
          中で flex child としての幅制約が機能し、ツリーカードが drawer-side 幅（256px）に収まる。
        - min-w-0 がないと block 要素として min-width: auto が効き、コンテンツ幅（深い階層では
          400px 超）で拡張して折りたたみボタンが drawer-side の右端外にはみ出す。
        - 内部の .tree-scroll-container (max-width: 100% + overflow-x: auto) で
          横スクロールを提供し、深い階層でもボタンが常に操作可能。
    --}}
    {{--
        面は検索カードと揃える（ADD-20c §7.8）。濃淡が違うと、同じ絞り込みの連なりを
        表している 2 つの器だという対応が読み取れない。ツリーを描画する 5 画面すべてに及ぶ。
    --}}
    <x-mary-card class="bg-base-100 border border-base-300 relative min-w-0 overflow-hidden !p-2" shadow="sm" body-class="!p-0"
        {{--
            IMP-10: 索引はこの 1 箇所へ渡す。以前は各フォルダ行の x-show へ
            「自身＋全祖先＋全子孫」を連結した branch 文字列を埋めていたため、
            同じ名前が行数ぶん複製され、341 フォルダで 414 KB に達していた。
            q の保持と localStorage の同期も folderTreeFilter が持つ。
        --}}
        {{--
            `@js()` は Blade **コンポーネントタグ**（x-mary-card）の属性値ではコンパイルされず、
            文字列としてそのまま出力される。`Js::from()` を `{{ }}` で出す形にする
            （`Js` は Htmlable なので二重エスケープされない）。
        --}}
        x-data="folderTreeFilter({{ \Illuminate\Support\Js::from($folderFilterIndex ?? ['terms' => [], 'parents' => []]) }})"
        {{--
            ADD-20c Phase 5: 確定した検索範囲を絞り込み欄へ映す（逆向きの同期）。
            検索窓を持たない 4 画面では誰もこのイベントを出さないため、何も起きない。
            差は「反映の有無」だけに閉じる（§7.3）。
        --}}
        @ledger-search-scope-applied.window="applyScopeTokens($event.detail.tokens)"
        {{-- 検索窓が空のまま開かれたとき、復元済みの絞り込みを送る（初期表示の優先順位）。 --}}
        @ledger-search-scope-requested.window="publishScope()">
        <div class="px-1 mb-2 relative">
            {{--
                ADD-20c: 当たる対象がフォルダ名だけではなくなったため、プレースホルダから
                「フォルダ名」を外した。入力欄は 144px しかなく 3 種を並べられないので、
                何に当たるかは title に置く。
            --}}
            <x-mary-input x-model="q" icon="o-magnifying-glass" class="input-sm pr-8"
                x-on:keydown.enter.prevent="requestApply()"
                title="{{ __('ledger.folder.filter_hint') }}"
                placeholder="{{ __('ledger.folder.filter_placeholder') }}" />
            <button type="button" x-show="q.length > 0" x-cloak
                x-on:click="q = ''"
                class="absolute right-2 top-1/2 -translate-y-1/2 btn btn-ghost btn-xs btn-circle"
                aria-label="{{ __('ledger.folder.clear_filter') }}">
                <i class="fas fa-times text-xs"></i>
            </button>
        </div>
        {{--
            タグの総計（ADD-20c §7.7）。タグは `tags.ledger_define_id` を持つため同じ名前が
            台帳定義ごとに別の行として存在し、フォルダ行ごとに数えると定義をまたぐタグを
            重複して数えることになる。したがって重複排除した名前の数を 1 箇所に置く。
            階層に属さない横断的な括りであることが、Top の上に置かれることで表れる。

            絞り込んでいないあいだは目立たせない。地の色のまま置き、色はアイコンと数字だけが持つ。
        --}}
        <div class="px-1 pb-2 flex items-center gap-1.5 text-xs"
            x-bind:title="isFiltering
                ? @js(__('ledger.folder.tag_total_filtered_hint', ['count' => ':count'])).replace(':count', tagCount())
                : @js(__('ledger.folder.tag_total_hint'))">
            <i class="fas fa-tags text-[10px]"
                x-bind:class="isFiltering ? 'text-success' : 'text-base-content/40'"></i>
            <span class="font-medium tabular-nums"
                x-bind:class="isFiltering ? 'text-success' : 'text-base-content/60'"
                x-text="tagCount()"></span>
            <span class="text-base-content/50">{{ __('ledger.folder.tag_total') }}</span>
        </div>
        <div class="tree-scroll-container">
            <x-folder.tree :folders="$folders" :writableFolderIds="$writableFolderIds" :readableFolderIds="$readableFolderIds" :currentFolderId="$effectiveFolderId ?? $currentFolderId" :manageableFolderIds="$manageableFolderIds"
                :selectedFolderIds="$selectedFolderIds ?? []" :selectedFolderAncestorIds="$selectedFolderAncestorIds ?? []" :parentComponentId="$parentComponentId"
                :clickNavigatesToLedgerList="$clickNavigatesToLedgerList ?? false" :favoriteFolderIds="$favoriteFolderIds ?? []"
                :showFavoriteToggle="true"
                :folderCountMap="$folderCountMap ?? []" />
            {{-- 絞り込みで 1 行も残らなかったとき、本体が空のままにならないようにする（ADD-20c §7.9）。 --}}
            <div x-show="hasNoMatch" x-cloak class="py-2">
                <x-ledger.empty-message />
            </div>
        </div>
    </x-mary-card>
</div>
