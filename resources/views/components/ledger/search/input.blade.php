{{-- 検索欄と候補（最近、関連、よく検索される、保存した検索）。旧一覧の検索カードと新一覧の検索バンドが共有する。
     候補の描画は resources/js の ledgerSearchSuggest()（Alpine）が担う。状態は Livewire の IndexManager 系（$wire）にある。 --}}
<div class="relative z-40 w-full"
     x-data="ledgerSearchSuggest()"
     @folder-tree-scope-changed.window="applyTreeScope($event.detail.tokens, $event.detail.initial)"
     @click.away="open = false; commitSuggestions()"
     {{-- キーボードの利用者のため、Tab で検索欄と候補の外へ出たら候補を閉じ、Esc でも閉じる（#518）。
          relatedTarget が無い（候補の項目を押して、フォーカスが外れた）ときは閉じない。押した操作が届く前に消えてしまう。 --}}
     @focusout="if ($event.relatedTarget && ! $el.contains($event.relatedTarget)) { open = false; selectedIndex = -1; commitSuggestions() }"
     @keydown.escape="if (open) { open = false; selectedIndex = -1 }">
    <x-mary-input type="search" icon="o-magnifying-glass"
                   class="input-primary input-lg shadow-md" placeholder="{{ __('ledger.search_message') }}"
                   autocomplete="off"
                   x-model="localSearch"
                   @focus="open = true; selectedIndex = -1; syncLocalFromInput()"
                   @input="onLocalInput()"
                   @blur="commitSuggestions()"
                   @keydown.space="onSpaceKey($event)"
                   @keydown.arrow-down.prevent="if (open && hasItems) navigateDown()"
                   @keydown.arrow-up.prevent="if (open && hasItems) navigateUp()"
    />
    {{-- クリアボタン (Mary UI clearable 非使用: wire:model 依存のため独自実装) --}}
    <svg x-show="localSearch !== ''" @click="localSearch = ''; open = false; selectedIndex = -1; commitSuggestions(); $wire.clearSearch()"
         class="absolute right-3 top-1/2 -translate-y-1/2 h-5 w-5 cursor-pointer text-base-content/40 hover:text-base-content/70"
         xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
    </svg>

    <div x-show="open && (hasItems || savedItems.length > 0)"
         class="absolute top-full left-0 right-0 z-40 mt-1"
         x-cloak>
        <div class="relative">
            {{-- Loading overlay (livewire-loading-ui skill, Tier 2):
                 applySavedSearch / applySearch（最近の検索）/ applyQuerySuggestion（関連検索）/
                 applyKeywordSearch（よく検索されている）の4系統いずれかが in-flight の間、
                 ドロップダウン全体を暗転させて視覚的フィードバックを出す。
                 このBladeツリーの実測レンダリング時間（約200-400ms）が wire:loading.delay の
                 デフォルト遅延しきい値（200ms）と近接しており、delay 付きだとキャッシュが効いた
                 通常速度のリクエストではスピナーが一度も表示されないため、delay 修飾子は使わない
                 （Issue #295 実機バグ調査で確認、Tier 2 パターン自体は delay を必須としていない）。
                 Issue #295 デザイン修正: 以前は items-center justify-center で absolute inset-0
                 の全高（saved/recent/related/popular が積み重なると max-h-[60vh] 一杯まで伸びる）
                 を縦方向中央寄せしていたため、リストが長いとスピナーが検索入力から離れた
                 空白の途中に浮いて見えた（ユーザー指摘: 「スピナーの位置がデザイン的に気持ち悪い」）。
                 items-start + pt-10 で、検索入力の直下＝ユーザーの視線が既にある位置の近くに
                 アンカーする。入力欄のアイコンをスピナーに差し替える案（mary-input 内部の
                 アイコンslot DOM構造に依存し壊れやすい）より、この一覧側オーバーレイの
                 位置調整のほうが影響範囲が閉じていて壊れにくいためこちらを採用。
                 wire:loading.flex 必須の注意: Livewire は wire:loading に display 系
                 modifier（.flex 等）が無いと表示切替時に el.style.display を
                 "inline-block" に固定する（vendor/livewire/livewire/dist/livewire.js
                 の wire:loading 実装、directive3.modifiers に一致が無ければ既定値
                 "inline-block"）。このインラインstyleはTailwindの flex クラスより
                 詳細度で勝つため、.flex を付けないと items-start/justify-center/pt-10 が
                 すべて無効化され、スピナーはオーバーレイ全体（inset-0 でリスト全高に
                 伸びる）の左上に描画されてしまう（実機の getBoundingClientRect() で確認済み、
                 旧実装 items-center justify-center も同じ理由で無効化されていた）。 --}}
            <div wire:loading.flex
                 wire:target="applySavedSearch,applySearch,applyQuerySuggestion,applyKeywordSearch"
                 class="absolute inset-0 z-50 items-start justify-center pt-10 rounded-box bg-base-100/60">
                <span class="loading loading-spinner loading-md text-primary"></span>
            </div>

            <div class="rounded-box bg-base-100 p-2 shadow-lg border border-base-300 max-h-[60vh] overflow-y-auto"
                 wire:loading.class="opacity-50 pointer-events-none"
                 wire:target="applySavedSearch,applySearch,applyQuerySuggestion,applyKeywordSearch"
                 wire:ignore>
        <ul class="menu menu-sm w-full">
            {{-- Issue #254 Phase A-9: Alpine.js x-for の「単一ルート要素」仕様
                 (https://alpinejs.dev/directives/for) に従い、recent / related /
                 popular をそれぞれ独立した x-for で描画する。
                 旧実装は 1 つの unifiedSuggestions 配列を単一 x-for で回し、
                 その中に <li> + <template x-if> + <a> の複数要素を置いていたため、
                 スコープが壊れて `Can't find variable: item` 大量発生していた。 --}}

            {{-- Saved section (ADD-01b): キーボードナビゲーション対象外（マウス操作のみ）。
                 recent/related/popular と selectedIndex を共有すると全オフセット計算の
                 変更が必要になるため、初版はマウスのみとする（実装計画 Phase 4.3 の判断）。 --}}
            <template x-if="savedItems.length > 0">
                <li class="menu-title" x-text="@js(__('ledger.saved_search.section_title'))"></li>
            </template>
            <template x-for="item in savedItems" :key="item.key">
                <li>
                    <a @click="$wire.applySavedSearch(item.id).then(() => { open = false; selectedIndex = -1; })"
                       class="flex justify-between"
                       :title="item.scopeLabel ? item.scopeLabel : null">
                        <span class="flex items-center gap-2 min-w-0">
                            {{-- Issue #295: 範囲あり/なしが主アイコンだけで見分けられるよう、
                                 範囲ありの項目にだけ小さなドットバッジを重ねる。デフォルト（範囲なし）は
                                 従来どおり素の o-bookmark のまま、busy にしない。 --}}
                            <span class="indicator shrink-0">
                                <span x-show="item.scopeLabel" x-cloak
                                      class="indicator-item indicator-top indicator-end badge badge-info badge-xs h-2 w-2 p-0 border-none"></span>
                                <x-mary-icon name="o-bookmark" class="h-4 w-4" />
                            </span>
                            <span class="min-w-0 truncate">
                                <span x-text="item.label" class="block truncate"></span>
                                <template x-if="item.scopeLabel">
                                    <span class="flex items-center gap-1 text-xs text-base-content/50 truncate">
                                        <x-mary-icon name="o-folder" class="h-3 w-3 shrink-0" />
                                        <span x-text="item.scopeLabel" class="truncate"></span>
                                    </span>
                                </template>
                                <template x-if="!item.scopeLabel">
                                    <span class="block text-xs text-base-content/40 truncate">{{ __('ledger.saved_search.item_no_scope_label') }}</span>
                                </template>
                            </span>
                        </span>
                        <span class="flex items-center gap-2 shrink-0">
                            <span @click.stop="$wire.confirmDeleteSavedSearch(item.id, item.label)"
                                  class="cursor-pointer text-base-content/40 hover:text-error">
                                <x-mary-icon name="o-x-mark" class="h-4 w-4" />
                            </span>
                        </span>
                    </a>
                </li>
            </template>

            {{-- Recent section --}}
            <template x-if="showRecent && recentItems.length > 0">
                <li class="menu-title" x-text="@js(__('ledger.search_suggest.recent'))"></li>
            </template>
            <template x-for="(item, idx) in recentItems" :key="item.key">
                <li :class="{ 'bg-base-200': selectedIndex === idx }"
                    @mouseenter="selectedIndex = idx">
                    <a @click="selectUnified(item).then(() => { open = false; selectedIndex = -1; })"
                       class="flex justify-between">
                        <span class="flex items-center gap-2 min-w-0">
                            <svg class="h-4 w-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                            <span x-text="item.label" class="truncate"></span>
                        </span>
                        <span class="flex items-center gap-2 shrink-0">
                            <span class="badge badge-ghost badge-xs"
                                  x-text="item.searchCount"></span>
                        </span>
                    </a>
                </li>
            </template>

            {{-- Related section --}}
            <template x-if="relatedItems.length > 0">
                <li class="menu-title" x-text="@js(__('ledger.search_suggest.related'))"></li>
            </template>
            <template x-for="(item, idx) in relatedItems" :key="item.key">
                <li :class="{ 'bg-base-200': selectedIndex === recentItems.length + idx }"
                    @mouseenter="selectedIndex = recentItems.length + idx">
                    <a @click="selectUnified(item).then(() => { open = false; selectedIndex = -1; })"
                       class="flex justify-between">
                        <span class="flex items-center gap-2 min-w-0">
                            <svg class="h-4 w-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                            <span class="truncate" x-html="highlight(item.label)"></span>
                        </span>
                        <span class="flex items-center gap-2 shrink-0">
                            <span class="badge badge-ghost badge-xs"
                                  x-text="item.searchCount"></span>
                        </span>
                    </a>
                </li>
            </template>

            {{-- Popular section --}}
            <template x-if="popularItems.length > 0">
                <li class="menu-title"
                    x-text="showPopularFallback ? @js(__('ledger.search_suggest.popular_fallback')) : @js(__('ledger.search_suggest.popular'))"></li>
            </template>
            <template x-for="(item, idx) in popularItems" :key="item.key">
                <li :class="{ 'bg-base-200': selectedIndex === recentItems.length + relatedItems.length + idx }"
                    @mouseenter="selectedIndex = recentItems.length + relatedItems.length + idx">
                    <a @click="selectUnified(item).then(() => { open = false; selectedIndex = -1; })"
                       class="flex justify-between">
                        <span class="flex items-center gap-2 min-w-0">
                            <svg class="h-4 w-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.362 5.214A8.252 8.252 0 0 1 12 21 8.25 8.25 0 0 1 6.038 7.047 8.287 8.287 0 0 0 9 9.601a8.983 8.983 0 0 1 3.361-6.867 8.21 8.21 0 0 0 3 2.48Z" /></svg>
                            <span x-text="item.label" class="truncate"></span>
                        </span>
                        <span class="flex items-center gap-2 shrink-0">
                            <span class="badge badge-ghost badge-xs"
                                  x-text="item.searchCount"></span>
                        </span>
                    </a>
                </li>
            </template>
        </ul>
            </div>
        </div>
    </div>
</div>
