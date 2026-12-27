{{-- アクセスと権限 v2（#668、モック 内部の設計メモ v3 の案 P2）。
     広い幅（部品の箱が 840px 以上）は 2 列。左が情報オーナー、右が読める範囲。読める人の一覧は下に 2 列ぶち抜き（畳む）。
     名前とメールの一覧は、書き込み以上の人にだけ描く（canSeeList）。閲覧のみの人には一覧のデータ自体を渡さない（CM-P55）。
     設定を開く入口は、いつも新しいタブ（CM-P54）。開いているフォームから離れない。 --}}
@php
    $owners = $this->owners;
    $holderView = $this->holderView;
    $reach = $this->reach;
    $places = $this->places;
    $canSeeList = $this->canSeeList();
    $canChange = $this->canChange();
    $listVisible = $this->listVisible();
    $permissions = $this->currentUserAllPermissions ?? [];
    $tenantId = $this->resolveTenantId();
    $listTargets = 'filterByRoleId,filterByOrganizationId,filterByPermissionValue,resetFilters,gotoPage,nextPage,previousPage,searchUserQuery,toggleList,setListTab';
    $scope = match ($this->resourceType) {
        'Folder' => 'folder',
        'LedgerDefine' => 'define',
        default => 'record',
    };
    $holderCount = count(collect($owners['units'])->firstWhere('unit', 'folder')['holders'] ?? []);
    $filtered = filled($filterByRoleId) || filled($filterByOrganizationId) || filled($filterByPermissionValue) || filled($searchUserQuery);
    $canOpenAny = collect($places)->contains(fn ($p) => $p['canOpen']);
    $blockedPlace = collect($places)->contains(fn ($p) => ! $p['canOpen'] && ! ($this->surface === 'sheet' && $p['self']));
