@props([
    'folders' => [],
    'currentFolderId' => 1,
    'selectedFolderIds' => [],
    'selectedFolderChildrenIds' => [],
    'selectedFolderAncestorIds' => [],
    'writableFolderIds' => [],
    'readableFolderIds' => [],
    'manageableFolderIds' => [],
    'interactive' => true,
    'clickNavigatesToLedgerList' => false,
    'showPermissionTooltip' => true,
    'parentComponentId' => null,
    'favoriteFolderIds' => [],
    'showFavoriteToggle' => false,
    'folderCountMap' => [],
])
<ul class="tree">
    @foreach ($folders as $folder)
        @php
            $isOpen = $folder->isRoot()
                || $folder->id == $currentFolderId
                || in_array($folder->id, $selectedFolderIds)
                || in_array($folder->id, $selectedFolderChildrenIds)
                || in_array($folder->id, $selectedFolderAncestorIds);
            $hasChildren = $folder->children->isNotEmpty();

            // ADD-19: 台帳の枠組み数とレコード件数。folderCountMap を渡さない呼び出し元
            // （マイポータル）では空配列となり、バッジは描画されない。
            $counts = $folderCountMap[$folder->id] ?? null;
            $ownDefineCount = $counts['defines'] ?? 0;
            $ownRecordCount = $counts['records'] ?? 0;
            $subtreeDefineCount = $counts['subtree_defines'] ?? 0;
            $subtreeRecordCount = $counts['subtree_records'] ?? 0;
        @endphp
        <li class="{{ $folder->isRoot() ? 'root' : '' }}" wire:key="f_li_{{ $folder->id }}_{{ $isOpen ? 1 : 0 }}"
            {{--
                IMP-10: 一致判定は folderTreeFilter が入力 1 回につき 1 度だけ行い、
                各行はその結果集合を参照するだけにする。以前はここへ branch 文字列を
                埋めていたため、索引が行数ぶん複製されていた（#363）。
                isVisible は祖先の x-data（ツリーのカード側）から Alpine のスコープ鎖で解決される。
            --}}
            x-show="isVisible({{ $folder->id }})"
            x-data="{
                open: (function() {
                    {{-- 選択フォルダ・先祖フォルダは localStorage より強制展開を優先 --}}
                    @if ($isOpen) return true; @endif
                    try {
                        var state = JSON.parse(localStorage.getItem('folderTree') || '{}');
                        return state[{{ $folder->id }}] !== undefined ? state[{{ $folder->id }}] : false;
                    } catch(e) { return false; }
                })(),
                {{--
                    Issue #339: フィルタ中は branch 一致により子孫が強制展開される。
                    この間に toggleOpen() で open を直接書き換えると、フィルタ解除後に
                    永続化された open state が意図せず変わってしまう
                    （「フィルタ中は展開/折りたたみが効かない」不具合の原因）。
                    filterOverride はフィルタ中だけの一時的な開閉状態で、フィルタが
                    空になったタイミング（下の x-effect）でリセットされ、open には影響しない。
                --}}
                filterOverride: null,
                toggleOpen() {
                    if (q.trim() !== '') {
                        var currentlyExpanded = this.filterOverride !== null ? this.filterOverride : true;
                        this.filterOverride = !currentlyExpanded;
                        return;
                    }
                    this.open = !this.open;
                    try {
                        var state = JSON.parse(localStorage.getItem('folderTree') || '{}');
                        state[{{ $folder->id }}] = this.open;
                        localStorage.setItem('folderTree', JSON.stringify(state));
                    } catch(e) {}
                }
            }"
            x-effect="if (q.trim() === '') filterOverride = null">
            {{--
                2カラム構造（Sprint 7 → Sprint 8 改善）:
                  - .tree-row: width: 100% の flex コンテナ
                  - .tree-row-left: flex-1 min-w-0 + overflow-x: auto で横スクロール可能
                    アイコン・タイトル・バッジを whitespace-nowrap で 1 行表示し、
                    タイトルが長い場合に左部分のみスクロール。
                  - ボタン: shrink-0 で常に .tree-row の右端に固定（スクロールに追従しない）
                li は width: 100% でコンテナ幅に収まるため、
                どんなに深い階層でもボタンが表示領域外に出ない。
            --}}
            <div class="tree-row flex items-center" wire:key="f_row_{{ $folder->id }}_{{ $isOpen ? 1 : 0 }}">
                {{-- 左部分: スクロール可能エリア（flex-1 min-w-0 overflow-x-auto） --}}
                <div class="tree-row-left">
                    <a @if ($clickNavigatesToLedgerList)
                            href="{{ \App\Support\LedgerListUrl::byFolder($folder->id) }}"
                        @elseif ($interactive)
                            @if ($parentComponentId)
                                x-on:click.prevent="Livewire.find('{{ $parentComponentId }}').call('changeCurrentFolder', {{ $folder->id }})"
                            @else
                                x-on:click.prevent="Livewire.dispatch('currentFolderChangeRequested', { newFolderId: {{ $folder->id }} })"
                            @endif
                        @endif
                        @if ($folder->id == $currentFolderId)
                            {{-- Sprint 2: 選択中ノードを独立スクロール領域内に自動スクロール --}}
                            x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))"
                        @endif
                        @class([
                            'flex items-center gap-1 px-1 py-0.5 rounded cursor-pointer whitespace-nowrap',
                            'bg-secondary/30 text-secondary-content font-bold shadow-inner' => $folder->id == $currentFolderId,
                            'bg-info/10' => in_array($folder->id, $selectedFolderIds) && $folder->id != $currentFolderId,
                        ]) wire:key="f_lnk_{{ $folder->id }}">
                        {{--
                            アイコン部: daisyUI tooltip で権限ラベルを表示。
                            tooltip-right で右にポップアップ（サイドバー内での向き）。
                        --}}
                        @php
                            $permissionLabel = in_array($folder->id, $manageableFolderIds)
                                ? __('ledger.folder.manageable')
                                : (in_array($folder->id, $writableFolderIds)
                                    ? __('ledger.folder.writable')
                                    : (in_array($folder->id, $readableFolderIds)
                                        ? __('ledger.folder.readable')
                                        : __('ledger.no_view_permissions')));
                        @endphp
                        <span @class(['shrink-0', 'tooltip tooltip-right' => $showPermissionTooltip])
                            @if($showPermissionTooltip)
                                data-tip="{{ $permissionLabel }}"
                            @else
                                title="{{ $permissionLabel }}"
                            @endif
                            aria-label="{{ $permissionLabel }}">
                            @if ($folder->isRoot())
                                <i class="fas fa-home text-primary"></i>
                            @else
                                @php
                                    $color = 'text-secondary';
                                    if (in_array($folder->id, $manageableFolderIds)) {
                                        $color = 'text-accent';
                                    } elseif (in_array($folder->id, $writableFolderIds)) {
                                        $color = 'text-accent/90';
                                    } elseif (in_array($folder->id, $readableFolderIds)) {
                                        $color = 'text-accent/80';
                                    }
                                @endphp
                                <span class="fa-stack">
                                    @if (in_array($folder->id, $selectedFolderIds) || in_array($folder->id, $selectedFolderChildrenIds) || $folder->id == $currentFolderId)
                                        <i class="fas fa-folder-open {{ $color }} fa-stack-2x"></i>
                                    @else
                                        <i class="fas fa-folder {{ $color }} fa-stack-2x"></i>
                                    @endif
                                    @if (in_array($folder->id, $manageableFolderIds))
                                        <i class="fas fa-fw fa-gear text-base-100 fa-stack-1x"></i>
                                    @elseif(in_array($folder->id, $writableFolderIds))
                                        <i class="fas fa-fw fa-pen text-base-100 fa-stack-1x"></i>
                                    @elseif(in_array($folder->id, $readableFolderIds))
                                        <i class="fas fa-fw fa-eye text-base-100 fa-stack-1x"></i>
                                    @endif
                                </span>
                            @endif
                        </span>

                        {{-- タイトル: whitespace-nowrap で全文表示（左部分がスクロールするため truncate 不要） --}}
                        <span class="text-sm leading-tight">
                            @if ($folder->isRoot()) {{ __('ledger.folder.root') }} @else {{ $folder->title }} @endif
                        </span>

                        {{--
                            件数バッジ（ADD-19）: 枠組み数とレコード件数を 1 つのバッジに入れる。
                            バッジ 2 つに分けると 256px のドロワーで深さ 2 から横に見切れる
                            （実測: 申請書 8px、報告書 11px のはみ出し）。padding とギャップを
                            1 組にまとめることで約 16px を節約している。

                            塗りつぶし（badge-info）は直下の件数、枠線のみ（badge-outline）は
                            配下の合計を指す。直下に枠組みを持たない中間フォルダでもバッジを
                            出さないと、折りたたんだ初期状態でツリー全体からバッジが消える。

                            権限の無いフォルダにも表示する（件数はメタデータ層。Issue #357）。
                        --}}
                        @php
                            $showsDirectCounts = $ownDefineCount > 0;
                            $showsSubtreeCounts = ! $showsDirectCounts && $subtreeDefineCount > 0;
                            $badgeDefineCount = $showsDirectCounts ? $ownDefineCount : $subtreeDefineCount;
                            $badgeRecordCount = $showsDirectCounts ? $ownRecordCount : $subtreeRecordCount;
                            $countBadgeLabel = $showsDirectCounts
                                ? __('ledger.folder.count_badge_direct', [
                                    'defines' => $ownDefineCount,
                                    'records' => $ownRecordCount,
                                    'subtree_defines' => $subtreeDefineCount,
                                    'subtree_records' => $subtreeRecordCount,
                                ])
                                : __('ledger.folder.count_badge_subtree', [
                                    'defines' => $subtreeDefineCount,
                                    'records' => $subtreeRecordCount,
                                ]);
                        @endphp
                        {{--
                            ADD-20c Phase 4: 絞り込み中は母集団を「全件」から「一致した件数」へ
                            切り替える（§7.1）。同じ器に別の意味を持たせる形なので、色も変えて
                            状態を出す。絞り込みの有無で塗り分けの規則（塗り=直下 / 枠線=配下合計）
                            まで変えると、意味が 2 度変わって読めなくなるため、そこは保つ。

                            数え方は `folder-tree-filter.js` が持つ。在圏の規則は
                            `SearchScopeCandidateService::resolveDefineIds()` と同じ 3 つで、
                            フォルダ名が一致した部分木では名前の一致していない定義も数える。
                        --}}
                        @if ($showsDirectCounts || $showsSubtreeCounts)
                            @php
                                $badgeScope = $showsDirectCounts ? 'own' : 'subtree';
                                $filteredLabel = $showsDirectCounts
                                    ? __('ledger.folder.count_badge_filtered_direct', ['defines' => ':defines', 'records' => ':records'])
                                    : __('ledger.folder.count_badge_filtered_subtree', ['defines' => ':defines', 'records' => ':records']);
                            @endphp
                            <span class="shrink-0"
                                x-bind:title="isFiltering
                                    ? @js($filteredLabel)
                                        .replace(':defines', countFor({{ $folder->id }}, 'defines', '{{ $badgeScope }}', {{ $badgeDefineCount }}))
                                        .replace(':records', countFor({{ $folder->id }}, 'records', '{{ $badgeScope }}', {{ $badgeRecordCount }}))
                                    : @js($countBadgeLabel)">
                                <span class="badge badge-xs gap-1"
                                    x-bind:class="isFiltering
                                        ? '{{ $showsDirectCounts ? 'badge-success text-base-100' : 'badge-outline text-success' }}'
                                        : '{{ $showsDirectCounts ? 'badge-info text-base-100' : 'badge-outline text-base-content/60' }}'">
                                    <span class="inline-flex items-center gap-0.5">
                                        <i class="fas fa-book" style="font-size:8px;"></i><span
                                            x-text="countFor({{ $folder->id }}, 'defines', '{{ $badgeScope }}', {{ $badgeDefineCount }})">{{ $badgeDefineCount }}</span>
                                    </span>
                                    <span class="inline-flex items-center gap-0.5">
                                        <i class="fas fa-list-ul" style="font-size:8px;"></i><span
                                            x-text="countFor({{ $folder->id }}, 'records', '{{ $badgeScope }}', {{ $badgeRecordCount }})">{{ $badgeRecordCount }}</span>
                                    </span>
                                </span>
                            </span>
                        @endif
                    </a>
                </div>

                {{--
                    右端固定のボタン列: .tree-row の flex 子として shrink-0 で固定。
                    .tree-row 自体は width: 100% のため、ボタンは常に表示領域の右端に位置する。
                --}}
                <div class="shrink-0 flex items-center gap-1">
                    @if ($showFavoriteToggle && ! $folder->isRoot())
                        @php
                            $isFavorited = $favoriteFolderIds[$folder->id] ?? false;
                            $favoriteLabel = $isFavorited
                                ? __('ledger.folder.remove_from_favorites')
                                : __('ledger.folder.add_to_favorites');
                        @endphp
                        <button type="button"
                            wire:click.stop="toggleFavorite({{ $folder->id }})"
                            wire:key="f_fav_{{ $folder->id }}"
                            class="shrink-0 btn btn-square btn-ghost btn-xs {{ $isFavorited ? 'text-warning' : 'text-base-content/40 hover:text-base-content' }}"
                            aria-label="{{ $favoriteLabel }}"
                            aria-pressed="{{ $isFavorited ? 'true' : 'false' }}">
                            <x-mary-icon :name="$isFavorited ? 's-star' : 'o-star'" />
                        </button>
                    @endif
                    @if ($hasChildren)
                        <button
                            x-on:click="toggleOpen()"
                            :style="(q.trim() === '' ? open : (filterOverride !== null ? filterOverride : true)) ? 'transform: rotate(90deg); transition: transform 0.2s ease;' : 'transform: rotate(0deg); transition: transform 0.2s ease;'"
                            class="shrink-0 btn btn-ghost btn-xs p-0 w-6 h-6 min-h-0 text-base-content/40 hover:text-base-content tree-toggle-btn"
                            :aria-label="(q.trim() === '' ? open : (filterOverride !== null ? filterOverride : true)) ? '{{ __('ledger.folder.collapse') }}' : '{{ __('ledger.folder.expand') }}'"
                            :aria-expanded="(q.trim() === '' ? open : (filterOverride !== null ? filterOverride : true))">
                            <i class="fas fa-chevron-right text-xs"></i>
                        </button>
                    @else
                        <span class="shrink-0 w-6 tree-toggle-btn-placeholder"></span>
                    @endif
                </div>
            </div>

            @if ($hasChildren)
                {{--
                    Sprint 3: x-show + CSS height アニメーション
                    Issue #339: フィルタ中も、フィルタ中だけの一時的な開閉オーバーライド（filterOverride）を
                    反映した式で開閉可能にする。詳細は x-data 内の filterOverride のコメントを参照。
                --}}
                <div class="tree-collapse" x-show="(q.trim() === '' ? open : (filterOverride !== null ? filterOverride : true))" x-cloak
                    style="overflow: hidden;"
                    x-transition:enter="transition-all duration-200 ease-out"
                    x-transition:enter-start="opacity-0 max-h-0"
                    x-transition:enter-end="opacity-100 max-h-screen"
                    x-transition:leave="transition-all duration-150 ease-in"
                    x-transition:leave-start="opacity-100 max-h-screen"
                    x-transition:leave-end="opacity-0 max-h-0">
                    <x-folder.tree
                        :folders="$folder->children"
                        :interactive="$interactive"
                        :clickNavigatesToLedgerList="$clickNavigatesToLedgerList"
                        :showPermissionTooltip="$showPermissionTooltip"
                        :writableFolderIds="$writableFolderIds"
                        :readableFolderIds="$readableFolderIds"
                        :manageableFolderIds="$manageableFolderIds"
                        :currentFolderId="$currentFolderId ?? null"
                        :selectedFolderIds="$selectedFolderIds ?? []"
                        :selectedFolderChildrenIds="$selectedFolderChildrenIds ?? []"
                        :selectedFolderAncestorIds="$selectedFolderAncestorIds ?? []"
                        :parentComponentId="$parentComponentId"
                        :favoriteFolderIds="$favoriteFolderIds ?? []"
                        :showFavoriteToggle="$showFavoriteToggle ?? false"
                        :folderCountMap="$folderCountMap ?? []" />
                </div>
            @endif
        </li>
    @endforeach
</ul>
