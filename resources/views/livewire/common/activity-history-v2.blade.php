{{-- 活動履歴 v2（#667、モック v6 `内部の設計メモ`）。記録の詳細のタブ、一覧のダイアログ、通知の活動タブが同じ部品を呼ぶ。
     根は常に置く（中を @if で出し分ける）。行と中身は、見てよい人にだけ Blade へ渡す（`rowFor()`）。
     幅は画面でなく部品の箱の幅（container query）で切り替える: 840 以上で 4 列、1200 以上で右の面、その間はシート。 --}}
@php
    $viaIcons = ['web' => 'o-computer-desktop', 'api' => 'o-code-bracket', 'mcp' => 'o-cpu-chip', 'console' => 'o-command-line'];
    $kindIcons = ['record' => 'o-document-text', 'define' => 'o-book-open', 'folder' => 'o-folder', 'user' => 'o-user', 'api_key' => 'o-key', 'search' => 'o-magnifying-glass', 'file' => 'o-paper-clip', 'other' => 'o-ellipsis-horizontal-circle'];
    $dow = ['日', '月', '火', '水', '木', '金', '土'];
@endphp
<div class="ll-activity @container min-h-[200px]" data-m="活動: 部品の枠" data-ll-activity>
    @if ($denied)
        <div class="rounded-box border border-base-300 bg-base-100 px-6 py-8 text-center">
            <p class="text-base-content/70">{{ __('ledger.activity.no_permission') }}</p>
        </div>
    @else
        @php
            $activityTargets = 'filterByUserId,filterByEvent,filterByChannel,filterByKind,filterStartDate,filterEndDate,applyConditions,resetFilters,dropCondition,toggleOnlyThis,loadMore,pageSize';
            // 閲覧のみ: 見える行が 1 つも無く、見えない履歴だけがある。割り当てだけ: 行は見えるが、見えない履歴もある。
            $viewer0 = $total === 0 && $reason === 'hidden';
            $showOwners = $hidden > 0;
            // 行ごとの「最初の 1 つ」に data-m を付けるための印
            $first = [];
            foreach ($rowsAll as $r) {
                $first['row'] ??= $r['id'];
                if ($r['comment'] !== '') { $first['comment'] ??= $r['id']; }
                if ($r['tomb']) { $first['tomb'] ??= $r['id']; }
                if ($r['arch']) { $first['arch'] ??= $r['id']; }
                if ($r['restricted']) { $first['restricted'] ??= $r['id']; }
                if ($r['showTag']) { $first['tag'] ??= $r['id']; }
                if ($r['mode'] !== 'none') { $first['summary'] ??= $r['id']; }
                if ($r['heavy']) { $first['detail'] ??= $r['id']; }
                if ($r['mode'] === 'fold') { $first['fold'] ??= $r['id']; }
                if ($r['mode'] === 'inline') { $first['inline'] ??= $r['id']; }
            }
            $topStick = $scope === 'record' || $scope === 'global' ? 'var(--ll-topbar-h,3.5rem)' : '0px';
            $note = $hidden > 0 && $total > 0 ? ($scope === 'global' ? __('ledger.activity_v2.note_viewer_global') : __('ledger.activity_v2.note_assigned')) : null;
            $sheetId = 'act-sheet-'.$this->getId();
        @endphp
        <div class="relative"
            x-data="{ panel: false, sel: null, w: 0, open: {}, who: false, whoQ: '',
                get pane() { return this.sel !== null && this.w >= 1200 },
                get sheet() { return this.sel !== null && this.w >= 840 && this.w < 1200 },
                wide(heavy) { return this.w >= 840 && (heavy || this.pane) },
                pick(id, heavy) { if (this.wide(heavy)) { this.sel = id } },
                toggle(list, v) { const a = [...$wire[list]]; const i = a.indexOf(v); i < 0 ? a.push(v) : a.splice(i, 1); $wire[list] = a },
                range(a, b) { $wire.filterStartDate = a; $wire.filterEndDate = b } }"
            x-init="new ResizeObserver(([e]) => { w = Math.round(e.contentRect.width) }).observe($el)"
            x-on:keydown.escape.window="sel = null">
            <x-element.loading-overlay tier="2" target="{{ $activityTargets }}" />

            {{-- 閲覧のみの案内（見える行が 1 つも無い人） --}}
            @if ($viewer0)
                <div data-m="活動: 閲覧のみの案内" data-ll-activity-viewer>
                    <div class="rounded-box border border-base-300 bg-base-100 px-4 py-6 text-center">
                        <x-mary-icon name="o-lock-closed" class="mx-auto w-8 h-8 opacity-60" />
                        <h3 class="mt-2 text-base font-semibold">{{ __('ledger.activity_v2.viewer_title') }}</h3>
                        <p class="mx-auto mt-1 max-w-md text-sm opacity-70">{{ __('ledger.activity_v2.viewer_body') }}</p>
                    </div>
                </div>
            @endif

            {{-- 見えない履歴の件数と、情報オーナー（#659、ADR 10）。行と中身は出さない --}}
            @if ($showOwners)
                <div class="my-3" data-m="活動: 情報オーナー" data-ll-activity-hidden>
                    <details class="rounded-box border border-base-300 bg-base-100" @if ($viewer0) open @endif>
                        <summary class="flex list-none cursor-pointer flex-wrap items-center gap-x-2 gap-y-1 px-4 py-3" @if ($viewer0) x-on:click.prevent @endif data-m="活動: 表示できない件数">
                            <x-mary-icon name="o-lock-closed" class="w-4 h-4 shrink-0 opacity-70" />
                            <span class="text-sm font-semibold" data-ll-activity-hidden-count>{{ __('ledger.activity_v2.hidden_count', ['count' => number_format($hidden)]) }}</span>
                            <span class="text-sm opacity-70">{{ __('ledger.activity_v2.owner_label') }}</span>
                            @unless ($viewer0)<x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5 shrink-0" />@endunless
                        </summary>
                        <div class="border-t border-base-300 px-4 py-3">
                            @if ($owners)
                                <x-v2.owner-chain :units="$owners['units']" :abouts="$owners['abouts']" :tenant-id="$this->tenantId" />
                            @endif
                            <p class="mt-3 border-t border-base-300 pt-2 text-xs opacity-70" data-m="活動: 読める範囲">{{ $viewer0 ? __('ledger.activity_v2.scope_note_viewer') : __('ledger.activity_v2.scope_note_assigned') }}</p>
                            @if ($accessAbout)
                                <div class="mt-3">
                                    @if ($accessAbout['type'] === 'Ledger')
                                        <button type="button" x-on:click="switchTab('permissions')" class="btn btn-soft btn-sm ll-tap-secondary" data-m="活動: アクセスと権限を見る">
                                            <x-mary-icon name="o-shield-check" class="w-4 h-4" />{{ __('ledger.activity_v2.see_access') }}
                                        </button>
                                    @else
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" data-m="活動: アクセスと権限を見る"
                                            x-on:click="$wire.$parent.showActivityModal = false; Livewire.dispatch('openPermissionModal', { resourceType: @js($accessAbout['type']), resourceId: {{ (int) $accessAbout['id'] }}, title: '' })">
                                            <x-mary-icon name="o-shield-check" class="w-4 h-4" />{{ __('ledger.activity_v2.see_access') }}
                                        </button>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </details>
                </div>
            @endif

            @unless ($viewer0)
                {{-- 見出しの帯。件数は絞り込む前の数（絞り込みで動かさない） --}}
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2" data-m="活動: 見出しの帯">
                    <span class="inline-flex items-center gap-1.5 text-sm" data-m="活動: 件数">
                        <span class="opacity-70">{{ __('ledger.activity_v2.title') }}</span>
                        <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm gap-1 font-mono tabular-nums" title="{{ __('ledger.activity_v2.total_title', ['count' => number_format($visibleAll)]) }}" data-ll-activity-visible-badge>
                            <x-mary-icon name="o-clock" class="w-3.5 h-3.5" /><span aria-hidden="true" data-ll-activity-visible>{{ number_format($visibleAll) }}</span><span class="sr-only">{{ __('ledger.activity_v2.total_sr', ['count' => number_format($visibleAll)]) }}</span>
                        </span>
                    </span>
                    @if ($scope === 'record' && $visibleAll > 0)
                        <button type="button" wire:click="toggleOnlyThis" aria-pressed="{{ $onlyThis ? 'true' : 'false' }}" class="btn btn-soft btn-sm ll-tap-secondary {{ $onlyThis ? 'btn-active' : '' }}" data-m="活動: このレコードだけ" data-ll-activity-only-this>
                            <x-mary-icon :name="$onlyThis ? 'o-check' : 'o-document-text'" class="w-4 h-4" />{{ __('ledger.activity_v2.only_this_record') }}
                        </button>
                    @endif
                    @if ($visibleAll > 0)
                        <button type="button" x-on:click="panel = ! panel" x-bind:aria-expanded="panel" class="btn btn-soft btn-sm ll-tap-secondary" data-m="活動: 絞り込みボタン" data-ll-activity-filter-toggle>
                            <x-mary-icon name="o-funnel" class="w-4 h-4" />{{ __('ledger.activity_v2.filter') }}
                            @if ($conditions > 0)<span class="badge badge-neutral badge-sm font-mono tabular-nums">{{ $conditions }}</span>@endif
                            <x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5" x-bind:class="panel && 'rotate-180'" />
                        </button>
                    @endif
                </div>

                @if ($note)
                    <p class="mt-2 flex items-start gap-1.5 text-xs opacity-70" data-m="活動: 範囲の注記"><x-mary-icon name="o-information-circle" class="mt-0.5 w-3.5 h-3.5 shrink-0" /><span>{{ $note }}</span></p>
                @endif

                {{-- 使っている条件のチップ --}}
                @if ($conditions > 0)
                    <div class="mt-2 flex flex-wrap items-center gap-2" data-m="活動: 条件のチップ" data-ll-activity-chips>
                        @foreach ($chips as $chip)
                            <span class="badge badge-soft h-auto min-h-[var(--ll-hit)] gap-1 py-0 pl-2.5 pr-0.5" wire:key="act-chip-{{ $chip['key'] }}">
                                <span class="min-w-0 break-words py-0.5">{{ $chip['text'] }}</span>
                                <button type="button" wire:click="dropCondition('{{ $chip['key'] }}')" class="btn btn-ghost btn-circle btn-xs ll-icon-btn" aria-label="{{ __('ledger.activity_v2.filter_drop', ['text' => $chip['text']]) }}"><x-mary-icon name="o-x-mark" class="w-3.5 h-3.5" /></button>
                            </span>
                        @endforeach
                        <span class="inline-flex items-center gap-1 text-sm" data-m="活動: 該当の件数">
                            <span class="opacity-70">{{ __('ledger.activity_v2.matched') }}</span>
                            <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" title="{{ __('ledger.activity_v2.matched_title', ['count' => number_format($total)]) }}" data-ll-activity-matched>{{ number_format($total) }}</span>
                        </span>
                        <button type="button" wire:click="resetFilters" class="btn btn-soft btn-xs ll-tap-secondary" data-m="活動: 条件をクリア"><x-mary-icon name="o-backspace" class="w-3.5 h-3.5" />{{ __('ledger.activity_v2.filter_clear') }}</button>
                    </div>
                @endif

                {{-- 絞り込みの面。選んだ値は「適用」で効く（それまで一覧は変わらない） --}}
                <div x-show="panel" x-cloak class="mt-3 rounded-box border border-base-300 bg-base-100 p-3" data-m="活動: 絞り込みの面" data-ll-activity-filter-panel>
                    <div class="grid grid-cols-1 gap-3 @min-[640px]:grid-cols-2 @min-[960px]:grid-cols-3">
                        @if ($scope !== 'record')
                            <div class="col-span-full flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" data-m="活動: 自分の">
                                <button type="button" x-on:click="$wire.mine = ! $wire.mine" x-bind:aria-pressed="$wire.mine ? 'true' : 'false'" title="{{ __('ledger.activity_v2.mine_hint') }}"
                                    class="ll-chip min-h-7 bg-base-100 px-2.5" x-bind:class="$wire.mine && 'll-chip--on'" data-ll-activity-mine>
                                    <x-mary-icon name="o-user" class="w-3 h-3" />{{ __('ledger.activity_v2.mine') }}
                                </button>
                                <span class="text-xs opacity-70">{{ __('ledger.activity_v2.mine_note') }}</span>
                            </div>
                        @endif

                        <div class="grid gap-1 text-sm">
                            <span class="font-semibold"><x-mary-icon name="o-user" class="mr-1 inline w-4 h-4" />{{ __('ledger.activity_v2.filter_causer_multi') }}</span>
                            <div class="relative" x-on:click.outside="who = false" data-m="活動: 実行者の欄">
                                <div class="input input-sm flex h-auto w-full flex-wrap items-center gap-1 py-1">
                                    <span x-show="$wire.filterOthers" class="badge badge-soft h-auto min-h-[var(--ll-hit)] gap-1 py-0 pl-2.5 pr-0.5"><span class="py-0.5">{{ __('ledger.activity_v2.others') }}</span><button type="button" class="btn btn-ghost btn-circle btn-xs ll-icon-btn" x-on:click="$wire.filterOthers = false" aria-label="{{ __('ledger.activity_v2.others') }}"><x-mary-icon name="o-x-mark" class="w-3.5 h-3.5" /></button></span>
                                    <span x-show="$wire.filterByUserId.includes({{ $me }})" class="badge badge-soft h-auto min-h-[var(--ll-hit)] gap-1 py-0 pl-2.5 pr-0.5"><span class="py-0.5">{{ __('ledger.activity_v2.me') }}</span><button type="button" class="btn btn-ghost btn-circle btn-xs ll-icon-btn" x-on:click="toggle('filterByUserId', {{ $me }})" aria-label="{{ __('ledger.activity_v2.me') }}"><x-mary-icon name="o-x-mark" class="w-3.5 h-3.5" /></button></span>
                                    @foreach ($userOptions->where('id', '!=', $me) as $option)
                                        <span x-show="$wire.filterByUserId.includes({{ $option->id }})" class="badge badge-soft h-auto min-h-[var(--ll-hit)] gap-1 py-0 pl-2.5 pr-0.5"><span class="py-0.5">{{ $option->name }}</span><button type="button" class="btn btn-ghost btn-circle btn-xs ll-icon-btn" x-on:click="toggle('filterByUserId', {{ $option->id }})" aria-label="{{ $option->name }}"><x-mary-icon name="o-x-mark" class="w-3.5 h-3.5" /></button></span>
                                    @endforeach
                                    <input type="search" class="min-w-[7rem] grow bg-transparent outline-none" x-model="whoQ" x-on:focus="who = true" x-on:input="who = true" placeholder="{{ __('ledger.activity_v2.who_search') }}" aria-label="{{ __('ledger.activity_v2.who_search_label') }}">
                                </div>
                                <ul x-show="who" x-cloak role="listbox" aria-multiselectable="true" aria-label="{{ __('ledger.activity_v2.who_options_label') }}" class="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-box border border-base-300 bg-base-100 p-1 shadow-lg">
                                    @php
                                        $whoRows = collect([['kind' => 'me', 'id' => $me, 'text' => __('ledger.activity_v2.me')], ['kind' => 'others', 'id' => null, 'text' => __('ledger.activity_v2.others')]])
                                            ->concat($userOptions->where('id', '!=', $me)->map(fn ($u) => ['kind' => 'user', 'id' => $u->id, 'text' => $u->name]));
                                    @endphp
                                    @foreach ($whoRows as $opt)
                                        @php $on = $opt['kind'] === 'others' ? '$wire.filterOthers' : '$wire.filterByUserId.includes('.$opt['id'].')'; @endphp
                                        <li x-show="! whoQ || @js($opt['text']).includes(whoQ)">
                                            <button type="button" role="option" class="flex min-h-[var(--ll-hit)] w-full items-center gap-2 rounded-field px-2 text-left hover:bg-base-200"
                                                @if ($opt['kind'] === 'others') x-on:click="$wire.filterOthers = ! $wire.filterOthers" x-bind:aria-selected="$wire.filterOthers ? 'true' : 'false'"
                                                @else x-on:click="toggle('filterByUserId', {{ $opt['id'] }})" x-bind:aria-selected="$wire.filterByUserId.includes({{ $opt['id'] }}) ? 'true' : 'false'" @endif>
                                                <x-mary-icon name="o-check" class="w-4 h-4 shrink-0 opacity-0" x-bind:class="{{ $on }} && 'opacity-100'" />
                                                <span>{{ $opt['text'] }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>

                        <div class="grid gap-1 text-sm">
                            <span class="font-semibold"><x-mary-icon name="o-globe-alt" class="mr-1 inline w-4 h-4" />{{ __('ledger.activity_v2.filter_channel') }}</span>
                            <div class="ll-seg w-max max-w-full flex-wrap" role="group" aria-label="{{ __('ledger.activity_v2.filter_channel') }}" data-m="活動: 経路の欄">
                                <button type="button" class="ll-seg-btn ll-tap-secondary" x-on:click="$wire.filterByChannel = ''" x-bind:class="! $wire.filterByChannel && 'is-active'" x-bind:aria-pressed="! $wire.filterByChannel ? 'true' : 'false'">{{ __('ledger.activity_v2.filter_all') }}</button>
                                @foreach ($channelOptions as $option)
                                    <button type="button" class="ll-seg-btn ll-tap-secondary" x-on:click="$wire.filterByChannel = @js($option['value'])" x-bind:class="$wire.filterByChannel === @js($option['value']) && 'is-active'" x-bind:aria-pressed="$wire.filterByChannel === @js($option['value']) ? 'true' : 'false'">{{ $option['label'] }}</button>
                                @endforeach
                            </div>
                        </div>

                        <div class="col-span-full grid gap-1 text-sm">
                            <span class="font-semibold"><x-mary-icon name="o-pencil-square" class="mr-1 inline w-4 h-4" />{{ __('ledger.activity_v2.filter_event_multi') }}</span>
                            <div class="flex flex-wrap gap-1.5" data-m="活動: 操作の欄">
                                @forelse ($eventOptions as $option)
                                    <button type="button" class="btn btn-sm ll-tap-secondary" x-on:click="toggle('filterByEvent', @js($option['value']))" x-bind:class="$wire.filterByEvent.includes(@js($option['value'])) ? 'btn-neutral' : 'btn-soft'" x-bind:aria-pressed="$wire.filterByEvent.includes(@js($option['value'])) ? 'true' : 'false'">
                                        <span x-show="$wire.filterByEvent.includes(@js($option['value']))"><x-mary-icon name="o-check" class="w-4 h-4" /></span>{{ $option['label'] }}
                                    </button>
                                @empty
                                    <span class="text-xs opacity-70">{{ __('ledger.activity_v2.filter_no_options') }}</span>
                                @endforelse
                            </div>
                        </div>

                        <div class="col-span-full grid gap-1 text-sm" @if ($scope === 'record') x-show="! $wire.onlyThis" @endif>
                            <span class="font-semibold"><x-mary-icon name="o-squares-2x2" class="mr-1 inline w-4 h-4" />{{ __('ledger.activity_v2.filter_kind') }}</span>
                            <div class="ll-seg w-max max-w-full flex-wrap" role="group" aria-label="{{ __('ledger.activity_v2.filter_kind') }}" data-m="活動: 対象の種類の欄">
                                <button type="button" class="ll-seg-btn ll-tap-secondary" x-on:click="$wire.filterByKind = ''" x-bind:class="! $wire.filterByKind && 'is-active'" x-bind:aria-pressed="! $wire.filterByKind ? 'true' : 'false'">{{ __('ledger.activity_v2.filter_all') }}</button>
                                @foreach ($kindOptions as $option)
                                    <button type="button" class="ll-seg-btn ll-tap-secondary gap-1" x-on:click="$wire.filterByKind = @js($option['value'])" x-bind:class="$wire.filterByKind === @js($option['value']) && 'is-active'" x-bind:aria-pressed="$wire.filterByKind === @js($option['value']) ? 'true' : 'false'">
                                        <x-mary-icon :name="$option['icon']" class="w-4 h-4" />{{ $option['label'] }}
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        <div class="col-span-full grid gap-1 text-sm">
                            <span class="font-semibold"><x-mary-icon name="o-calendar-days" class="mr-1 inline w-4 h-4" />{{ __('ledger.activity_v2.filter_period') }}</span>
                            <div class="flex flex-wrap items-center gap-2" data-m="活動: 期間の欄">
                                <input type="date" class="input input-sm min-w-0 grow" wire:model="filterStartDate" aria-label="{{ __('ledger.activity_v2.filter_start') }}" max="{{ $today }}">
                                <span class="opacity-60">〜</span>
                                <input type="date" class="input input-sm min-w-0 grow" wire:model="filterEndDate" aria-label="{{ __('ledger.activity_v2.filter_end') }}" max="{{ $today }}">
                                @foreach (['today' => 'range_today', '7' => 'range_7', '30' => 'range_30'] as $key => $label)
                                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" x-on:click="range(@js($ranges[$key][0]), @js($ranges[$key][1]))">{{ __('ledger.activity_v2.'.$label) }}</button>
                                @endforeach
                                <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" x-on:click="range(@js($ranges['prev'][0]), @js($ranges['prev'][1]))"><x-mary-icon name="o-calendar" class="w-4 h-4" />{{ __('ledger.activity_v2.range_prev') }}</button>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-base-300 pt-3" data-m="活動: 絞り込みの操作">
                        <button type="button" wire:click="resetFilters" class="btn btn-soft btn-sm ll-tap-secondary"><x-mary-icon name="o-backspace" class="w-4 h-4" />{{ __('ledger.activity_v2.filter_reset') }}</button>
                        <button type="button" x-on:click="panel = false" class="btn btn-soft btn-sm ll-tap-secondary"><x-mary-icon name="o-x-mark" class="w-4 h-4" />{{ __('ledger.activity_v2.filter_close') }}</button>
                        <button type="button" wire:click="applyConditions" x-on:click="panel = false; who = false" class="btn btn-primary btn-sm ll-tap-primary" data-m="活動: 適用" data-ll-activity-apply><x-mary-icon name="o-check" class="w-4 h-4" />{{ __('ledger.activity_v2.filter_apply') }}</button>
                    </div>
                </div>

                {{-- 0 件 --}}
                @if ($total === 0)
                    @if ($reason === 'filtered')
                        <div class="mt-4 flex flex-col items-center gap-1 rounded-box border border-base-300 bg-base-100 px-4 py-10 text-center text-base-content/70" data-m="活動: 絞り込みの結果が 0 件" data-ll-activity-empty="filtered">
                            <x-mary-icon name="o-funnel" class="w-8 h-8" />
                            <h3 class="mt-2 text-base font-bold text-base-content">{{ __('ledger.activity_v2.empty_filtered') }}</h3>
                            <p class="text-sm">{{ __('ledger.activity_v2.empty_filtered_hint') }}</p>
                            <button type="button" wire:click="resetFilters" class="btn btn-soft btn-sm ll-tap-secondary mt-2"><x-mary-icon name="o-backspace" class="w-4 h-4" />{{ __('ledger.activity_v2.filter_clear') }}</button>
                        </div>
                    @else
                        <div class="mt-4 flex flex-col items-center gap-1 rounded-box border border-base-300 bg-base-100 px-4 py-12 text-center text-base-content/70" data-m="活動: 0 件" data-ll-activity-empty="{{ $reason }}">
                            <x-mary-icon name="o-clock" class="w-8 h-8" />
                            <h3 class="mt-2 text-base font-bold text-base-content">{{ __('ledger.activity_v2.empty_title') }}</h3>
                            <p class="text-sm">{{ __('ledger.activity_v2.empty_'.$scope) }}</p>
                        </div>
                    @endif
                @else
                    {{-- 時系列。箱の幅で、狭い形、列に揃える形（840 以上）、右の面（1200 以上）に切り替える --}}
                    <div class="mt-3" x-bind:class="pane ? '@min-[1200px]:grid @min-[1200px]:grid-cols-[minmax(0,1fr)_26rem] @min-[1200px]:items-start @min-[1200px]:gap-4' : ''">
                        <div class="min-w-0 overflow-clip rounded-box border border-base-300 bg-base-100" data-m="活動: 時系列">
                            <div class="hidden gap-x-4 border-b border-base-300 bg-base-100 px-4 py-1.5 text-xs font-semibold opacity-70 @min-[840px]:grid @min-[840px]:grid-cols-[4.5rem_9.5rem_minmax(0,1.3fr)_minmax(0,1.7fr)]"
                                x-bind:class="pane && '@min-[1200px]:grid-cols-[4.5rem_9.5rem_minmax(0,1fr)_minmax(0,15rem)]'" data-m="活動: 列の見出し">
                                <span>{{ __('ledger.activity_v2.col_time') }}</span><span>{{ __('ledger.activity_v2.col_who') }}</span><span>{{ __('ledger.activity_v2.col_op') }}</span><span><span x-show="! pane">{{ __('ledger.activity_v2.col_changes') }}</span><span x-show="pane" x-cloak>{{ __('ledger.activity_v2.col_changes_summary') }}</span></span>
                            </div>

                            @foreach ($days as $date => $rows)
                                @php
                                    $day = \Illuminate\Support\Carbon::parse($date);
                                    $diff = (int) $day->copy()->startOfDay()->diffInDays(now()->startOfDay());
                                    $rel = $diff === 0 ? __('ledger.activity_v2.today') : ($diff === 1 ? __('ledger.activity_v2.yesterday') : __('ledger.activity_v2.days_ago', ['days' => $diff]));
                                @endphp
                                <section wire:key="act-day-{{ $date }}" data-ll-activity-day="{{ $date }}">
                                    <h3 class="sticky z-10 flex min-h-[var(--ll-row-h)] items-center gap-2 border-b border-base-300 bg-base-200 px-4 py-1 text-sm font-semibold" style="top: {{ $topStick }}" @if ($loop->first) data-m="活動: 日付の区切り" @endif>
                                        <x-mary-icon name="o-calendar-days" class="w-4 h-4 opacity-70" />
                                        <span><span class="font-mono tabular-nums">{{ $date }}</span>（{{ $dow[$day->dayOfWeek] }}）</span>
                                        <span class="text-xs font-normal opacity-70">{{ $rel }}</span>
                                        <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" title="{{ __('ledger.activity_v2.day_count_title', ['day' => $date, 'count' => $rows->count()]) }}">{{ $rows->count() }}</span>
                                    </h3>
                                    <ul class="divide-y divide-base-300">
                                        @foreach ($rows as $row)
                                            @php $id = $row['id']; $heavy = $row['heavy']; @endphp
                                            <li wire:key="act-row-{{ $id }}" @class(['border-t-2 border-dashed border-base-300' => $row['pageStart']]) data-ll-activity-row="{{ $id }}">
                                                @if ($row['pageStart'])
                                                    <div class="flex items-center gap-2 bg-base-200/50 px-4 py-1 text-xs opacity-70"><x-mary-icon name="o-arrow-down" class="w-3.5 h-3.5" />{{ __('ledger.activity_v2.continued') }}</div>
                                                @endif
                                                <div class="grid grid-cols-1 gap-x-4 gap-y-1 px-4 py-3 @min-[840px]:grid-cols-[4.5rem_9.5rem_minmax(0,1.3fr)_minmax(0,1.7fr)] {{ $heavy ? 'border-s-4 border-transparent' : '' }} {{ $row['parent'] ? 'bg-base-200/30' : '' }}"
                                                    x-bind:class="[pane && '@min-[1200px]:grid-cols-[4.5rem_9.5rem_minmax(0,1fr)_minmax(0,15rem)]', pane && @js(! $heavy) && 'border-s-4 border-transparent', wide(@js($heavy)) && 'cursor-pointer', sel === {{ $id }} && '@min-[840px]:border-neutral @min-[840px]:bg-base-200']"
                                                    x-on:click="pick({{ $id }}, @js($heavy))" x-bind:tabindex="wide(@js($heavy)) ? 0 : null" x-on:keydown.enter="pick({{ $id }}, @js($heavy))"
                                                    x-bind:aria-current="pane && sel === {{ $id }} ? 'true' : null" @if ($id === ($first['row'] ?? null)) data-m="活動: 行" @endif>
                                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm @min-[840px]:contents">
                                                        <span class="font-mono text-xs tabular-nums opacity-70" title="{{ $row['datetime'] }}">{{ $row['time'] }}</span>
                                                        <span class="inline-flex flex-wrap items-center gap-x-2 gap-y-0.5 @min-[840px]:flex-col @min-[840px]:items-start" data-ll-activity-causer>
                                                            <span class="font-semibold">{{ $row['causer']['name'] ?? ($row['causerMissing'] ? __('ledger.activity_v2.unknown_user') : __('ledger.activity_v2.system')) }}</span>
                                                            <span class="inline-flex items-center gap-1 text-xs opacity-70"><x-mary-icon :name="$viaIcons[$row['via']] ?? 'o-computer-desktop'" class="w-3.5 h-3.5" />{{ __('ledger.activity.filter.channel.'.$row['via']) }}</span>
                                                        </span>
                                                    </div>

                                                    <div class="min-w-0">
                                                        <p class="mt-0.5 text-sm @min-[840px]:mt-0">{{ $row['operation'] }}</p>
                                                        @if ($row['showTag'] || $row['showTarget'])
                                                            <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                                                                @if ($row['showTag'])
                                                                    @php
                                                                        $tagKind = $row['kind'];
                                                                        $tagLabel = $row['tomb'] ? __('ledger.activity_v2.tag_tomb') : ($row['arch'] ? __('ledger.activity_v2.tag_arch') : ($row['parent'] ? __('ledger.activity_v2.tag_parent', ['kind' => __('ledger.activity_v2.target_'.$tagKind)]) : __('ledger.activity_v2.target_'.$tagKind)));
                                                                        $tagIcon = $row['tomb'] ? 'o-trash' : ($row['arch'] ? 'o-archive-box' : ($kindIcons[$tagKind] ?? 'o-ellipsis-horizontal-circle'));
                                                                    @endphp
                                                                    <span class="badge ll-tag badge-soft badge-sm gap-1 {{ $row['tomb'] || $row['arch'] ? 'badge-warning' : '' }}" @if ($id === ($first['tag'] ?? null)) data-m="活動: 対象の札" @endif><x-mary-icon :name="$tagIcon" class="w-3.5 h-3.5" />{{ $tagLabel }}</span>
                                                                @endif
                                                                @if ($row['showTarget'])
                                                                    @if ($row['link'])
                                                                        <a href="{{ $row['link'] }}" class="link link-primary ll-hit-link font-medium">{{ $row['target'] }}</a>
                                                                    @else
                                                                        <span class="font-medium" @if ($row['unopenable']) data-ll-activity-unopenable @endif>{{ $row['target'] }}</span>
                                                                        @if ($row['unopenable'])
                                                                            <span class="inline-flex items-center gap-1 text-xs opacity-70"><x-mary-icon name="o-lock-closed" class="w-3.5 h-3.5" />{{ __('ledger.activity_v2.unopenable') }}</span>
                                                                        @endif
                                                                    @endif
                                                                    @if ($row['sub'])<span class="truncate text-xs opacity-70">{{ $row['sub'] }}</span>@endif
                                                                @endif
                                                            </p>
                                                        @endif
                                                        @if ($row['tomb'])
                                                            <p class="mt-1 flex items-start gap-1 text-xs opacity-70" @if ($id === ($first['tomb'] ?? null)) data-m="活動: 削除したレコードの行" @endif><x-mary-icon name="o-trash" class="mt-0.5 w-3.5 h-3.5 shrink-0" /><span>{{ __('ledger.activity_v2.tomb_note') }}</span></p>
                                                        @endif
                                                        @if ($row['arch'])
                                                            <p class="mt-1 flex items-start gap-1 text-xs opacity-70" @if ($id === ($first['arch'] ?? null)) data-m="活動: アーカイブ済みの行" @endif><x-mary-icon name="o-archive-box" class="mt-0.5 w-3.5 h-3.5 shrink-0" /><span>{{ __('ledger.activity_v2.arch_note') }}</span></p>
                                                        @endif
                                                    </div>

                                                    {{-- 変更。A: 全部出す形（少ない行。狭い幅では畳む）。B: 要約（多い行、右の面を開いている間の全行） --}}
                                                    <div class="min-w-0">
                                                        <div class="{{ $heavy ? '@min-[840px]:hidden' : '' }}" @unless ($heavy) x-bind:class="pane && '@min-[1200px]:hidden'" @endunless>
                                                            @if (! $row['restricted'] && $row['mode'] !== 'none')
                                                                <div class="mt-2 @min-[840px]:mt-0">
                                                                    @if ($row['mode'] === 'fold')
                                                                        <div class="flex flex-wrap items-center gap-2 @min-[840px]:hidden">
                                                                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" x-bind:aria-expanded="open[{{ $id }}] ? 'true' : 'false'" aria-controls="act-ch-{{ $id }}" x-on:click.stop="open[{{ $id }}] = ! open[{{ $id }}]" @if ($id === ($first['fold'] ?? null)) data-m="活動: 変更の開閉" @endif>
                                                                                <x-mary-icon name="o-chevron-down" class="w-4 h-4" x-bind:class="open[{{ $id }}] && 'rotate-180'" />{{ __('ledger.activity_v2.changes') }}
                                                                                <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ count($row['changes']) }}</span>
                                                                            </button>
                                                                        </div>
                                                                    @endif
                                                                    <dl id="act-ch-{{ $id }}" class="gap-2 rounded-box border border-base-300 bg-base-200/40 p-3 text-sm {{ $row['mode'] === 'inline' ? 'grid' : ($heavy ? 'hidden' : 'hidden @min-[840px]:grid') }}"
                                                                        @if ($row['mode'] === 'fold') x-bind:class="open[{{ $id }}] && 'mt-2 !grid'" @endif
                                                                        @if ($id === ($first['fold'] ?? null)) data-m="活動: 変更の中身" @elseif ($id === ($first['inline'] ?? null)) data-m="活動: 変更の中身（1 項目）" @endif>
                                                                        @foreach ($row['changes'] as $change)
                                                                            <div class="grid grid-cols-1 gap-x-3 gap-y-0.5 @min-[480px]:grid-cols-[8rem_1fr]">
                                                                                <dt class="font-semibold opacity-80">{{ $change['label'] }}</dt>
                                                                                <dd class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5">
                                                                                    @if ($change['kind'] === 'opaque')
                                                                                        <span class="min-w-0 text-success">{{ __('ledger.activity_v2.content_changed') }}</span>
                                                                                    @else
                                                                                        @if ($change['kind'] !== 'added')<span class="whitespace-pre-line break-words text-error line-through">{{ $change['old'] }}</span>@endif
                                                                                        @if ($change['kind'] === 'changed')<x-mary-icon name="o-arrow-right" class="w-4 h-4 shrink-0 opacity-60" />@endif
                                                                                        @if ($change['kind'] !== 'removed')<span class="min-w-0 whitespace-pre-line break-words text-success">{{ $change['new'] }}</span>@endif
                                                                                    @endif
                                                                                </dd>
                                                                            </div>
                                                                        @endforeach
                                                                    </dl>
                                                                </div>
                                                            @endif
                                                            @if ($row['comment'] !== '')
                                                                <p class="mt-2 flex items-start gap-1.5 text-sm" @if ($id === ($first['comment'] ?? null)) data-m="活動: コメント" @endif><x-mary-icon name="o-chat-bubble-left-ellipsis" class="mt-0.5 w-4 h-4 shrink-0 opacity-70" /><span class="min-w-0"><span class="font-semibold">{{ __('ledger.activity_v2.comment') }}</span><span class="ml-2">{{ $row['comment'] }}</span></span></p>
                                                            @endif
                                                            @if ($row['restricted'])
                                                                <p class="mt-2 inline-flex items-center gap-1 text-xs opacity-70" data-ll-activity-restricted @if ($id === ($first['restricted'] ?? null)) data-m="活動: 伏せた中身" @endif><x-mary-icon name="o-lock-closed" class="w-3.5 h-3.5" />{{ __('ledger.activity_v2.restricted') }}</p>
                                                            @endif
                                                        </div>
                                                        <div class="{{ $heavy ? 'hidden @min-[840px]:block' : 'hidden' }}" @unless ($heavy) x-bind:class="pane && '@min-[1200px]:block'" @endunless @if ($id === ($first['summary'] ?? null)) data-m="活動: 変更の要約" @endif>
                                                            @if (! $row['restricted'] && $row['mode'] !== 'none')
                                                                <div class="grid gap-1 text-xs" data-ll-activity-changes>
                                                                    <div class="flex flex-wrap items-center gap-2">
                                                                        @if ($heavy)
                                                                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" x-bind:aria-expanded="sel === {{ $id }} && (pane || sheet) ? 'true' : 'false'" x-on:click.stop="sel = {{ $id }}" @if ($id === ($first['detail'] ?? null)) data-m="活動: 詳細を開く" @endif><x-mary-icon name="o-chevron-right" class="w-4 h-4" />{{ __('ledger.activity_v2.detail') }}</button>
                                                                        @endif
                                                                        <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm gap-1 font-mono tabular-nums" title="{{ __('ledger.activity_v2.changes_n', ['count' => count($row['changes'])]) }}"><x-mary-icon name="o-pencil-square" class="w-3.5 h-3.5" />{{ count($row['changes']) }}</span>
                                                                    </div>
                                                                    <div class="grid gap-0.5 opacity-80">
                                                                        @foreach ($row['summary'] as $line)<p class="truncate">{{ $line }}</p>@endforeach
                                                                    </div>
                                                                </div>
                                                            @elseif ($row['restricted'])
                                                                <x-mary-icon name="o-lock-closed" class="w-3.5 h-3.5 opacity-70" />
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>
                            @endforeach

                            {{-- 件数の送り --}}
                            <div class="border-t border-base-300 bg-base-100 px-4 py-3" data-m="活動: 件数の送り">
                                @if ($hasMore)
                                    <p class="mb-2 flex items-center gap-2 text-xs opacity-70" data-gap-ok="左右の線で区切る" data-m="活動: 次へつづく"><span class="h-px grow bg-base-300"></span><span>{{ __('ledger.activity_v2.continues') }}</span><span class="h-px grow bg-base-300"></span></p>
                                @else
                                    <p class="mb-2 text-center text-xs opacity-70">{{ __('ledger.activity_v2.end') }}</p>
                                @endif
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <span class="text-xs opacity-70 font-mono tabular-nums" data-ll-activity-shown>{{ __('ledger.activity_v2.range', ['shown' => number_format($shown), 'total' => number_format($total)]) }}</span>
                                    @if ($hasMore)
                                        <button type="button" wire:click="loadMore" class="btn btn-soft btn-sm ll-tap-secondary" data-m="活動: つづきを表示" data-ll-activity-more>
                                            <x-mary-icon name="o-chevron-down" class="w-4 h-4" />{{ __('ledger.activity_v2.more') }}
                                            <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ __('ledger.activity_v2.remaining', ['count' => number_format($total - $shown)]) }}</span>
                                        </button>
                                    @endif
                                    @if ($scope === 'global')
                                        <label class="flex items-center gap-2 text-xs"><span class="opacity-70">{{ __('ledger.activity_v2.page_size') }}</span>
                                            <select class="select select-sm w-auto" wire:model.live.number="pageSize" data-m="活動: 1回の件数">
                                                @foreach ($pageSizes as $size)<option value="{{ $size }}">{{ $size }}</option>@endforeach
                                            </select>
                                        </label>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- 右の面（箱の幅 1200 以上） --}}
                        <aside x-show="pane" x-cloak class="sticky hidden rounded-box border border-base-300 bg-base-100 p-4 @min-[1200px]:block" style="top: calc({{ $topStick }} + 0.5rem)" aria-label="{{ __('ledger.activity_v2.detail_aria') }}" data-m="活動: 詳細の面">
                            <div class="mb-3 flex items-center gap-2"><x-mary-icon name="o-pencil-square" class="w-4 h-4" /><p class="grow text-sm font-semibold">{{ __('ledger.activity_v2.detail_selected') }}</p>
                                <button type="button" class="btn btn-ghost btn-square ll-icon-btn" aria-label="{{ __('ledger.activity_v2.detail_close') }}" x-on:click="sel = null" data-m="活動: 詳細の面を閉じる"><x-mary-icon name="o-x-mark" class="w-5 h-5" /></button></div>
                            @foreach ($rowsAll as $row)@include('livewire.common.partials.activity-detail-v2', ['row' => $row])@endforeach
                        </aside>
                    </div>

                    {{-- シート（箱の幅 840 以上 1200 未満のとき、右の面の代わりに出す） --}}
                    <x-v2.sheet :id="$sheetId" open="sheet" close="sel = null" ignore-self persistent box-class="sm:w-[32rem] bg-base-100" aria-label="{{ __('ledger.activity_v2.detail_aria') }}" data-m="活動: 詳細のシート">
                        <div class="flex items-center gap-2 border-b border-base-300 px-4 py-3"><x-mary-icon name="o-pencil-square" class="w-5 h-5 shrink-0" /><h2 class="min-w-0 grow truncate text-base font-semibold" data-gap-ok="閉じるは見出しの右端">{{ __('ledger.activity_v2.detail_selected') }}</h2>
                            <button type="button" class="btn btn-ghost btn-square ll-icon-btn" aria-label="{{ __('ledger.activity_v2.detail_close') }}" x-on:click="sel = null" data-m="活動: シートを閉じる"><x-mary-icon name="o-x-mark" class="w-5 h-5" /></button></div>
                        <div class="min-h-0 grow overflow-y-auto p-4">
                            @foreach ($rowsAll as $row)@include('livewire.common.partials.activity-detail-v2', ['row' => $row])@endforeach
                        </div>
                    </x-v2.sheet>
                @endif
            @endunless
        </div>
    @endif
</div>