@endphp
<div class="@container relative" data-ll-access-v2 data-ll-access-surface="{{ $this->surface }}" data-m="アクセス: 部品の枠">
    <div class="grid gap-4 @min-[840px]:grid-cols-2 @min-[840px]:items-start">
        {{-- 1. 情報オーナー（全員に、個人の名前で出す。ADR 10）。書き込みの範囲を一番重く、先頭に置く --}}
        <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4" data-ll-access-owners data-m="アクセス: 情報オーナー">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <x-mary-icon name="o-user-group" class="h-5 w-5" />
                <h3 class="text-base font-semibold">{{ __('ledger.access_v2.owner_title') }}</h3>
                <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm gap-1" data-m="アクセス: 変更の人数"><x-mary-icon name="o-key" class="h-3.5 w-3.5" />{{ __('ledger.access_v2.holders_badge') }}<span class="font-mono tabular-nums">{{ $holderCount }}</span></span>
            </div>
            <p class="mt-1 text-sm opacity-70">{{ __('ledger.access_v2.owner_lead_'.$scope) }}</p>
            <p class="mt-1 text-xs opacity-70">{{ __('ledger.access_v2.owner_next') }}</p>
            <x-v2.owner-chain variant="access" :units="$holderView['units']" :abouts="$owners['abouts']" :tenant-id="$tenantId" :show-hint="false" :holder-paging="$holderView['paging']" />
        </section>

        {{-- 2. 読める範囲。要約は、情報オーナーの下に小さく置く --}}
        <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4" data-ll-access-reach data-m="アクセス: 要約">
            <div class="flex items-center gap-2">
                <x-mary-icon name="o-shield-check" class="h-5 w-5" />
                <h3 class="text-base font-semibold">{{ __('ledger.access_v2.reach_heading') }}</h3>
            </div>
            <p class="mt-2 flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm" data-ll-access-reach-count data-m="アクセス: 人数">
                <span><span class="text-xl font-semibold tabular-nums">{{ number_format($reach['users']) }}</span><span class="ml-0.5">{{ __('ledger.access_v2.reach_users_unit') }}</span></span>
                <span class="inline-flex items-center gap-1"><x-mary-icon name="o-tag" class="h-4 w-4 opacity-70" />{{ __('ledger.access_v2.roles_label') }}<span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ $reach['roles'] }}</span></span>
                <span class="inline-flex items-center gap-1"><x-mary-icon name="o-building-office-2" class="h-4 w-4 opacity-70" />{{ __('ledger.access_v2.orgs_label') }}<span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ $reach['organizations'] }}</span></span>
            </p>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm" data-ll-access-yours data-m="アクセス: あなたの権限">
                <span class="opacity-70">{{ __('ledger.access_v2.yours') }}</span>
                {{-- 持っている権限のうち、一番上の 1 つだけを出す（利用者の決定）。管理があれば、書き込みや閲覧は重ねない --}}
                @php $topPermission = collect($permissions)->sortByDesc(fn ($p) => $p->getOrder())->first(); @endphp
                @if ($topPermission)
                    <x-v2.perm-badge :permission="$topPermission" />
                @endif
            </p>
            @if (count($permissions) === 0)
                <p class="mt-2 flex items-start gap-1 text-sm" data-m="アクセス: 直接の権限が無い"><x-mary-icon name="o-information-circle" class="mt-0.5 h-4 w-4 shrink-0 opacity-70" /><span>{{ __('ledger.access_and_permissions.no_direct_access') }}</span></p>
            @endif

            {{-- 3. 権限を決めている場所 --}}
            @if ($places !== [])
                <details class="mt-3 border-t border-base-300 pt-3" @if ($canChange) open @endif data-ll-access-places data-m="アクセス: 決めている場所">
                    <summary class="cursor-pointer text-base font-semibold">{{ __('ledger.access_v2.places_title') }}</summary>
                    <ul class="mt-3">
                        @foreach ($places as $place)
                            @php $here = $this->surface === 'sheet' && $place['self']; @endphp
                            <li class="relative grid gap-y-1 pb-6 pl-10 last:pb-0 after:absolute after:bottom-1 after:left-[0.8125rem] after:top-9 after:w-0.5 after:bg-base-content/30 after:content-[''] last:after:hidden" data-ll-access-place="{{ $place['id'] }}">
                                <span class="absolute left-0 top-0 grid size-7 place-items-center rounded-full bg-base-300" aria-hidden="true"><x-mary-icon name="o-folder" class="h-4 w-4" /></span>
                                <div class="flex min-h-7 flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                                    <span class="min-w-0 break-words text-base font-semibold">{{ $place['name'] }}</span>
                                    <span class="badge ll-tag badge-ghost badge-sm gap-1"><x-mary-icon :name="$place['self'] ? 'o-link' : 'o-arrow-trending-up'" class="h-3.5 w-3.5" />{{ $place['self'] ? __('ledger.access_v2.place_direct_badge') : __('ledger.access_v2.place_inherit_badge') }}</span>
                                    <span class="text-xs opacity-70">{{ __('ledger.access_v2.roles_label') }}<span class="ml-1 font-mono tabular-nums">{{ $place['direct'] }}</span></span>
                                    @if ($here)
                                        <span class="text-xs opacity-70" data-ll-access-here data-m="アクセス: いま開いている設定">{{ __('ledger.access_v2.place_here') }}</span>
                                    @elseif ($place['canOpen'])
                                        {{-- 権限を書き換えるのは管理画面だけ。フォルダーの設定（読むだけ）を挟まず、直接送る。
                                             新しいタブで開く（CM-P54）。フォルダーの設定のシートの中でも、開いているフォームの未保存を失わない --}}
                                        <a class="btn btn-soft btn-xs ll-tap-secondary" target="_blank" rel="noopener" data-ll-access-open data-m="アクセス: 設定を開く"
                                           aria-label="{{ __('ledger.access_v2.open_settings_for', ['name' => $place['name']]) }}"
                                           href="{{ $place['url'] }}">
                                            <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('ledger.access_v2.open_settings') }}
                                        </a>
                                    @endif
                                </div>
                                @if (! $place['self'])
                                    <p class="text-xs opacity-70">{{ __('ledger.access_v2.place_inherit') }}</p>
                                @elseif ($place['direct'] === 0)
                                    <p class="text-xs opacity-70">{{ __('ledger.access_v2.place_can_add') }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($canOpenAny && $blockedPlace)
                        <p class="mt-2 flex items-start gap-1 text-xs opacity-70" data-ll-access-ask data-m="アクセス: 設定を開けない行の理由"><x-mary-icon name="o-information-circle" class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ __('ledger.access_v2.open_blocked') }}</p>
                    @endif
                    @if ($canOpenAny && $this->surface === 'sheet')
                        <p class="mt-2 flex items-start gap-1 text-xs opacity-70" data-m="アクセス: 設定を開く（案内）"><x-mary-icon name="o-information-circle" class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ __('ledger.access_v2.sheet_note') }}</p>
                    @endif
                </details>
            @endif
        </section>

        {{-- 3.5 権限が無くても見せる印を付けた列。フォルダーを管理する人（単位 3）にだけ。印は台帳の設定の人が付けるので、ここで見張れるようにする（ADR 10 批判 5） --}}
        @if ($this->showsDisclosureMarks())
            @php $marks = $this->disclosureMarks; @endphp
            <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4 @min-[840px]:col-span-2" data-ll-access-marks data-m="アクセス: 見せる印の一覧">
                <div class="flex flex-wrap items-center gap-2">
                    <x-mary-icon name="o-eye" class="h-5 w-5" />
                    <h3 class="text-base font-semibold">{{ __('ledger.access_v2.marks_title') }}</h3>
                    <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" data-ll-access-marks-count>{{ $marks->count() }}</span>
                </div>
                <p class="mt-1 text-sm opacity-70">{{ __('ledger.access_v2.marks_lead') }}</p>
                @if ($marks->isEmpty())
                    <p class="mt-2 text-sm" data-ll-access-marks-empty>{{ __('ledger.access_v2.marks_empty') }}</p>
                @else
                    <ul class="mt-2 divide-y divide-base-300">
                        @foreach ($marks as $mark)
                            <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2" wire:key="mark-{{ $mark['define_id'] }}">
                                <span class="min-w-0 break-words font-medium">{{ $mark['define_title'] }}</span>
                                <span class="text-xs opacity-70">{{ $mark['folder_title'] }}</span>
                                <span class="flex flex-wrap items-center gap-1">
                                    @foreach ($mark['columns'] as $name)
                                        <span class="badge ll-tag badge-warning badge-soft badge-sm">{{ $name }}</span>
                                    @endforeach
                                </span>
                                @if ($mark['url'])
                                    <a class="btn btn-soft btn-xs ll-tap-secondary" href="{{ $mark['url'] }}" target="_blank" rel="noopener">
                                        <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('ledger.access_v2.open_settings') }}
                                    </a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif

        {{-- 4. 読める人の一覧。書き込み以上の人にだけ。畳んである --}}
        @if (! $canSeeList)
            <section class="min-w-0 rounded-box border border-base-300 bg-base-100 p-4 @min-[840px]:col-span-2" data-ll-access-list-section data-m="アクセス: 閲覧のみの案内">
                <p class="flex items-start gap-2 text-sm" data-ll-access-list-note>
                    <x-mary-icon name="o-lock-closed" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" /><span>{{ __('ledger.access_v2.list_note') }}</span>
                </p>
            </section>
        @else
            <section class="min-w-0 rounded-box border border-base-300 bg-base-100 @min-[840px]:col-span-2" data-ll-access-list-section data-m="アクセス: 一覧の面">
                <div class="flex flex-wrap items-center gap-2 px-4 py-3">
                    <x-mary-icon name="o-users" class="h-5 w-5" />
                    <h3 class="text-base font-semibold">{{ __('ledger.access_v2.list_heading') }}</h3>
                    <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ number_format($reach['users']) }}</span>
                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" wire:click="toggleList" aria-expanded="{{ $listVisible ? 'true' : 'false' }}" aria-controls="ll-access-list" data-ll-access-list-toggle data-m="アクセス: 一覧を開く">
                        <x-mary-icon :name="$listVisible ? 'o-chevron-up' : 'o-chevron-down'" class="h-4 w-4" />
                        {{ $listVisible ? __('ledger.access_v2.list_toggle_close') : __('ledger.access_v2.list_toggle_open') }}
                    </button>
                </div>

                @if ($listVisible)
                    @php
                        $choices = $this->filterChoices;
                        $users = $listTab === 'users' ? $this->accessUsers : null;
                        $roleItems = $listTab === 'roles' ? $this->accessRoles : null;
                        $orgItems = $listTab === 'organizations' ? $this->accessOrganizations : null;
                        $rows = $users ?? $roleItems ?? $orgItems;
                        $total = $users ? $users->total() : $rows->count();
                        $from = $total === 0 ? 0 : ($users ? $users->firstItem() : 1);
                        $to = $total === 0 ? 0 : ($users ? $users->lastItem() : $total);
                        $tabs = [['users', 'tab_users', 'o-users', $reach['users']], ['roles', 'tab_roles', 'o-tag', $reach['roles']], ['organizations', 'tab_organizations', 'o-building-office-2', $reach['organizations']]];
                    @endphp
                    <div id="ll-access-list" class="relative border-t border-base-300 p-4" data-ll-access-list data-m="アクセス: 一覧の中身">
                        <x-element.loading-overlay tier="2" :target="$listTargets" />
                        <div class="@container/list" wire:loading.class="opacity-50 pointer-events-none" wire:target="{{ $listTargets }}">
                            <div role="tablist" class="tabs tabs-border flex-wrap" data-m="アクセス: 一覧のタブ">
                                @foreach ($tabs as [$tab, $key, $icon, $count])
                                    <button type="button" role="tab" class="tab inline-flex flex-nowrap items-center gap-1 whitespace-nowrap {{ $listTab === $tab ? 'tab-active' : '' }}" aria-selected="{{ $listTab === $tab ? 'true' : 'false' }}"
                                            wire:click="setListTab('{{ $tab }}')" data-ll-access-tab="{{ $tab }}">
                                        <x-mary-icon :name="$icon" class="h-4 w-4" /><span>{{ __('ledger.access_v2.'.$key) }}</span><span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums">{{ number_format($count) }}</span>
                                    </button>
                                @endforeach
                            </div>

                            <div class="mt-3 grid gap-2 @min-[600px]/list:grid-cols-[minmax(0,1.4fr)_repeat(3,minmax(0,1fr))_auto] @min-[600px]/list:items-end" data-m="アクセス: 絞り込み">
                                <label class="input input-sm flex w-full items-center gap-1"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60" />
                                    <input type="search" class="min-w-0 grow" wire:model.live.debounce.300ms="searchUserQuery" placeholder="{{ $listTab === 'users' ? __('ledger.access_and_permissions.search_users_placeholder') : __('ledger.access_v2.search_name') }}" aria-label="{{ __('ledger.access_v2.search_label') }}"></label>
                                <select class="select select-sm w-full" wire:model.live="filterByRoleId" aria-label="{{ __('ledger.access_and_permissions.column.role_name') }}">
                                    <option value="">{{ __('ledger.all_roles') }}</option>
                                    @foreach ($choices['roles'] as $role)<option value="{{ $role->id }}">{{ $role->name }}</option>@endforeach
                                </select>
                                <select class="select select-sm w-full" wire:model.live="filterByOrganizationId" aria-label="{{ __('ledger.access_and_permissions.column.organization_name') }}">
                                    <option value="">{{ __('ledger.all_organizations') }}</option>
                                    @foreach ($choices['organizations'] as $org)<option value="{{ $org->id }}">{{ $org->name }}</option>@endforeach
                                </select>
                                <select class="select select-sm w-full" wire:model.live="filterByPermissionValue" aria-label="{{ __('ledger.access_and_permissions.column.permissions') }}">
                                    <option value="">{{ __('ledger.all_permissions') }}</option>
                                    @foreach ($permissionOptions as $option)<option value="{{ $option['value'] }}">{{ $option['label'] }}</option>@endforeach
                                </select>
                                @if ($filtered)
                                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" wire:click="resetFilters" data-m="アクセス: リセット"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" />{{ __('ledger.reset') }}</button>
                                @endif
                            </div>
                            <p class="mt-3 text-sm" data-m="アクセス: 件数"><span class="font-mono tabular-nums">{{ $total === 0 ? __('ledger.access_v2.range_none') : __('ledger.access_v2.range', ['from' => $from, 'to' => $to, 'total' => $total]) }}</span></p>

                            @if ($total === 0)
                                <p class="mt-2 rounded-box border border-base-300 px-4 py-6 text-center text-sm opacity-70" data-m="アクセス: 0 件">{{ $listTab === 'users' ? __('ledger.access_v2.zero_users') : ($listTab === 'roles' ? __('ledger.access_and_permissions.no_roles_found') : __('ledger.access_and_permissions.no_organizations_found')) }}</p>
                            @elseif ($listTab === 'users')
                                <div class="mt-2" data-ll-access-users data-m="アクセス: ユーザーの表">
                                    <div class="ll-people" data-m="アクセス: 人の行（ユーザー）">
                                        @foreach ($users as $user)
                                            @php
                                                $orgs = $user->organizations->sortBy('name')->map(fn ($o) => $o->name.($o->pivot->is_primary ? __('ledger.access_v2.primary') : ''))->implode('、');
                                                $roles = collect(optional($user->categorized_roles)['direct'] ?? [])->merge(optional($user->categorized_roles)['inherited_from_organizations'] ?? [])->pluck('name')->implode('、');
                                                $perm = collect(optional($user->categorized_permissions)['direct'] ?? [])->merge(optional($user->categorized_permissions)['inherited_from_organizations'] ?? [])->unique('value')->sortByDesc(fn ($p) => $p->getOrder())->first();
                                            @endphp
                                            <x-v2.person :name="$user->name" :email="$user->email" :sub="[$orgs !== '' ? $orgs : __('ledger.access_and_permissions.no_organizations'), $roles]" :about="$owners['abouts']['folder'] ?? null" :tenant-id="$tenantId" wire:key="access-user-{{ $user->id }}">
                                                @if ($perm)
                                                    <x-v2.perm-badge :permission="$perm" />
                                                @endif
                                            </x-v2.person>
                                        @endforeach
                                    </div>
                                </div>
                            @elseif ($listTab === 'roles')
                                <div class="mt-2" data-ll-access-roles data-m="アクセス: ロールの表">
                                    <ul>
                                        @foreach ($roleItems as $item)
                                            @php $top = $item->permissions->first(); @endphp
                                            <li class="grid min-h-[var(--ll-row-h)] items-center gap-x-3 gap-y-0.5 border-b border-base-300 px-3 py-2 @min-[720px]/list:grid-cols-[minmax(0,1.3fr)_minmax(0,1.6fr)_6.5rem_5rem]" wire:key="access-role-{{ $item->role->id }}">
                                                <span class="min-w-0 truncate font-medium" title="{{ $item->role->name }}">{{ $item->role->name }}</span>
                                                <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-sm opacity-90">
                                                    <span class="inline-flex min-w-0 items-center gap-1"><x-mary-icon name="o-folder" class="h-4 w-4 shrink-0" /><span class="break-words">{{ $item->is_inherited ? __('ledger.access_v2.via_inherited', ['folder' => $item->source_folder_title ?? '']) : __('ledger.access_v2.via_direct') }}</span></span>
                                                    @if ($item->is_inherited && ! empty($item->source_folder_id) && ($roleAdminUrl = $this->adminFolderUrl((int) $item->source_folder_id)))
                                                        <a class="btn btn-soft btn-xs ll-tap-secondary" target="_blank" rel="noopener" data-ll-access-open data-m="アクセス: ロールの行の設定を開く"
                                                           aria-label="{{ __('ledger.access_v2.open_settings_for', ['name' => $item->source_folder_title ?? '']) }}"
                                                           href="{{ $roleAdminUrl }}">
                                                            <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('ledger.access_v2.open_settings') }}
                                                        </a>
                                                    @endif
                                                </span>
                                                <span>@if ($top)<x-v2.perm-badge :permission="$top" />@endif</span>
                                                <span class="text-xs opacity-70">{{ __('ledger.access_v2.users_label') }}<span class="ml-1 font-mono tabular-nums">{{ $this->roleUserCount($item->role->name) }}</span></span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @else
                                <div class="mt-2" data-ll-access-organizations data-m="アクセス: 組織の表">
                                    <ul>
                                        @foreach ($orgItems as $item)
                                            @php $top = $item->permissions->first(); @endphp
                                            <li class="grid min-h-[var(--ll-row-h)] items-center gap-x-3 gap-y-0.5 border-b border-base-300 px-3 py-2 @min-[720px]/list:grid-cols-[minmax(0,1.3fr)_minmax(0,1.6fr)_6.5rem_5rem]" wire:key="access-org-{{ $item->organization->id }}">
                                                <span class="min-w-0 truncate font-medium" title="{{ $item->display_name }}">{{ $item->display_name }}</span>
                                                <span class="min-w-0 truncate text-sm opacity-80">{{ $item->direct_roles->merge($item->inherited_roles)->pluck('name')->implode('、') }}（{{ $item->is_inherited ? __('ledger.access_and_permissions.inherited_from_parent') : __('ledger.access_v2.via_direct') }}）</span>
                                                <span>@if ($top)<x-v2.perm-badge :permission="$top" />@endif</span>
                                                <span class="text-xs opacity-70">{{ __('ledger.access_v2.users_label') }}<span class="ml-1 font-mono tabular-nums">{{ $item->organization->users()->count() }}</span></span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            @if ($users && $users->lastPage() > 1)
                                @php $pn = 'permission_user_page'; @endphp
                                <div class="mt-3 flex flex-wrap items-center gap-3" data-m="アクセス: ページ送り">
                                    <span class="text-sm font-mono tabular-nums">{{ __('ledger.access_v2.page_of', ['page' => $users->currentPage(), 'pages' => $users->lastPage()]) }}</span>
                                    <div class="join">
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="gotoPage(1, '{{ $pn }}')" @disabled($users->onFirstPage()) aria-label="{{ __('ledger.access_v2.page_first') }}"><x-mary-icon name="o-chevron-double-left" class="h-4 w-4" /></button>
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="previousPage('{{ $pn }}')" @disabled($users->onFirstPage()) aria-label="{{ __('ledger.v2_related.prev') }}"><x-mary-icon name="o-chevron-left" class="h-4 w-4" />{{ __('ledger.v2_related.prev') }}</button>
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="nextPage('{{ $pn }}')" @disabled(! $users->hasMorePages()) aria-label="{{ __('ledger.v2_related.next') }}">{{ __('ledger.v2_related.next') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="gotoPage({{ $users->lastPage() }}, '{{ $pn }}')" @disabled(! $users->hasMorePages()) aria-label="{{ __('ledger.access_v2.page_last') }}"><x-mary-icon name="o-chevron-double-right" class="h-4 w-4" /></button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif
            </section>
        @endif
    </div>
</div>
