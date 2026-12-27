@php
    // IndexManager で監視すべき主要なアクションとプロパティ
    // 重い処理（フォルダ切り替え、検索など）: スケルトンを表示する対象
    $heavyMethods = 'changeCurrentFolder,search';
    $heavyEvents = 'currentFolderChangeRequested';
    $heavyTargets = $heavyMethods . ',' . $heavyEvents;

    // 軽い処理（表示レベル変更、ソート、フィルタ、箇別のトグルなど）: 現在の表示を維持し、オーバーレイ/透過のみ行う対象
    $lightMethods =
        'displayLevel,updateDisplayLevel,sort,filter,updateFilterFromChild,filterStatus,perPage,orderBy,orderAsc,gotoPage,nextPage,previousPage,selectedLedgerDefineIds,selectedFolderIds,focusLedgerDefine,toggleFolderId,toggleLedgerDefineId,openPermissionModal,openActivityModal';
    // 子コンポーネントからの通知などは IndexManager 全体の透過 (opacity-50) で対応し、
    // 頻繁に発生するイベント (recordsUpdated) や個別のフィルタ (filterUpdated) は Tier 1 / Tier 2 の対象外にする
    $lightEvents =
        'displayLevelRequested,sortRequested,perPageUpdated,focusLedgerDefineRequested,folderIdToggled,ledgerDefineIdToggled,openPermissionModalRequested,openActivityModalRequested';
    $lightTargets = $lightMethods . ',' . $lightEvents;

    $allLoadingTargets = $heavyTargets . ',' . $lightTargets;

    $adminAnnouncements = app(\App\Services\AdminAnnouncementService::class)->notificationCenterAnnouncements();
@endphp

