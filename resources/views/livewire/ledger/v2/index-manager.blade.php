{{-- 台帳リスト再設計の新一覧。シェル（トップバー、レール、ドロワー、一覧の領域）。
     検索バンドは次の段、グリッドは S4、周辺機能は S5。機能対応表の行ごとに足す。 --}}
@php
    $adminAnnouncements = app(\App\Services\AdminAnnouncementService::class)->notificationCenterAnnouncements();
@endphp

<div class="ll-shell relative h-full w-full overflow-hidden" @if ($effectiveShape !== 'auto' && ($ledgerGroups->isNotEmpty() || $recordsPending)) data-has-pager @endif data-density="{{ $density }}" data-colfilter="{{ $columnFilter ? '1' : '0' }}" data-text="{{ $textSize }}" :data-drawer-pinned="$wire.drawerPinned ? '1' : '0'" x-data="{
         sheet: null, railFocus: null, railOpener: null,
         // ページの送り方は画面の配置（幅 1023px 以下はモバイル）で決める（決定 10）。監視はコンポーネントが消えるときに外す。
         mq: null, coarseMq: null,
         syncMode: null, syncShape: null,
         // 別タブの単独画面で保存したとき、現在のページの記録を取り直す（#530 F8 S3）。合図は取り直しの契機だけで、データは載らない。
         stopStored: null,
         init() {
             this.stopStored = window.llLedgerStored ? window.llLedgerStored.listen($wire.tenantId, (m) => $wire.dispatch('ledgerStored', { ledgerId: m.ledgerId, tenantId: m.tenantId })) : null;
             this.mq = window.matchMedia('(max-width: 1023px)');
             this.syncMode = () => { if (this.mq.matches !== ($wire.streamMode === 'load')) $wire.resolveStreamMode(this.mq.matches) };
             // 自動の形は、タッチか、幅 1023px 以下のとき、カード（#518）。窓の幅を変えたときも追従する。
             this.coarseMq = window.matchMedia('(pointer: coarse)');
             this.syncShape = () => { const compact = this.mq.matches || this.coarseMq.matches; if ($wire.pointerCoarse !== null && $wire.pointerCoarse !== compact) $wire.resolveShape(compact) };
             this.mq.addEventListener('change', this.syncShape); this.coarseMq.addEventListener('change', this.syncShape);
             this.syncMode(); this.$watch('$wire.drawerOpen', (open) => { if (open && this.railFocus) { const target = this.railFocus; this.railFocus = null; window.dispatchEvent(new CustomEvent('ll-rail-focus', { detail: { target: target } })); } });
             this.mq.addEventListener('change', this.syncMode);
         },
         destroy() { this.stopStored?.(); this.mq?.removeEventListener('change', this.syncMode); this.mq?.removeEventListener('change', this.syncShape); this.coarseMq?.removeEventListener('change', this.syncShape) },
         // 畳んだレールのアイコン。開閉は画面側で先に切り替え、サーバへは値の同期だけを送る（描き直さない）。
         // 開いているときに押すと閉じる（固定も外す）。開くときは、押したアイコンに縁のある節へ送る合図（railFocus）を残す。
         toggleRail(target, opener) {
             if (this.$wire.drawerOpen) { this.$wire.drawerOpen = false; this.$wire.drawerPinned = false; }
             else { this.$wire.drawerOpen = true; this.railFocus = target; this.railOpener = opener || null; }
             this.$wire.$commit();
         },
         // キーボードの利用者のため、ドロワーを閉じたら、開いたレールのアイコンへフォーカスを返す（#518）。
         // ドロワーは DOM でレールより前にあり、閉じたまま Tab で入れないので、開くときは中へフォーカスを送る（ll-rail-focus）。
         closeDrawerByKey() {
             if (! this.$wire.drawerOpen || this.$wire.drawerPinned) { return; }
             this.$wire.drawerOpen = false; this.$wire.drawerPinned = false; this.$wire.$commit();
             const opener = this.railOpener; this.railOpener = null;
             if (opener && opener.isConnected) { this.$nextTick(() => opener.focus()); }
         },
     }" x-effect="$store.layers.sync('sheet', sheet !== null, () => { sheet = null })">

    {{-- ドロワーの幅（利用者ごと）。:root に置く。JS（ledger-list-v2.js）は <html> へ書く。
         Livewire の morph はルート要素の style 属性を差し替えるため、ルートの style には書かない。
         この <style> はルート div の内側に置く。外に置くと最初の要素が <style> になり、Livewire の wire:id が
         <style> に付いて、本体の .ll-shell がコンポーネントのルートの外へ出る（$wire が効かなくなる）。 --}}
    <style>:root { --ll-drawer-w: {{ (int) $drawerWidth }}px; --ll-rp-w: {{ (int) $readWidth }}px; }</style>

    {{-- トップバー（z-60）。既存のナビを流用する。 --}}
    <x-v2.topbar :nav="['listViewSettings' => true, 'navLedgerActive' => true]" />

    {{-- 検索バンド（z-55）。検索欄、候補、検索範囲、保存した検索は旧一覧と同じ部品と同じ状態（IndexManager 系）を使う。
         期間は既存の検索条件に無いため、機能対応表で要確認のまま残す。 --}}
    <div class="ll-glass ll-m-band absolute inset-x-0 z-[55] border-b border-base-300 px-3 py-2" id="ll-searchband"
         style="top: var(--ll-topbar-h)" x-data="{ optionsOpen: false, colsOpen: false, colsDefine: '', toolsOpen: false }" :class="{ 'is-open': sheet === 'search', 'is-tools-open': toolsOpen }"
         :role="sheet === 'search' ? 'dialog' : null">
        <div class="ll-m-only mb-2 flex items-center gap-2 font-bold">
            <span class="flex-1">{{ __('actions.search') }}</span>
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="sheet = null" aria-label="{{ __('ledger.cancel') }}">
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <div class="min-w-64 grow basis-96">
                <x-ledger.search.input />
            </div>

            {{-- 期間（記録の作成日）。モックの見た目: カレンダー + 「期間」+ 選択値を太字のアクセント色。 --}}
            <label class="select select-sm w-auto shrink-0 whitespace-nowrap">
                <span class="label"><i class="fa-solid fa-calendar"></i> {{ __('ledger.v2_search.period.label') }}</span>
                <select class="font-bold {{ $period !== '' ? 'text-primary' : '' }}" wire:model.live="period">
                    <option value="">{{ __('ledger.v2_search.period.options.none') }}</option>
                    @foreach (\App\Services\Ledger\LedgerListPeriod::OPTIONS as $p)
                        <option value="{{ $p }}">{{ __('ledger.v2_search.period.options.'.$p) }}</option>
                    @endforeach
                </select>
            </label>

            @php
                // 既定と違う検索オプションの数（検索オプションのボタンの印）。期間と検索語は 1 行目と適用中の条件に出ている。
                $optionsChanged = (int) ! $useTechnicalTerm + (int) ! $useSynonym + (int) $useSemanticSearch + (int) $useScopePartialMatch
                    + (int) ($filterStatus !== '') + (int) $mine + (int) (! in_array($orderBy, ['default', 'composite_score'], true)) + (int) (bool) $orderAsc;
            @endphp
            @php
                // いまのページの台帳のどれかで、列を既定から変えているか（hidden か order が空でない）。
                $levelAdjusted = $ledgerGroups->keys()->contains(
                    fn ($id) => ! empty($columnPrefs[$id]['hidden'] ?? []) || ! empty($columnPrefs[$id]['order'] ?? [])
                );
            @endphp

            {{-- 狭い幅（1023px 以下）では、表示 Lv・列の表示・列フィルタ・保存をこのボタンの裏へまとめる（モック v15 の toolsBtn）。 --}}
            <button type="button" class="btn btn-sm shrink-0 whitespace-nowrap ll-tap-secondary ll-tools-btn" data-ll-tools-button aria-controls="ll-searchband"
                    @click="toolsOpen = !toolsOpen" :aria-expanded="toolsOpen" title="{{ __('ledger.column_prefs.tools_title') }}">
                <x-mary-icon name="o-view-columns" class="h-4 w-4" />
                {{ __('ledger.column_prefs.tools') }}
                {{-- 閉じていても列を変えていることが分かるよう、ボタンにも印を出す。 --}}
                @if ($levelAdjusted)
                    <span class="badge badge-warning badge-xs" data-ll-tools-adjusted title="{{ __('ledger.column_prefs.level_adjusted_title') }}">{{ __('ledger.column_prefs.level_adjusted') }}</span>
                @endif
            </button>

            {{-- 表示レベル（列の量）。詳細ページの切り替え（rb-level）と同じ見た目: 外枠 1px、区切り線、選んだものは反転。主の色の塗りは使わない。 --}}
            <div class="ll-seg ll-tool-item shrink-0 whitespace-nowrap" role="group" aria-label="{{ __('ledger.form.display_level') }}"
                 title="{{ __('ledger.column_prefs.level_title') }}" data-ll-level-seg>
                <span class="ll-seg-name">{{ __('ledger.form.display_level') }}</span>
                @foreach ([
                    1 => __('ledger.form.display_level_options.1'),
                    2 => __('ledger.form.display_level_options.2'),
                    3 => __('ledger.form.display_level_options.3'),
                ] as $level => $levelTitle)
                    <button type="button"
                            class="ll-seg-btn ll-tap-secondary {{ (int) $displayLevel === $level ? 'is-active' : '' }}"
                            wire:click="setDisplayLevel({{ $level }})"
                            title="{{ $levelTitle }}"
                            aria-pressed="{{ (int) $displayLevel === $level ? 'true' : 'false' }}">
                        {{ __('ledger.v2_search.level.'.$level) }}
                    </button>
                @endforeach
            </div>

            {{-- 列の表示（モック v15）。台帳が無いときは出さない。開閉は Alpine の状態で持ち、描画で戻らないようにする。 --}}
            @if ($ledgerGroups->isNotEmpty())
                <button type="button" class="btn btn-sm shrink-0 whitespace-nowrap ll-tap-secondary ll-tool-item" data-ll-columns-button
                        @click="colsOpen = !colsOpen" :aria-expanded="colsOpen">
                    <x-mary-icon name="o-view-columns" class="h-4 w-4" />
                    {{ __('ledger.column_prefs.title') }}
                    {{-- 列を初期の並びから変えているときの印。表示レベルを切り替えても、この変更が優先されて列が変わらないことの理由で、戻す操作もこのパネルにある。 --}}
                    @if ($levelAdjusted)
                        <span class="badge badge-warning badge-xs" data-ll-level-adjusted title="{{ __('ledger.column_prefs.level_adjusted_title') }}" aria-label="{{ __('ledger.column_prefs.level_adjusted') }}"></span>
                    @endif
                </button>
            @endif

            <button type="button" class="btn btn-sm shrink-0 whitespace-nowrap ll-tap-secondary" @click="optionsOpen = !optionsOpen"
                    :aria-expanded="optionsOpen">
                <x-mary-icon name="o-adjustments-horizontal" class="h-4 w-4" />
                {{ __('ledger.search_options') }}
                @if ($optionsChanged > 0)
                    <span class="badge badge-primary badge-xs" data-ll-options-changed title="{{ __('ledger.v2_search.options.changed') }}">{{ $optionsChanged }}</span>
                @endif
            </button>

            <button type="button" class="btn btn-sm shrink-0 whitespace-nowrap ll-tap-secondary ll-tool-item"
                    @click="$wire.openSaveSearchModal(document.querySelector('input[type=search]')?.value || '')"
                    @disabled(! ($search !== '' || $filterStatus !== '' || $period !== '' || $mine || ! empty($filter)))>
                <x-mary-icon name="o-bookmark" class="h-4 w-4" />
                {{ __('ledger.saved_search.save_button') }}
            </button>
        </div>

        {{-- 適用中の条件。保存した検索、検索範囲、意味検索、条件のクリア。検索した語のバッジは先頭（モック v15 の .appliedrow 先頭）。 --}}
        <div class="mt-2 flex flex-wrap items-center gap-2">
            @php
                // 検索した語（実際に当てた語。捨てた語は出さない、#484）。データ源は旧一覧と同じ。
                // 検索結果カード（当て方・ヒット数・範囲の内訳）は要らないため消し、語バッジだけをここへ移した（#514、2026-10-06 の回答）。
                $lexemes = \App\Services\Ledger\SearchContext::flattenSearchTerms($keywords ?? [], $nounTerms ?? []);
            @endphp
            {{-- 検索語が辞書に落ちた（語バッジが無い）ときは、打った語そのものを 1 バッジで出す。 --}}
            @if ($search !== '' && empty($lexemes))
                <span class="badge badge-ghost ll-tag badge-sm gap-1"><x-mary-icon name="o-magnifying-glass" class="h-3 w-3" />{{ __('ledger.v2_search.terms') }}: <b>{{ $search }}</b></span>
            @endif
            @foreach ($lexemes as $keyword)
                <span class="badge badge-ghost ll-tag badge-sm gap-1.5" data-ll-lexeme>
                    <span class="font-bold">{{ $keyword }}</span>
                    @if (! empty($synonyms[$keyword]))
                        <span class="tooltip tooltip-bottom" data-tip="{{ implode(' / ', $synonyms[$keyword]) }}" data-ll-synonyms>
                            <i class="fas fa-layer-group text-[10px] opacity-70"></i>
                        </span>
                    @endif
                </span>
            @endforeach
            @if ($activeSavedSearchId)
                <div class="badge badge-accent badge-sm tooltip gap-1.5 border-none shadow-xs" data-tip="{{ __('ledger.saved_search.applied_tooltip') }}">
                    <x-mary-icon name="o-bookmark" class="h-3.5 w-3.5" />
                    <span class="max-w-48 truncate font-bold">{{ $activeSavedSearchName }}</span>
                    <button type="button" wire:click="dismissActiveSavedSearch" class="ml-0.5 opacity-70 hover:opacity-100"
                            aria-label="{{ __('ledger.cancel') }}">
                        <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                    </button>
                </div>
            @endif
            @if ($filterStatus !== '' && ($appliedStatus = \App\Enums\WorkflowStatus::tryFrom($filterStatus)))
                {{-- 適用中のステータス（モック v15 の #statusApplied）。× で外す。 --}}
                <span class="badge ll-chip badge-sm gap-1" data-ll-mark="filterStatus" data-ll-mark-when="set" data-ll-mark-sample="draft" data-ll-status-applied>
                    <x-mary-icon name="o-funnel" class="h-3 w-3" /> {{ $appliedStatus->label() }}
                    <button type="button" wire:click="$set('filterStatus', '')" class="ml-0.5 opacity-70 hover:opacity-100"
                            aria-label="{{ __('ledger.status_chip.clear', ['status' => $appliedStatus->label()]) }}">
                        <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                    </button>
                </span>
            @endif
            @if ($period !== '')
                {{-- 適用中の期間。× で指定なしに戻す。 --}}
                <span class="badge ll-chip badge-sm gap-1" data-ll-period-applied>
                    <i class="fa-solid fa-calendar text-[10px]"></i> {{ __('ledger.v2_search.period.options.'.$period) }}
                    <button type="button" wire:click="$set('period', '')" class="ml-0.5 opacity-70 hover:opacity-100"
                            aria-label="{{ __('ledger.v2_search.period.clear', ['period' => __('ledger.v2_search.period.options.'.$period)]) }}">
                        <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                    </button>
                </span>
            @endif
            {{-- 適用中の「自分の」。× で外す。表示は $wire.mine に合わせて即時に切り替え、往復を待たない。 --}}
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="mine" data-ll-mark-when="on" data-ll-mine-applied x-show="$wire.mine" x-cloak @if (! $mine) style="display: none" @endif>
                <x-mary-icon name="o-user" class="h-3 w-3" /> {{ __('ledger.v2_search.mine.label') }}
                <button type="button" wire:click="$set('mine', false)" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.mine.clear') }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            @include('livewire.ledger.partials.search-scope-active', ['scopeActiveTokens' => $scopeActiveTokens])
            {{-- 検索の方法のうち、オンのものだけを適用中の印として出す。オフにすると消える（操作は検索オプションのカード）。
                 表示は $wire の値に合わせて即時に切り替え、往復を待たない。× でオフにする。 --}}
            @if (config('rag.enabled', false))
                <span class="badge ll-chip badge-sm gap-1" data-ll-mark="useSemanticSearch" data-ll-mark-when="on" data-ll-chip="semantic" x-show="$wire.useSemanticSearch" x-cloak
                      @if (! $useSemanticSearch) style="display: none" @endif
                      title="{{ __('ledger.v2_search.chip_semantic_title') }}">
                    {{-- 帯の凡例は意味検索オンのときだけ。オフの帯は総合スコアの info 色で、この凡例と意味が違う。 --}}
                    @if ($useSemanticSearch)
                        <span class="ll-semlegend" aria-hidden="true"><i></i><i></i><i></i></span>
                    @endif
                    <x-mary-icon name="o-sparkles" class="h-3 w-3" /> {{ __('ledger.v2_search.method_semantic') }}
                    {{-- 帯の濃さの意味は、ボタンの名前と分けて読み上げに渡す。 --}}
                    @if ($useSemanticSearch)
                        <span class="sr-only">{{ __('ledger.v2_search.chip_semantic_title') }}</span>
                    @endif
                    <button type="button" wire:click="$set('useSemanticSearch', false)" class="ml-0.5 opacity-70 hover:opacity-100"
                            aria-label="{{ __('ledger.v2_search.method_clear', ['method' => __('ledger.v2_search.method_semantic')]) }}">
                        <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                    </button>
                </span>
            @endif
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="useTechnicalTerm" data-ll-mark-when="on" data-ll-chip="technical" x-show="$wire.useTechnicalTerm" x-cloak
                  @if (! $useTechnicalTerm) style="display: none" @endif
                  title="{{ __('ledger.search_technical_term_hint') }}">
                <x-mary-icon name="o-book-open" class="h-3 w-3" /> {{ __('ledger.v2_search.method_technical') }}
                <button type="button" wire:click="$set('useTechnicalTerm', false)" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.method_clear', ['method' => __('ledger.v2_search.method_technical')]) }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            {{-- 並び替えが既定と違うとき。既定は「スコア」（台帳に既定の並びがあるときは「既定の並び」）。 --}}
            @php
                $sortIsDefault = in_array($orderBy, ['default', 'composite_score'], true);
                $sortLabels = [
                    'composite_score' => __('ledger.scoring.score'),
                    'created_at' => __('common.created_at'),
                    'updated_at' => __('common.updated_at'),
                    'semantic_score' => __('ledger.semantic_score_sort'),
                ];
                $sortLabels[$orderBy] = $sortLabels[$orderBy] ?? ($orderByLabel !== '' ? $orderByLabel : $orderBy);
            @endphp
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="orderBy" data-ll-mark-when="set" data-ll-mark-sample="created_at"
                  x-data="{ labels: @js($sortLabels) }"
                  x-show="! ['default', 'composite_score'].includes($wire.orderBy)" x-cloak
                  @if ($sortIsDefault) style="display: none" @endif>
                <x-mary-icon name="o-arrows-up-down" class="h-3 w-3" />
                {{ __('ledger.sort_by') }}: <span x-text="labels[$wire.orderBy] ?? $wire.orderBy">{{ $sortLabels[$orderBy] }}</span>
                <button type="button" wire:click="$set('orderBy', '{{ ! empty($defaultSortColumns) ? 'default' : 'composite_score' }}')" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.sort_clear') }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="orderAsc" data-ll-mark-when="on" x-show="$wire.orderAsc" x-cloak
                  @if (! $orderAsc) style="display: none" @endif>
                <x-mary-icon name="o-bars-arrow-up" class="h-3 w-3" /> {{ __('ledger.v2_search.sort_asc') }}
                <button type="button" wire:click="$set('orderAsc', false)" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.sort_asc_clear') }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            {{-- 既定と違う検索の方法も、効いている間だけ印を出す。部分一致は # の絞り込みに効く（既定はオフ）。
                 同義語は既定がオンで、オフの印を出す。意味検索のときは同義語が使えないので出さない。 --}}
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="useScopePartialMatch" data-ll-mark-when="on" data-ll-chip="partial" x-show="$wire.useScopePartialMatch" x-cloak
                  @if (! $useScopePartialMatch) style="display: none" @endif
                  title="{{ __('ledger.search_scope_partial_match_hint') }}">
                <x-mary-icon name="o-hashtag" class="h-3 w-3" /> {{ __('ledger.v2_search.method_partial') }}
                <button type="button" wire:click="$set('useScopePartialMatch', false)" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.method_clear', ['method' => __('ledger.v2_search.method_partial')]) }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            <span class="badge ll-chip badge-sm gap-1" data-ll-mark="useSynonym" data-ll-mark-when="off" data-ll-chip="synonym-off" x-show="! $wire.useSynonym && ! $wire.useSemanticSearch" x-cloak
                  @if ($useSynonym || $useSemanticSearch) style="display: none" @endif
                  title="{{ __('ledger.search_synonym_hint') }}">
                <x-mary-icon name="o-chat-bubble-left-right" class="h-3 w-3" /> {{ __('ledger.v2_search.method_synonym_off') }}
                <button type="button" wire:click="$set('useSynonym', true)" class="ml-0.5 opacity-70 hover:opacity-100"
                        aria-label="{{ __('ledger.v2_search.method_synonym_restore') }}">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                </button>
            </span>
            @if ($search !== '' || $filterStatus !== '' || $period !== '' || $mine || ! $sortIsDefault || $orderAsc || ! empty($filter) || ! empty($scopeActiveTokens))
                <button type="button" class="btn btn-ghost btn-xs" wire:click="clearAllConditions">
                    <x-mary-icon name="o-x-mark" class="h-3 w-3" /> {{ __('ledger.search_scope.clear_all') }}
                </button>
            @endif
        </div>
        @if ($mine && $mineWordSearch !== null && $mineWordSearch === $search)
            <p class="mt-2 flex items-center gap-1 text-xs text-base-content/70" role="status" data-ll-mine-word><x-mary-icon name="o-information-circle" class="h-3.5 w-3.5 flex-none" />{{ __('ledger.v2_search.mine.from_word') }}</p>
        @endif

        @if (! empty($scopeCandidateGroups))
            @include('livewire.ledger.partials.search-scope-facets')
        @else
            {{-- 台帳が 1 つのときは、同じ件数が台帳ヘッダとページャに出るので、ここでは出さない。 --}}
            @if ($ledgerGroups->count() !== 1)
                <div class="mt-2">
                    @include('livewire.ledger.partials.record-count-badge', ['totalRecords' => $totalRecords, 'totalRecordsLoaded' => $totalRecordsLoaded])
                </div>
            @endif
        @endif

        {{-- 列の表示パネル。検索バンドの下へ開く。台帳ごとの一覧をサーバで描き、x-show で切り替える（往復なし）。 --}}
        @if ($ledgerGroups->isNotEmpty())
            <div x-show="colsOpen" x-collapse.duration.200ms x-cloak data-ll-columns-panel
                 data-first-define="{{ $ledgerGroups->keys()->first() }}"
                 x-effect="if (! $el.querySelector('[data-cols-define=\'' + colsDefine + '\']')) colsDefine = $el.dataset.firstDefine"
                 class="mt-2 space-y-2 rounded-box border border-base-300 bg-base-100 p-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold">{{ __('ledger.column_prefs.panel_title') }}</span>
                    <label class="flex items-center gap-1 whitespace-nowrap text-sm">
                        <span class="shrink-0 text-base-content/60">{{ __('ledger.column_prefs.target') }}</span>
                        <select class="select select-sm max-w-64" x-model="colsDefine">
                            @foreach ($ledgerGroups as $colsDefineId => $unused)
                                <option value="{{ $colsDefineId }}">{{ $defineRecordsById[$colsDefineId]->title ?? ('#'.$colsDefineId) }}</option>
                            @endforeach
                        </select>
                    </label>
                    @foreach ($ledgerGroups as $colsDefineId => $unused)
                        <button type="button" class="btn btn-ghost btn-sm" x-show="colsDefine === '{{ $colsDefineId }}'"
                                wire:click="resetColumns({{ $colsDefineId }})">{{ __('ledger.column_prefs.reset_default') }}</button>
                    @endforeach
                </div>
                <p class="text-xs text-base-content/60">{{ __('ledger.column_prefs.note') }}</p>
                @foreach ($ledgerGroups as $colsDefineId => $unused)
                    <div data-cols-define="{{ $colsDefineId }}" x-show="colsDefine === '{{ $colsDefineId }}'" wire:key="ll-cols-{{ $colsDefineId }}">
                        <x-ledger-v2.column-list :defineId="$colsDefineId" :allColumns="$allColumns[$colsDefineId] ?? collect()"
                                                 :columnPref="$columnPrefs[$colsDefineId] ?? []" />
                    </div>
                @endforeach
            </div>
        @endif

        {{-- 検索オプション。バンドの下へ開く。開いたあいだ、操作中の面として不透明にする。 --}}
        <div x-show="optionsOpen" x-collapse.duration.200ms x-cloak class="mt-2 space-y-2 rounded-box border border-base-300 bg-base-100 p-2">
            <x-ledger-v2.search-options :defaultSortColumns="$defaultSortColumns" :orderBy="$orderBy" :orderByLabel="$orderByLabel"
                                        :filterStatus="$filterStatus" :useSemanticSearch="$useSemanticSearch" />
        </div>
    </div>

    {{-- 一覧の領域。検索バンドの下から画面の下端まで。 --}}
    {{-- レールのホバー展開はしない。モックはアイコンを押して開き、ホバーでは説明だけ出す。
         ドロワーの開閉（$drawerOpen）はアイコンの操作で変える。 --}}
    <div class="ll-m-stage absolute inset-x-0 bottom-0" style="top: var(--ll-chrome-h)">

        {{-- 畳んだレール（z-50）。各アイコンを押すとドロワーを開く（モックの data-openrail。ホバーでは開かない）。 --}}
        <aside class="ll-glass ll-m-rail absolute bottom-0 left-0 top-0 z-[50] border-r border-base-300"
               style="width: var(--ll-rail-w)">
            <div class="flex flex-col items-center gap-3 py-3">
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-right"
                        @click="toggleRail('current', $el)"  data-tip="{{ __('ledger.v2_tree.current_location') }}: {{ $this->currentFolder?->title }}" aria-label="{{ __('ledger.v2_tree.current_location') }}" :aria-expanded="$wire.drawerOpen ? 'true' : 'false'">
                    <x-mary-icon name="o-folder-open" class="h-5 w-5" />
                </button>
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-right"
                        @click="toggleRail('scope', $el)"  data-tip="{{ __('ledger.v2_tree.scope_label') }}"
                        aria-label="{{ __('ledger.v2_tree.scope_label') }}">
                    <x-mary-icon name="o-funnel" class="h-5 w-5" />
                    @if ($railScope !== null)
                        <span class="ll-rail-cnt" aria-hidden="true">{{ $railScope['included'] }}/{{ $railScope['total'] }}</span>
                    @endif
                </button>
                {{-- お気に入りが無いときは不活性（押しても行き先が無い）。あるときは件数を印で出す。 --}}
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-right {{ $railFavoritesCount === 0 ? 'opacity-40' : '' }}"
                        @if ($railFavoritesCount > 0) @click="toggleRail('favorites', $el)" @else aria-disabled="true" @endif
                         data-tip="{{ $railFavoritesCount > 0 ? __('ledger.v2_tree.favorites_nav') : __('ledger.v2_tree.favorites_none') }}"
                        aria-label="{{ __('ledger.v2_tree.favorites_nav') }}">
                    <x-mary-icon name="o-star" class="h-5 w-5" />
                    @if ($railFavoritesCount > 0)
                        <span class="ll-rail-cnt" aria-hidden="true">{{ $railFavoritesCount }}</span>
                    @endif
                </button>
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-right"
                        @click="toggleRail('search', $el)"
                         data-tip="{{ __('ledger.v2_tree.search_nav') }}"
                        aria-label="{{ __('ledger.v2_tree.search_nav') }}">
                    <x-mary-icon name="o-magnifying-glass" class="h-5 w-5" />
                </button>
            </div>
        </aside>

        {{-- フォルダのドロワー（z-70）。一覧へ重ねて開く。ツリーは新一覧専用の部品（#514）。
             ドロワーは常に DOM に置き、開閉は表示だけで切り替える（ツリーの状態を保つため）。
             幅は利用者ごとに保存し（--ll-drawer-w）、右端のつまみで変える（#514）。 --}}
        <aside class="ll-glass ll-m-drawer absolute bottom-0 left-0 top-0 z-[70] border-r border-base-300 shadow-xl"
               x-show="$wire.drawerOpen" @if (! $drawerOpen) style="display: none" @endif
               x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-slide-from" x-transition:enter-end="ll-anim-slide-to"
               x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-slide-to" x-transition:leave-end="ll-anim-slide-from"
               id="ll-folder-drawer" role="complementary"
               x-effect="$store.layers.sync('folder-drawer', $wire.drawerOpen && ! $wire.drawerPinned, () => closeDrawerByKey())"
               aria-label="{{ __('ledger.v2_tree.title') }}" data-ll-drawer>
            <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
                <span class="text-sm font-bold">{{ __('ledger.v2_tree.title') }}</span>
                <span class="flex-1" data-gap-ok="固定と閉じるは見出しの右端"></span>
                {{-- すべてたたむ（モックの #collapseAll）。ツリーの開閉は端末の状態なので、イベントでツリーへ伝える。 --}}
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-bottom"
                        @click="$dispatch('ll-tree-collapse-all')" data-tip="{{ __('ledger.v2_tree.collapse_all') }}"
                        aria-label="{{ __('ledger.v2_tree.collapse_all') }}" data-ll-tree-collapse-all>
                    <i class="fas fa-angles-up" aria-hidden="true"></i>
                </button>
                {{-- 固定は画面側で先に切り替え、サーバの往復を待たずに一覧を寄せる（$commit で状態を送る）。
                     見た目（色、アイコン、aria）も $wire を読み、往復の前後で食い違わないようにする。 --}}
                <button type="button"
                        class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" :class="{ 'text-primary': $wire.drawerPinned }"
                        @click="$wire.drawerPinned = ! $wire.drawerPinned; if ($wire.drawerPinned) { $wire.drawerOpen = true } $wire.$commit()"
                        :aria-pressed="$wire.drawerPinned ? 'true' : 'false'"
                        :title="$wire.drawerPinned ? @js(__('ledger.v2_tree.unpin')) : @js(__('ledger.v2_tree.pin'))"
                        :aria-label="$wire.drawerPinned ? @js(__('ledger.v2_tree.unpin')) : @js(__('ledger.v2_tree.pin'))"
                        data-ll-drawer-pin>
                    {{-- 画鋲（モックの #i-pin）。固定中はまっすぐ、解除中は傾ける。 --}}
                    <i class="fas fa-thumbtack text-base transition-transform" :class="{ '-rotate-45 opacity-70': ! $wire.drawerPinned }" aria-hidden="true"></i>
                </button>
                {{-- × は閉じるだけ。画面側で先に閉じ、closeDrawer で送る。toggleDrawer は開く側にも倒れるので使わない。 --}}
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                        @click="$wire.drawerOpen = false; $wire.drawerPinned = false; const opener = railOpener; railOpener = null; if (opener && opener.isConnected) { $nextTick(() => opener.focus()) }" wire:click="closeDrawer" aria-label="{{ __('ledger.v2_tree.close') }}" data-ll-drawer-close>
                    <x-mary-icon name="o-x-mark" class="h-5 w-5" />
                </button>
            </div>
            <div class="h-[calc(100%-3rem)] w-full min-w-0 overflow-y-auto">
                <livewire:ledger.v2.folder-tree
                    :current-folder-id="$currentFolderId"
                    :selected-ledger-define-ids="$selectedLedgerDefineIds"
                    :selected-folder-ids="$selectedFolderIds"
                    wire:key="folder-tree-v2-{{ $folderTreeVersion }}" />
            </div>
            {{-- 幅のつまみ。ドラッグで --ll-drawer-w を変え、離したら setDrawerWidth で保存する。 --}}
            <span class="ll-drawer-resize" data-ll-drawer-resize data-ll-resize data-ll-resize-var="--ll-drawer-w" data-ll-resize-target="[data-ll-drawer]"
                  data-ll-resize-edge="right" data-ll-resize-save="setDrawerWidth"
                  data-ll-resize-min="{{ \App\Services\Ledger\LedgerListPreferences::DRAWER_WIDTH_MIN }}" data-ll-resize-max="{{ \App\Services\Ledger\LedgerListPreferences::DRAWER_WIDTH_MAX }}"
                  role="separator" aria-orientation="vertical" tabindex="0"
                  aria-valuemin="{{ \App\Services\Ledger\LedgerListPreferences::DRAWER_WIDTH_MIN }}" aria-valuemax="{{ \App\Services\Ledger\LedgerListPreferences::DRAWER_WIDTH_MAX }}" aria-valuenow="{{ (int) $drawerWidth }}"
                  aria-label="{{ __('ledger.v2_grid.drawer_resize') }}"></span>
        </aside>

        {{-- 一覧（ステージ）。グリッドは S4。いまはシェルの確認用に、選択中のフォルダと台帳を示す。 --}}
        <main class="ll-m-main absolute bottom-0 right-0 top-0 overflow-auto" style="left: var(--ll-rail-w)">
            @if (! empty($adminAnnouncements))
                <x-admin.announcement-stack
                    :announcements="$adminAnnouncements"
                    :banner-sync-offset="true"
                    :banner-respect-dismissed="true"
                    :banner-dismissible="true"
                    banner-container-class="m-0" />
            @endif

            {{-- 機密区分は、台帳ヘッダごとのチップに出す（モック v15、旧一覧の画面右上のスタンプは新一覧では出さない）。 --}}

            {{-- フォルダの帯（モック v15 の .folderstrip、#514 §5-24）。今いるフォルダ、対象 n/m 台帳、外している台帳、すべて含める。
                 ドロワーが開いている間は、ドロワーが同じ情報を出すので隠す。旧一覧のパンくずは、新一覧では置き換える。 --}}
            @php
                $stripPath = collect($breadcrumbs)->pluck('title')->filter(fn ($t) => $t !== null && $t !== '' && $t !== '/')->implode(' › ');
            @endphp
            <nav class="ll-folderstrip" data-ll-folderstrip aria-label="{{ __('ledger.v2_tree.strip_label') }}"
                 x-show="! $wire.drawerOpen" @if ($drawerOpen) style="display: none" @endif>
                <button type="button" class="ll-chipnav" @click="toggleRail('current', $el)" title="{{ __('ledger.v2_tree.strip_location_title') }}" data-ll-strip-location>
                    <x-mary-icon name="o-folder-open" class="h-3.5 w-3.5" />
                    <span class="truncate">{{ $stripPath !== '' ? $stripPath : __('ledger.folder.root') }}</span>
                </button>
                {{-- 今いるフォルダーのメニュー（#576 X12、モック v13 の「今いるフォルダーのチップ」）。メニューは帯（sticky）を基準に置く。チップを基準にすると 375px で右へはみ出す。開いている間は帯を台帳の見出しより前に出す。設定と作成の入口をここに集める。
                     行き先はどれも同じ画面の上のシート、ダイアログ、モーダルで、押した人の権限は開く操作でもう一度検査する。 --}}
                @php
                    $menuFolder = ! empty($currentFolderId) ? \App\Models\Folder::query()->find($currentFolderId) : null;
                    $menuTenant = tenant()->getTenantKey();
                    $menuUser = auth()->user();
                    $menuCanEdit = $menuFolder && \Illuminate\Support\Facades\Gate::allows('update', $menuFolder);
                    $menuCanCreateFolder = $menuFolder && \Illuminate\Support\Facades\Gate::allows('create', [\App\Models\Folder::class, $menuFolder]);
                    $menuCanCreateDefine = $menuFolder && $canCreateDefineHere;
                    $menuTitle = $menuFolder ? ($menuFolder->isRoot() ? __('ledger.folder.root') : (string) $menuFolder->title) : '';
                @endphp
                @if ($menuFolder)
                    <div x-data="llMenuButton" x-effect="$el.closest('.ll-folderstrip').style.zIndex = open ? 60 : ''" @click.outside="hide(false)" @click="onItemClick($event)">
                        <button type="button" x-ref="btn" class="ll-chipnav" @click="toggle()" @keydown="onButtonKey($event)" :aria-expanded="open" aria-haspopup="menu" data-ll-strip-menu
                                title="{{ __('ledger.v2_tree.strip_menu_title') }}">
                            <x-mary-icon name="o-ellipsis-horizontal-circle" class="h-3.5 w-3.5" />
                            {{ __('ledger.v2_tree.strip_menu') }}
                            <x-mary-icon name="o-chevron-down" class="h-3 w-3" />
                        </button>
                        <ul class="menu absolute left-3 top-full z-40 -mt-1 w-72 max-w-[calc(100vw-1.5rem)] rounded-box border border-base-300 bg-base-100 p-1 shadow" role="menu"
                            x-ref="list" @keydown="onListKey($event)" x-show="open" x-cloak style="display: none" data-ll-strip-menu-list>
                            <li class="menu-title">{{ __('ledger.v2_tree.strip_menu_heading', ['name' => $menuTitle]) }}</li>
                            @if ($menuCanEdit)
                                <li role="none"><a role="menuitem" data-ll-menu-item data-ll-menu="folder-setting" href="{{ route('folder.edit', ['tenant' => $menuTenant, 'folder' => $menuFolder->id]) }}"
                                       wire:click.prevent="openFolderSheet({{ $menuFolder->id }})">
                                    <x-mary-icon name="o-cog-6-tooth" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_folder_setting') }}</a></li>
                            @endif
                            <li role="none"><button type="button" role="menuitem" data-ll-menu-item data-ll-menu="folder-access"
                                    wire:click="openPermissionModal('Folder', {{ $menuFolder->id }}, @js($menuTitle))">
                                <x-mary-icon name="o-shield-check" class="h-4 w-4" /> {{ __('ledger.access_and_permissions.title') }}</button></li>
                            <li role="none"><button type="button" role="menuitem" data-ll-menu-item data-ll-menu="folder-activity"
                                    wire:click="openActivityModal('Folder', {{ $menuFolder->id }}, @js($menuTitle))">
                                <x-mary-icon name="o-clock" class="h-4 w-4" /> {{ __('ledger.activity.title') }}</button></li>
                            @if ($menuCanCreateFolder || $menuCanCreateDefine)
                                <li class="menu-title">{{ __('ledger.v2_tree.menu_create_heading') }}</li>
                            @endif
                            @if ($menuCanCreateFolder)
                                <li role="none"><a role="menuitem" data-ll-menu-item data-ll-menu="folder-create" href="{{ route('folder.create', ['tenant' => $menuTenant, 'parentId' => $menuFolder->id]) }}"
                                       wire:click.prevent="openFolderSheet(null, {{ $menuFolder->id }})">
                                    <x-mary-icon name="o-folder-plus" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_create_folder') }}</a></li>
                            @endif
                            @if ($menuCanCreateDefine)
                                <li role="none"><a role="menuitem" data-ll-menu-item data-ll-menu="define-create" href="{{ route('ledgerDefine.createWithFolderId', ['tenant' => $menuTenant, 'folderId' => $menuFolder->id]) }}"
                                       wire:click.prevent="openDefineCreate(false)">
                                    <x-mary-icon name="o-document-plus" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_create_define') }}</a></li>
                                {{-- X10 の入口 1。copy=1 の URL は、ダイアログが開けないときの戻り道 --}}
                                <li role="none"><a role="menuitem" data-ll-menu-item data-ll-menu="define-copy" data-ll-strip-copy-define
                                       href="{{ route('ledgerDefine.createWithFolderId', ['tenant' => $menuTenant, 'folderId' => $menuFolder->id, 'copy' => 1]) }}"
                                       wire:click.prevent="openDefineCreate(true)">
                                    <x-mary-icon name="o-document-duplicate" class="h-4 w-4" /> {{ __('ledger.define_v2.create.entry_pick') }}</a></li>
                            @endif
                        </ul>
                    </div>
                @endif
                @if ($railScope !== null)
                    <button type="button" class="ll-chipnav" @click="toggleRail('scope', $el)" title="{{ __('ledger.v2_tree.strip_scope_title') }}" data-ll-strip-scope>
                        <x-mary-icon name="o-funnel" class="h-3.5 w-3.5" />
                        {{ __('ledger.v2_tree.scope_label') }} <b class="font-mono">{{ $railScope['included'] }}/{{ $railScope['total'] }}</b> {{ __('ledger.v2_tree.scope_unit') }}
                    </button>
                    @if (! empty($railScope['excluded']))
                        <span class="ll-strip-lbl" title="{{ implode('、', $railScope['excluded']) }}" data-ll-strip-excluded>
                            <x-mary-icon name="o-eye-slash" class="h-3.5 w-3.5" />
                            {{ __('ledger.v2_tree.strip_excluded', ['name' => $railScope['excluded'][0]]) }}@if (count($railScope['excluded']) > 1) <x-v2.count native :label="__('ledger.v2_tree.strip_excluded_more', ['count' => count($railScope['excluded']) - 1])">+{{ count($railScope['excluded']) - 1 }}</x-v2.count>@endif
                        </span>
                        <button type="button" class="ll-chipnav" wire:click="selectAllInCurrentFolder" title="{{ __('ledger.v2_tree.scope_all_title') }}" data-ll-strip-all>
                            <x-mary-icon name="o-arrow-path" class="h-3.5 w-3.5" /> {{ __('ledger.v2_tree.strip_include_all') }}
                        </button>
                    @endif
                @endif
            </nav>

            @include('livewire.ledger.v2.partials.records', ['fileMode' => $fileMode])
        </main>

        {{-- ページャ（デスクトップ）。一覧の上に浮く（z-41。レールとドロワーより下）。 --}}
        @if ($effectiveShape !== 'auto' && ($ledgerGroups->isNotEmpty() || $recordsPending))
            <x-ledger-v2.pager :paginator="$ledgerPage->records"
                               :total="(int) $totalRecords"
                               :totalLoaded="$totalRecordsLoaded"
                               :lastPage="$this->lastPage()"
                               :defineHits="array_map(fn ($c) => (int) $c['hits'], $listDefineCounts)"
                               :foldedIds="array_keys(array_filter($listDefineCounts, fn ($c, $id) => (bool) ($columnPrefs[$id]['folded'] ?? false), ARRAY_FILTER_USE_BOTH))" />
        @endif
    </div>

    {{-- 下部の操作バー（z-80。モバイルだけ）。検索はバンド、フォルダはドロワーを、下から開く。
         押す対象は二次操作の下限（44px）に追従する。セーフエリアで下端が隠れない（ledger-list-v2.css）。 --}}
    <footer class="ll-m-only ll-foot ll-m-foot flex-col" id="ll-foot">
        @if ($streamMode === 'load' && $effectiveShape !== 'auto' && ($ledgerGroups->isNotEmpty() || $recordsPending))
            {{-- 下部の件数の帯（モック v15 の .foot の 1 段目）。台帳数とたたみ中はページャと同じく $wire から数える。 --}}
            <div class="ll-foot-meta" data-ll-foot-meta
                 x-data="{
                     get ids() { return Object.keys($wire.listDefineCounts || {}) },
                     isFolded(id) { return !! ($wire.columnPrefs?.[id]?.folded) },
                     get shown() { return this.ids.filter(id => ! this.isFolded(id)).length },
                     get foldedIds() { return this.ids.filter(id => this.isFolded(id)) },
                     get foldedRows() { return this.foldedIds.reduce((sum, id) => sum + ($wire.listDefineCounts[id]?.hits || 0), 0) },
                 }">
                <span class="badge border-base-300 bg-base-300 text-base-content ll-tag badge-sm gap-1 font-mono tabular-nums" data-ll-count
                      :title="@js(__('ledger.pager.defines', ['count' => '__N__'])).replace('__N__', shown)">
                    <x-mary-icon name="o-book-open" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span aria-hidden="true" x-text="shown"></span>
                    <span class="sr-only" x-text="@js(__('ledger.pager.defines', ['count' => '__N__'])).replace('__N__', shown)"></span>
                </span>
                <x-v2.count icon="o-document-text" :label="__('ledger.stream.total', ['total' => number_format((int) $totalRecords)])">{{ number_format((int) $totalRecords) }}</x-v2.count>
                <button type="button" class="btn btn-ghost btn-xs gap-1 text-base-content/70" x-show="foldedIds.length > 0" x-cloak
                        @click="foldedIds.forEach(id => $dispatch('ll-unfold', { id: Number(id) }))"
                        :title="@js(__('ledger.pager.folded', ['count' => '__N__', 'rows' => '__R__'])).replace('__N__', foldedIds.length).replace('__R__', foldedRows)">
                    <x-mary-icon name="o-bars-3" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ __('ledger.pager.folded_action') }}
                    <span class="badge border-base-300 bg-base-300 text-base-content ll-tag badge-sm font-mono tabular-nums" x-text="foldedRows"></span>
                </button>
                <x-v2.count icon="o-document-text" :label="__('ledger.stream.showing', ['loaded' => number_format(min((int) $totalRecords, $this->loadedCount())), 'total' => number_format((int) $totalRecords)])">{{ number_format(min((int) $totalRecords, $this->loadedCount())) }}/{{ number_format((int) $totalRecords) }}</x-v2.count>
            </div>
        @endif
        <nav class="ll-foot-nav" role="navigation" aria-label="{{ __('ledger.records_title') }}">
            <button type="button" aria-label="{{ __('actions.search') }}" title="{{ __('actions.search') }}"
                    @click="sheet = sheet === 'search' ? null : 'search'" :aria-expanded="sheet === 'search'">
                <x-mary-icon name="o-magnifying-glass" class="h-5 w-5" />
            </button>
            <button type="button" aria-label="{{ __('ledger.navigation.open_folder_tree') }}" title="{{ __('ledger.navigation.open_folder_tree') }}"
                    @click="sheet = null; toggleRail('current', $el)" :aria-expanded="$wire.drawerOpen ? 'true' : 'false'">
                <x-mary-icon name="o-folder-open" class="h-5 w-5" />
            </button>
            <button type="button" aria-label="{{ __('ledger.search_options') }}" title="{{ __('ledger.search_options') }}"
                    @click="sheet = 'search'">
                <x-mary-icon name="o-adjustments-horizontal" class="h-5 w-5" />
            </button>
            <button type="button" aria-label="{{ __('ledger.v2_more.title') }}" title="{{ __('ledger.v2_more.title') }}"
                    @click="sheet = sheet === 'more' ? null : 'more'" :aria-expanded="sheet === 'more'" data-ll-more-button>
                <x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5" />
            </button>
        </nav>
    </footer>

    {{-- 「その他」のシート（モバイル、モック v15 の下部バーの「その他」、#514 §5-24）。下から出る面で、トリガーの位置と揃える。
         QR・リンク共有と、見やすさ、一覧の表示設定（利用者メニューと同じ設定）を、親指の届く範囲に置く。 --}}
    <div class="ll-glass ll-m-more" x-show="sheet === 'more'" x-cloak data-ll-more-sheet
         x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-sheet-from" x-transition:enter-end="ll-anim-slide-to"
         x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-slide-to" x-transition:leave-end="ll-anim-sheet-from"
         x-trap="sheet === 'more'" role="dialog" aria-modal="true" aria-labelledby="ll-more-title">
        <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
            <span id="ll-more-title" class="flex-1 font-bold">{{ __('ledger.v2_more.title') }}</span>
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="sheet = null" aria-label="{{ __('ledger.cancel') }}">
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
        </div>
        <ul class="menu w-full p-2">
            <li x-data="{ qrLoading: false }" @page-qr-code-url-synced.window="qrLoading = false">
                <button type="button" class="ll-tap-secondary" :class="{ 'pointer-events-none opacity-50': qrLoading }"
                        @click="qrLoading = true; window.dispatchEvent(new CustomEvent('open-page-qr-code'))" data-ll-more-share>
                    <span x-show="! qrLoading"><x-mary-icon name="o-qr-code" class="h-4 w-4" /></span>
                    <span x-show="qrLoading" class="loading loading-spinner loading-xs" x-cloak></span>
                    {{ __('ledger.navigation.share_qr_link') }}
                </button>
            </li>
            @include('layouts.partials.list-view-settings')
        </ul>
    </div>

    {{-- 添付のファイルインスペクタ（旧一覧と同じ部品を常駐させる）。選択は HandlesFileInspectorSelection が受ける。 --}}
    <livewire:attached-file.file-inspector wire:key="file-inspector-ledger-v2-drawer" />

    {{-- 関連案件のパネル。親とは独立した部品で、行のボタンが open-related を送ると開く（#514 §5-24）。 --}}
    <livewire:ledger.v2.related-panel wire:key="ledger-v2-related-panel" />
    {{-- 外部リンクの行き先パネル（#514、モック v15 の #linkpanel）。外部リンクを押したときだけ、移動の前に出す。 --}}
    <x-ledger-v2.link-panel />

    <x-ledger-v2.read-pane :tenant="$currentTenantId" :search="$search" :actions="true" :related="true" />
    {{-- 承認と差し戻しの実行は、通知の画面と同じ部品。出す操作は本文の取得先が権限で決める（RecordActions）。 --}}
    <livewire:ledger.v2.workflow-action-host wire:key="ledger-v2-workflow-action-host" />

    {{-- 台帳フォーム再設計（#524、#530）。一覧の「編集」と「新規」をサイドシートで開く。置く条件は ledger_v2 のフラグだけ。 --}}
    @if (config('ledgerleap.features.ledger_v2'))
        <livewire:ledger.v2.form-sheet-host wire:key="ledger-form-sheet-host" />
    @endif

    {{-- 検索の保存と削除確認のモーダル。backdrop-filter を持つ面（検索バンド）の外に置く。 --}}
    @include('livewire.ledger.partials.saved-search-modals')

    {{-- アクセスと権限と活動履歴のモーダル（#514、台帳ヘッダの情報パネルの管理ボタン）。同じく面の外に置く。 --}}
    @include('livewire.ledger.v2.partials.permission-activity-modals')

    {{-- 対象が今いるフォルダーの外にもあるまま移るときの 3 択（#551、計画 §2.5）。
         見た目は他の確認（アクセスと権限、保存検索の削除）と同じ maryUI の部品に揃える。
         開閉は showMoveScopeModal が持つ。尋ねている移動先（movePendingFolderId）はサーバだけが入れる。
         ドロワーは backdrop-filter を持つため、固定配置のダイアログは面の外（この画面の根）に置く。 --}}
    {{-- 台帳定義の作成のダイアログ（#574 X10）。開いている間だけ部品を載せ、閉じると状態ごと捨てる。
         箱は透明にして、部品の側が枠と固定の見出し・足元と閉じるボタンを持つ（Mary の枠の閉じるボタン `>form` は隠す。二重になる）（狭い画面で足元のボタンを動かさない）。
         URL（ledgerDefine/create）で直接開いたときは、同じ部品が全画面で出る。 --}}
    <x-mary-modal wire:model="showDefineCreate" persistent class="backdrop-blur" box-class="w-11/12 max-w-4xl max-h-[calc(100dvh-1.5rem)] bg-transparent p-0 shadow-none [&>form]:hidden" data-define="create-dialog">
        @if ($showDefineCreate)
            <livewire:ledger-define.v2.define-create :modal="true" :folder-id="$defineCreateFolderId" :source="$defineCreateSource" :copy="$defineCreateCopy"
                                                     :key="'define-create-'.($defineCreateSource ?? 0).'-'.(int) $defineCreateCopy" />
        @endif
    </x-mary-modal>

    {{-- フォルダの作成と編集のシート（#575 X11、#568 R-E01）。右から重ねるシート。作りは partials/folder-sheet-dialog。
         URL（folders/create、folders/{folder}/edit）で直接開いたときは、同じ部品が全画面で出る。 --}}
    @include('livewire.partials.folder-sheet-dialog', ['dialogId' => 'folder-sheet-list'])

    <x-mary-modal wire:model="showMoveScopeModal" box-class="w-11/12 max-w-lg">
        <x-mary-header :title="__('ledger.v2_tree.move_prompt_title')"
                       :subtitle="__('ledger.v2_tree.move_prompt_body')"
                       icon="o-arrow-right-circle" separator size="text-lg" class="!mb-4" />
        <x-slot:actions>
            {{-- 携帯では 1 つずつ縦に積む（幅いっぱい）。机では右に寄せ、幅が足りなければ折り返す。
                 ボタンの語は、押したときにチェックがどう変わるかを書く（対象に足す / 対象を置き換える）。
                 説明を並べると、押せるものと見分けにくい（利用者の指摘）。 --}}
            <div class="flex w-full flex-wrap justify-end gap-2">
                <x-mary-button :label="__('ledger.v2_tree.move_cancel')" icon="o-x-mark"
                               class="btn-ghost w-full sm:w-auto" wire:click="cancelScopeMove" />
                <x-mary-button :label="__('ledger.v2_tree.move_discard')" icon="o-arrow-uturn-left"
                               class="btn-outline w-full sm:w-auto" wire:click="discardScopeAndMove" />
                <x-mary-button :label="__('ledger.v2_tree.move_keep')" icon="o-plus"
                               class="btn-primary w-full sm:w-auto" wire:click="keepScopeAndMove" spinner />
            </div>
        </x-slot:actions>
    </x-mary-modal>
</div>
