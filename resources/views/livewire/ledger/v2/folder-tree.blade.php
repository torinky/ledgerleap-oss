@php
    $searchIndex = [];
    $parents = [];
    $folderHasChildren = [];
    $defaults = [];
    foreach ($rows as $row) {
        $searchIndex[$row['key']] = $row['search'];
        $parents[$row['key']] = $row['parentKey'];
        if ($row['parentKey'] !== null) {
            $folderHasChildren[$row['parentKey']] = true;
        }
    }
    foreach ($crumbs as $crumb) {
        // 今いるフォルダまでの経路を初期展開にする（モックの OPEN.add と同じ）。利用者の開閉は localStorage が上書きする。
        $defaults[] = 'f'.$crumb['id'];
    }
    $treeData = [
        'search' => $searchIndex,
        'parents' => $parents,
        'folders' => $folderHasChildren,
        'defaults' => array_values(array_unique($defaults)),
    ];
@endphp

{{-- 新一覧のフォルダドロワーのツリー表（#514）。モック v15 の 5 列。端末側の開閉と名前で探すは Alpine が持つ。 --}}
<div class="ll-v2-tree" x-data="ledgerV2FolderTree(@js($treeData))"
     @ll-rail-focus.window="focusSection($event.detail.target)"
     @ll-tree-collapse-all.window="collapseAll()">

    {{-- 今いるフォルダのパンくず --}}
    <div class="ll-v2-tree-ctx" title="{{ __('ledger.v2_tree.current_location') }}">
        <x-mary-icon name="o-folder-open" class="h-4 w-4 shrink-0 text-primary" />
        <span class="ll-v2-tree-ctx-text">
            @foreach ($crumbs as $i => $crumb)
                @if ($i > 0)
                    <span class="ll-v2-tree-sep" aria-hidden="true">›</span>
                @endif
                @if ($crumb['isCurrent'])
                    <b title="{{ $crumb['name'] }}">{{ $crumb['name'] }}</b>
                @else
                    <button type="button" class="ll-v2-tree-crumb" wire:click="navigateTo({{ $crumb['id'] }})"
                            title="{{ __('ledger.v2_tree.move_to', ['name' => $crumb['name']]) }}">{{ $crumb['name'] }}</button>
                @endif
            @endforeach
        </span>
        {{-- フォルダ単位の操作（モック v15 の rctx-act）。旧一覧のフォルダ見出しのモーダルと同じ。 --}}
        <span class="inline-flex shrink-0 items-center gap-0.5">
            <button type="button" class="btn btn-ghost btn-xs btn-square ll-icon-btn tooltip tooltip-bottom" wire:click="openFolderPermission"
                    data-tip="{{ __('ledger.v2_tree.folder_permission') }}" aria-label="{{ __('ledger.v2_tree.folder_permission') }}" data-ll-folder-permission>
                <x-mary-icon name="o-shield-check" class="h-4 w-4" />
            </button>
            <button type="button" class="btn btn-ghost btn-xs btn-square ll-icon-btn tooltip tooltip-bottom" wire:click="openFolderActivity"
                    data-tip="{{ __('ledger.v2_tree.folder_activity') }}" aria-label="{{ __('ledger.v2_tree.folder_activity') }}" data-ll-folder-activity>
                <x-mary-icon name="o-clock" class="h-4 w-4" />
            </button>
            {{-- フォルダの設定と、この中に作成（#576 X12）。ボタンを 4 つ並べると 300px のドロワーで窮屈になるので、アイコンの 1 つにまとめてメニューにする。
                 出し分けは帯の「このフォルダー」メニューと同じ。開く操作は親（V2\IndexManager）が Gate で検査し直す。 --}}
            @php
                $treeFolder = $this->currentFolderModel();
                $treeCanEdit = $treeFolder && \Illuminate\Support\Facades\Gate::allows('update', $treeFolder);
                $treeCanCreateFolder = $treeFolder && \Illuminate\Support\Facades\Gate::allows('create', [\App\Models\Folder::class, $treeFolder]);
                $treeCanCreateDefine = $treeFolder && app(\App\Services\UserService::class)->hasPermission(auth()->user(), 'create_ledger_defines');
            @endphp
            @if ($treeCanEdit || $treeCanCreateFolder || $treeCanCreateDefine)
                <span class="relative inline-flex" x-data="llMenuButton" @click.outside="hide(false)" @click="onItemClick($event)">
                    <button type="button" x-ref="btn" class="btn btn-ghost btn-xs btn-square ll-icon-btn tooltip tooltip-bottom" @click="toggle()" @keydown="onButtonKey($event)" :aria-expanded="open" aria-haspopup="menu"
                            data-tip="{{ __('ledger.v2_tree.strip_menu_title') }}" aria-label="{{ __('ledger.v2_tree.strip_menu_title') }}" data-ll-folder-menu>
                        <x-mary-icon name="o-ellipsis-horizontal" class="h-4 w-4" />
                    </button>
                    <ul class="menu absolute right-0 top-full z-50 mt-1 w-60 max-w-[calc(100vw-1.5rem)] rounded-box border border-base-300 bg-base-100 p-1 shadow" role="menu"
                        x-ref="list" @keydown="onListKey($event)" x-show="open" x-cloak style="display: none" data-ll-folder-menu-list>
                        @if ($treeCanEdit)
                            <li role="none"><button type="button" role="menuitem" data-ll-tree-menu-item data-ll-tree-menu="folder-setting" wire:click="$parent.openFolderSheet({{ $treeFolder->id }})">
                                <x-mary-icon name="o-cog-6-tooth" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_folder_setting') }}</button></li>
                        @endif
                        @if ($treeCanCreateFolder || $treeCanCreateDefine)
                            <li class="menu-title">{{ __('ledger.v2_tree.menu_create_heading') }}</li>
                        @endif
                        @if ($treeCanCreateFolder)
                            <li role="none"><button type="button" role="menuitem" data-ll-tree-menu-item data-ll-tree-menu="folder-create" wire:click="$parent.openFolderSheet(null, {{ $treeFolder->id }})">
                                <x-mary-icon name="o-folder-plus" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_create_folder') }}</button></li>
                        @endif
                        @if ($treeCanCreateDefine)
                            <li role="none"><button type="button" role="menuitem" data-ll-tree-menu-item data-ll-tree-menu="define-create" wire:click="$parent.openDefineCreate(false)">
                                <x-mary-icon name="o-document-plus" class="h-4 w-4" /> {{ __('ledger.v2_tree.menu_create_define') }}</button></li>
                            <li role="none"><button type="button" role="menuitem" data-ll-tree-menu-item data-ll-tree-menu="define-copy" wire:click="$parent.openDefineCreate(true)">
                                <x-mary-icon name="o-document-duplicate" class="h-4 w-4" /> {{ __('ledger.define_v2.create.entry_pick') }}</button></li>
                        @endif
                    </ul>
                </span>
            @endif
        </span>
    </div>

    {{-- 対象の要約 --}}
    <div class="ll-v2-tree-sum" data-ll-scope-summary>
        <x-mary-icon name="o-funnel" class="h-3.5 w-3.5 shrink-0" />
        <span>{{ __('ledger.v2_tree.scope_label') }}</span>
        <span class="ll-v2-tree-sum-count font-mono">{{ $summary['included'] }}/{{ $summary['total'] }}</span>
        <span>{{ __('ledger.v2_tree.scope_unit') }}</span>
        <span class="ll-v2-tree-sum-ex" title="{{ implode('、', $summary['excluded']) }}">
            {{ empty($summary['excluded']) ? __('ledger.v2_tree.scope_all_included') : __('ledger.v2_tree.scope_excluded', ['names' => implode('、', $summary['excluded'])]) }}
        </span>
        <span class="inline-flex items-center gap-1">
            <button type="button" class="btn btn-ghost btn-xs" wire:click="selectAllDefines"
                    @disabled(empty($summary['excluded'])) title="{{ __('ledger.v2_tree.scope_all_title') }}">
                {{ __('ledger.v2_tree.scope_all') }}
            </button>
            <button type="button" class="btn btn-ghost btn-xs" wire:click="selectDirectDefinesOnly"
                    title="{{ __('ledger.v2_tree.scope_direct_title') }}">
                {{ __('ledger.v2_tree.scope_direct') }}
            </button>
        </span>
    </div>

    {{-- 名前で探す --}}
    <div class="ll-v2-tree-search">
        <label class="ll-v2-tree-search-box">
            <x-mary-icon name="o-magnifying-glass" class="h-4 w-4 shrink-0 opacity-60" />
            <input x-ref="treeSearch" x-model="q" type="search" class="ll-v2-tree-search-input"
                   placeholder="{{ __('ledger.v2_tree.search_placeholder') }}"
                   aria-label="{{ __('ledger.v2_tree.search_placeholder') }}" />
        </label>
        <button type="button" class="btn btn-ghost btn-xs btn-square" x-show="q.length > 0" x-cloak
                x-on:click="q = ''" aria-label="{{ __('ledger.v2_tree.search_clear') }}">
            <x-mary-icon name="o-x-mark" class="h-4 w-4" />
        </button>
    </div>

    {{-- 権限の印の凡例（2026-11-25、マイポータルと同じ案 A） --}}
    <x-folder.permission-legend class="px-2 pb-1" />

    {{-- 列の見出しは 1 回だけ。行には言葉を添えない --}}
    <div class="ll-v2-tgrid-head" aria-hidden="true">
        <span>{{ __('ledger.v2_tree.col_name') }}</span>
        <span title="{{ __('ledger.v2_tree.col_count_title') }}">{{ __('ledger.v2_tree.col_count') }}</span>
        <span title="{{ __('ledger.v2_tree.col_latest_title') }}">{{ __('ledger.v2_tree.col_latest') }}</span>
        <span title="{{ __('ledger.v2_tree.col_favorite') }}">★</span>
        <span title="{{ __('ledger.v2_tree.col_target_title') }}">{{ __('ledger.v2_tree.col_target') }}</span>
    </div>

    {{-- お気に入りの節（モック v15 の tsec と favs）。お気に入りがあるときだけ先頭に出す。名前で探す中は出さない。
         行はお気に入りの付け外しと移動を持ち、対象のチェックは #551 のフラグが true のときだけ持つ。 --}}
    @if (! empty($favorites))
        <div x-show="! nq" x-cloak role="tree" aria-label="{{ __('ledger.v2_tree.favorites_section') }}">
            <div class="ll-v2-tsec" data-ll-fav-section>
                <x-mary-icon name="o-star" class="h-3.5 w-3.5" />
                <span>{{ __('ledger.v2_tree.favorites_section') }}</span>
            </div>
            @foreach ($favorites as $row)
                <div class="ll-v2-tn is-folder" role="treeitem" aria-level="1" wire:key="fav-{{ $row['id'] }}" data-ll-fav-key="{{ $row['key'] }}" style="--d: 0">
                    <span class="ll-v2-tn-name">
                        <span class="ll-v2-tn-disc is-leaf" aria-hidden="true"></span>
                        <x-folder.permission-mark :level="$row['perm']" />
                        <button type="button" @class(['ll-v2-tn-label', 'text-base-content/45' => $row['perm'] === 'none'])
                                wire:click="navigateTo({{ $row['id'] }})"
                                title="{{ __('ledger.v2_tree.move_folder', ['name' => $row['name']]) }}">
                            <span>{{ $row['name'] }}</span>
                        </button>
                    </span>
                    <span class="ll-v2-tn-n" title="{{ $row['countTitle'] }}">{{ $row['count'] }}</span>
                    <span class="ll-v2-tn-upd" title="{{ $row['latest'] }}">{{ $row['latest'] !== '' ? mb_substr($row['latest'], 5) : '—' }}</span>
                    <span class="ll-v2-tn-fav">
                        <button type="button" class="on"
                                wire:click="toggleFavorite({{ $row['id'] }})"
                                aria-pressed="true"
                                aria-label="{{ __('ledger.folder.remove_from_favorites') }}">
                            <x-mary-icon name="s-star" class="h-4 w-4" />
                        </button>
                    </span>
                    <span class="ll-v2-tn-chk">
                        @if ($scopeExclave)
                            <x-ledger-v2.target-checkbox :row="$row" />
                        @endif
                    </span>
                </div>
            @endforeach
            <div class="ll-v2-tsec">{{ __('ledger.v2_tree.all_folders_section') }}</div>
        </div>
    @endif
    {{-- ツリー表。行は平坦に描き、入れ子の見え方は --d のインデントで出す。開閉と名前で探すは Alpine。 --}}
    <div class="ll-v2-tlist" role="tree" aria-label="{{ __('ledger.v2_tree.title') }}">
        @foreach ($rows as $row)
            <div class="ll-v2-tn @if ($row['isFolder']) is-folder @else is-leaf @endif"
                 @if ($row['isFolder']) :class="{ 'is-current': isCur({{ $row['id'] }}) }" @endif
                 role="treeitem" aria-level="{{ $row['depth'] + 1 }}" data-ll-key="{{ $row['key'] }}"
                 @if ($row['isFolder']) x-bind:aria-expanded="isOpen('{{ $row['key'] }}')" @endif
                 @if ($row['isFolder'] && $row['inScope'] && $row['tri'] === 'false') data-ll-ex @endif
                 x-show="visible('{{ $row['key'] }}')" x-collapse.duration.200ms x-cloak
                 style="--d: {{ $row['depth'] }}">
                <span class="ll-v2-tn-name">
                    @if ($row['isFolder'])
                        @if (isset($folderHasChildren[$row['key']]))
                            <button type="button" class="ll-v2-tn-disc"
                                    x-on:click="toggleOpen('{{ $row['key'] }}')"
                                    x-bind:aria-expanded="isOpen('{{ $row['key'] }}')"
                                    aria-label="{{ __('ledger.folder.expand') }}">
                                <i class="fas fa-chevron-right" x-bind:class="isOpen('{{ $row['key'] }}') ? 'rotate-90' : ''"></i>
                            </button>
                        @else
                            <span class="ll-v2-tn-disc is-leaf" aria-hidden="true"></span>
                        @endif
                        {{-- 権限の印（2026-11-25、マイポータルと同じ案 A）。開閉の形は Alpine の isOpen に追従する。 --}}
                        @php($openExpr = "isOpen('".$row['key']."')")
                        <x-folder.permission-mark :level="$row['perm']" :open-expr="$openExpr" />
                    @else
                        <span class="ll-v2-tn-disc is-leaf" aria-hidden="true"></span>
                        <i class="fas fa-book shrink-0 text-base-content/60"></i>
                    @endif
                    <button type="button" @class(['ll-v2-tn-label', 'text-base-content/45' => $row['isFolder'] && $row['perm'] === 'none'])
                            @if ($row['isFolder']) @click="cur = {{ $row['id'] }}" @endif
                            wire:click="{{ $row['isFolder'] ? 'navigateTo('.$row['id'].')' : 'focusDefine('.$row['id'].')' }}"
                            title="{{ $row['isFolder'] ? __('ledger.v2_tree.move_folder', ['name' => $row['name']]) : __('ledger.v2_tree.move_ledger', ['name' => $row['name']]) }}">
                        <span x-html="hl(@js($row['name']))">{{ $row['name'] }}</span>
                    </button>
                </span>

                <span class="ll-v2-tn-n" title="{{ $row['countTitle'] }}">{{ $row['count'] }}</span>
                <span class="ll-v2-tn-upd" title="{{ $row['latest'] }}">{{ $row['latest'] !== '' ? mb_substr($row['latest'], 5) : '—' }}</span>

                <span class="ll-v2-tn-fav">
                    @if ($row['isFolder'])
                        <button type="button" class="{{ $row['isFavorite'] ? 'on' : '' }}"
                                wire:click="toggleFavorite({{ $row['id'] }})"
                                aria-pressed="{{ $row['isFavorite'] ? 'true' : 'false' }}"
                                aria-label="{{ $row['isFavorite'] ? __('ledger.folder.remove_from_favorites') : __('ledger.folder.add_to_favorites') }}">
                            <x-mary-icon :name="$row['isFavorite'] ? 's-star' : 'o-star'" class="h-4 w-4" />
                        </button>
                    @endif
                </span>

                <span class="ll-v2-tn-chk">
                    @if ($row['inScope'] || ($scopeExclave && $row['isFolder']))
                        <x-ledger-v2.target-checkbox :row="$row" />
                    @endif
                </span>
            </div>
        @endforeach
    </div>

    {{-- 名前で探すに 1 行も一致しなかったとき --}}
    <div x-show="nq && matchingSet().size === 0" x-cloak class="py-3">
        <x-ledger.empty-message />
    </div>
</div>