<div>
    @push('scripts')
        @vite(['resources/js/ledgerIndex.js'])
    @endpush
    @push('stylesheets')
        @vite(['resources/sass/ledgerIndex.scss'])
    @endpush

    <x-ledger.confidentiality-stamp
        :level="$confidentiality['level'] ?? null"
        :label="$confidentiality['label'] ?? null"
        :scopes="$confidentiality['scope_labels'] ?? []"
        :tenant-id="$this->resolveTenantId($currentTenantId)"
        :source-type="$canEditConfidentiality ? ($confidentiality['source']['type'] ?? null) : null"
        :source-name="$confidentiality['source']['name'] ?? null"
        :source-id="$canEditConfidentiality ? ($confidentiality['source']['id'] ?? null) : null"
        :source-path="$confidentiality['source_path'] ?? null"
        :inherited="$confidentiality['inherited'] ?? false"
    />

    {{--
        台帳リスト初期化中オーバーレイ
        - Alpine.js x-data で制御。livewire:navigated を @window で受け取り非表示にする。
        - Livewireのルート<div>内に配置することで Livewire のレンダリングに含まれる。
        - position:fixed のためビューポート全体をカバーし、ボタン等を pointer-events:none で素通しする。
        - フォールバック: 8秒後にタイムアウトで強制非表示。
        - x-show + x-transition で opacity フェードアウト。
        - x-data内でfunction記法を使用（Bladeコンパイラのクロージャ誤解釈を回避）
    --}}
    <div id="ledger-init-overlay"
         x-data="ledgerInitOverlay()"
         x-show="visible"
         x-transition:leave="transition-opacity duration-300"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         x-on:ledger-init-overlay:timing.window="console.debug('[ledger-init-overlay]', $event.detail)"
         x-on:livewire:navigated.window.once="hide('livewire:navigated')"
         x-on:livewire:load.window.once="hide('livewire:load')"
         x-init="startFallbackTimer()"
         class="fixed inset-0 z-150 bg-base-100/75 backdrop-blur-sm flex items-end justify-center pb-10 pointer-events-none">
        <div class="flex items-center gap-3 bg-base-200/90 backdrop-blur rounded-full px-5 py-2 shadow-lg border border-base-300">
            <span class="loading loading-spinner loading-sm text-primary"></span>
            <span class="text-xs font-bold tracking-wider opacity-75 text-base-content">
                {{ __('ledger.loading') }}
            </span>
        </div>
    </div>

    <div class="relative min-h-screen">
        @if (! empty($adminAnnouncements))
            <x-admin.announcement-stack
                :announcements="$adminAnnouncements"
                :banner-sync-offset="false"
                :banner-respect-dismissed="true"
                :banner-dismissible="true"
                banner-container-class="m-0"
            />
        @endif

        {{-- Tier 1: Global Loading Overlay --}}
        {{-- .delay.longest (1秒) を使用し、非常に重い通信の時のみ中央にスピナーを表示する --}}
        <div wire:loading.delay.longest wire:target="{{ $allLoadingTargets }}"
             class="fixed inset-0 z-200 flex items-center justify-center pointer-events-none">
            {{-- 指定されたコンポーネントを使用。!static !inset-auto で確実に中央へ固定 --}}
            <x-element.loading-overlay tier="1" manual message="{{ __('ledger.loading') }}"
                                       class="static! inset-auto! m-0!"/>
        </div>

        <x-slot:drawer>
            {{--
                Sprint 7: w-full min-w-0 を付与し ul.menu（flex column コンテナ）内で
                flex child としての幅制約を機能させる。これがないと min-width: auto で
                コンテンツ幅（深い階層では400px超）に拡張してしまう。
                Tree Content: 瞬時に真っ白にならないよう opacity で制御。クリックを妨げない。
            --}}
            <div class="w-full min-w-0" wire:loading.class="opacity-50" wire:target="{{ $allLoadingTargets }}">
                <livewire:folder.tree :currentFolderId="$currentFolderId" :selectedFolderIds="$selectedFolderIds"
                                      :parentComponentId="$this->getId()"
                                      wire:key="folder-tree-stable"/>
            </div>
            {{-- Tree Skeleton: ヘビーな通信中（200ms〜）のみ表示 --}}
            <div wire:loading.delay wire:target="{{ $heavyTargets }}" class="p-4 space-y-3">
                @foreach (range(1, 5) as $i)
                    <div class="flex items-center gap-2">
                        <div class="h-4 w-4 bg-base-content/10 rounded shimmer"></div>
                        <div class="h-4 bg-base-content/10 rounded w-{{ [1, 2, 3][random_int(0, 2)] }}/4 shimmer"></div>
                    </div>
                @endforeach
            </div>
        </x-slot:drawer>

        {{-- Always visible search section moved from RecordsTable.
             Issue #295 バグ2フォローアップ: この外側 div がかつて sticky top-16 z-40 の
             ラッパーだったが、<x-ledger.search>（search.blade.php）が自分自身の内部で
             「常時表示の薄い帯だけ sticky、折りたたみパネル本体は通常フロー」という構造を
             持つようになったため（コミット dc1b9526）、ここで二重に sticky ラップすると
             外側 div の実高さが内側の意図を無視してパネル展開時に再び膨張してしまう
             （実測: 397px、`.sticky.top-16` が2つネストしていることを elementsFromPoint
             等で確認済み）。ここは素通しにして sticky は search.blade.php 側だけに任せる。 --}}
        <x-ledger.search :hasWorkflowEnabled="$hasWorkflowEnabled" :orderBy="$orderBy" :orderByLabel="$orderByLabel"
                         :useSemanticSearch="$useSemanticSearch"
                         :defaultSortColumns="$defaultSortColumns" :search="$search" :perPage="$perPage"
                         :displayLevel="$displayLevel"
                         :totalRecordsLoaded="$this->totalRecordsLoaded"
                         :useSynonym="$useSynonym"
                         :useTechnicalTerm="$useTechnicalTerm" :useScopePartialMatch="$useScopePartialMatch" :orderAsc="$orderAsc" :filterStatus="$filterStatus"
                         :filter="$filter"
                          :recentSearches="$recentSearches" :savedSearches="$savedSearches" :popularKeywords="$popularKeywords" :showSearchSuggestions="$showSearchSuggestions"
                          :activeSavedSearchId="$activeSavedSearchId" :activeSavedSearchName="$activeSavedSearchName" />

        <div class="container max-w-full px-0 md:px-4 mt-4">
            {{-- ★★★ Info & Results Section (常に表示、Loading 時に透過) ★★★ --}}
            <div class="px-4" wire:loading.class="opacity-50" wire:target="{{ $allLoadingTargets }}">
                <div
                        class="info-block sticky top-[11rem] z-10 space-y-2 py-2 bg-base-200/50 backdrop-blur-sm rounded-box px-4 shadow-sm border border-base-300/30 mb-6 items-center">

        {{-- ADD-20b（Issue #360）: 結果表示カードの構成。
             以前は md:grid-cols-2/3 で子要素を列へ割っていたため、検索範囲の帯が画面の
             半分に潰れて窮屈だった。列数の判定も旧 $tags に依存したままだった。

             Helios の filter patterns が applied filters を「データセットの上に全幅で置く」
             とし、主フィルタを左、全体操作を右端へ寄せる形を示している。
             NN/g の eyetracking は注視の 80% が画面左半分に落ちるとしており、
             中央寄せは重要な情報を読まれにくくする。
             よって列分割をやめ、全幅の帯を縦に積み、内容は左寄せにする。 --}}
                    <div class="flex flex-col gap-2">

                        @if (!empty($this->highlights))
                            <div class="flex flex-wrap gap-2 items-center justify-center">
                            <span class="text-xs shrink-0"><i
                                        class="fas fa-search mr-1 opacity-50"></i>{{ __('ledger.searched') }}</span>
                                {{-- 実際に検索した語（打った語と名詞の検索語）だけを出す。捨てた語（「する」「を」）は出さない（#484）。 --}}
                                @foreach (\App\Services\Ledger\SearchContext::flattenSearchTerms($this->keywords, $this->nounTerms) as $keyword)
                                    <div
                                            class="badge {{ empty($this->synonyms[$keyword]) ? 'badge-neutral' : 'badge-primary' }} badge-md gap-2 py-3 shadow-sm border-none">
                                        <span class="font-bold">{{ $keyword }}</span>
                                        @if (!empty($this->synonyms[$keyword]))
                                            <div class="tooltip tooltip-bottom"
                                                 data-tip="{{ implode(' / ', $this->synonyms[$keyword]) }}">
                                                <i class="fas fa-layer-group text-[10px] opacity-70"></i>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif

        {{-- ADD-20b（Issue #360）: 検索範囲で絞り込み中の表示。
             NN/g の scoped search が「スコープのラベルを検索窓の近くと検索結果の先頭に置くこと」
             「どのスコープも 1 クリックで外せること」を推奨しており、両方をここで満たす。 --}}
                        @include('livewire.ledger.partials.search-scope-active', [
                            'scopeActiveTokens' => $scopeActiveTokens,
                        ])

        {{-- ADD-20b（Issue #360）: 検索中はフォルダ・台帳定義・タグの 3 バッジを出し、
             その語に名前が一致した数を示す。押すと一致した名前が直下に開く。

             バッジと中身を 1 つの枠（common region）で囲み、あいだに他のバッジを挟まない。
             NN/g "Tabs, Used Right" が、選択したタブとパネルの結び付けには common region か
             proximity を使えとし、両者のあいだに余白や別のタグが入ると視覚的関係が弱まる例
             （Panera Bread）を挙げている。レコード件数と「スコア順」のバッジは枠の外へ出す。 --}}
                        @include('livewire.ledger.partials.search-scope-facets')

                        {{--
                            確定のボタン（ADD-20c Phase 6 / §7.4）。条件が未反映のあいだだけ出す。

                            **置き場所は件数カードの直下である。** 当初はレコード一覧の直上へ置いたが、
                            そこはフォルダカードのさらに下になり、気づけない位置だった（2026-08-09 実機指摘）。
                            古くなっているものの真上、という当初の理屈は、あいだにフォルダカードが挟まると
                            成り立たない。動かないのは 4 つのバッジと台帳リストの両方であり、
                            その両方に接しているのは件数カードの直下である。

                            判定はクライアント側の `localSearch !== $wire.search` であり、
                            `ledgerSearchSuggest` が `window` のイベントで知らせる。ボタンは別の
                            Alpine スコープにあるため、プロパティを直接は見られない。
                        --}}
                        <div x-data="{ pending: false, value: '' }"
                             @ledger-search-pending-changed.window="pending = $event.detail.pending; value = $event.detail.value"
                             @ledger-search-apply-requested.window="if (pending) $wire.executeSearch(value)"
                             x-show="pending" x-cloak class="mt-2">
                            {{--
                                ショートカットの合図はボタンの**名前の一部にしない**。
                                中央寄せの一列に混ぜると「台帳リストを更新する Enter」という
                                一つの文として読め、押す対象の名前が伸びたように見える。
                                名前は左、合図は右端の付属枠へ置く（Supabase design system の
                                `<Button iconRight={<KeyboardShortcut variant="inline" />}>` と同じ形）。

                                記号だけにはしない。NN/g が「symbols and functions は必ず
                                キーボード上の**キーの名前**と結び付けよ、多くの利用者は記号だけでは
                                キーボードを見ないと分からない」と述べている。`↵` は名前に添える。
                            --}}
                            <button type="button"
                                    @click="$wire.executeSearch(value)"
                                    class="btn btn-primary btn-sm w-full justify-between gap-2">
                                <span class="inline-flex items-center gap-2 min-w-0">
                                    <i class="fas fa-rotate text-xs"></i>
                                    <span class="truncate">{{ __('ledger.search_scope.apply_band') }}</span>
                                </span>
                                {{-- daisyUI の `.kbd` は inline-flex かつ flex-shrink:0 のため、
                                     gap がそのまま効き、縮まない。合図は名前より弱く見せたいので
                                     ボタンから継承する太字だけ戻す。 --}}
                                <kbd class="kbd kbd-xs font-normal gap-1">
                                    <span aria-hidden="true">↵</span>Enter
                                </kbd>
                            </button>
                        </div>

                        <div class="flex flex-wrap gap-4 items-center pt-1">
                            @if (empty($scopeCandidateGroups))
                                {{--
                                    検索中の共通領域（`data-search-scope-region` の中）と同じく中央へ寄せる。
                                    同じ連なりが検索の有無で左右に動くと、目が追う位置が変わる。

                                    外側の `flex` へ直接 `justify-center` を付けても効かない。
                                    下の「並び替えを戻す」が `ml-auto` を持ち、auto margin が
                                    justify-content より先に余白を吸うためである。連なりを
                                    `grow` の枠で包み、その中で中央寄せする。
                                --}}
                                <div class="flex grow justify-center flex-wrap gap-3 items-center">
                                @if (!empty($selectedFolderIds))
                                    <div class="badge badge-info bg-info/90 tooltip h-8 flex items-stretch min-w-16 shadow-sm border-none"
                                         data-tip="{{ __('ledger.folder.opened_count') }}">
                                        <div class="self-center flex items-center gap-2 text-base-content">
                                            <i class="fas fa-folder-open text-info-content/50"></i>
                                            <span class="font-bold">{{ count($selectedFolderIds) }}</span>
                                        </div>
                                    </div>
                                    <i class="fas fa-filter text-info/30 fa-rotate-270 text-[10px]"></i>
                                @endif

                                @if (!empty($selectedLedgerDefineIds))
                                    <div class="badge badge-info bg-info/60 tooltip h-8 flex items-stretch min-w-16 shadow-sm border-none"
                                         data-tip="{{ __('ledger.define.opened_count') }}">
                                        <div class="self-center flex items-center gap-2 text-base-content">
                                            <i class="fas fa-book-open text-info-content/50"></i>
                                            <span class="font-bold">{{ count($selectedLedgerDefineIds) }}</span>
                                        </div>
                                    </div>
                                    <i class="fas fa-filter text-info/30 fa-rotate-270 text-[10px]"></i>
                                @endif

                                {{-- 検索していないときは従来どおりここへ置く。検索中は
                                     検索範囲の共通領域の中（連なりの終端）へ移す。 --}}
                                @include('livewire.ledger.partials.record-count-badge', [
                                    'totalRecords' => $totalRecords,
                                    'totalRecordsLoaded' => $totalRecordsLoaded,
                                ])
                                </div>
                            @endif

        {{-- 並び順の表示は検索オプションカードのヘッダーが既に出しているため、ここには置かない
                                 （2026-08-04 実機レビュー）。並び替えのリセットは表示ではなく操作なので残し、
                                 Helios の filter patterns に従って全体操作として末尾へ寄せる。 --}}
                            @if ($orderBy !== 'default' && !empty($defaultSortColumns))
                                <x-mary-button wire:click="sort('default')"
                                               label="{{ __('ledger.actions.reset_sort') }}"
                                               icon="o-arrow-path" class="btn-xs btn-outline btn-info h-8 ml-auto" spinner/>
                            @endif
                        </div>

                    </div>

                </div>

                {{-- Consolidated Navigation & Folder Info Card --}}
                <x-mary-card shadow class="bg-base-100 border border-base-300 overflow-visible relative group/nav">
                    {{-- Tier 2 overlay for stable navigation UX --}}
                    <x-element.loading-overlay tier="2"
                                               target="{{ $heavyTargets }},selectedFolderIds,selectedLedgerDefineIds,toggleFolderId,toggleLedgerDefineId"/>

                    <x-slot:title>
                        <div class="grid grid-cols-[1fr_auto] gap-4 items-start w-full">
                            {{-- Title & Breadcrumbs Area --}}
                            <div class="space-y-3 min-w-0">
                                {{-- Breadcrumbs embedded in card header --}}
                                <div class="bg-base-200/50 text-base-content/60 rounded-lg px-3 py-1 text-sm font-medium w-fit max-w-full overflow-hidden">
                                    <x-ledger.livewire-breadcrumbs :breadcrumbs="$this->breadcrumbs" />
                                </div>

                                {{-- Folder Title & Badge Area --}}
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    @if($this->currentFolder)
                                        <h2 class="text-xl md:text-2xl font-black tracking-tighter text-base-content flex items-center gap-2 truncate">
                                            <i class="fas fa-folder text-warning/80"></i>
                                            {{ $this->currentFolder->title }}
                                        </h2>

                                        <div class="flex items-center gap-1.5 shrink-0">
                                            @if ($this->currentUserPermissionForFolder)
                                                <div class="badge badge-{{ $this->currentUserPermissionForFolder->getColor() }} badge-md font-bold px-3 py-0.5 shadow-sm">
                                                    {{ $this->currentUserPermissionForFolder->getLabel() }}
                                                </div>
                                            @else
                                                <div class="badge badge-outline badge-md opacity-50 font-medium">
                                                    {{ __('ledger.access_and_permissions.no_direct_access') }}
                                                </div>
                                            @endif
                                        </div>
                                    @else
                                        <h2 class="text-xl md:text-2xl font-black tracking-tighter text-base-content flex items-center gap-2">
                                            <i class="fas fa-home text-primary/80"></i>
                                            {{ __('ledger.folder.root') }}
                                        </h2>
                                    @endif
                                </div>
                            </div>

                            {{-- Actions Area --}}
                            @if($this->currentFolder)
                                @php
                                    $favLabel = $this->isCurrentFolderFavorite
                                        ? __('ledger.folder.remove_from_favorites')
                                        : __('ledger.folder.add_to_favorites');
                                @endphp
                                <div class="flex flex-nowrap items-center gap-2 pt-1 md:pt-0">
                                    <x-mary-button
                                        wire:click="toggleCurrentFolderFavorite"
                                        :label="$favLabel"
                                        icon="{{ $this->isCurrentFolderFavorite ? 's-star' : 'o-star' }}"
                                        class="btn-sm btn-ghost border-none {{ $this->isCurrentFolderFavorite ? 'text-warning' : '' }}"
                                        responsive
                                        spinner
                                    />
                                    <x-mary-button
                                        wire:click="openPermissionModal('Folder', {{ $this->currentFolder->id }}, '{{ $this->currentFolder->title }}')"
                                        :label="__('ledger.access_and_permissions.title')"
                                        icon="o-shield-check"
                                        class="btn-sm btn-ghost bg-base-200/50 hover:bg-base-300 border-none"
                                        responsive
                                        spinner
                                    />
                                    <x-mary-button
                                        wire:click="openActivityModal('Folder', {{ $this->currentFolder->id }}, '{{ $this->currentFolder->title }}')"
                                        :label="__('ledger.activity.title')"
                                        icon="o-clock"
                                        class="btn-sm btn-ghost bg-base-200/50 hover:bg-base-300 border-none"
                                        responsive
                                        spinner
                                    />
                                </div>
                            @endif
                        </div>
                    </x-slot:title>

                    {{-- Navigation Panels Area --}}
                    <div class="mt-2 text-base-content">
                        <x-folder.folder-and-ledger-panels :folderRecords="$this->folderRecords"
                                                           :selectedFolderIds="$selectedFolderIds"
                                                           :ledgerDefineRecords="$this->ledgerDefineRecords"
                                                           :selectedLedgerDefineIds="$selectedLedgerDefineIds"
                                                           :currentTenantId="$currentTenantId"/>
                    </div>
                </x-mary-card>

                <div class="divider opacity-30 my-6"></div>
            </div>

            {{-- Result Area: heavy な時はスケルトン、light な時は透過 --}}
            <div class="px-4">
                {{-- Main Content: ヘビーな通信時は一定時間(200ms)経過後に隠す。ライトな通信時は表示を維持しつつ透明度だけ変える。 --}}
                <div wire:loading.remove.delay wire:target="{{ $heavyTargets }}">
                    <div wire:loading.class="opacity-50 pointer-events-none" wire:target="{{ $lightTargets }}">
                        <livewire:ledger.records-table lazy :search="$search" :orderBy="$orderBy" :orderAsc="$orderAsc"
                                                       :filterStatus="$filterStatus" :filter="$filter"
                                                       :selectedLedgerDefineIds="$selectedLedgerDefineIds"
                                                       :selectedFolderIds="$selectedFolderIds"
                                                       :currentFolderId="$currentFolderId" :displayLevel="$displayLevel"
                                                       :useSemanticSearch="$useSemanticSearch" :useSynonym="$useSynonym"
                                                       :useTechnicalTerm="$useTechnicalTerm" :perPage="$perPage"
                                                       :useScopePartialMatch="$useScopePartialMatch"
                                                       :defaultSortColumns="$defaultSortColumns"
                                                       :hasWorkflowEnabled="$hasWorkflowEnabled"
                                                       :keywords="$this->keywords" :nounTerms="$this->nounTerms"
                                                       :tags="$tags" :highlights="$this->highlights"
                                                       :synonyms="$this->synonyms"
                                                        :tenantId="$this->tenantId"
                                                        wire:key="ledger-records-table-mount-{{ $recordsTableMountKey }}"/>
                    </div>
                </div>

                {{-- Mega Skeleton: 通信開始時に即座に表示して視覚的フィードバックを提供（ヘビーな通信のみ） --}}
                <div wire:loading wire:target="{{ $heavyTargets }}" class="w-full">
                    <div class="px-4">
                        {{-- Unified Navigation Card Skeleton --}}
                        <div class="card bg-base-100 border border-base-300 shadow-sm mb-6">
                            <div class="card-body p-6 space-y-6">
                                <div class="space-y-3">
                                    {{-- Breadcrumb skeleton --}}
                                    <div class="h-6 bg-base-300 rounded-lg w-1/3 shimmer"></div>
                                    {{-- Title & Badge skeleton --}}
                                    <div class="flex items-center gap-4">
                                        <div class="h-8 bg-base-300 rounded-lg w-1/2 shimmer"></div>
                                        <div class="h-6 bg-base-300 rounded-full w-20 shimmer"></div>
                                    </div>
                                </div>
                                {{-- Panel grid skeleton --}}
                                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                                    @foreach(range(1, 4) as $i)
                                        <div class="h-16 bg-base-200 rounded-xl shimmer"></div>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        {{-- Records Skeleton --}}
                        <div class="records-list-container mt-6">
                            @foreach (range(1, 2) as $i)
                                <div class="card bg-base-100 shadow-xl my-10 border border-base-200 overflow-hidden">
                                    <div class="card-body pt-0 px-0">
                                        <div
                                                class="bg-base-300 mt-0 px-4 py-4 rounded-t-box flex items-center gap-4 shimmer">
                                            <div class="h-8 w-8 bg-base-content/10 rounded-full"></div>
                                            <div class="h-6 bg-base-content/10 rounded-lg w-1/3"></div>
                                        </div>
                                        <x-element.skeleton-table rows="8" cols="10"/>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @include('livewire.ledger.partials.saved-search-modals')
</div>

