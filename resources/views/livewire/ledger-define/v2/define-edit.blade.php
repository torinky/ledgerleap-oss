{{-- 台帳定義の編集 v2（#542 X4）。モック v13 の「定義の編集（列と並び）」。
     上部バーと .ll-shell（表示の設定 data-density、data-text）は部品の外（ledgerDefine/v2/edit.blade.php）が持つ。
     この部品は、その .ll-shell の中の本体（見出し、構造、中身、保存バー、プレビュー、確認）だけを描く。 --}}
<div class="flex min-h-0 w-full flex-1 flex-col" data-ll-define-edit data-pv-key="{{ \App\Support\DefinePreviewChannel::key(tenant()->getTenantKey(), auth()->id(), $ledgerDefineRecord->id) }}" data-pv-url="{{ route('ledgerDefine.preview', ['tenant' => tenant()->getTenantKey(), 'ledgerDefineId' => $ledgerDefineRecord->id]) }}"
     x-data="llDefineStructure(@js($selectMode), @js($selectMode === 'client' ? null : $selectedId), @js(__('ledger.define_v2.say')), @js(__('ledger.define_v2.summary')), @js(__('ledger.form.group_default')), @js($columnInputTypes), @js(__('ledger.define_v2.edit.locked_banner')), @js(__('ledger.define_v2.edit.locked_row')), @js(['treeValue' => __('ledger.define_v2.edit.tree_resize_value'), 'treeReset' => __('ledger.define_v2.edit.tree_resize_reset'), 'error' => __('ledger.define_v2.edit.row_error'), 'changed' => __('ledger.define_v2.edit.row_changed'), 'moved' => __('ledger.define_v2.edit.row_moved'), 'required' => __('ledger.define_v2.edit.required'), 'unique' => __('ledger.define_v2.edit.field_unique'), 'disclose' => __('ledger.define_v2.edit.disclose_identity'), 'reverted' => __('ledger.define_v2.edit.column_reverted'), 'newGroup' => __('ledger.define_v2.edit.new_group_name'), 'typeIcons' => $columnInputTypeIcons, 'errNameEmpty' => __('ledger.define_v2.edit.err_name_empty'), 'errNameRequired' => __('ledger.define_v2.edit.err_name_required'), 'errItem' => __('ledger.define_v2.edit.err_item'), 'noName' => __('ledger.define_v2.edit.no_name'), 'columnLabel' => __('ledger.define_v2.edit.column_id')]))"
     x-on:message.window="pvMessage($event)"
     @beforeunload.window="if (! leaving && (changed() > 0 || movedCount() > 0)) { $event.preventDefault(); $event.returnValue = '' }">

    {{-- 見出し --}}
    <div class="flex flex-none flex-wrap items-center gap-x-2 gap-y-1 border-b border-base-300 bg-base-100 px-3 py-2" data-define="head">
        <a class="btn btn-ghost btn-sm min-w-[var(--ll-hit)]" href="{{ route('ledgerV2.byDefine', ['tenant' => tenant()->getTenantKey(), 'defineId' => $ledgerDefineRecord->id]) }}"
           @click="if (changed() > 0 || movedCount() > 0) { $event.preventDefault(); remember(); leaveOpen = true }" x-ref="backLink" data-define="back">
            <x-mary-icon name="o-arrow-left" class="h-4 w-4"/><span class="max-sm:hidden">{{ __('ledger.define_v2.edit.back_to_list') }}</span>
        </a>
        <div class="min-w-0 flex-1 basis-40">
            <div class="truncate text-xs text-base-content/60">{{ $folderName }}</div>
            <h2 class="flex items-center gap-1.5 font-bold"><x-mary-icon :name="\App\Support\SectionIcon::of('define')" class="h-4 w-4 flex-none" /><span class="min-w-0 break-words" data-define="title">{{ $ledgerDefineRecord->title }}</span></h2>
        </div>
        {{-- 機密区分のチップと、版、最終変更者、最終更新日時の 1 行（モック v13、#568 R-A03、R-A05）。狭い幅（lg 未満）は別の段へ回し、定義名を切らない。
             ワークフローは見出しに置かない（X7）。 --}}
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 max-lg:order-last max-lg:basis-full" data-define="head-meta">
            {{-- 一覧の台帳の見出しと同じ小さなチップ（.ll-conf）。浮く判子（confidentiality-stamp）は fixed で、375px で定義名に重なった（2026-11-07 実測）。 --}}
            @if ($headConfidentiality)
                @php
                    $headConfScopes = collect($headConfidentiality['scope_labels'] ?? [])->map(fn ($s) => is_array($s) ? ($s['name'] ?? '') : $s)->filter()->implode(', ');
                    $headConfTitle = __($headConfidentiality['inherited'] ? 'ledger.v2_grid.conf_chip_inherited' : 'ledger.v2_grid.conf_chip_direct', ['label' => $headConfidentiality['label']])
                        .($headConfScopes !== '' ? ' | '.__('ledger.confidentiality.tooltip.scope_label', ['scopes' => $headConfScopes]) : '');
                @endphp
                <x-v2.confidentiality :level="$headConfidentiality['level']" :label="$headConfidentiality['label']" title="{{ $headConfTitle }}" data-define="head-conf" />
            @endif
            {{-- 375px では見出しが高くなるので出さず、台帳の設定のタブの先頭に出す（利用者、2026-11-05） --}}
            <p class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-base-content/60 max-sm:hidden" data-define="meta">
                <span>{{ __('ledger.version') }} {{ $ledgerDefineRecord->version }}</span>
                <span>{{ __('ledger.modified_by') }}: {{ $ledgerDefineRecord->modifier?->name }}</span>
                <span>{{ __('ledger.last_updated_at') }}: {{ $ledgerDefineRecord->updated_at?->format('Y-m-d H:i') }}</span>
            </p>
        </div>
        <div class="join">
            <button type="button" class="btn btn-sm join-item min-w-[var(--ll-hit)]" :class="pv ? 'btn-active' : ''" @click="openPreview()" data-define="preview">
                <x-mary-icon name="o-eye" class="h-4 w-4"/><span class="max-sm:hidden">{{ __('ledger.define_v2.edit.preview') }}</span>
            </button>
            <a class="btn btn-sm join-item btn-square min-w-[var(--ll-hit)]" href="{{ route('ledgerDefine.preview', ['tenant' => tenant()->getTenantKey(), 'ledgerDefineId' => $ledgerDefineRecord->id]) }}" target="_blank" rel="noopener"
               @click="pvTabOpened()" aria-label="{{ __('ledger.define_v2.preview.new_tab_aria') }}" title="{{ __('ledger.define_v2.preview.new_tab_aria') }}" data-define="head-preview-new-tab">
                <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4"/>
            </a>
        </div>
        {{-- その他の操作（DF-A08）。台帳の削除は、削除の権限がある人にだけ出す。押すと確認が出る（記録の件数つき）。 --}}
        @can('delete', $ledgerDefineRecord)
            <div class="relative" x-data="llMenuButton" @click.outside="hide(false)" @click="onItemClick($event)" data-define="more">
                <button type="button" x-ref="btn" class="btn btn-ghost btn-sm btn-square" @click="toggle()" @keydown="onButtonKey($event)" :aria-expanded="open" aria-haspopup="menu"
                        aria-label="{{ __('ledger.define_v2.edit.more') }}" title="{{ __('ledger.define_v2.edit.more') }}" data-define="more-btn"><x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5"/></button>
                <ul class="menu absolute right-0 top-full z-50 mt-1 w-56 rounded-box border border-base-300 bg-base-100 p-1 shadow" role="menu" x-ref="list" @keydown="onListKey($event)" x-show="open" x-cloak style="display: none">
                    <li role="none"><button type="button" role="menuitem" class="text-error" @click="openDelete()" data-define="delete-open"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.delete_menu') }}</button></li>
                </ul>
            </div>
        @endcan
    </div>

    {{-- 編集する部分のタブ。台帳の設定と列は同じ 1 つの保存（下の保存バー）に載る。
         タブの名前は短く保ち（NN/g「Tabs, Used Right」）、説明はタブの外（広い幅の右）に出す。選んだタブは、下線と太字と地色の 3 つで示す。
         作りは WAI-ARIA APG のタブ（tablist、tab、tabpanel、矢印、Home、End、選んだタブだけ tabindex 0）。
         狭い幅（sm 未満）は、親指で届く下の切り替えにして保存バーのすぐ上に置く（NN/g のタブバー。2 つ、アイコンと名前つき）。 --}}
    <div class="flex flex-none items-center border-b border-base-300 bg-base-100 px-2 max-sm:order-[90] max-sm:border-b-0 max-sm:border-t max-sm:px-0" data-define="tabs-bar">
        <div role="tablist" aria-label="{{ __('ledger.define_v2.edit.tabs_label') }}" class="tabs tabs-lift ll-tabs-join flex-none flex-nowrap max-sm:tabs-bottom max-sm:grid max-sm:w-full max-sm:grid-cols-2" data-define="tabs"
             @keydown="tabKey($event)">
            <button type="button" role="tab" id="define-tab-settings" aria-controls="define-panel-settings" class="tab min-h-[var(--ll-hit)] gap-2 whitespace-nowrap max-sm:flex-col max-sm:gap-0.5 max-sm:py-1 max-sm:text-xs"
                    :class="tab === 'settings' ? 'tab-active font-bold' : ''" :aria-selected="tab === 'settings'" :tabindex="tab === 'settings' ? 0 : -1"
                    @click="tab = 'settings'" data-define="tab-settings">
                <x-mary-icon name="o-cog-6-tooth" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.tab_settings') }}
                @if ($errors->hasAny(['title', 'parentFolderId', 'confidentialityLevel', 'confidentialityScopes', 'createDescription', 'listDescription', 'detailDescription']))
                    <span class="text-error" role="status" data-define="settings-error"><x-mary-icon name="o-exclamation-triangle" class="h-4 w-4"/><span class="sr-only">{{ __('ledger.define_v2.edit.settings_error') }}</span></span>
                @endif
            </button>
            <button type="button" role="tab" id="define-tab-columns" aria-controls="define-panel-columns" class="tab min-h-[var(--ll-hit)] gap-2 whitespace-nowrap max-sm:flex-col max-sm:gap-0.5 max-sm:py-1 max-sm:text-xs"
                    :class="tab === 'columns' ? 'tab-active font-bold' : ''" :aria-selected="tab === 'columns'" :tabindex="tab === 'columns' ? 0 : -1"
                    @click="tab = 'columns'" data-define="tab-columns">
                <x-mary-icon name="o-queue-list" class="h-4 w-4"/><span class="inline-flex items-center gap-1">{{ __('ledger.define_v2.edit.tab_columns') }}<span class="badge border-base-300 bg-base-300 text-base-content badge-sm" x-text="cols.length"></span></span>
            </button>
        </div>
        <p class="ml-3 min-w-0 flex-1 truncate text-xs text-base-content/60 max-lg:hidden" data-define="tab-hint" x-text="tab === 'settings' ? @js(__('ledger.define_v2.edit.tab_settings_hint')) : @js(__('ledger.define_v2.edit.tab_columns_hint'))"></p>
    </div>

    {{-- 点検待ちと承認待ちがあるあいだ（DF-A09）。止める理由は、押す前に見せる。本体の判定は保存（canModifyColumns）が持つ。 --}}
    <div class="flex-none border-b border-warning/40 bg-warning/10 px-3 py-1.5 text-xs" x-show="locked" x-cloak role="status" data-define="locked">
        <x-mary-icon name="o-lock-closed" class="mr-1 inline h-4 w-4"/><span x-text="lockedMessage"></span>
    </div>

    {{-- 誤りの帯（モック v13 の define-error、#568 R-A41）。件数と、誤りのある列か項目へのリンク。押すとその列を選んで欄へ焦点を移す。
         保存の前は、木の赤と同じ判定（表示名が空）を、保存のあとは、サーバーの検証の誤り（errorItems）を足して出す。 --}}
    <div class="flex-none border-b border-error/40 bg-error/10 px-3 py-1.5 text-xs" x-show="errList().length > 0" x-cloak role="alert" data-define="error-band">
        <div class="flex max-h-24 flex-wrap items-baseline gap-x-1 gap-y-0.5 overflow-y-auto">
            <x-mary-icon name="o-exclamation-triangle" class="mr-1 inline h-4 w-4 flex-none self-center text-error"/>
            <span class="font-medium" x-text="fmt(@js(__('ledger.define_v2.edit.error_band')), { n: errList().length })" data-define="error-band-count"></span>
            <template x-for="(e, i) in errList()" :key="e.key">
                <span><span x-show="i > 0" aria-hidden="true"> ・ </span><a href="#" class="link" @click.prevent="goError(e)" x-text="e.text" data-define="error-link"></a></span>
            </template>
        </div>
    </div>

    <div class="flex min-h-0 flex-1" x-show="tab === 'columns'" role="tabpanel" id="define-panel-columns" aria-labelledby="define-tab-columns" data-define="columns-pane">
        {{-- 構造（木）。$wire.columns を直接読み、並べ替えと区切りの名前の変更は往復しない。 --}}
        <aside class="relative flex min-h-0 w-full flex-none flex-col border-r border-base-300 bg-base-100 md:w-[var(--ll-tree-w-user,var(--ll-tree-w))]" data-define="tree-aside"
               :class="mview === 'detail' ? 'max-md:hidden' : ''" aria-label="{{ __('ledger.define_v2.edit.structure_label') }}" wire:ignore>
            <div class="flex flex-none flex-wrap items-center gap-1 border-b border-base-300 p-2">
                <label class="input input-sm flex min-w-0 flex-1 items-center gap-1">
                    <x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60"/>
                    <input class="w-full" placeholder="{{ __('ledger.define_v2.edit.search_columns') }}" x-model="q">
                </label>
                <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="{{ __('ledger.define_v2.edit.collapse_all') }}" @click="setAll(false)"><x-mary-icon name="o-chevron-double-up" class="h-4 w-4"/></button>
                <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="{{ __('ledger.define_v2.edit.expand_all') }}" @click="setAll(true)"><x-mary-icon name="o-chevron-double-down" class="h-4 w-4"/></button>
            </div>
            <div class="flex flex-none flex-wrap items-center gap-2 border-b border-base-300 px-2 py-1 text-xs">
                <label class="flex items-center gap-1"><x-mary-icon name="o-eye" class="h-4 w-4 opacity-60"/><span class="sr-only">{{ __('ledger.define_v2.edit.level_filter') }}</span>
                    <select class="select select-xs w-auto" x-model.number="lvFilter" data-define="level-filter">
                        <option value="0">{{ __('ledger.define_v2.edit.level_all') }}</option>
                        <option value="1">{{ __('ledger.define_v2.edit.level_upto', ['n' => 1]) }}</option>
                        <option value="2">{{ __('ledger.define_v2.edit.level_upto', ['n' => 2]) }}</option>
                    </select>
                </label>
                <span class="text-base-content/60" x-show="lvFilter > 0" x-cloak x-text="fmt(@js(__('ledger.define_v2.edit.level_shown')), { n: shownCount() })"></span>
            </div>
            <p class="flex-none border-b border-base-300 px-2 py-1 text-xs text-base-content/60" data-define="grab-hint"><x-mary-icon name="o-bars-2" class="mr-1 inline h-3 w-3"/>{{ __('ledger.define_v2.edit.grab_hint') }}<span class="max-sm:hidden">{{ __('ledger.define_v2.edit.grab_hint_drag') }}</span><span class="max-sm:hidden"> {{ __('ledger.define_v2.edit.grab_hint_menu') }}</span></p>
            <div class="@container min-h-0 flex-1 overflow-y-auto p-1 text-sm" role="tree" aria-label="{{ __('ledger.define_v2.edit.tree_label') }}" data-define="tree"
                 x-effect="groups; locked; narrow; $nextTick(() => syncSortable())" @keydown="treeKey($event)">
                <template x-for="(g, gi) in groups" :key="g.key">
                    <div class="mb-1" role="treeitem" aria-level="1" :aria-expanded="isOpen(g)" :data-gkey="g.key" :aria-label="g.name">
                        <div class="ll-ghead flex min-h-[var(--ll-hit)] items-center gap-1 rounded px-1 py-[var(--ll-pad-y)] font-bold sm:cursor-grab" data-nav :tabindex="isStop('g:' + g.key) ? 0 : -1" @focus="navKey = 'g:' + g.key" aria-keyshortcuts="Space"
                             :class="grab?.active && grabId === 'g:' + g.key ? 'ring-2 ring-primary bg-primary/10' : ''" @keydown="groupKey($event, g)">
                            <span class="ll-drag-g opacity-40 max-sm:hidden" :class="locked ? 'invisible' : ''" aria-hidden="true" title="{{ __('ledger.define_v2.edit.drag_handle_group') }}"><x-mary-icon name="o-bars-2" class="h-4 w-4"/></span>
                            <button type="button" tabindex="-1" class="btn btn-ghost btn-xs btn-square" @click="toggle(g)" :aria-label="isOpen(g) ? @js(__('ledger.define_v2.edit.close')) : @js(__('ledger.define_v2.edit.open'))">
                                <x-mary-icon name="o-chevron-right" class="h-4 w-4 transition-transform duration-200" ::class="isOpen(g) ? 'rotate-90' : ''"/>
                            </button>
                            <x-mary-icon name="o-folder" class="h-4 w-4 text-base-content/50"/>
                            <template x-if="renaming !== g.key">
                                <span class="min-w-0 truncate" x-text="g.name"></span>
                            </template>
                            <template x-if="renaming === g.key">
                                <input class="input input-sm min-w-0 flex-1 font-normal" x-model="renameVal" x-init="$nextTick(() => { $el.focus(); $el.select() })"
                                       @keydown.enter.prevent="commitRename(g)" @keydown.escape.stop="renaming = null" @blur="commitRename(g)" data-define="rename">
                            </template>
                            <span class="badge badge-xs badge-error" x-show="errCount(g) > 0" x-cloak :title="fmt(@js(__('ledger.define_v2.edit.group_error')), { n: errCount(g) })"><span x-text="errCount(g)"></span><span class="sr-only" x-text="fmt(@js(__('ledger.define_v2.edit.group_error')), { n: errCount(g) })"></span></span>
                            <span class="badge badge-xs border-base-300 bg-base-300 text-base-content" x-text="g.cols.length"></span>
                            <div class="dropdown dropdown-end" :class="menu === 'g' + gi ? 'dropdown-open' : ''" @click.outside="if (menu === 'g' + gi) menu = null">
                                <button type="button" tabindex="-1" data-define="menu-btn" class="btn btn-ghost btn-xs btn-square" aria-label="{{ __('ledger.define_v2.edit.group_actions') }}" @click="openMenu($event, 'g' + gi)"><x-mary-icon name="o-ellipsis-horizontal" class="h-4 w-4"/></button>
                                <ul class="menu menu-sm dropdown-content fixed z-[88] max-h-[min(24rem,60dvh)] w-56 flex-nowrap overflow-y-auto rounded-box border border-base-300 bg-base-100 p-1 font-normal shadow" :style="menuPos" x-show="menu === 'g' + gi" x-cloak role="menu" @keydown="menuKey($event)">
                                    <li :class="locked ? 'menu-disabled' : ''"><a @click="startRename(g)">{{ __('ledger.define_v2.edit.rename_group') }}</a></li>
                                    <li :class="locked ? 'menu-disabled' : ''"><a @click="moveGroup(gi, -1)">{{ __('ledger.define_v2.edit.move_up') }}</a></li>
                                    <li :class="locked ? 'menu-disabled' : ''"><a @click="moveGroup(gi, 1)">{{ __('ledger.define_v2.edit.move_down') }}</a></li>
                                </ul>
                            </div>
                        </div>
                        <ul x-show="isOpen(g)" x-collapse.duration.200ms role="group" :data-gkey="g.key" class="ll-col-list">
                            <template x-for="c in g.cols" :key="c.id">
                                <li :data-cid="c.id" class="group/row focus-visible:outline-offset-[-2px] flex min-h-[var(--ll-hit)] items-center gap-1 rounded py-[var(--ll-pad-y)] pl-2 pr-1" role="treeitem" aria-level="2" :tabindex="isStop('c' + c.id) ? 0 : -1" @focus="navKey = 'c' + c.id" data-nav x-show="match(c)" aria-keyshortcuts="Space"
                                    :aria-selected="sel === c.id" :class="[sel === c.id ? 'bg-primary/10' : 'hover:bg-base-200', dim(c) ? 'opacity-40' : '', grab?.active && grabId === c.id ? 'ring-2 ring-inset ring-primary bg-primary/10' : '', locked ? '' : 'sm:cursor-grab']"
                                    @keydown="rowKey($event, c)">
                                    <span class="ll-drag opacity-40 max-sm:hidden" :class="locked ? 'invisible' : ''" aria-hidden="true" title="{{ __('ledger.define_v2.edit.drag_handle') }}"><x-mary-icon name="o-bars-2" class="h-4 w-4"/></span>
                                    <div class="flex min-w-[8.75rem] flex-1 items-center gap-1 text-left" @click="pick(c.id)">
                                        <span class="truncate" :class="isErr(c) ? 'text-error' : ''" x-text="c.name || @js(__('ledger.define_v2.edit.no_name'))"></span>
                                        <span class="badge badge-xs badge-primary flex-none" x-show="grab?.active && grabId === c.id" x-cloak>{{ __('ledger.define_v2.edit.grabbing') }}</span>
                                    </div>
                                    {{-- 行の状態は 1 つの印にまとめる。出す印は 誤り、変更あり、並びを変えた の順で 1 つ。全部の状態は title と読み上げの文に並べる。 --}}
                                    <span class="inline-flex flex-none items-center" x-show="rowStates(c).length > 0" x-cloak :class="isErr(c) ? 'text-error' : 'text-info'" :title="rowStates(c).join('、')" data-define="row-state">
                                        <span x-show="isErr(c)"><x-mary-icon name="o-exclamation-triangle" class="h-3 w-3"/></span><span x-show="!isErr(c) && rowChanged(c)" x-cloak><x-mary-icon name="o-pencil" class="h-3 w-3"/></span><span x-show="!isErr(c) && !rowChanged(c)" x-cloak data-define="moved-mark"><x-mary-icon name="o-arrows-up-down" class="h-3 w-3"/></span>
                                        <span class="sr-only" x-text="rowStates(c).join('、')"></span>
                                    </span>
                                    {{-- 必須と重複を許さないは 1 組にする。title と読み上げは「必須、重複を許さない」。 --}}
                                    <span class="inline-flex flex-none items-center gap-0.5" x-show="c.required || c.unique || c.disclose_identity" x-cloak :title="constraintLabel(c)" data-define="constraints">
                                        <span class="badge badge-xs badge-error badge-outline [.ll-shell[data-density=thick]_&]:hidden" x-show="c.required" aria-hidden="true">{{ __('ledger.define_v2.edit.required') }}</span>
                                        {{-- 厚手は幅が足りないので、必須は文字でなく記号にする（title と読み上げは同じ） --}}
                                        <span class="hidden items-center text-error [.ll-shell[data-density=thick]_&]:inline-flex" x-show="c.required" aria-hidden="true"><x-mary-icon name="o-exclamation-circle" class="h-3 w-3"/></span>
                                        <span class="inline-flex items-center text-base-content/70" x-show="c.unique" x-cloak aria-hidden="true" data-define="unique-mark"><x-mary-icon name="o-square-2-stack" class="h-3 w-3"/></span>
                                        <span class="inline-flex items-center text-warning" x-show="c.disclose_identity" x-cloak aria-hidden="true" data-define="disclose-mark"><x-mary-icon name="o-eye" class="h-3 w-3"/></span>
                                        <span class="sr-only" x-text="constraintLabel(c)"></span>
                                    </span>
                                    {{-- 入力形式は、木の幅に余裕があるときだけ（2 つ並べる画面では右の詳細に任せる） --}}
                                    {{-- 入力形式は、いつもアイコンで出す（読み上げ名とツールチップつき）。木の幅に余裕があるとき（28rem 以上）は語も添える（#568 R-A24） --}}
                                    <span class="inline-flex flex-none items-center gap-1 text-base-content/70" :title="types[c.type] || c.type" data-define="type-mark">
                                        <span class="inline-flex" role="img" :aria-label="types[c.type] || c.type" x-html="typeIcons[c.type] || ''"></span>
                                        <span class="badge badge-xs badge-ghost hidden @min-[28rem]:inline-flex" aria-hidden="true" x-text="types[c.type] || c.type"></span>
                                    </span>
                                    <div class="dropdown dropdown-end" :class="menu === 'l' + c.id ? 'dropdown-open' : ''" @click.outside="if (menu === 'l' + c.id) menu = null">
                                        <button type="button" tabindex="-1" class="btn btn-ghost btn-xs min-w-[var(--ll-hit)]" :aria-label="fmt(@js(__('ledger.define_v2.edit.level_menu')), { level: 'Lv' + c.display_level })" @click="openMenu($event, 'l' + c.id)"><span x-text="'Lv' + c.display_level"></span></button>
                                        <ul class="menu menu-sm dropdown-content fixed z-[88] w-44 flex-nowrap rounded-box border border-base-300 bg-base-100 p-1 shadow" :style="menuPos" x-show="menu === 'l' + c.id" x-cloak role="menu" @keydown="menuKey($event)">
                                            @foreach (__('ledger.form.display_level_options') as $value => $label)
                                                <li><a :class="Number(c.display_level) === {{ $value }} ? 'menu-active' : ''" @click="setLevel(c, {{ $value }})">{{ $label }}</a></li>
                                            @endforeach
                                        </ul>
                                    </div>
                                    <div class="dropdown dropdown-end" :class="menu === 'c' + c.id ? 'dropdown-open' : ''" @click.outside="if (menu === 'c' + c.id) menu = null">
                                        <button type="button" tabindex="-1" data-define="menu-btn" class="btn btn-ghost btn-xs btn-square" aria-label="{{ __('ledger.define_v2.edit.column_actions') }}" @click="openMenu($event, 'c' + c.id)"><x-mary-icon name="o-ellipsis-horizontal" class="h-4 w-4"/></button>
                                        <ul class="menu menu-sm dropdown-content fixed z-[88] max-h-[min(24rem,60dvh)] w-60 flex-nowrap overflow-y-auto rounded-box border border-base-300 bg-base-100 p-1 shadow" :style="menuPos" x-show="menu === 'c' + c.id" x-cloak role="menu" @keydown="menuKey($event)">
                                            {{-- 並べ替えの合図（kbd）は右端、記号は aria-hidden（design-detail §12）。キーは、つかむ方式（Space でつかみ、↑↓、Home、End）の実際の操作 --}}
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="move(c, -1)"><x-mary-icon name="o-arrow-up" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate">{{ __('ledger.define_v2.edit.move_up') }}</span><span class="ml-auto flex flex-none items-center gap-0.5" data-gap-ok="メニューのキーは右端にそろえる" aria-hidden="true"><kbd class="kbd kbd-xs">Space</kbd><kbd class="kbd kbd-xs">↑</kbd></span></a></li>
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="move(c, 1)"><x-mary-icon name="o-arrow-down" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate">{{ __('ledger.define_v2.edit.move_down') }}</span><span class="ml-auto flex flex-none items-center gap-0.5" data-gap-ok="メニューのキーは右端にそろえる" aria-hidden="true"><kbd class="kbd kbd-xs">Space</kbd><kbd class="kbd kbd-xs">↓</kbd></span></a></li>
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="moveEnd(c, true)"><x-mary-icon name="o-chevron-double-up" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate">{{ __('ledger.define_v2.edit.move_to_head') }}</span><span class="ml-auto flex flex-none items-center gap-0.5" data-gap-ok="メニューのキーは右端にそろえる" aria-hidden="true"><kbd class="kbd kbd-xs">Space</kbd><kbd class="kbd kbd-xs">Home</kbd></span></a></li>
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="moveEnd(c, false)"><x-mary-icon name="o-chevron-double-down" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate">{{ __('ledger.define_v2.edit.move_to_tail') }}</span><span class="ml-auto flex flex-none items-center gap-0.5" data-gap-ok="メニューのキーは右端にそろえる" aria-hidden="true"><kbd class="kbd kbd-xs">Space</kbd><kbd class="kbd kbd-xs">End</kbd></span></a></li>
                                            <li class="menu-title">{{ __('ledger.define_v2.edit.move_to_other_group') }}</li>
                                            <template x-for="t in groups"><li x-show="t.key !== g.key" :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="moveTo(c, t)"><x-mary-icon name="o-folder" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate" x-text="t.name"></span></a></li></template>
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2" @click="duplicateColumn(c)" data-define="duplicate-column"><x-mary-icon name="o-document-duplicate" class="h-4 w-4 flex-none"/><span class="min-w-0 flex-1 truncate">{{ __('ledger.define_v2.edit.duplicate_column') }}</span></a></li>
                                            <li x-show="canRevert(c)" x-cloak :class="locked ? 'menu-disabled' : ''"><a @click="revertColumn(c, 'menu')" data-define="revert-column"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.revert_column') }}</a></li>
                                            <li :class="locked ? 'menu-disabled' : ''"><a class="flex items-center gap-2 text-error" @click="removeColumn(c)" data-define="remove-column"><x-mary-icon name="o-trash" class="h-4 w-4 flex-none"/>{{ __('ledger.define_v2.edit.remove_column') }}</a></li>
                                        </ul>
                                    </div>
                                </li>
                            </template>
                        </ul>
                    </div>
                </template>
            </div>
            <div class="sr-only" aria-live="polite" x-text="announce"></div>
            {{-- 木の下に張り付く帯（モック v13、#568 R-A21、R-A43）。木だけがスクロールし、追加の入口はいつも見える。
                 列を追加は選んでいる列の次へ。区切りを追加は、新しい区切りに列を 1 つ作り、区切りの名前の変更を開く。点検待ちか承認待ちのあいだは押せない（理由は title）。 --}}
            <div class="flex flex-none flex-wrap items-center gap-2 border-t border-base-300 bg-base-100 p-2" data-define="tree-footer">
                <button type="button" class="btn btn-outline btn-sm" :disabled="locked" :title="locked ? lockedMessage : ''" @click="addColumn()" data-define="add-column" aria-label="{{ __('ledger.define_v2.edit.add_column_aria') }}"><x-mary-icon name="o-plus" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.add_column') }}</button>
                <button type="button" class="btn btn-outline btn-sm" :disabled="locked" :title="locked ? lockedMessage : ''" @click="addGroup()" data-define="add-group" aria-label="{{ __('ledger.define_v2.edit.add_group_aria') }}"><x-mary-icon name="o-folder-plus" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.add_group') }}</button>
                <span class="text-xs text-base-content/60" data-define="column-count"><span class="sr-only">{{ __('ledger.define_v2.edit.group_count') }}</span><span x-text="fmt(@js(__('ledger.define_v2.edit.item_count')), { n: cols.length })"></span></span>
            </div>
            {{-- 幅のつまみ（台帳リストのドロワーと同じ作法。#514）。ドラッグと左右キーで --ll-tree-w-user を変え、離したら保存する。重ねる形の幅では出さない。 --}}
            <span class="ll-tree-resize max-md:hidden" role="separator" aria-orientation="vertical" tabindex="0" data-define="tree-resize"
                  aria-label="{{ __('ledger.define_v2.edit.tree_resize') }}" :aria-valuenow="treeW" :aria-valuemin="treeMin" :aria-valuemax="treeMax" :aria-valuetext="fmt(@js(__('ledger.define_v2.edit.tree_resize_value')), { px: treeW })"
                  @pointerdown="startResize($event)" @keydown="resizeKey($event)" @dblclick="resetWidth()"></span>
        </aside>

        {{-- 中身（選んだ 1 列） --}}
        <main class="min-w-0 flex-1 overflow-y-auto scroll-pb-24 bg-base-200/40" :class="mview === 'struct' ? 'max-md:hidden' : ''" data-define="detail">
            <div class="mx-auto max-w-3xl p-4 pb-24">
                <button type="button" class="btn btn-ghost btn-sm mb-2 md:hidden" @click="mview = 'struct'; refocus(sel)" data-define="back-to-structure"><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.back_to_structure') }}</button>

                <div wire:loading.delay.short wire:target="selectColumn" class="space-y-3" data-define="skeleton">
                    <x-element.skeleton-input-form rows="4"/>
                </div>

                @foreach ($orderedColumns as $columnId => $column)
                    @if ($selectMode === 'client' || $columnId === $selectedId)
                        <section class="ll-sec-body rounded-box border border-base-300 bg-base-100 text-sm"
                                 wire:key="detail-{{ $columnId }}" data-col="{{ $columnId }}"
                                 @if ($selectMode === 'client') x-show="sel === {{ $columnId }}" x-cloak @else wire:loading.remove wire:target="selectColumn" @endif>
                            {{-- 位置の帯（区切りの名前と、区切りの中の位置）。右に前の列、次の列（木の表示順）。題は小さめ（利用者の指示）。--}}
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-base-content/60" data-define="detail-pos">
                                <x-mary-icon name="o-folder" class="h-4 w-4 flex-none"/>
                                <span class="min-w-0 truncate" x-text="posBand({{ $columnId }})"></span>
                                <span class="badge badge-outline badge-sm flex-none font-mono font-normal" title="{{ __('ledger.define_v2.edit.column_id') }}"><span class="sr-only">{{ __('ledger.define_v2.edit.column_id') }}</span>{{ $columnId }}</span>
                                <span class="join flex-none" role="group" aria-label="{{ __('ledger.define_v2.edit.position_label') }}">
                                    <button type="button" class="btn btn-ghost btn-xs join-item min-h-[var(--ll-hit)]" :disabled="neighborId({{ $columnId }}, -1) === null" @click="goNeighbor({{ $columnId }}, -1)" data-define="prev-column"><x-mary-icon name="o-chevron-up" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.prev_column') }}</button>
                                    <button type="button" class="btn btn-ghost btn-xs join-item min-h-[var(--ll-hit)]" :disabled="neighborId({{ $columnId }}, 1) === null" @click="goNeighbor({{ $columnId }}, 1)" data-define="next-column"><x-mary-icon name="o-chevron-down" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.next_column') }}</button>
                                </span>
                            </div>
                            <h3 class="flex items-center gap-1.5 text-base font-bold"><x-mary-icon :name="\App\Support\SectionIcon::of('column')" class="h-4 w-4 flex-none" /><span class="min-w-0 break-words" data-define="detail-title">{{ ($column['name'] ?? '') !== '' ? $column['name'] : __('ledger.define_v2.edit.no_name') }}</span></h3>
                            <h4 class="font-bold">{{ __('ledger.define_v2.edit.settings_basic') }}</h4>
                            {{-- 列名の候補と、同名で別の入力形式の警告（ADD-21、ADR 2）。候補は読むだけの往復（Renderless）で取る。 --}}
                            <div class="relative pl-5" x-data="llNameSuggest({{ $columnId }})" @click.outside="open = false" data-define="field-name" data-ll-required
                                 @column-type-changed.window="if ($event.detail.columnId === {{ $columnId }}) { check(); }"
                                 @column-reverted.window="if ($event.detail.columnId === {{ $columnId }}) { check(); }">
                                <span class="ll-req-bar" aria-hidden="true" :data-state="fieldErr({{ $columnId }}, 'name') ? 'error' : 'done'"></span>
                                <div class="flex items-center gap-2"><label class="font-medium" for="define-col-name-{{ $columnId }}">{{ __('ledger.define_v2.edit.field_name') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                                <input id="define-col-name-{{ $columnId }}" class="input mt-1 w-full font-normal" :class="fieldErr({{ $columnId }}, 'name') ? 'input-error' : ''" wire:model.live.blur="columns.{{ $columnId }}.name" x-ref="inp" autocomplete="off" role="combobox" aria-autocomplete="list" :aria-expanded="open" aria-describedby="define-col-name-err-{{ $columnId }}"
                                       @input.debounce.300ms="fetchItems(); check()" @focus="fetchItems(); check()" @keydown.escape="open = false" @blur="nameTouched[{{ $columnId }}] = true" data-define="name-input">
                                <p id="define-col-name-err-{{ $columnId }}" class="mt-1 text-xs text-error" x-show="fieldErr({{ $columnId }}, 'name')" x-cloak x-text="fieldErr({{ $columnId }}, 'name')" role="alert" data-define="name-error"></p>
                                <div class="absolute left-5 right-0 top-full z-40 mt-1" x-show="open && items.length > 0" x-cloak>
                                    <ul class="menu menu-sm max-h-[40vh] w-full flex-nowrap overflow-y-auto rounded-box border border-base-300 bg-base-100 p-2 shadow-lg">
                                        <li class="menu-title">{{ __('ledger.column.name_suggest.title') }}</li>
                                        <template x-for="it in items" :key="it.name">
                                            <li><a class="flex items-center gap-2" @mousedown.prevent="pickName(it)"><span class="truncate" x-text="it.name"></span><span class="badge border-base-300 bg-base-300 text-base-content badge-xs flex-none" x-text="fmt(@js(__('ledger.column.name_suggest.count_unit')), { count: it.count })"></span></a></li>
                                        </template>
                                    </ul>
                                </div>
                                <p class="mt-1 text-xs text-warning" x-show="collision.length > 0" x-cloak role="status" x-text="fmt(@js(__('ledger.column.name_type_collision_warning')), { types: collision.join('、') })" data-define="name-collision"></p>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="relative pl-5" data-define="field-type" data-ll-required>
                                    <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has("columns.{$columnId}.type") ? 'error' : 'done' }}"></span>
                                    <div class="flex items-center gap-2"><label class="font-medium" for="define-col-type-{{ $columnId }}">{{ __('ledger.define_v2.edit.field_type') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                                    <select id="define-col-type-{{ $columnId }}" class="select mt-1 w-full font-normal" wire:model.live="columns.{{ $columnId }}.type">
                                        @foreach ($columnInputTypes as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <label class="block pl-5 font-medium sm:pl-0" data-define="field-group">{{ __('ledger.define_v2.edit.field_group') }}
                                    <input class="input mt-1 w-full font-normal" list="define-v2-groups" wire:model.live.blur="columns.{{ $columnId }}.group">
                                </label>
                            </div>
                            <div class="flex flex-wrap gap-x-6 gap-y-2 pl-5">
                                <label class="flex min-h-[var(--ll-hit)] items-center gap-2"><input type="checkbox" class="checkbox checkbox-sm" wire:model.live="columns.{{ $columnId }}.required">{{ __('ledger.define_v2.edit.required') }}</label>
                                <label class="flex min-h-[var(--ll-hit)] items-center gap-2"><input type="checkbox" class="checkbox checkbox-sm" wire:model.live="columns.{{ $columnId }}.unique">{{ __('ledger.define_v2.edit.field_unique') }}</label>
                                @if (\App\Models\ColumnDefine::canDiscloseType($column['type'] ?? null))
                                    @can('update', $ledgerDefineRecord)
                                        <label class="flex min-h-[var(--ll-hit)] items-center gap-2" data-define="field-disclose"><input type="checkbox" class="checkbox checkbox-sm" wire:model.live="columns.{{ $columnId }}.disclose_identity" aria-describedby="define-disclose-hint-{{ $columnId }}">{{ __('ledger.define_v2.edit.disclose_identity') }}</label>
                                        <p class="w-full text-xs text-base-content/60" id="define-disclose-hint-{{ $columnId }}">{{ __('ledger.define_v2.edit.disclose_identity_hint') }}</p>
                                    @endcan
                                @endif
                            </div>
                            <div class="grid gap-3 pl-5 sm:grid-cols-2" data-define="field-level-sort">
                                <label class="block font-medium">{{ __('ledger.define_v2.edit.field_display_level') }}
                                    <select class="select mt-1 w-full font-normal" wire:model.live="columns.{{ $columnId }}.display_level">
                                        @foreach (__('ledger.form.display_level_options') as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="block font-medium">{{ __('ledger.column.sort_index') }}
                                    <input type="number" min="1" class="input mt-1 w-full font-normal" :class="fieldErr({{ $columnId }}, 'sort_index') ? 'input-error' : ''" placeholder="1" wire:model.live.blur="columns.{{ $columnId }}.sort_index" data-define="sort-index">
                                    <span class="mt-1 block text-xs font-normal text-error" x-show="fieldErr({{ $columnId }}, 'sort_index')" x-cloak x-text="fieldErr({{ $columnId }}, 'sort_index')"></span>
                                </label>
                            </div>
                            <label class="block pl-5 font-medium">{{ __('ledger.define_v2.edit.field_hint') }}
                                <textarea class="textarea mt-1 w-full font-normal" :class="fieldErr({{ $columnId }}, 'hint') ? 'textarea-error' : ''" rows="2" wire:model.live.blur="columns.{{ $columnId }}.hint"></textarea>
                                <span class="mt-1 block text-xs font-normal text-error" x-show="fieldErr({{ $columnId }}, 'hint')" x-cloak x-text="fieldErr({{ $columnId }}, 'hint')"></span>
                            </label>
                            @include('livewire.ledger-define.v2.partials.column-settings', ['columnId' => $columnId, 'column' => $columns[$columnId] ?? $column])
                            <div class="flex flex-wrap items-center gap-2 border-t border-base-300 pt-3">
                                <button type="button" class="btn btn-outline btn-sm" x-show="canRevert(cols.find((x) => x.id === {{ $columnId }}))" x-cloak :disabled="locked" @click="revertColumn(cols.find((x) => x.id === {{ $columnId }}), 'detail')" data-define="revert-column-detail"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.revert_column') }}</button>
                                <button type="button" class="btn btn-outline btn-error btn-sm" :disabled="locked" @click="removeColumn(cols.find((x) => x.id === {{ $columnId }}))" data-define="remove-column-detail"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.remove_column') }}</button>
                                <span class="text-xs text-base-content/60">{{ __('ledger.define_v2.edit.remove_note') }}</span>
                            </div>
                        </section>
                    @endif
                @endforeach
                <datalist id="define-v2-groups">
                    <template x-for="g in groups"><option :value="g.key" x-text="g.name"></option></template>
                </datalist>
            </div>
        </main>
    </div>

    {{-- 台帳の設定（DF-C01 から C05、C07、C08）。保存は下の保存バーの 1 つ。見た目はモック v13 の「編集（台帳の設定）」。 --}}
    <main class="min-h-0 flex-1 overflow-y-auto bg-base-200/40" x-show="tab === 'settings'" x-cloak role="tabpanel" id="define-panel-settings" aria-labelledby="define-tab-settings" data-define="settings"
          x-data="{ descOpen: { createDescription: true, listDescription: false, detailDescription: false } }">
        <div class="mx-auto flex max-w-3xl flex-col gap-[var(--ll-form-gap)] p-4 pb-24 text-sm">
            {{-- 版の行の狭い幅での置き場所（見出しでは隠す） --}}
            <p class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-base-content/60 sm:hidden" data-define="meta-narrow">
                <span>{{ __('ledger.version') }} {{ $ledgerDefineRecord->version }}</span>
                <span>{{ __('ledger.modified_by') }}: {{ $ledgerDefineRecord->modifier?->name }}</span>
                <span>{{ __('ledger.last_updated_at') }}: {{ $ledgerDefineRecord->updated_at?->format('Y-m-d H:i') }}</span>
            </p>
            <section class="ll-sec-body rounded-box border border-base-300 bg-base-100">
                <h4 class="font-bold">{{ __('ledger.define_v2.edit.settings_basic') }}</h4>
                <div class="relative pl-5" data-define="field-title">
                    <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('title') ? 'error' : 'done' }}" :data-state="($wire.title || '').trim() === '' ? 'todo' : 'done'"></span>
                    <div class="flex items-center gap-2"><label class="font-medium" for="define-title">{{ __('ledger.define_v2.edit.field_title') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                    <input id="define-title" class="input mt-1 w-full" wire:model="title" autocomplete="off" aria-describedby="define-title-err">
                    @error('title')<p id="define-title-err" class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="relative pl-5" data-define="field-folder">
                    <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('parentFolderId') ? 'error' : 'done' }}"></span>
                    <div class="flex items-center gap-2"><label class="font-medium" for="define-folder">{{ __('ledger.folder.containing') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                    <select id="define-folder" class="select mt-1 w-full" wire:model.live="parentFolderId" aria-describedby="define-folder-note">
                        @foreach ($folderIdNameMap as $folderId => $option)
                            <option value="{{ $folderId }}" @disabled($option['disabled'] ?? false)>{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    <p id="define-folder-note" class="mt-1 text-xs text-base-content/60">{{ __('ledger.define_v2.edit.folder_note') }}</p>
                    @error('parentFolderId')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="grid gap-3 pl-5 sm:grid-cols-2">
                    <label class="block font-medium" data-define="field-level">{{ __('ledger.confidentiality.level.label') }}
                        <select class="select mt-1 w-full font-normal" wire:model.live="confidentialityLevel">
                            @foreach ($confidentialityLevelOptions as $option)
                                <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                            @endforeach
                        </select>
                        @if ($confidentialityLevel === '' && is_string($inheritedLevelLabel))
                            <span class="mt-1 block text-xs font-normal text-base-content/60">{{ __('ledger.confidentiality.inherit.current', ['level' => $inheritedLevelLabel]) }}</span>
                        @endif
                    </label>
                    <div class="font-medium" x-data="llChoicesLayer('addScopeText')" @keydown.escape="onEscape($event)" @keydown.space="onSpace($event)" @keydown.enter="onEnter($event)" data-define="field-scopes" role="group" aria-labelledby="define-scope-label">
                        <span id="define-scope-label">{{ __('ledger.confidentiality.scope.label') }}</span>
                        {{-- 選択欄は候補の並びを初期化のときに Alpine へ焼き込む。足した名前（P7）で候補が変わると、morph が内側を描き直して Alpine のデータが外れる。
                             描き直しから外す。選んだ値は @entangle で同期し、足した候補は llChoicesLayer が並びに加える --}}
                        <div wire:ignore>
                            <x-mary-choices-offline class="mt-1" wire:model="confidentialityScopes" :options="$confidentialityScopeOptions" multiple searchable
                                                    placeholder="{{ __('ledger.confidentiality.scope.placeholder_free') }}" no-result-text="{{ __('ledger.confidentiality.scope.no_result_free') }}"/>
                        </div>
                        <span class="mt-1 block text-xs font-normal text-base-content/60" data-scope-free-hint>{{ __('ledger.confidentiality.scope.free_hint') }}</span>
                        <span class="mt-1 block text-xs font-normal text-base-content/60">{{ __('ledger.define_v2.edit.scope_note') }}</span>
                    </div>
                </div>
                <div class="pl-5" data-define="field-workflow">
                    <label class="flex min-h-[var(--ll-hit)] cursor-pointer items-center gap-2 font-medium">
                        <input type="checkbox" class="toggle toggle-primary toggle-sm" wire:model="workflowEnabled" aria-describedby="define-wf-note">{{ __('ledger.define.enable_workflow') }}
                    </label>
                    <p id="define-wf-note" class="mt-1 text-xs text-base-content/60">{{ __('ledger.define_v2.edit.workflow_note') }}{{ __('ledger.define_v2.edit.workflow_off_note') }}</p>
                </div>
            </section>

            <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="descriptions">
                <h4 class="font-bold">{{ __('ledger.define_v2.edit.desc_title') }}</h4>
                <p class="text-xs text-base-content/60">{{ __('ledger.define_v2.edit.desc_note') }}</p>
                @foreach ([
                    ['prop' => 'createDescription', 'label' => __('ledger.define.create_description'), 'where' => __('ledger.define_v2.edit.desc_create'), 'icon' => 'o-plus-circle', 'color' => 'text-primary'],
                    ['prop' => 'listDescription', 'label' => __('ledger.define.list_description'), 'where' => __('ledger.define_v2.edit.desc_list'), 'icon' => 'o-list-bullet', 'color' => 'text-success'],
                    ['prop' => 'detailDescription', 'label' => __('ledger.define.detail_description'), 'where' => __('ledger.define_v2.edit.desc_detail'), 'icon' => 'o-magnifying-glass-circle', 'color' => 'text-secondary'],
                ] as $d)
                    <div class="rounded-box border border-base-300" wire:key="desc-{{ $d['prop'] }}" data-define="desc-{{ $d['prop'] }}">
                        <button type="button" class="flex min-h-[var(--ll-hit)] w-full flex-wrap items-center gap-x-2 gap-y-0.5 p-2 text-left" @click="descOpen.{{ $d['prop'] }} = !descOpen.{{ $d['prop'] }}" :aria-expanded="descOpen.{{ $d['prop'] }}">
                            <x-mary-icon name="{{ $d['icon'] }}" class="h-4 w-4 {{ $d['color'] }}"/><span class="font-medium">{{ $d['label'] }}</span>
                            <span class="text-xs text-base-content/60">{{ $d['where'] }}</span>
                            <span class="text-xs text-base-content/60" x-text="(($wire.{{ $d['prop'] }} || '').length > 0) ? @js(__('ledger.define_v2.edit.desc_chars')).replace(':n', ($wire.{{ $d['prop'] }} || '').length) : @js(__('ledger.define_v2.edit.desc_empty'))"></span>
                            <x-mary-icon name="o-chevron-down" class="h-4 w-4 transition-transform duration-200" ::class="descOpen.{{ $d['prop'] }} ? 'rotate-180' : ''"/>
                            <span class="w-full truncate pl-6 text-xs text-base-content/60" x-show="!descOpen.{{ $d['prop'] }} && ($wire.{{ $d['prop'] }} || '').trim() !== ''" x-text="($wire.{{ $d['prop'] }} || '').trim().split('\n')[0].replace(/^#+\s*/, '')"></span>
                        </button>
                        <div class="border-t border-base-300 p-1" x-show="descOpen.{{ $d['prop'] }}" x-collapse.duration.200ms x-cloak>
                            <template x-if="descOpen.{{ $d['prop'] }}">
                                <div><x-mary-markdown wire:model="{{ $d['prop'] }}"/></div>
                            </template>
                        </div>
                    </div>
                @endforeach
            </section>

            <section class="rounded-box border border-dashed border-base-300 p-3 text-xs text-base-content/60">{{ __('ledger.define_v2.edit.desc_not_adopted') }}</section>
        </div>
    </main>

    {{-- 保存バー（1 つ）。z は台帳フォームの保存バーと同じ 85 --}}
    <div class="ll-define-savebar flex flex-none max-sm:order-[95] items-center gap-3 border-t border-base-300 bg-base-100 px-3 py-2" style="position:relative;z-index:85">
        <span class="ll-ind ll-ind-info" x-show="changed() > 0" x-cloak><x-mary-icon name="o-pencil" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.changed_count') }} <span x-text="changed()"></span></span>
        <span class="ll-ind ll-ind-info" x-show="movedCount() > 0" x-cloak data-define="moved-count"><x-mary-icon name="o-arrows-up-down" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.moved_count') }} <span x-text="movedCount()"></span></span>
        <button type="button" class="ll-ind ll-ind-err" x-show="errList().length > 0" x-cloak @click="goError(errList()[0])" title="{{ __('ledger.define_v2.edit.err_goto_first') }}" data-define="error-count"><x-mary-icon name="o-exclamation-triangle" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.error_count') }} <span x-text="errList().length"></span></button>
        <span class="hidden text-xs text-base-content/60 lg:inline">{{ __('ledger.define_v2.edit.save_hint') }}</span>
        <button type="button" class="btn btn-primary ml-auto" data-gap-ok="主の操作は帯の右端" @click="askConfirm()" data-define="save" wire:loading.attr="disabled" wire:target="confirmSummary,save">
            <x-mary-icon name="o-pencil" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.save') }}
        </button>
    </div>

    {{-- 入力画面のプレビューのシート（z 90。台帳フォームのシートと同じ。DF-E01、E05）。
         中身は iframe で描く。幅で組み替わるクラスが本物の画面の幅に従うので、端末の幅は iframe の幅で切り替える（計画 §8.3）。
         保存していない定義は、BroadcastChannel とローカルの領域で iframe に渡す（ledgerDefinePreview.js）。 --}}
    <x-v2.sheet id="define-v2-preview" open="pv" close="pv = false; refocusOpener()"
                  box-class="bg-base-300 lg:w-[var(--ll-sheet-w,min(54rem,64%))] [&>form]:hidden"
                  ::style="pvSheetW ? '--ll-sheet-w:' + pvSheetW + 'px' : ''" aria-label="{{ __('ledger.define_v2.edit.preview_title') }}" data-define="preview-sheet">
        <button type="button" class="absolute inset-y-0 left-0 z-10 hidden w-3 cursor-col-resize touch-none items-center justify-center lg:flex" role="separator" aria-orientation="vertical"
                aria-label="{{ __('ledger.form_v2.sheet_resize') }}" title="{{ __('ledger.form_v2.sheet_resize') }}" @pointerdown="pvStartDrag($event)" data-define="preview-resize"><span class="h-10 w-1 rounded-full bg-base-content/20"></span></button>
        <div class="flex flex-none flex-wrap items-center gap-2 border-b border-base-300 bg-base-100 p-2">
            <button type="button" class="btn btn-ghost btn-sm min-w-[var(--ll-hit)]" @click="pv = false" data-define="preview-close"><x-mary-icon name="o-x-mark" class="h-5 w-5"/>{{ __('ledger.define_v2.edit.close') }}</button>
            <h3 class="font-bold">{{ __('ledger.define_v2.edit.preview_title') }}</h3>
            <div class="ll-seg" role="group" aria-label="{{ __('ledger.define_v2.preview.device') }}">
                @foreach ([['phone', 'o-device-phone-mobile'], ['tablet', 'o-device-tablet'], ['pc', 'o-computer-desktop']] as [$dev, $devIcon])
                    <button type="button" class="ll-seg-btn min-w-[var(--ll-hit)] justify-center gap-1" :class="pvDevice === '{{ $dev }}' && 'is-active'" :aria-pressed="pvDevice === '{{ $dev }}'" @click="pvDevice = '{{ $dev }}'" data-define="preview-device-{{ $dev }}">
                        <x-mary-icon name="{{ $devIcon }}" class="h-4 w-4"/><span class="max-sm:hidden">{{ __('ledger.define_v2.preview.'.$dev) }}</span>
                    </button>
                @endforeach
            </div>
            <a class="btn btn-ghost btn-sm min-w-[var(--ll-hit)]" href="{{ route('ledgerDefine.preview', ['tenant' => tenant()->getTenantKey(), 'ledgerDefineId' => $ledgerDefineRecord->id]) }}" target="_blank" rel="noopener"
               @click="pvTabOpened()" aria-label="{{ __('ledger.define_v2.preview.new_tab_aria') }}" data-define="preview-new-tab">
                <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4"/><span class="max-sm:hidden">{{ __('ledger.define_v2.preview.new_tab') }}</span>
            </a>
        </div>
        <div class="relative min-h-0 flex-1 overflow-auto p-3">
            {{-- 初回の読み込み（枠の HTML と最初の定義の受け取り）のあいだ、フォーム v2 の骨組みを出す。文字は出さない。 --}}
            <div class="absolute inset-0 z-10 overflow-hidden bg-base-200 p-3" x-show="pvLoading" x-cloak role="status" data-define="preview-loading">
                <span class="sr-only">{{ __('ledger.define_v2.preview.loading') }}</span>
                <div class="mx-auto max-w-[80rem] space-y-3" :style="'width:' + ({ phone: '390px', tablet: '768px', pc: '100%' }[pvDevice]) + '; max-width: 100%'" aria-hidden="true">
                    <div class="skeleton h-10 w-full"></div>
                    <div class="skeleton h-6 w-1/2"></div>
                    <div class="skeleton h-4 w-3/4"></div>
                    @foreach ([0, 1, 2, 3] as $i)
                        <div class="space-y-2 rounded-box border border-base-300 bg-base-100 p-3">
                            <div class="skeleton h-4 w-1/3"></div>
                            <div class="skeleton h-10 w-full"></div>
                        </div>
                    @endforeach
                </div>
            </div>
            <iframe class="mx-auto block h-full min-h-[24rem] rounded-box border-0 bg-base-100" :style="'width:' + ({ phone: '390px', tablet: '768px', pc: '100%' }[pvDevice]) + '; max-width: 100%'"
                    :src="pvSrc" title="{{ __('ledger.define_v2.preview.frame') }}" data-define="preview-frame"></iframe>
        </div>
    </x-v2.sheet>

    {{-- 確認 3 つは x-mary-modal（native の <dialog>。showModal が囲い込み、背後の inert、Esc は最前面だけ、閉じたあとの戻り先を持つ）。
         persistent は背景のクリックと枠の × を外す。Esc は「戻る」と同じで、閉じる語は足元のボタンに 1 つ（#542 X13 先取り、H1 H2）。 --}}
    <x-v2.confirm id="define-v2-confirm" open="confirmOpen" close="confirmOpen = false; refocusOpener()" title="{{ __('ledger.define_v2.edit.confirm_title') }}" :role="null" class="backdrop-blur" data-define="confirm">
        <div class="max-h-[60vh] overflow-y-auto text-sm">
            <p x-show="summary.length === 0">{{ __('ledger.define_v2.edit.confirm_no_change') }}</p>
            <p class="mb-2 font-medium" x-show="summary.length > 0" x-text="fmt(@js(__('ledger.define_v2.edit.confirm_counts')), counts)" data-define="confirm-counts"></p>
            {{-- 変更を、追加、変えた、削除、並びに分ける（モック v13 の define-confirm、#568 R-A39）。削除の行だけ、警告の色と確認のチェックを付ける。 --}}
            <div class="space-y-3" data-define="confirm-groups">
                <template x-for="g in confirmGroups()" :key="g.key">
                    <section :data-group="g.key">
                        <h4 class="mb-1 flex items-center gap-1 text-xs font-bold text-base-content/70">
                            <span class="inline-flex size-4 flex-none items-center justify-center" aria-hidden="true">
                                <x-mary-icon name="o-plus-circle" class="h-4 w-4 text-success" x-show="g.key === 'add'"/>
                                <x-mary-icon name="o-pencil" class="h-4 w-4 text-info" x-show="g.key === 'edit'" x-cloak/>
                                <x-mary-icon name="o-trash" class="h-4 w-4 text-error" x-show="g.key === 'remove'" x-cloak/>
                                <x-mary-icon name="o-arrows-up-down" class="h-4 w-4" x-show="g.key === 'order'" x-cloak/>
                            </span>
                            <span x-text="@js(__('ledger.define_v2.edit.confirm_group'))[g.key]"></span>
                            <span class="badge border-base-300 bg-base-300 text-base-content badge-xs" x-text="g.items.length"></span>
                        </h4>
                        <ul class="space-y-1">
                            <template x-for="(it, i) in g.items" :key="i">
                                <li class="rounded px-2 py-1" :class="g.key === 'remove' ? 'bg-error/10' : (it.kind === 'type' ? 'bg-warning/10' : '')" x-text="describe(it)"></li>
                            </template>
                        </ul>
                    </section>
                </template>
            </div>
            {{-- 「権限が無くても見せる」印を付ける、外すとき。内容を確認しないと保存を押せない。印は保存のたびに活動履歴へ警告で残る。 --}}
            <div class="mt-3 rounded-box border border-warning/40 bg-warning/5 p-2" x-show="disclosure" x-cloak style="display: none" data-define="confirm-disclosure">
                <p class="flex items-center gap-2 font-medium"><x-mary-icon name="o-eye" class="h-4 w-4 flex-none text-warning"/>{{ __('ledger.define_v2.edit.confirm_disclosure_title') }}</p>
                <ul class="mt-1 space-y-0.5">
                    <li x-show="disclosure && disclosure.enabled.length > 0" x-text="disclosure ? fmt(@js(__('ledger.define_v2.edit.confirm_disclosure_on')), { names: disclosure.enabled.join('、') }) : ''"></li>
                    <li x-show="disclosure && disclosure.disabled.length > 0" x-text="disclosure ? fmt(@js(__('ledger.define_v2.edit.confirm_disclosure_off')), { names: disclosure.disabled.join('、') }) : ''"></li>
                </ul>
                <p class="mt-1 flex items-start gap-2" x-show="disclosure && disclosure.enabled.length > 0"><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-4 w-4 flex-none text-warning"/>{{ __('ledger.define_v2.edit.confirm_disclosure_warning') }}</p>
                <p class="mt-1 font-medium" x-show="disclosure && disclosure.level" x-text="disclosure && disclosure.level ? fmt(@js(__('ledger.define_v2.edit.confirm_disclosure_level')), { level: disclosure.level }) : ''" data-define="confirm-disclosure-level"></p>
                <label class="mt-1 flex min-h-[var(--ll-hit)] cursor-pointer items-center gap-2"><input type="checkbox" class="checkbox checkbox-sm" x-model="discOk" data-define="confirm-disclosure-check">{{ __('ledger.define_v2.edit.confirm_disclosure_check') }}</label>
            </div>
            {{-- 列を削除するときだけ。警告と、値が失われることの確認。確認しないと保存を押せない。 --}}
            <div class="mt-3 rounded-box border border-error/40 bg-error/5 p-2" x-show="hasRemove()" x-cloak style="display: none" data-define="confirm-loss">
                <p class="flex items-start gap-2"><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-4 w-4 flex-none text-error"/>{{ __('ledger.define_v2.edit.confirm_loss_warning') }}</p>
                <label class="mt-1 flex min-h-[var(--ll-hit)] cursor-pointer items-center gap-2"><input type="checkbox" class="checkbox checkbox-sm" x-model="lossOk" data-define="confirm-loss-check">{{ __('ledger.define_v2.edit.confirm_loss_check') }}</label>
            </div>
            {{-- 列を削除する保存の前に、この台帳の全記録（絞り込みなし）を既存の CSV 出力で手元に残せるようにする（DF-D11）。
                 出力の部品は閲覧できる人にだけ置く（部品の mount が閲覧の権限を検査し、無ければ 403 で画面ごと落ちる）。
                 閲覧できない人には、一覧と同じ無効のボタンを出す。この箱は wire:ignore の中だが、部品は自分の往復で自分の中身を描き直す。 --}}
            <div class="mt-3 border-t border-base-300 pt-3" x-show="summary.some((i) => i.kind === 'remove')" x-cloak style="display: none" data-define="confirm-export">
                @can('ledgerView', $ledgerDefineRecord)
                    <p class="mb-2">{{ __('ledger.define_v2.edit.confirm_export_hint') }}</p>
                    <livewire:ledger.export :ledgerDefineId="$ledgerDefineRecord->id"
                                            :ledgerDefineTitle="$ledgerDefineRecord->title"
                                            :ledgerDefine="$ledgerDefineRecord"
                                            :keywords="[]"
                                            :filter="[]"
                                            :options="[]"
                                            wire:key="define-edit-export-{{ $ledgerDefineRecord->id }}" />
                @else
                    <div class="tooltip" data-tip="{{ __('ledger.not_allow_view') }}">
                        <button type="button" class="btn btn-outline btn-secondary bg-base-200/30 btn-sm" disabled>
                            <i class="fas fa-upload" aria-hidden="true"></i>
                            {{ __('ledger.export_csv') }}
                        </button>
                    </div>
                @endcan
            </div>
        </div>
        <x-slot:actions>
            <button type="button" class="btn btn-ghost" @click="confirmOpen = false"><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.confirm_back') }}</button>
            <button type="button" class="btn btn-primary" @click="doSave()" :disabled="(hasRemove() && !lossOk) || (disclosure && !discOk)" data-define="confirm-save" autofocus><x-mary-icon name="o-check" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.save') }}</button>
        </x-slot:actions>
    </x-v2.confirm>

    {{-- 秘密区分を下げる警告（Q9）。保存前の確認より先に出す。確認は閲覧の話を入れない（personas-and-scenarios.md §11）。 --}}
    <x-confidentiality-lowering-dialog id="define-v2-lowering" data-define="lowering"
        open="lowering" summary="lowering" on-close="lowering = null; refocusOpener()" on-back="lowering = null; confirmOpen = false"
        on-ok="loweringOk = true; lowering = null; confirmOpen = true" :ok-label="__('ledger.define_v2.edit.lowering_next')" :ok-attrs="['data-define' => 'lowering-ok']"/>

    {{-- 未保存の変更を捨てて一覧へ戻る確認（H3）。破壊的なので persistent。Esc は「編集に戻る」。 --}}
    <x-v2.confirm id="define-v2-leave" open="leaveOpen" close="leaveOpen = false; refocusOpener()" title="{{ __('ledger.define_v2.edit.leave_title') }}" class="backdrop-blur" data-define="leave">
        <p class="text-sm">{{ __('ledger.define_v2.edit.leave_body') }}</p>
        <x-slot:actions>
            <button type="button" class="btn btn-ghost" @click="leaveOpen = false" autofocus><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.leave_stay') }}</button>
            <button type="button" class="btn btn-warning" @click="leaving = true; location.href = $refs.backLink.href" data-define="leave-discard"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.leave_discard') }}</button>
            <button type="button" class="btn btn-primary" @click="saveAndLeave()" data-define="leave-save"><x-mary-icon name="o-check" class="h-4 w-4"/>{{ __('ledger.save_and_return') }}</button>
        </x-slot:actions>
    </x-v2.confirm>

    {{-- 台帳の削除の確認（DF-A08）。件数は開くときに数える。破壊的なので persistent。Esc は「キャンセル」と同じ。 --}}
    <x-v2.confirm id="define-v2-delete" open="delOpen" close="delOpen = false; refocusOpener()" title="{{ __('ledger.define_v2.edit.delete_title') }}" class="backdrop-blur" data-define="delete">
        <p class="text-sm" x-text="fmt(@js(__('ledger.define_v2.edit.delete_body')), { title: @js($ledgerDefineRecord->title), count: delCount === null ? '…' : delCount })"></p>
        <x-slot:actions>
            <button type="button" class="btn btn-ghost" @click="delOpen = false" autofocus><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.delete_cancel') }}</button>
            <button type="button" class="btn btn-error" @click="leaving = true; $wire.deleteDefine()" :disabled="delCount === null" data-define="delete-ok"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.delete_confirm') }}</button>
        </x-slot:actions>
    </x-v2.confirm>

    @include('livewire.partials.confidentiality-lowering-modal')

    @push('scripts')
    <script>
        // 列名の候補と同名異型の警告（詳細の列ごと）。候補と警告は読むだけの往復で取る。
        document.addEventListener('alpine:init', () => Alpine.data('llNameSuggest', (id) => ({
            open: false, items: [], collision: [],
            fmt(t, v) { return Object.entries(v).reduce((a, [k, x]) => a.replaceAll(':' + k, x), t); },
            async fetchItems() { const q = this.$refs.inp.value; if (q.trim() === '') { this.items = []; return; } this.items = await this.$wire.suggestColumnNames(id, q); this.open = true; },
            async check() { this.collision = await this.$wire.checkColumnNameTypeCollision(id, this.$refs.inp.value); },
            pickName(it) { this.$wire.$set('columns.' + id + '.name', it.name, false); this.$refs.inp.value = it.name; this.open = false; this.check(); },
        })));
        document.addEventListener('alpine:init', () => Alpine.data('llDefineStructure', (selectMode, selected, say, sum, groupDefault, types, lockedText, lockedRow, labels) => ({
            // テンプレートの式（x-text など）から読む名前は、ここで返すオブジェクトに入れる。引数のままでは ReferenceError になる（メソッドの中からは引数を読める）。
            types, typeIcons: labels.typeIcons,
            fmt(t, v) { return Object.entries(v).reduce((a, [k, x]) => a.replaceAll(':' + k, x), t); },
            async openDelete() { this._opener = this.$root.querySelector('[data-define=more-btn]'); this.delCount = null; this.delOpen = true; this.delCount = await this.$wire.countLedgers(); },
            sel: selected ?? 0, navKey: null, menuOpener: null, q: '', menu: null, renaming: null, renameVal: '', announce: '', mview: 'struct',
            tab: new URLSearchParams(location.search).get('tab') === 'settings' ? 'settings' : 'columns', lowering: null, loweringOk: false, origS: '', menuPos: '', collapsed: {}, lvFilter: 0, sortables: [], narrow: false, grab: null, grabId: null, _guard: null, _inited: false, pv: false, pvSrc: '', pvLoading: false, pvReady: false, pvLoadTimer: null, pvDevice: 'pc', pvSheetW: null, pvTab: false, pvTimer: null, nameTouched: {}, attempted: false, confirmOpen: false, lossOk: false, disclosure: null, discOk: false, returnAfterSave: false, leaveOpen: false, delOpen: false, delCount: null, leaving: false, summary: [], counts: { content: 0, order: 0 }, treeW: 0, treeMin: 280, treeMax: 720, origWf: false, orig: {}, origPos: {}, origGroups: [], touched: {}, renamed: {},
            init() {
                // 開いたあと手が空いたら、プレビューの枠を骨組みの状態で先読みする。
                (window.requestIdleCallback || ((f) => setTimeout(f, 1500)))(() => this.warmPreview(), { timeout: 4000 });
                // client の型は、選択の初期値を x-data の引数に焼き込まない（列の追加と削除で selectedId が変わると、morph で x-data が評価し直され、変更の基準（orig）が消える）。
                if (selected === null && !this._inited) this.sel = this.cols[0]?.id ?? 0;
                this._inited = true;
                const mq = window.matchMedia('(max-width: 640px)');
                this.narrow = mq.matches;
                mq.addEventListener('change', (e) => { this.narrow = e.matches; });
                this.orig = Object.fromEntries(Object.values(this.$wire.columns).map((c) => [c.id, this.sig(c)]));
                this.origPos = window.llDefineTreeReorder.positions(this.flatCols());
                this.origGroups = this.groups.map((g) => g.key);
                this.touched = {}; this.renamed = {}; this.nameTouched = {}; this.attempted = false;
                this.origWf = this.$wire.workflowEnabled;
                this.origS = this.settingsSig();
                this.initWidth();
                if (!this._pvWatching) { this._pvWatching = true; this.$watch(() => JSON.stringify(this.pvDraft()), () => this.pvPublishLater()); }
            },
            // ---- 木の幅（台帳リストのドロワーと同じ作法。--ll-tree-w-user を :root に置き、離したら保存する） ----
            tree() { return this.$root.querySelector('[data-define=tree-aside]'); },
            initWidth() {
                const saved = this.$wire.treeWidth;
                if (saved) document.documentElement.style.setProperty('--ll-tree-w-user', saved + 'px');
                this.$nextTick(() => { this.treeW = Math.round(this.tree()?.offsetWidth || 0); this.limits(); });
            },
            // 上限は、右の詳細が読める幅（22rem 相当）を残す。
            limits() { const w = this.$root.querySelector('[data-define=detail]')?.parentElement?.clientWidth || 1200; this.treeMax = Math.max(this.treeMin, Math.min(720, w - 352)); },
            setWidth(px, persist) {
                this.limits();
                this.treeW = Math.max(this.treeMin, Math.min(this.treeMax, Math.round(px)));
                document.documentElement.style.setProperty('--ll-tree-w-user', this.treeW + 'px');
                if (persist) { this.$wire.setTreeWidth(this.treeW); this.announce = this.fmt(labels.treeValue, { px: this.treeW }); }
            },
            startResize(ev) {
                ev.preventDefault();
                const el = ev.currentTarget, x0 = ev.clientX, w0 = this.tree().offsetWidth;
                let moved = false;
                el.setPointerCapture(ev.pointerId);
                const move = (e) => { moved = true; this.setWidth(w0 + e.clientX - x0, false); };
                // 押しただけ（動かしていない）なら保存しない。既定の幅が利用者の選んだ幅として残らないように。
                const up = () => { el.removeEventListener('pointermove', move); el.removeEventListener('pointerup', up); el.removeEventListener('pointercancel', up); if (moved) this.setWidth(this.treeW, true); };
                el.addEventListener('pointermove', move); el.addEventListener('pointerup', up); el.addEventListener('pointercancel', up);
            },
            resizeKey(ev) {
                const step = ev.shiftKey ? 64 : 16;
                const to = { ArrowLeft: this.treeW - step, ArrowRight: this.treeW + step, Home: this.treeMin, End: this.treeMax }[ev.key];
                if (to === undefined) return;
                ev.preventDefault(); this.setWidth(to, true);
            },
            resetWidth() {
                document.documentElement.style.removeProperty('--ll-tree-w-user');
                this.$wire.setTreeWidth(null);
                this.$nextTick(() => { this.treeW = Math.round(this.tree().offsetWidth); });
                this.announce = labels.treeReset;
            },
            // ---- 誤りの見せ方（上の帯、欄の下の文、保存バーの数が同じ一覧を読む） ----
            errList() { return window.llDefineTreeReorder.errorList({ groups: this.groups, items: this.$wire.errorItems || [], labels, fmt: (t, v) => this.fmt(t, v), touched: this.nameTouched, attempted: this.attempted }); },
            // 欄の下の文。列ごとに何度も呼ぶので、一覧は作らず、その列と項目だけ見る。
            fieldErr(id, field) {
                const c = this.$wire.columns[id];
                if (!c) return '';
                const items = this.$wire.errorItems || [];
                if (field === 'name' && (c.name || '').trim() === '') {
                    return window.llDefineTreeReorder.nameErrorVisible({ touched: this.nameTouched[id] === true, attempted: this.attempted, serverHas: items.some((x) => x.id === id && x.field === 'name') }) ? labels.errNameRequired : '';
                }
                return items.find((x) => x.id === id && x.field === field)?.message || '';
            },
            // 押すと、その列を選んで欄へ焦点を移す。台帳の設定の誤りは、そのタブの欄へ。
            goError(e) {
                if (!e) return;
                if (e.tab === 'settings') { this.tab = 'settings'; } else {
                    this.tab = 'columns'; this.q = ''; this.sel = e.id; this.mview = 'detail';
                    const c = this.$wire.columns[e.id];
                    if (c) this.collapsed[this.gname(c)] = false;
                    if (selectMode === 'server') this.$wire.selectColumn(e.id);
                }
                this.$nextTick(() => setTimeout(() => {
                    const scope = e.tab === 'settings' ? this.$root.querySelector('[data-define=settings]') : this.$root.querySelector('[data-col="' + e.id + '"]');
                    if (!scope) return;
                    const model = e.tab === 'settings' ? e.field : 'columns.' + e.id + '.' + e.field;
                    const el = e.field === 'name' && e.tab !== 'settings' ? scope.querySelector('[data-define=name-input]') : [...scope.querySelectorAll('input,select,textarea')].find((x) => [...x.attributes].some((a) => a.name.startsWith('wire:model') && a.value === model));
                    (el || scope).scrollIntoView?.({ block: 'center' });
                    el?.focus();
                    if (e.tab !== 'settings') this.$root.querySelector('[data-cid="' + e.id + '"]')?.scrollIntoView?.({ block: 'nearest' });
                }, 0));
            },
            // ---- 詳細の位置の帯と、前の列、次の列（木の表示順。区切りをまたぐ） ----
            posBand(id) {
                if (this.sel !== id) return '';
                const c = this.$wire.columns[id];
                if (!c) return '';
                const g = this.groups.find((x) => x.key === this.gname(c));
                return g ? g.name + ' › ' + (g.cols.findIndex((x) => x.id === id) + 1) + '/' + g.cols.length : '';
            },
            neighborId(id, dir) { return this.sel !== id ? null : window.llDefineTreeReorder.neighborId(this.groups.flatMap((g) => g.cols.map((c) => c.id)), id, dir); },
            goNeighbor(id, dir) {
                const n = this.neighborId(id, dir);
                if (n === null) return;
                this.collapsed[this.gname(this.$wire.columns[n])] = false;
                this.sel = n; this.mview = 'detail';
                if (selectMode === 'server') this.$wire.selectColumn(n);
                this.$nextTick(() => {
                    this.$root.querySelector('[data-cid="' + n + '"]')?.scrollIntoView?.({ block: 'nearest' });
                    const sec = this.$root.querySelector('[data-col="' + n + '"]');
                    const want = sec?.querySelector('[data-define=' + (dir < 0 ? 'prev-column' : 'next-column') + ']');
                    (want && !want.disabled ? want : sec?.querySelector('[data-define=' + (dir < 0 ? 'next-column' : 'prev-column') + ']'))?.focus({ preventScroll: true });
                });
            },
            // ---- 列の追加と削除（保存するまで確定しない） ----
            async addColumn() {
                if (this.blocked()) return;
                const id = await this.$wire.addColumnAfter(this.sel);
                if (id < 0) return;
                this.q = ''; this.sel = id; this.mview = 'detail';
                this.$nextTick(() => this.$root.querySelector('[data-col="' + id + '"] [data-define=name-input]')?.focus());
            },
            // 区切りを追加: 新しい区切り（既存と重ならない名前）に列を 1 つ作り、区切りの名前の変更を開く。保存するまでサーバーへ書かない（列の追加と同じ往復）。
            async addGroup() {
                if (this.blocked()) return;
                const name = window.llDefineTreeReorder.nextGroupName(this.groups.flatMap((g) => [g.key, g.name]), labels.newGroup);
                const id = await this.$wire.addColumnAfter(this.sel);
                if (id < 0) return;
                this.$wire.$set('columns.' + id + '.group', name, false);
                const flat = this.cols.filter((x) => x.id !== id);
                flat.push(this.$wire.columns[id]);
                this.commit(flat, this.fmt(say.group_added, { name }));
                this.q = ''; this.sel = id; this.collapsed[name] = false;
                this.$nextTick(() => { const g = this.groups.find((x) => x.key === name); if (g) this.startRename(g); });
            },
            async duplicateColumn(c) {
                if (!c || this.blocked()) return;
                this.menu = null;
                const id = await this.$wire.duplicateColumn(c.id);
                if (id < 0) return;
                this.q = ''; this.sel = id;
                this.announce = this.fmt(say.duplicated, { name: c.name });
                this.refocus(id);
            },
            async removeColumn(c) {
                if (!c || this.blocked()) return;
                this.menu = null;
                await this.$wire.removeColumn(c.id);
                this.sel = this.$wire.selectedId; delete this.touched[c.id];
            },
            // 保存した状態と属性が違う列だけ「元に戻す」を出す（保存前に足した列は orig に無いので対象外。並びと区切りは戻さない）。
            canRevert(c) { return !!c && this.orig[c.id] !== undefined && this.sig(c) !== this.orig[c.id]; },
            async revertColumn(c, from) {
                if (!c || this.blocked()) return;
                this.menu = null;
                await this.$wire.revertColumn(c.id);
                this.sel = c.id; this.announce = labels.reverted;
                this.$nextTick(() => {
                    window.dispatchEvent(new CustomEvent('column-reverted', { detail: { columnId: c.id } }));
                    const root = this.$root;
                    (from === 'menu' ? root.querySelector('[data-cid="' + c.id + '"] button.btn-square') : root.querySelector('[data-col="' + c.id + '"] [data-define=name-input]'))?.focus();
                });
            },
            get locked() { return (this.$wire.pendingInspection + this.$wire.pendingApproval) > 0; },
            get lockedMessage() { return this.fmt(lockedText, { inspection: this.$wire.pendingInspection, approval: this.$wire.pendingApproval }); },
            // 止めている間は、ドラッグも、メニューも、つかむ操作も動かさず、理由を読み上げる。
            blocked() { if (this.locked) { this.announce = lockedRow; this.menu = null; } return this.locked; },
            // 「変更あり」は内容の変更だけ。並びを動かしただけの列には付けない（動かした列の印は rowMoved）。
            rowChanged(c) { return this.orig[c.id] === undefined || this.sig(c) !== this.orig[c.id] || (this.renamed[c.id] === true && this.gname(c) !== this.origPos[c.id]?.group); },
            movedList() { return window.llDefineTreeReorder.movedIds(this.origPos, Object.keys(this.touched).map(Number), this.flatCols()); },
            rowStates(c) {
                const l = [];
                if (this.isErr(c)) l.push(labels.error);
                if (this.rowChanged(c)) l.push(labels.changed);
                if (this.rowMoved(c)) l.push(labels.moved);
                return l;
            },
            constraintLabel(c) { return [c.required ? labels.required : null, c.unique ? labels.unique : null, c.disclose_identity ? labels.disclose : null].filter(Boolean).join('、'); },
            rowMoved(c) { return this.touched[c.id] === true && this.movedList().includes(c.id); },
            groupsMoved() { return window.llDefineTreeReorder.groupOrderChanged(this.origGroups, this.groups.map((g) => g.key)); },
            movedCount() { return this.movedList().length + (this.groupsMoved() ? 1 : 0); },
            isErr(c) { return (c.name || '').trim() === ''; },
            errCount(g) { return g.cols.filter((c) => this.isErr(c)).length; },
            dim(c) { return this.lvFilter > 0 && Number(c.display_level) > this.lvFilter; },
            shownCount() { return this.cols.filter((c) => !this.dim(c)).length; },
            setLevel(c, v) { this.$wire.$set('columns.' + c.id + '.display_level', v, false); this.menu = null; },
            sig(c) { return window.llDefineTreeReorder.contentSig(c); },
            // 台帳の設定の変更の印。変えた項目ごとの内訳は保存前の確認（サーバ）が出すので、ここは「変えたか」だけ見る。
            settingsSig() { const w = this.$wire; return JSON.stringify([w.title, w.parentFolderId, w.confidentialityLevel, w.confidentialityScopes, w.createDescription || '', w.listDescription || '', w.detailDescription || '']); },
            changed() {
                const cur = this.$wire.columns;
                let n = 0;
                if (this.$wire.workflowEnabled !== this.origWf) n++;
                if (this.settingsSig() !== this.origS) n++;
                for (const id of Object.keys(cur)) { if (this.orig[id] === undefined) n++; }
                for (const id of Object.keys(this.orig)) { if (!cur[id] || this.sig(cur[id]) !== this.orig[id] || (this.renamed[id] === true && this.gname(cur[id]) !== this.origPos[id]?.group)) n++; }
                return n;
            },
            get cols() { return Object.values(this.$wire.columns).sort((a, b) => (a.order - b.order) || (a.id - b.id)); },
            gname(c) { return typeof c.group === 'string' ? c.group : ''; },
            get groups() {
                const m = new Map();
                for (const c of this.cols) {
                    const k = this.gname(c);
                    if (!m.has(k)) m.set(k, { key: k, name: k || groupDefault, cols: [] });
                    m.get(k).cols.push(c);
                }
                return [...m.values()];
            },
            isOpen(g) { return this.q !== '' || this.collapsed[g.key] !== true; },
            toggle(g) { this.collapsed[g.key] = this.isOpen(g); },
            setAll(open) { for (const g of this.groups) this.collapsed[g.key] = !open; },
            match(c) { return this.q === '' || (c.name || '').includes(this.q); },
            pick(id) {
                // ドラッグが終わった直後のクリックは、右の詳細の切り替えとして扱わない。
                if (this.guard.shouldIgnoreClick()) return;
                this.endGrab();
                this.sel = id; this.mview = 'detail';
                if (selectMode === 'server') this.$wire.selectColumn(id);
                // 狭い幅（md 未満）では木が隠れ、焦点の行が消えて body へ落ちる（2026-11-07 実測）。詳細の「構成へ戻る」へ移す。
                this.$nextTick(() => {
                    const back = this.$root.querySelector('[data-define=back-to-structure]');
                    if (back && back.getClientRects().length > 0) back.focus({ preventScroll: true });
                });
            },
            // 並びは flat（表示順の列の配列）で決め、変わった列だけ order を書く。往復は起きない（保存の往復に載る）。
            // 動かしたあとも、フォーカスを動かした行に残す（APG。残さないと、続けて ↑↓ で動かせない）。
            refocus(id) { this.$nextTick(() => setTimeout(() => this.$root.querySelector('[role=treeitem][data-cid="' + id + '"]')?.focus(), 0)); },
            commit(flat, say, movedId) {
                if (movedId !== undefined) this.touched[movedId] = true;
                // 前に動かして元へ戻した列が、あとで別の列に押し出されて位置が変わっても、移動の印を戻さない。元の位置にいる列（今動かして戻した列も）は、動かした列から外す。
                const now = window.llDefineTreeReorder.positions(flat.map((x) => ({ id: x.id, group: this.gname(x) })));
                for (const id of Object.keys(this.touched)) {
                    const o = this.origPos[id], n = now[id];
                    if (o && n && o.group === n.group && o.idx === n.idx) delete this.touched[id];
                }
                flat.forEach((c, i) => { if (c.order !== i + 1) this.$wire.$set('columns.' + c.id + '.order', i + 1, false); });
                if (say) this.announce = say;
            },
            move(c, dir) {
                if (this.blocked()) return;
                const g = this.groups.find((x) => x.key === this.gname(c));
                const i = g.cols.findIndex((x) => x.id === c.id), j = i + dir;
                if (j < 0 || j >= g.cols.length) return;
                const flat = this.cols.slice(), a = flat.findIndex((x) => x.id === c.id), b = flat.findIndex((x) => x.id === g.cols[j].id);
                [flat[a], flat[b]] = [flat[b], flat[a]];
                this.commit(flat, this.fmt(dir < 0 ? say.moved_up : say.moved_down, { name: c.name, position: j + 1 }), c.id); this.refocus(c.id);
            },
            moveEnd(c, head) {
                if (this.blocked()) return;
                const g = this.groups.find((x) => x.key === this.gname(c));
                const rest = g.cols.filter((x) => x.id !== c.id), block = head ? [c, ...rest] : [...rest, c];
                const flat = this.cols.filter((x) => this.gname(x) !== g.key);
                const at = this.cols.findIndex((x) => this.gname(x) === g.key);
                flat.splice(Math.min(at, flat.length), 0, ...block);
                this.commit(flat, this.fmt(head ? say.moved_to_head : say.moved_to_tail, { name: c.name }), c.id); this.refocus(c.id);
                this.menu = null;
            },
            moveTo(c, target) {
                if (this.blocked()) return;
                this.$wire.$set('columns.' + c.id + '.group', target.key, false);
                const flat = this.cols.filter((x) => x.id !== c.id);
                const last = flat.map((x, i) => (this.gname(x) === target.key ? i : -1)).filter((i) => i >= 0).pop();
                flat.splice(last + 1, 0, c);
                this.commit(flat, this.fmt(say.moved_to_group, { name: c.name, group: target.name }), c.id); this.refocus(c.id);
                this.menu = null;
            },
            moveGroup(gi, dir) {
                if (this.blocked()) return;
                const gs = this.groups.slice(), j = gi + dir;
                if (j < 0 || j >= gs.length) return;
                [gs[gi], gs[j]] = [gs[j], gs[gi]];
                this.commit(gs.flatMap((g) => g.cols), this.fmt(dir < 0 ? say.group_moved_up : say.group_moved_down, { name: gs[j].name }));
                this.menu = null;
            },
            // 行の「⋯」のメニューは、木のスクロール枠（overflow）で切れないよう fixed に出す。
            // 座標は入れ物（部品の外の .ll-form。container-type で fixed の包含ブロックになる）の左上を引いて決める。
            // 下に収まらなければ、保存バーの上に収まるよう上へ反転する。
            openMenu(ev, key, btn = ev.currentTarget, byKey = false) {
                if (this.menu === key) { this.menu = null; return; }
                this.menu = key; this.menuPos = 'visibility:hidden';
                this.menuOpener = byKey ? btn.closest('[data-nav]') : btn;
                this.$nextTick(() => {
                    const m = btn.parentElement.querySelector('.dropdown-content');
                    const b = btn.getBoundingClientRect(), r = this.$root.closest('.ll-form').getBoundingClientRect();
                    const bar = this.$root.querySelector('.ll-define-savebar').getBoundingClientRect().top;
                    const h = m.offsetHeight, w = m.offsetWidth;
                    let top = b.bottom + 4;
                    if (top + h > bar - 4) top = Math.max(r.top + 8, b.top - h - 4);
                    const left = Math.min(Math.max(r.left + 8, b.right - w), r.right - w - 8);
                    this.menuPos = `top:${Math.round(top - r.top)}px;left:${Math.round(left - r.left)}px`;
                    if (byKey) this.$nextTick(() => setTimeout(() => this.menuItems(m)[0]?.focus({ preventScroll: true }), 0));
                });
            },
            // 行から Shift+F10 か Menu キーで開いた「⋯」のメニューのキー操作（APG の Menu）。項目は Tab の停止にせず、矢印で巡る。
            // Esc は、このメニューだけを閉じて、開いた行へ戻る（R8b）。選んだら閉じて、行へ戻る（行が消える操作は戻さない）。
            menuItems(m) { const a = [...m.querySelectorAll('li:not(.menu-disabled):not(.menu-title) > a')].filter((el) => el.getClientRects().length > 0); a.forEach((el) => { el.tabIndex = -1; el.setAttribute('role', 'menuitem'); }); return a; },
            menuKey(e) {
                const ul = e.currentTarget, items = this.menuItems(ul), i = items.indexOf(document.activeElement);
                const to = (el) => { e.preventDefault(); e.stopPropagation(); el?.focus({ preventScroll: true }); };
                const back = () => { const o = this.menuOpener; this.menu = null; setTimeout(() => { if (o?.isConnected && (document.activeElement === document.body || ul.contains(document.activeElement))) o.focus(); }, 0); };
                if (e.altKey || e.ctrlKey || e.metaKey) return;
                if (e.key === 'ArrowDown') to(items[(i + 1) % items.length]);
                else if (e.key === 'ArrowUp') to(items[(i - 1 + items.length) % items.length]);
                else if (e.key === 'Home') to(items[0]);
                else if (e.key === 'End') to(items[items.length - 1]);
                else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); back(); }
                else if (e.key === 'Tab') this.menu = null;
                else if ((e.key === 'Enter' || e.key === ' ') && i >= 0) { e.preventDefault(); e.stopPropagation(); items[i].click(); back(); }
            },
            // Tab の停止は木の中で 1 つだけ（APG の roving tabindex）。最後に焦点があった行、なければ選んでいる列、なければ先頭の区切り。
            stopKey() {
                const keys = [];
                for (const g of this.groups) { keys.push('g:' + g.key); if (this.isOpen(g)) for (const c of g.cols) if (this.match(c)) keys.push('c' + c.id); }
                if (this.navKey && keys.includes(this.navKey)) return this.navKey;
                if (this.sel && keys.includes('c' + this.sel)) return 'c' + this.sel;
                return keys[0];
            },
            isStop(key) { return this.stopKey() === key; },
            startRename(g) { if (this.blocked()) return; this.renaming = g.key; this.renameVal = g.key; this.menu = null; },
            commitRename(g) {
                if (this.renaming !== g.key) return;
                const v = this.renameVal.trim();
                this.renaming = null;
                if (v === g.key) return;
                for (const c of g.cols) { this.$wire.$set('columns.' + c.id + '.group', v, false); this.renamed[c.id] = true; }
                this.announce = this.fmt(say.group_renamed, { name: v || say.none });
            },
            // ドラッグ（SortableJS を直接使う。wire:sortable は落とすたびに往復するが、ここは往復 0 で保存の往復に載せる）。
            // Sortable が動かした DOM は元へ戻し、状態（$wire.columns）だけを書き換えて Alpine に描き直させる。
            syncSortable() {
                if (!window.Sortable) { window.addEventListener('ll-sortable-ready', () => this.syncSortable(), { once: true }); return; }
                const tree = this.$root.querySelector('[role=tree]');
                const make = (el, opt) => {
                    if (!el._llSortable) { el._llSortable = window.Sortable.create(el, opt); this.sortables.push(el._llSortable); }
                    el._llSortable.option('disabled', this.locked || this.narrow);
                };
                // 行全体をつかめる。押しただけのクリックと区別するため、マウスは動かした距離がブラウザ既定の閾値（ネイティブのドラッグ）を超えるまで始まらず、
                // 疑似ドラッグでも 5px 動くまで始めない。タッチは 200ms 押してから始める（スクロールと区別。SortableJS の delay、delayOnTouchOnly、touchStartThreshold、fallbackTolerance）。
                const pointer = { delay: 200, delayOnTouchOnly: true, touchStartThreshold: 5, fallbackTolerance: 5 };
                let ref = null;
                const remember = (evt) => { ref = { parent: evt.from, next: evt.item.nextSibling }; };
                const restore = (evt) => { if (ref) ref.parent.insertBefore(evt.item, ref.next); };
                make(tree, {
                    group: 'll-groups', handle: '.ll-ghead', draggable: '[data-gkey][role=treeitem]', animation: 120,
                    filter: 'input, button, .dropdown', preventOnFilter: false, ...pointer,
                    onStart: remember,
                    onEnd: (evt) => {
                        this.guard.dragEnded();
                        if (evt.oldIndex === evt.newIndex) return;
                        const keys = [...tree.querySelectorAll(':scope > [data-gkey]')].map((el) => el.dataset.gkey);
                        restore(evt);
                        if (this.blocked()) return;
                        const gs = keys.map((k) => this.groups.find((g) => g.key === k)).filter(Boolean);
                        const g = gs.find((x) => x.key === evt.item.dataset.gkey);
                        this.commit(gs.flatMap((x) => x.cols), this.fmt(say.group_dropped, { name: g.name, position: gs.indexOf(g) + 1 }));
                    },
                });
                this.$root.querySelectorAll('ul.ll-col-list').forEach((ul) => make(ul, {
                    group: 'll-cols', draggable: 'li[data-cid]', animation: 120, filter: 'input, .dropdown', preventOnFilter: false, ...pointer, onStart: remember,
                    onEnd: (evt) => {
                        this.guard.dragEnded();
                        const id = Number(evt.item.dataset.cid), toKey = evt.to.dataset.gkey;
                        if (evt.from === evt.to && evt.oldIndex === evt.newIndex) return;
                        const ids = [...evt.to.querySelectorAll(':scope > li[data-cid]')].map((el) => Number(el.dataset.cid));
                        restore(evt);
                        if (this.blocked()) return;
                        this.dropColumn(id, toKey, ids);
                    },
                }));
            },
            dropColumn(id, toKey, ids) {
                const byId = new Map(this.cols.map((c) => [c.id, c]));
                const c = byId.get(id);
                const flat = this.groups.flatMap((g) => (g.key === toKey ? ids.map((i) => byId.get(i)) : g.cols.filter((x) => x.id !== id)));
                if (this.gname(c) !== toKey) this.$wire.$set('columns.' + id + '.group', toKey, false);
                const name = toKey || groupDefault;
                this.commit(flat, this.fmt(say.dropped, { name: c.name, group: name, position: ids.indexOf(id) + 1 }), id);
                this.refocus(id);
            },
            get guard() { return (this._guard ??= window.llDefineTreeReorder.createClickGuard()); },
            // つかむ方式のキーボード操作（Space でつかみ、↑↓ で動かし、Space か Enter で置き、Esc で戻す）。
            flatCols() { return this.cols.map((c) => ({ id: c.id, group: this.gname(c) })); },
            snapshot() { return Object.fromEntries(this.cols.map((c) => [c.id, { order: c.order, group: this.gname(c) }])); },
            groupName(key) { return key || groupDefault; },
            positionIn(id) { const c = this.cols.find((x) => x.id === id); return this.cols.filter((x) => this.gname(x) === this.gname(c)).findIndex((x) => x.id === id) + 1; },
            startGrab(target, name) {
                if (this.blocked()) return;
                this.grab = window.llDefineTreeReorder.createGrab();
                this.grab.start(target, this.snapshot());
                this.grabId = target;
                this.announce = this.fmt(say.grabbed, { name });
            },
            endGrab(say_) { if (this.grab?.active) { this.grab.end(); this.grabId = null; if (say_) this.announce = say_; } },
            cancelGrab(name) {
                const snap = this.grab?.cancel();
                if (!snap) return;
                for (const [id, v] of Object.entries(snap)) {
                    const cur = this.$wire.columns[id];
                    if (cur && Number(cur.order) !== v.order) this.$wire.$set('columns.' + id + '.order', v.order, false);
                    if (cur && this.gname(cur) !== v.group) this.$wire.$set('columns.' + id + '.group', v.group, false);
                }
                this.grabId = null;
                this.announce = this.fmt(say.cancelled, { name });
            },
            rowKey(e, c) {
                const R = window.llDefineTreeReorder;
                const mine = this.grab?.active && this.grabId === c.id;
                const a = R.grabKeyAction({ key: e.key, grabbed: mine, hasModifier: e.altKey || e.ctrlKey || e.metaKey, onRow: e.target === e.currentTarget });
                if (!a) return;
                if (a === 'pick') { this.pick(c.id); return; }
                e.preventDefault();
                if (a === 'grab') { this.startGrab(c.id, c.name); return; }
                if (a === 'drop') { this.endGrab(this.fmt(say.placed, { name: c.name, group: this.groupName(this.gname(c)), position: this.positionIn(c.id) })); return; }
                if (a === 'cancel') { this.cancelGrab(c.name); this.refocus(c.id); return; }
                const r = a === 'up' ? R.stepColumn(this.flatCols(), c.id, -1) : a === 'down' ? R.stepColumn(this.flatCols(), c.id, 1) : R.stepColumnToEnd(this.flatCols(), c.id, a === 'head');
                if (!r) { this.announce = this.fmt(say.edge, { name: c.name }); return; }
                const byId = new Map(this.cols.map((x) => [x.id, x]));
                if (this.gname(c) !== r.group) this.$wire.$set('columns.' + c.id + '.group', r.group, false);
                this.commit(r.flat.map((x) => byId.get(x.id)), this.fmt(say.dropped, { name: c.name, group: this.groupName(r.group), position: r.position }), c.id);
                this.refocus(c.id);
            },
            groupKey(e, g) {
                const R = window.llDefineTreeReorder;
                const id = 'g:' + g.key, mine = this.grab?.active && this.grabId === id;
                const a = R.grabKeyAction({ key: e.key, grabbed: mine, hasModifier: e.altKey || e.ctrlKey || e.metaKey, onRow: e.target === e.currentTarget });
                if (!a || a === 'pick') return;
                e.preventDefault();
                if (a === 'grab') { this.startGrab(id, g.name); return; }
                if (a === 'drop') { this.endGrab(this.fmt(say.group_dropped, { name: g.name, position: this.groups.findIndex((x) => x.key === g.key) + 1 })); return; }
                const focus = () => this.$nextTick(() => setTimeout(() => [...this.$root.querySelectorAll('[role=tree] [data-gkey]')].find((el) => el.dataset.gkey === g.key)?.querySelector('[data-nav]')?.focus(), 0));
                if (a === 'cancel') { this.cancelGrab(g.name); focus(); return; }
                if (a === 'up' || a === 'down') { this.moveGroup(this.groups.findIndex((x) => x.key === g.key), a === 'up' ? -1 : 1); focus(); }
            },
            // 木のキー操作（W3C APG の Tree View）。↑↓ で見えている行を移り、→ で区切りを開く／中へ、← で閉じる／区切りへ。つかんでいる間は、矢印は並べ替えに使うので触らない。修飾キー付きは OS の近道なので触らない。
            treeKey(e) {
                const t = e.target;
                if (this.grab?.active || e.altKey || e.ctrlKey || e.metaKey || !t.matches || !t.matches('[data-nav]')) return;
                const items = [...this.$root.querySelectorAll('[role=tree] [data-nav]')].filter((el) => el.offsetParent !== null);
                const i = items.indexOf(t), isGroup = t.getAttribute('role') !== 'treeitem';
                const go = (el) => { if (el) { e.preventDefault(); el.focus(); } };
                const g = isGroup ? this.groups.find((x) => x.key === t.parentElement.dataset.gkey) : null;
                if (e.key === 'ArrowDown') go(items[i + 1]);
                else if (e.key === 'ArrowUp') go(items[i - 1]);
                else if (e.key === 'Home') go(items[0]);
                else if (e.key === 'End') go(items[items.length - 1]);
                else if (e.key === 'ContextMenu' || (e.key === 'F10' && e.shiftKey)) {
                    const b = t.querySelector('[data-define=menu-btn]');
                    if (b) { e.preventDefault(); this.openMenu(e, isGroup ? 'g' + this.groups.indexOf(g) : 'c' + t.dataset.cid, b, true); }
                } else if (e.key === 'ArrowRight' && g) { e.preventDefault(); if (!this.isOpen(g)) this.toggle(g); else go(items[i + 1]); }
                else if (e.key === 'ArrowLeft') {
                    if (g && this.isOpen(g)) { e.preventDefault(); this.toggle(g); }
                    else if (!g) go(t.closest('[aria-level="1"]')?.querySelector('[data-nav]'));
                } else if (e.key === 'Enter' && g) { e.preventDefault(); this.toggle(g); }
            },
            // タブの矢印、Home、End（APG の自動で切り替える作り）。選んだタブへ焦点も移す。
            tabKey(ev) {
                const order = ['settings', 'columns'];
                const i = order.indexOf(this.tab);
                const next = { ArrowRight: order[(i + 1) % order.length], ArrowLeft: order[(i + order.length - 1) % order.length], Home: order[0], End: order[order.length - 1] }[ev.key];
                if (!next) return;
                ev.preventDefault();
                this.tab = next;
                this.$nextTick(() => document.getElementById('define-tab-' + next)?.focus());
            },
            // ---- 入力画面のプレビュー（X8）。保存していない定義を、iframe と新しいタブへ渡す ----
            pvDraft() { return { columns: this.$wire.columns, title: this.$wire.title, createDescription: this.$wire.createDescription, listDescription: this.$wire.listDescription, detailDescription: this.$wire.detailDescription }; },
            pvPublish() { window.llDefinePreviewChannel?.publish(this.$root.dataset.pvKey, this.pvDraft()); },
            pvPublishLater() { clearTimeout(this.pvTimer); this.pvTimer = setTimeout(() => { if (this.pv || this.pvTab) this.pvPublish(); }, 100); },
            // 初めて開くときだけ、枠が読み込み終わる（プレビュー側が最初の定義を描き終えて知らせる）まで読み込み中を出す。知らせが届かなくても 15 秒で消す。
            // 画面を開いたあと手が空いたら、枠を骨組みの状態で先に読み込んでおく（JS、CSS、Livewire の起動。フォームは描かない）。
            // 開くときに定義を渡すと、そこで初めてフォームを 1 度だけ描く。
            warmPreview() { if (!this.pvSrc) { this.pvSrc = this.$root.dataset.pvUrl + '?warm=1'; } },
            // 確認やシートを閉じたら、開いたボタンへフォーカスを戻す。保存は往復のあいだボタンが無効になり、native の戻り先（開く直前の要素）が失われるため、自分で覚える。
            // 別の面がまだ開いている（警告から確認へ進む途中）ときは戻さない。
            remember() { this._opener = document.activeElement; },
            refocusOpener() { this.$nextTick(() => { if (document.querySelector('dialog[open]')) return; const el = (this._opener?.isConnected && this._opener !== document.body) ? this._opener : this.$root.querySelector('[data-define=save]'); el?.focus(); }); },
            openPreview() {
                this.remember();
                this.pvPublish();
                if (!this.pvSrc) { this.pvSrc = this.$root.dataset.pvUrl + '?warm=1'; }
                if (!this.pvReady) { this.pvLoading = true; clearTimeout(this.pvLoadTimer); this.pvLoadTimer = setTimeout(() => { this.pvLoading = false; }, 15000); }
                this.pv = true;
            },
            pvMessage(ev) {
                if (ev.origin !== location.origin || ev.source !== this.$root.querySelector('[data-define=preview-frame]')?.contentWindow) return;
                if (ev.data?.llPreview === 'ready') { this.pvReady = true; this.pvLoading = false; clearTimeout(this.pvLoadTimer); }
            },
            pvTabOpened() { this.pvTab = true; this.pvPublish(); },
            pvStartDrag(ev) {
                const aside = ev.currentTarget.parentElement, x0 = ev.clientX, w0 = aside.offsetWidth;
                ev.currentTarget.setPointerCapture(ev.pointerId);
                const move = (e) => { this.pvSheetW = Math.max(360, Math.min(window.innerWidth - 80, Math.round(w0 - (e.clientX - x0)))); };
                const up = () => { window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up); };
                window.addEventListener('pointermove', move); window.addEventListener('pointerup', up);
            },
            // returning が true のときは、保存が通ったら一覧へ戻る（離れる確認の「保存して戻る」）。
            async askConfirm(returning = false) {
                this.returnAfterSave = returning;
                this.attempted = true;
                this.lossOk = false;
                this.discOk = false;
                this.remember();
                this.endGrab();
                const r = await this.$wire.confirmSummary(this.movedList(), this.groupsMoved());
                this.summary = r.items; this.counts = { content: r.content, order: r.order }; this.disclosure = r.disclosure;
                this.loweringOk = false;
                // 秘密区分を下げる保存は、保存前の確認より先に警告を出す（Q9）。
                this.lowering = r.lowering;
                this.confirmOpen = r.lowering === null;
                // 影響の数は、確認を開いたあとに 1 回の往復で数える（記録が多い定義でも、確認の表示を待たせない）。
                const ids = r.items.filter((i) => i.columnId !== undefined).map((i) => i.columnId);
                if (ids.length > 0) {
                    const n = await this.$wire.countRecordsWithValue(ids);
                    this.summary = this.summary.map((i) => (i.columnId !== undefined ? { ...i, records: n[i.columnId] ?? 0 } : i));
                }
            },
            // 離れる確認の「保存して戻る」。誤りがあれば戻らず、確認を閉じて誤りを示す。なければ保存前の確認へ進み、保存が通ったら戻る。
            async saveAndLeave() {
                this.leaveOpen = false;
                this.attempted = true;
                const first = this.errList()[0];
                if (first) { this.goError(first); return; }
                await this.askConfirm(true);
            },
            // 保存前の確認を、変更の種類（追加、変えた、削除、並び）に分ける。入力形式を変えた列と台帳の設定、ワークフローは「変えた」に入れる。
            confirmGroups() {
                const of = { add: 'add', edit: 'edit', type: 'edit', setting: 'edit', workflow_off: 'edit', remove: 'remove', order: 'order' };
                return ['add', 'edit', 'remove', 'order'].map((k) => ({ key: k, items: this.summary.filter((i) => of[i.kind] === k) })).filter((g) => g.items.length > 0);
            },
            hasRemove() { return this.summary.some((i) => i.kind === 'remove'); },
            describe(it) {
                const t = sum[it.kind];
                if (it.kind === 'workflow_off') return this.fmt(sum.workflow_off_line, { label: t, count: it.records });
                if (it.kind === 'setting') return this.fmt(sum.setting_line, { label: sum.setting[it.field] });
                if (it.kind === 'order') return this.fmt(sum.g_order, { moved: it.moved, groups: it.groups });
                const n = it.records !== undefined ? this.fmt(sum.records, { count: it.records }) : (it.columnId !== undefined ? sum.counting : '');
                if (it.kind === 'add') return this.fmt(sum.g_add, { name: it.name, group: it.group || groupDefault });
                if (it.kind === 'type') return this.fmt(sum.g_type, { name: it.name, from: this.types[it.from] || it.from, to: this.types[it.to] || it.to, records: n });
                if (it.kind === 'remove') return this.fmt(sum.g_remove, { name: it.name, records: n });
                if (it.kind === 'edit') return this.fmt(sum.g_edit, { name: it.name });
                return this.fmt(sum.line, { label: t, name: it.name, records: n });
            },
            async doSave() {
                if ((this.hasRemove() && !this.lossOk) || (this.disclosure && !this.discOk)) return;
                this.confirmOpen = false;
                // 警告を経た下げる保存は、確認を経た印つきで同じ保存に入る（ConfirmsConfidentialityLowering）。
                let ok;
                if (this.loweringOk) { this.loweringOk = false; ok = await this.$wire.confirmLoweringAndSave(); } else { ok = await this.$wire.save(); }
                // 通らなかった保存（誤り、別の人の保存、下げる確認の待ち）で、変更の基準を取り直さない。変更の印と数が消えるため。
                if (ok === true) {
                    this.init();
                    if (this.returnAfterSave) { this.leaving = true; location.href = this.$refs.backLink.href; }
                    return;
                }
                this.returnAfterSave = false;
                const first = this.errList()[0];
                if (first) this.goError(first);
            },
        })));
    </script>
    @endpush
</div>
