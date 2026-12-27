{{-- 新一覧の記録の並び。決定 8: 表かカードの一方だけを描く。auto は骨組みを出し、pointer 判定で確定する。
     Livewire コンポーネントは 1 つで、台帳定義ごとの区間（x-ledger-v2.define-section）が表かカードを切り替える。 --}}
{{-- Tier 2（blade-alpine の読み込み表示）: 一覧の構造は保ったまま、更新中は薄くして操作を止める。
     wire:target は必ず指定する（指定しないと無関係な更新でちらつく）。 --}}
<div class="ll-records-wrap" wire:key="records-shape-{{ $effectiveShape }}"
     wire:loading.class="opacity-50 pointer-events-none"
     wire:target="loadRecords,toggleStatusFilter,sort,sortColumn,updateFilterFromChild,setDisplayLevel,gotoPage,nextPage,previousPage,applySearch,applyKeywordSearch,applySavedSearch,clearAllConditions,clearSearch,toggleScopeKind,applyScopeToken,removeScopeToken,removeScopeKind,changeCurrentFolder,focusLedgerDefine,toggleFolderId,toggleLedgerDefineId,selectAllInCurrentFolder,selectDirectDefinesOnly,perPage,orderBy,orderAsc,filterStatus,period,useSemanticSearch,useSynonym,useTechnicalTerm,useScopePartialMatch,toggleColumn,setColumnPin,resetColumns,moveColumn,setColumnOrder,density,textSize,shape,fileMode">
    {{-- 重い操作（ツリーの移動・対象の切り替え）の進行バー（#514 item11）。
         ツリーの操作は子が dispatch したイベントを親が受け、内部では __dispatch になるため wire:target に載らない。
         対象を絞らず、遅い往復（delay=200ms）のときだけ一覧の上端に出す。 --}}
    <div class="ll-busybar" wire:loading.delay.block aria-hidden="true"></div>
    @if ($effectiveShape === 'auto')
        <div x-init="$wire.resolveShape(window.matchMedia('(pointer: coarse)').matches || window.matchMedia('(max-width: 1023px)').matches)">
            <x-v2.skeleton />
        </div>
    @elseif ($recordsPending)
        {{-- 記録の描画を後回しにしている（ツリーの操作の直後）。骨組みを出し、すぐ次の往復で記録を読む。
             キーは後回しにするたびに変え、続けて操作しても x-init が必ず走るようにする。 --}}
        <div wire:key="ll-records-pending-{{ $recordsPendingNonce }}" x-data="{ failed: false }"
             x-init="$wire.loadRecords().catch(() => { failed = true })" data-ll-records-pending>
            <x-v2.skeleton />
            {{-- 読み込みの往復が失敗したとき（通信断など）は、骨組みのまま固まらないよう、やり直しを出す。 --}}
            <div x-show="failed" x-cloak class="flex items-center justify-center gap-2 py-3 text-sm" role="alert" data-ll-records-retry>
                <span>{{ __('ledger.v2_grid.records_load_failed') }}</span>
                <button type="button" class="btn btn-sm ll-tap-secondary" @click="failed = false; $wire.loadRecords().catch(() => { failed = true })">{{ __('ledger.v2_grid.records_retry') }}</button>
            </div>
        </div>
    @elseif ($ledgerGroups->isEmpty())
        {{-- 対象の台帳があるのに 0 件なら、条件に合う記録が無いのであって、選んでいないのではない（旧一覧は、どちらも「選択」と出す）。
             モック v15 の .emptybox（未選択と 0 件）。 --}}
        @if (! empty($this->listTargets['ids']))
            @php
                // 対象が 1 つの台帳だけなら、記録が 0 件でも最初の記録を作れるようにする（#590）。
                // 台帳の帯（define-section）の「新規追加」と同じ行き先と権限。帯は記録が 1 件以上のときしか描かれない。
                $emptyTargetDefine = count($this->listTargets['ids']) === 1
                    ? \App\Models\LedgerDefine::query()->find((int) $this->listTargets['ids'][0])
                    : null;
                $emptyCanCreate = $emptyTargetDefine && auth()->user()->can('ledgerCreate', $emptyTargetDefine);
            @endphp
            <x-v2.empty-state icon="fa-magnifying-glass" data-ll-empty="no-match"
                                     :title="__('ledger.v2_grid.empty_nomatch_title')"
                                     :body="__('ledger.v2_grid.empty_nomatch_body')"
                                     :action="__('ledger.v2_grid.empty_clear_conditions')" action-icon="fa-xmark"
                                     action-click="$wire.clearAllConditions()">
                @if ($emptyCanCreate)
                    <a class="btn btn-primary btn-sm ll-tap-primary whitespace-nowrap" data-ll-empty-create
                       href="{{ route('ledger.create', ['tenant' => $currentTenantId, 'ledgerDefineId' => $emptyTargetDefine->id]) }}"
                       target="ledgerCreate_{{ $emptyTargetDefine->id }}">
                        <x-mary-icon name="o-plus-circle" class="h-4 w-4" /> {{ __('common.create') }}
                    </a>
                @endif
            </x-v2.empty-state>
        @elseif ($railScope !== null && (int) ($railScope['total'] ?? 1) === 0)
            {{-- 選んだフォルダーに台帳の枠組みが 0 件。未選択（ツリーから選ぶ案内）とは別に、作る入口を案内する（DF-B05）。
                 ボタンは「⋯」メニューの「台帳の枠組みを作成」と同じ openDefineCreate を呼ぶ。作れない人には文だけを出す。 --}}
            <x-v2.empty-state icon="fa-folder-plus" data-ll-empty="no-define"
                                     :title="__('ledger.v2_grid.empty_nodefine_title')"
                                     :body="$canCreateDefineHere ? __('ledger.v2_grid.empty_nodefine_body_can') : __('ledger.v2_grid.empty_nodefine_body_cannot')"
                                     :action="$canCreateDefineHere ? __('ledger.v2_tree.menu_create_define') : null" action-icon="fa-file-circle-plus"
                                     action-click="$wire.openDefineCreate(false)" />
        @else
            <x-v2.empty-state icon="fa-folder-open" data-ll-empty="unselected"
                                     :title="__('ledger.v2_grid.empty_unselected_title')"
                                     :body="__('ledger.v2_grid.empty_unselected_body')"
                                     :action="__('ledger.v2_grid.empty_open_tree')" action-icon="fa-table-columns"
                                     action-click="$wire.drawerOpen = true" />
        @endif
    @else
        @php
            // 取り込みの実行中（#501）。表示中の全定義で 1 回だけ引く。
            $activeImportRuns = app(\App\Services\Ledger\LedgerImportActivityService::class)
                ->activeRunsFor($ledgerGroups->keys()->map(fn ($id) => (int) $id)->all());
        @endphp
        @php
            // 階層の帯（モック sticky-bands）。流れの順（flowOrder）は変えず、連続する台帳のフォルダーが変わる所で区切る。
            // 同じフォルダーが続くあいだは 1 つの区間にして、帯の position: sticky の範囲を区間（容器）にする。
            $folderRuns = [];
            foreach ($ledgerGroups as $runDefineId => $unused) {
                $runDefine = $defineRecordsById[$runDefineId] ?? null;
                if (! $runDefine) {
                    continue;
                }
                $runFolder = (int) $runDefine->folder_id;
                $lastRun = count($folderRuns) - 1;
                if ($lastRun >= 0 && $folderRuns[$lastRun]['folder'] === $runFolder) {
                    $folderRuns[$lastRun]['ids'][] = $runDefineId;
                } else {
                    $folderRuns[] = ['folder' => $runFolder, 'ids' => [$runDefineId]];
                }
            }
        @endphp
        @foreach ($folderRuns as $folderRun)
        @php
            // ルートのフォルダの名前は「/」。経路には出さない（フォルダの帯と同じ）。
            $bandNames = collect($breadcrumbsPerDefine[$folderRun['ids'][0]] ?? [])->map(fn ($f) => $f->title ?? $f->name ?? '')->filter(fn ($t) => $t !== '' && $t !== '/')->values();
        @endphp
        <div class="ll-folder-run" data-ll-folder-run="{{ $folderRun['folder'] }}" wire:key="ll-folder-run-{{ $folderRun['ids'][0] }}">
            {{-- 階層の帯。台帳の置かれたフォルダーの経路を、台帳ヘッダの上に張り付ける（場所は帯が担う）。
                 現在地と対象の帯（data-ll-folderstrip、メニューつき）とは別の部品で、こちらは押せない。
                 ドロワーが開いている間は、ドロワーが同じ情報を出すので隠す。 --}}
            <div class="ll-folderband" data-ll-folderband role="group" aria-label="{{ __('ledger.v2_grid.folderband_label') }}"
                 x-show="! $wire.drawerOpen" @if ($drawerOpen) style="display: none" @endif>
                <x-mary-icon name="o-folder" class="h-3.5 w-3.5 shrink-0" />
                <span class="min-w-0 truncate" title="{{ $bandNames->implode(' › ') }}">
                    @forelse ($bandNames as $bandName)
                        @if (! $loop->first)<span class="text-base-content/40" aria-hidden="true"> › </span>@endif<span @class(['font-bold text-base-content' => $loop->last])>{{ $bandName }}</span>
                    @empty
                        <span class="font-bold text-base-content">{{ __('ledger.folder.root') }}</span>
                    @endforelse
                </span>
            </div>
        @foreach ($folderRun['ids'] as $ledgerDefineId)
            @php
                $ledgerDefine = $defineRecordsById[$ledgerDefineId];
                $groupRecords = $ledgerGroups[$ledgerDefineId];
            @endphp
            <x-ledger-v2.define-section
                :ledgerDefine="$ledgerDefine"
                :records="$groupRecords"
                :columns="$visibleColumns[$ledgerDefineId]"
                :allColumns="$allColumns[$ledgerDefineId]"
                :flowRange="$flowRanges[$ledgerDefineId] ?? null"
                :streamMode="$streamMode"
                :selectedFileId="$selectedFileId"
                :selectedLedgerId="$selectedLedgerId"
                :selectedColumnId="$selectedColumnId"
                :statusCounts="$listDefineCounts[$ledgerDefineId]['statuses'] ?? []"
                :hitCount="$listDefineCounts[$ledgerDefineId]['hits'] ?? null"
                :activeStatus="(string) $filterStatus"
                :canLoadMore="$streamMode === 'load' && $this->canLoadMore()"
                :columnPref="$columnPrefs[$ledgerDefineId] ?? ['hidden' => [], 'widths' => [], 'pin' => 0, 'folded' => false, 'order' => []]"
                :breadcrumbs="$breadcrumbsPerDefine[$ledgerDefineId] ?? []"
                :overallStats="$overallStatsByDefineId[$ledgerDefineId] ?? null"
                :latestRecordAt="$latestRecordAtByDefineId[$ledgerDefineId] ?? null"
                :shape="$effectiveShape"
                :canCreate="auth()->user()->can('ledgerCreate', $ledgerDefine)"
                :canUpdate="auth()->user()->can('ledgerUpdate', $ledgerDefine)"
                :canView="auth()->user()->can('ledgerView', $ledgerDefine)"
                :viewDenial="app(\App\Policies\LedgerDefinePolicy::class)->ledgerViewDenial(auth()->user(), $ledgerDefine)"
                :canManage="auth()->user()->can('update', $ledgerDefine)"
                :currentTenantId="$currentTenantId"
                :currentFolderId="$currentFolderId"
                :search="$search"
                :orderBy="$orderBy"
                :orderAsc="$orderAsc"
                :defaultSortColumns="$defaultSortColumns"
                :activeImportRunId="$activeImportRuns->get((int) $ledgerDefineId)?->id"
                :showRelevance="$useSemanticSearch && $search !== ''"
                :keywords="$keywords"
                :filter="$filter"
                :exportOptions="$this->exportSearchOptions"
                :fileMode="$fileMode" />
        @endforeach
        </div>
        @endforeach

        @if ($streamMode === 'load')
            {{-- 段階読み込み（モバイル、決定 10。モック v15 の .sentinel と .later）。末尾に近づくと自動で読み込み、ボタンでも読み込める。 --}}
            @php
                $loadedNow = min((int) $totalRecords, $this->loadedCount());
                $canLoadMore = $this->canLoadMore();
            @endphp
            {{-- 読み込みごとに要素を作り直す。同じ要素のままだと、新しい行がたたんだ台帳に入って目印が見えたままのとき、
                 x-intersect が二度と発火せず自動の読み込みが止まる。作り直せば、見えていればもう一度読み込む（上限で止まる）。 --}}
            <div class="ll-sentinel flex flex-col items-center gap-2 px-3 pb-5 pt-4 text-center" data-ll-sentinel wire:key="ll-sentinel-{{ $loadedNow }}"
                 @if ($canLoadMore) x-intersect.margin.160px="$wire.loadMore()" @endif>
                @if ($canLoadMore)
                    <button type="button" class="btn btn-outline btn-sm ll-tap-secondary" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">
                        <x-mary-icon name="o-chevron-down" class="h-4 w-4" /> {{ __('ledger.stream.load_more') }}
                    </button>
                    <x-v2.count icon="o-document-text" :label="__('ledger.stream.showing', ['loaded' => number_format($loadedNow), 'total' => number_format((int) $totalRecords)])">{{ number_format($loadedNow) }}/{{ number_format((int) $totalRecords) }}</x-v2.count>
                @elseif ($loadedNow < (int) $totalRecords)
                    <span class="text-sm text-base-content/70">{{ __('ledger.stream.limit', ['max' => number_format($this->loadMax())]) }}</span>
                @else
                    <span class="inline-flex items-center gap-1.5 text-sm text-base-content/70"><x-mary-icon name="o-check" class="h-4 w-4" aria-hidden="true" /> {{ __('ledger.stream.all_shown') }}
                        <x-v2.count icon="o-document-text" :label="__('ledger.stream.total', ['total' => number_format((int) $totalRecords)])">{{ number_format((int) $totalRecords) }}</x-v2.count></span>
                @endif
            </div>
            @if (! empty($laterDefines))
                <nav class="ll-later mx-3 mb-4 rounded-box border border-dashed border-base-300 p-1.5" aria-label="{{ __('ledger.stream.later') }}" data-ll-later>
                    <div class="flex items-center gap-1 px-1.5 py-1 text-xs font-bold text-base-content/70">
                        <x-mary-icon name="o-book-open" class="h-4 w-4" /> {{ __('ledger.stream.later') }}
                    </div>
                    @foreach ($laterDefines as $laterId => $later)
                        <button type="button" class="flex w-full items-center gap-2 rounded-lg px-1.5 text-left hover:bg-base-200 ll-tap-secondary"
                                wire:key="ll-later-{{ $laterId }}" wire:click="jumpToDefine({{ $laterId }})">
                            <span class="min-w-0 flex-1 truncate text-sm font-bold">{{ $later['title'] }}</span>
                            <span class="inline-flex items-center gap-1.5 text-xs text-base-content/70">
                                <x-v2.count :label="__('ledger.stream.later_count', ['count' => number_format($later['hits'])])">{{ number_format($later['hits']) }}</x-v2.count>
                                @if ($later['folded'])<span>{{ __('ledger.stream.later_folded') }}</span>@endif
                            </span>
                            <x-mary-icon name="o-chevron-right" class="h-4 w-4" />
                        </button>
                    @endforeach
                </nav>
            @endif
        @endif
    @endif
</div>
