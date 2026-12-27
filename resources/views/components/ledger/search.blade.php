@props([
    'hasWorkflowEnabled',
    'orderBy',
    'orderByLabel',
    'useSemanticSearch',
    'defaultSortColumns' => [],
    'search' => '',
    'perPage' => 100,
    'displayLevel' => 1,
    'totalRecordsLoaded' => false,
    'useSynonym' => false,
    'useTechnicalTerm' => false,
    'useScopePartialMatch' => false,
    'orderAsc' => true,
    'filterStatus' => '',
    'filter' => [],
    'recentSearches' => [],
    'savedSearches' => [],
    'popularKeywords' => [],
    'querySuggestions' => [],
    'showSearchSuggestions' => false,
    'activeSavedSearchId' => null,
    'activeSavedSearchName' => '',
])

<div class="mt-15 pb-0 space-y-2"
     x-data="{ open: localStorage.getItem('ledger_search_open') === 'true' }"
     x-init="$watch('open', value => localStorage.setItem('ledger_search_open', value))">
    {{-- Issue #295 バグ2: 以前はこの検索オプション折りたたみパネル（表示レベル等を含む）まで
         index-manager.blade.php 側の `sticky top-16 z-40` コンテナに含めていたため、
         パネルを展開するとスティッキー領域の実高さが500px超まで膨張し、スクロール中は
         z-40 のこの領域が下のパンくず/フォルダ見出しカードを広範囲に覆ってクリックを
         奪っていた（`elementFromPoint()` で実測・再現確認済み）。
         sticky を「常時表示すべき薄い帯」（キーワード入力 + 並び順/表示件数 + オプション
         トグル行）だけに限定し、折りたたみオプション本体は sticky の外（通常フロー）に
         出すことで、パネルを開いていても隠蔽領域を最小限に保つ。
         参照: 内部の設計メモ
         （2.4 節: sticky ヘッダーのスクロール時 occlusion に関する既知の懸念）。

         フォローアップ: この sticky の役割は元々 index-manager.blade.php 側の外側 div が
         担っていたが、二重ラップ（内側 sticky + 外側 sticky）になり外側の実高さが展開時に
         再び膨張していたため、外側 div を撤去してここに一本化した。z-index は Issue #296
         の階層（`docs/development/ui-z-index-hierarchy.md`）に合わせて z-20（検索セクション
         のsticky header）を使う。 --}}
    <div class="sticky top-16 z-20 bg-base-100/80 backdrop-blur-sm px-4 pt-2 pb-2 -mx-4">
    <x-mary-card shadow="sm" class="w-full min-w-0 border border-base-300 bg-base-100 py-0"
                 body-class="p-0">
        <div class="space-y-2 py-2">
            @php
                $currentDisplayLevelLabel = __('ledger.form.display_level_options.' . (int) $displayLevel);
            @endphp
            {{--
                        <div class="relative overflow-hidden rounded-2xl border border-primary/15 bg-linear-to-r from-primary/10 via-base-100 to-secondary/10 px-3 py-1.5">
                            <div class="absolute inset-y-0 left-0 w-1 bg-primary/60"></div>
                            <div class="flex items-center gap-3 pl-2">
                                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-2xl bg-primary/15 text-primary">
                                    <x-mary-icon name="o-magnifying-glass" class="h-4 w-4" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2 text-xs font-semibold uppercase tracking-widest text-primary">
                                        <span>{{ __('ledger.search_view') }}</span>
                                        @if ($useSemanticSearch ?? false)
                                            <x-mary-badge :value="__('ledger.semantic_search')" class="badge-secondary badge-sm" />
                                        @endif
                                    </div>
                                    <h2 class="truncate text-base font-bold leading-tight text-base-content md:text-lg">
                                        {{ __('ledger.search_hero_title') }}
                                    </h2>
                                </div>
                                @if (!empty($search))
                                    <x-mary-badge :value="__('ledger.search_active')" class="badge-primary badge-sm shrink-0" />
                                @endif
                            </div>
                        </div>
            --}}

            <div class="grid grid-cols-1 gap-2.5 lg:grid-cols-[minmax(0,1.3fr)_minmax(19.5rem,19.5rem)] xl:grid-cols-[minmax(0,1.5fr)_minmax(20.5rem,20.5rem)] items-center">
                {{-- TODO(#243-follow-up): ActivityLog は監査証跡として残す必要があるため、履歴削除ボタンは一時非表示。SearchHistoryService::delete() / IndexManager::deleteSearchHistory() は実装済みで、今後「非表示化」または「管理画面からの削除」設計時に再利用予定。 --}}
                {{--
                    ADD-20c Phase 5: ツリーの絞り込みを検索窓へ映す。`window` のイベントで受けるのは、
                    ツリーと検索窓が別の Alpine ルートかつ別の Livewire コンポーネントに属し、
                    スコープを直接跨げないためである。`.window` 修飾子を使うと Alpine が
                    リスナの取り外しまで面倒を見る（morph のたびに手で外す必要がない）。
                --}}
                <x-ledger.search.input />

            <x-ledger.search.sort-per-page :defaultSortColumns="$defaultSortColumns" :orderBy="$orderBy" :orderByLabel="$orderByLabel" :useSemanticSearch="$useSemanticSearch" />
            </div>

            <div class="rounded-2xl border border-base-300 bg-base-200/40">
                <div @click="open = !open" class="flex cursor-pointer select-none items-center justify-between gap-3 px-3 py-1.5 sm:px-4">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-base-100 text-primary shadow-sm">
                            <x-mary-icon name="o-adjustments-horizontal" class="h-4 w-4"/>
                        </span>
                        <div class="min-w-0">
                            <div class="text-sm font-semibold text-base-content">{{ __('ledger.search_options') }}</div>
                            <div :class="open ? 'hidden' : 'block'" class="text-xs text-base-content/60 whitespace-nowrap overflow-hidden text-ellipsis">{{ __('ledger.show_more') }}</div>
                            <div :class="open ? 'block' : 'hidden'" class="text-xs text-base-content/60">{{ __('ledger.show_less') }}</div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs text-base-content/60">
                        @if ($activeSavedSearchId)
                        <div class="badge badge-accent badge-sm tooltip inline-flex items-center gap-1.5 shadow-xs border-none"
                             data-tip="{{ __('ledger.saved_search.applied_tooltip') }}">
                            <x-mary-icon name="o-bookmark" class="h-3.5 w-3.5 text-accent-content/80" />
                            <span class="font-bold text-accent-content truncate max-w-48">
                                {{ $activeSavedSearchName }}
                            </span>
                            <span wire:click="dismissActiveSavedSearch"
                                  class="cursor-pointer text-accent-content/50 hover:text-accent-content ml-0.5">
                                <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                            </span>
                        </div>
                    @endif
                        @php
                            $activeSortLabel = match($orderBy) {
                                'default' => $orderByLabel ?: __('common.default_sort_order'),
                                'composite_score' => __('ledger.scoring.score'),
                                'created_at' => __('common.created_at'),
                                'updated_at' => __('common.updated_at'),
                                'semantic_score' => __('ledger.semantic_score_sort'),
                                default => $orderByLabel ?: $orderBy
                            };
                            $statusEnum = !empty($filterStatus) ? \App\Enums\WorkflowStatus::tryFrom($filterStatus) : null;
                            $workflowStatusLabel = $statusEnum?->label();
                        @endphp
                            <x-mary-badge :value="$activeSortLabel . ': ' . ($orderAsc ? __('ledger.ascending') : __('ledger.descending'))"
                                          :icon="$orderAsc ? 'o-bars-arrow-up' : 'o-bars-arrow-down'"
                                          class="badge-ghost badge-sm hidden sm:inline-flex whitespace-nowrap shadow-xs"/>

                        <div class="tooltip tooltip-bottom" data-tip="{{ __('ledger.form.display_level') }}">
                            <x-mary-badge :value="__('ledger.form.display_level') . ': ' . $currentDisplayLevelLabel"
                                          icon="o-view-columns"
                                          class="badge-info badge-sm hidden sm:inline-flex whitespace-nowrap shadow-xs"/>
                        </div>
                        <div class="tooltip tooltip-bottom" data-tip="{{ __('ledger.semantic_search_requires_query') }}"
                             x-show="$wire.useSemanticSearch" x-cloak>
                            <x-mary-badge :value="__('ledger.semantic_search')"
                                          icon="o-sparkles"
                                          class="badge-secondary badge-sm hidden sm:inline-flex shadow-xs"/>
                        </div>
                        <div class="tooltip tooltip-bottom" data-tip="{{ __('ledger.search_technical_term_hint') }}"
                             x-show="$wire.useTechnicalTerm" x-cloak>
                            <x-mary-badge :value="__('ledger.search_technical_term')"
                                          icon="o-book-open"
                                          class="badge-neutral badge-sm hidden sm:inline-flex shadow-xs"/>
                        </div>
                        <div class="tooltip tooltip-bottom"
                             :data-tip="$wire.useSemanticSearch ? @js(__('ledger.synonym_disabled_in_semantic_search')) : @js(__('ledger.search_synonym_hint'))"
                             x-show="$wire.useSynonym" x-cloak>
                            <x-mary-badge :value="__('ledger.search_synonym')"
                                          icon="o-chat-bubble-left-right"
                                          class="badge-neutral badge-sm hidden sm:inline-flex shadow-xs"/>
                        </div>
                        {{-- 既定から外れたときだけ出す。既定は完全一致であり、入れると範囲が広がる（Issue #419）。 --}}
                        <div class="tooltip tooltip-bottom" data-tip="{{ __('ledger.search_scope_partial_match_hint') }}"
                             x-show="$wire.useScopePartialMatch" x-cloak>
                            <x-mary-badge :value="__('ledger.search_scope_partial_match')"
                                          icon="o-hashtag"
                                          class="badge-neutral badge-sm hidden sm:inline-flex whitespace-nowrap shadow-xs"/>
                        </div>

                        @if (!empty($workflowStatusLabel))
                        <div class="tooltip tooltip-bottom" data-tip="{{ __('ledger.workflow.status.label') }}">
                            <x-mary-badge :value="$workflowStatusLabel"
                                          :icon="$statusEnum?->heroicon() ?? 'o-funnel'"
                                          class="badge-info badge-sm hidden sm:inline-flex shadow-xs"/>
                        </div>
                        @endif
                        <span :class="open ? 'hidden' : 'inline-flex'" class="items-center gap-1 shrink-0">
                            <span class="tooltip tooltip-bottom" data-tip="{{ __('ledger.show_more') }}">
                                <x-mary-icon name="o-chevron-down" />
                            </span>
                        </span>
                        <span :class="open ? 'inline-flex' : 'hidden'" class="items-center gap-1 shrink-0">
                            <span class="tooltip tooltip-bottom" data-tip="{{ __('ledger.show_less') }}">
                                <x-mary-icon name="o-chevron-up" />
                            </span>
                        </span>
                    </div>
                </div>
                <div x-show="open" x-collapse x-cloak>
                    <x-ledger.search.options :displayLevel="$displayLevel" :filter="$filter" :filterStatus="$filterStatus" :search="$search" :useSemanticSearch="$useSemanticSearch" />
                </div>
            </div>
        </div>
    </x-mary-card>
    </div>

    {{-- Issue #295: 保存検索モーダルは index-manager.blade.php 側に移設した。
         このモーダルは、上のスティッキーな要約カード（`sticky top-16 z-20
         backdrop-blur-sm`）の子孫として描画されると、backdrop-filter を持つ
         祖先が position:fixed 子孫の containing block になってしまう
         （CSS仕様）。<x-mary-modal> は `open` 属性トグル方式で描画され
         showModal() の top-layer には乗らないため、そのまま置くと
         daisyUI .modal の position:fixed による中央寄せがスティッキー
         コンテナの範囲内に閉じ込められ、ビューポート全体ではなく検索ブロック内で
         見切れて表示される。IndexManager の直下（backdrop-blur コンテナの外）に
         置くことでこの containing block を回避している。 --}}
</div>
