@inject('userService', 'App\Services\UserService')
@inject('savedSearchService', 'App\Services\Ledger\SavedSearchService')
@php
    // navLedgerActive: 台帳の画面の部品（Livewire）の中にこのナビを置くとき true。更新の要求ではルート名が取れず、「台帳」の強調が消えるため。
    // NAV-07: お気に入りフォルダは Livewire コンポーネント（NavFavoriteFolders）で
    // 動的更新に対応する。favorite-folders-updated イベントで再描画される。
    // NAV-06: 最近使ったフォルダは Livewire コンポーネント（RecentFolders）で
    // 動的更新に対応する。recent-folders-updated イベントで再描画される。
    // NAV-08: 保存済み検索も同様に、ナビ描画のたびに 1 回だけ軽量な単一クエリで取得する。
    $navSavedSearches = tenant()
        ? $savedSearchService->recentFor(Auth::user())
        : collect();
    // NAV-16: テナント文脈では現組織のみの未処理件数、グローバル文脈では users.pending_* の合算を表示する。
    $navPendingTaskCounts = tenant()
        ? app(\App\Services\WorkflowService::class)->getPendingTaskCountsForUser(Auth::user(), tenant()->id)
        : [
            'inspection' => Auth::user()->pending_inspection_count ?? 0,
            'approval' => Auth::user()->pending_approval_count ?? 0,
        ];
@endphp
<style>
    [data-nav-state-key] .menu {
        --menu-active-bg: color-mix(in oklab, var(--color-base-content) 15%, transparent);
        --menu-active-fg: var(--color-base-content);
    }

    /*
     * NAV: フォルダツリードロワー展開時、開いているナビゲーションドロップダウンを
     * 視覚的に隠す（Issue #315）。ドロップダウン（z-60）がドロワー（z-40）より
     * 前面に来てしまうため。
     *
     * `<details>` の `open` 属性は変更しない（CSS のみで非表示にする）。JS で
     * `open` を書き換えると `toggle` イベントが非同期（キューされたタスク）で
     * 発火するため、直前のユーザー操作による localStorage 書き込みと競合し、
     * 開閉状態の永続化が壊れる不具合が生じた。CSS で見た目だけ隠せばこの問題は
     * 起こらず、ドロワーを閉じれば元の開閉状態がそのまま見える。
     */
    body:has(#app-drawer:checked) [data-nav-group] > summary ~ *,
    body:has(#app-drawer:checked) [data-nav-hamburger] > summary ~ * {
        display: none !important;
    }
</style>
<nav class="row" data-m="外枠: 上部バー" data-nav-state-key="{{ Auth::id() }}:{{ tenant()?->id ?? 'global' }}">
    <div class="navbar bg-base-100 shadow-sm">
        <div class="navbar-start w-auto grow gap-1">
            {{-- ハンバーガー (lg未満で表示) --}}
            <details class="dropdown lg:hidden" data-nav-hamburger>
                <summary class="btn btn-ghost btn-square" data-m="外枠: ハンバーガー" aria-label="{{ __('ledger.navigation.menu') }}">
                    <x-mary-icon name="o-bars-3" class="w-5 h-5" />
                </summary>
                <ul class="dropdown-content menu bg-base-100 rounded-box z-60 mt-2 w-72 p-2 shadow">
                    @if (tenant())
                        <li>
                            <details data-nav-group="ledger" name="nav-main-mobile">
                                <summary>
                                    <x-mary-icon name="o-book-open" class="w-4 h-4" />
                                    {{ __('ledger.navigation.ledgers') }}
                                </summary>
                                <ul>
                                    <li>
                                        <details data-nav-group="ledger-recent"
                                            @toggle="localStorage.setItem('nav-details:ledger-recent', $el.open ? 'open' : 'closed')"
                                            x-data="{}"
                                            x-init="setTimeout(() => { const s = localStorage.getItem('nav-details:ledger-recent'); if (s === 'open') $el.setAttribute('open', ''); }, 0)">
                                            <summary>
                                                <x-mary-icon name="o-clock" class="w-4 h-4" />
                                                {{ __('ledger.navigation.recent_folders') }}
                                            </summary>
                                            <livewire:navigation.recent-folders />
                                        </details>
                                    </li>
                                    @if (config('ledgerleap.features.ledger_v2'))
    @include('layouts.partials.ledger-list-v2-link')
@endif
<livewire:navigation.favorite-folders />
                                    @if ($navSavedSearches->isNotEmpty())
                                        <li>
                                            <details data-nav-group="ledger-saved">
                                                <summary>
                                                    <x-mary-icon name="o-bookmark" class="w-4 h-4" />
                                                    {{ __('ledger.navigation.saved_searches') }}
                                                    <span class="badge badge-sm badge-ghost">{{ $navSavedSearches->count() }}</span>
                                                </summary>
                                                <ul>
                                                    @foreach ($navSavedSearches as $navSavedSearch)
                                                        <li>
                                                            <a href="{{ route(config('ledgerleap.features.ledger_v2') ? 'ledgerV2.index' : 'ledger.index', ['tenant' => tenant()->id, 'ss' => $navSavedSearch->id]) }}"
                                                                @class(['menu-active' => request()->routeIs('ledger.index', 'ledgerV2.index') && (int) request()->query('ss') === $navSavedSearch->id])>
                                                                <x-mary-icon name="o-bookmark" class="w-4 h-4" />
                                                                <span class="truncate">{{ $navSavedSearch->name }}</span>
                                                            </a>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            </details>
                                        </li>
                                    @endif
                                    {{-- 台帳定義の入口は、v2 では新一覧と同じ行き先になる。同じ行き先の項目を 2 つ並べない（G1-b #629）。 --}}
                                    @if (! config('ledgerleap.features.ledger_v2') && $userService->canUserAccessSettings(Auth::user()))
                                        <li>
                                            <a href="{{ \App\Support\LedgerListUrl::defineEntry() }}" @class(['menu-active' => request()->routeIs('ledgerDefine.*', 'ledgerDefinesByFolderId')])>
                                                <x-mary-icon name="o-document-plus" class="w-4 h-4" />
                                                {{ __('ledger.ledger_define') }}
                                            </a>
                                        </li>
                                    @endif
                                </ul>
                            </details>
                        </li>
                        @if ($showDrawerButton ?? false)
                            <li>
                                <a href="#" onclick="event.preventDefault(); document.getElementById('app-drawer')?.click();">
                                    <x-mary-icon name="o-folder-open" class="w-4 h-4" />
                                    {{ __('ledger.navigation.open_folder_tree') }}
                                </a>
                            </li>
                        @endif
                        <li>
                            <details data-nav-group="workflow" name="nav-main-mobile">
                                <summary>
                                    <x-mary-icon name="o-clipboard-document-check" class="w-4 h-4" />
                                    {{ __('ledger.navigation.workflow') }}
                                    @php $wfCount = ($navPendingTaskCounts['inspection'] ?? 0) + ($navPendingTaskCounts['approval'] ?? 0); @endphp
                                    @if ($wfCount > 0)
                                        <span class="badge badge-sm badge-warning">{{ $wfCount > 99 ? '99+' : $wfCount }}</span>
                                    @endif
                                </summary>
                                <ul>
                                    <li>
                                        <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'approval', 'tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'approval'])>
                                            <x-mary-icon name="o-clipboard-document-check" class="w-4 h-4" />
                                            {{ __('ledger.navigation.pending_approval') }}
                                            @php $approvalCount = $navPendingTaskCounts['approval'] ?? 0; @endphp
                                            {{-- 0 件時も明示表示（0 は ghost、1 件以上は warning） --}}
                                            <span class="badge badge-sm {{ $approvalCount > 0 ? 'badge-warning' : 'badge-ghost' }}">{{ $approvalCount > 99 ? '99+' : $approvalCount }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'inspection', 'tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'inspection'])>
                                            <x-mary-icon name="o-magnifying-glass" class="w-4 h-4" />
                                            {{ __('ledger.navigation.pending_inspection') }}
                                            @php $inspectionCount = $navPendingTaskCounts['inspection'] ?? 0; @endphp
                                            {{-- 0 件時も明示表示（0 は ghost、1 件以上は warning） --}}
                                            <span class="badge badge-sm {{ $inspectionCount > 0 ? 'badge-warning' : 'badge-ghost' }}">{{ $inspectionCount > 99 ? '99+' : $inspectionCount }}</span>
                                        </a>
                                    </li>
                                    <li>
                                        <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'mine', 'tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'mine'])>
                                            <x-mary-icon name="o-paper-airplane" class="w-4 h-4" />
                                            {{ __('ledger.navigation.my_applications') }}
                                        </a>
                                    </li>
                                </ul>
                            </details>
                        </li>
                        @if ($userService->canUserAccessSettings(Auth::user()))
                            <li>
                            <details data-nav-group="management" name="nav-main-mobile">
                                <summary>
                                    <x-mary-icon name="o-wrench-screwdriver" class="w-4 h-4" />
                                    {{ __('ledger.navigation.management') }}
                                </summary>
                                <ul>
                                    <li class="menu-title"><span>{{ __('role.navigation_project_label') }}</span></li>
                                    <li>
                                        <a href="{{ \App\Filament\Resources\FolderResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.folders.*')])>
                                            <x-mary-icon name="o-folder" class="w-4 h-4" />
                                            {{ __('ledger.navigation.folder_management') }}
                                        </a>
                                    </li>
                                    @if (Auth::user()->can('viewAny', \App\Models\Role::class))
                                        <li>
                                            <a href="{{ \App\Filament\Resources\RoleResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.roles.*')])>
                                                <x-mary-icon name="o-shield-check" class="w-3.5 h-3.5" />
                                                {{ __('ledger.settings.role_permission_management') }}
                                            </a>
                                        </li>
                                    @endif
                                    @if (\App\Filament\Pages\AdministeredRoles::shouldRegisterNavigation())
                                        <li>
                                            <a href="{{ \App\Filament\Pages\AdministeredRoles::getUrl(['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.pages.administered-roles')])>
                                                <x-mary-icon name="o-rectangle-group" class="w-3.5 h-3.5" />
                                                {{ __('role.participants.administered_roles_nav_label') }}
                                            </a>
                                        </li>
                                    @endif
                                    @if ($userService->hasPermission(Auth::user(), ['view_tags', 'manage_tags']))
                                        <li>
                                            <a href="{{ \App\Filament\Resources\TagResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.tags.*')])>
                                                <x-mary-icon name="o-tag" class="w-3.5 h-3.5" />
                                                {{ __('tag.navigation_label') }}
                                            </a>
                                        </li>
                                    @endif
                                    <li>
                                        <details>
                                            <summary>
                                                <x-mary-icon name="o-language" class="w-4 h-4" />
                                                {{ __('synonym.navigation_label') }}
                                            </summary>
                                            <ul>
                                                <li>
                                                    <a href="{{ \App\Filament\Resources\Synonym\TechnicalTermGroupResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.technical-term-groups.*')])>
                                                        <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                        {{ __('ledger.navigation.technical_term_management') }}
                                                    </a>
                                                </li>
                                                @if (\App\Filament\Resources\Synonym\TansiResource::isDictionaryInstalled())
                                                    <li>
                                                        <a href="{{ \App\Filament\Resources\Synonym\TansiResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.tansis.*')])>
                                                            <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                            {{ __('ledger.navigation.tansi_management') }}
                                                        </a>
                                                    </li>
                                                @endif
                                                <li>
                                                    <a href="{{ \App\Filament\Resources\Synonym\WordResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.words.*')])>
                                                        <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                        {{ __('ledger.navigation.word_management') }}
                                                    </a>
                                                </li>
                                            </ul>
                                        </details>
                                    </li>
                                    @if ($userService->hasPermission(Auth::user(), 'manage_auto_links'))
                                        <li>
                                            <a href="{{ \App\Filament\Resources\AutoLinkResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.auto-links.*')])>
                                                <x-mary-icon name="o-link" class="w-3.5 h-3.5" />
                                                {{ __('ledger.settings.auto_link_management') }}
                                            </a>
                                        </li>
                                    @endif
                                    <div class="divider my-1"></div>
                                    <li class="menu-title"><span>{{ __('ledger.navigation.management_section_organization') }}</span></li>
                                    @if ($userService->hasPermission(Auth::user(), ['view_organizations', 'manage_organizations']))
                                        <li>
                                            <a href="{{ \App\Filament\Resources\OrganizationResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.organizations.*')])>
                                                <x-mary-icon name="o-building-office-2" class="w-3.5 h-3.5" />
                                                {{ __('organization.navigation_label') }}
                                            </a>
                                        </li>
                                    @endif
                                    <li>
                                        <a href="{{ \App\Filament\Resources\UserResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.users.*')])>
                                            <x-mary-icon name="o-users" class="w-3.5 h-3.5" />
                                            {{ __('common.navigation_user_management') }}
                                        </a>
                                    </li>
                                    @if (\App\Filament\Resources\ApiKeyResource::canViewAny())
                                        <li>
                                            <a href="{{ \App\Filament\Resources\ApiKeyResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.api-keys.*')])>
                                                <x-mary-icon name="o-key" class="w-3.5 h-3.5" />
                                                {{ __('admin.api_keys') }}
                                            </a>
                                        </li>
                                    @endif
                                    @if ($userService->hasPermission(Auth::user(), ['view_tenants', 'manage_tenants']))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\TenantResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.tenants.*')])>
                                            <x-mary-icon name="o-building-office-2" class="w-3.5 h-3.5" />
                                            {{ __('ledger.settings.tenant_management') }}
                                        </a>
                                    </li>
                                    @endif
                                    <div class="divider my-1"></div>
                                    <li class="menu-title"><span>{{ __('ledger.navigation.management_section_system_owner') }}</span></li>
                                    @if ($userService->hasPermission(Auth::user(), 'create_admin_announcements'))
                                        <li>
                                            <a href="{{ \App\Filament\Resources\AdminAnnouncementResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.admin-announcements.*')])>
                                                <x-mary-icon name="o-megaphone" class="w-3.5 h-3.5" />
                                                {{ __('ledger.navigation.admin_announcement_management') }}
                                            </a>
                                        </li>
                                    @endif
                                    @if (\App\Filament\Resources\HangingAttachedFileResource::canViewAny())
                                        <li>
                                            <a href="{{ \App\Filament\Resources\HangingAttachedFileResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                @class(['menu-active' => request()->routeIs('filament.admin.resources.hanging-attached-files.*')])>
                                                <x-mary-icon name="o-exclamation-triangle" class="w-3.5 h-3.5" />
                                                {{ __('attached_file.hang_monitor.title') }}
                                            </a>
                                        </li>
                                    @endif
                                </ul>
                            </details>
                            </li>
                        @endif
                        <li class="border-t border-base-content/10 my-2 !h-0 min-h-0 !p-0"></li>
                        <li x-data="{ qrLoading: false }"
                            @page-qr-code-url-synced.window="qrLoading = false">
                            <a href="#"
                                @click.prevent="qrLoading = true; window.dispatchEvent(new CustomEvent('open-page-qr-code'))"
                                :class="{ 'pointer-events-none opacity-50': qrLoading }">
                                <span x-show="!qrLoading"><x-mary-icon name="o-qr-code" class="w-4 h-4" /></span>
                                <span x-show="qrLoading" class="loading loading-spinner loading-xs" x-cloak></span>
                                {{ __('ledger.navigation.share_qr_link') }}
                            </a>
                        </li>
                    @else
                    @endif
                </ul>
            </details>

            {{-- ブランドマーク（マイポータルへのリンク） --}}
            @php
                $logo      = config('ledgerleap.branding.logo');
                $appName   = config('ledgerleap.branding.app_name', config('app.name', 'LedgerLeap'));
                $shortName = config('ledgerleap.branding.short_name') ?: mb_substr($appName, 0, 2);
            @endphp
            <a href="{{ tenant() ? route('my-portal', ['tenant' => tenant()->id]) : route('global.my-portal') }}"
                data-m="外枠: ロゴ" data-tip="{{ __('ledger.navigation.go_to_my_portal') }}" @class([
                    'btn btn-ghost tooltip tooltip-bottom flex items-center gap-2',
                    'btn-active' => request()->routeIs('my-portal') || request()->routeIs('global.my-portal'),
                ])>
                @if ($logo)
                    <img src="{{ asset($logo) }}"
                         alt="{{ $appName }}"
                         style="height: {{ config('ledgerleap.branding.logo_height', '1.75rem') }}"
                         class="object-contain">
                    <span class="hidden lg:inline text-xl font-semibold">{{ $appName }}</span>
                @else
                    <span class="lg:hidden text-xl font-semibold" aria-hidden="true">{{ $shortName }}</span>
                    <span class="hidden lg:inline text-xl font-semibold">{{ $appName }}</span>
                @endif
            </a>

            {{-- デスクトップメニュー (lg以上で表示) --}}
            @if (tenant())
                <div class="hidden lg:flex items-center gap-1 ml-2">
                    {{-- 台帳ドロップダウン --}}
                    <details class="dropdown" data-nav-group="ledger" name="nav-main-desktop">
                        <summary data-m="外枠: 台帳メニュー" @class([
                            'btn btn-ghost btn-sm font-normal',
                            'btn-active' => ($navLedgerActive ?? false) || request()->routeIs('ledger.*', 'ledgerV2.*', 'ledgerDefine.*', 'ledgersByFolderId', 'ledgersByDefineId'),
                        ])>
                            <x-mary-icon name="o-book-open" class="w-4 h-4" />
                            {{ __('ledger.navigation.ledgers') }}
                            <x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5" />
                        </summary>
                        <ul class="dropdown-content menu menu-sm bg-base-100 rounded-box z-60 mt-2 w-64 p-2 shadow">
                            <li>
                                <details data-nav-group="ledger-recent"
                                    @toggle="localStorage.setItem('nav-details:ledger-recent', $el.open ? 'open' : 'closed')"
                                    x-data="{}"
                                    x-init="setTimeout(() => { const s = localStorage.getItem('nav-details:ledger-recent'); if (s === 'open') $el.setAttribute('open', ''); }, 0)">
                                    <summary>
                                        <x-mary-icon name="o-clock" class="w-4 h-4" />
                                        {{ __('ledger.navigation.recent_folders') }}
                                    </summary>
                                    <livewire:navigation.recent-folders />
                                </details>
                            </li>
                            @if (config('ledgerleap.features.ledger_v2'))
    @include('layouts.partials.ledger-list-v2-link')
@endif
<livewire:navigation.favorite-folders />
                            @if ($navSavedSearches->isNotEmpty())
                                <li>
                                    <details data-nav-group="ledger-saved">
                                        <summary>
                                            <x-mary-icon name="o-bookmark" class="w-4 h-4" />
                                            {{ __('ledger.navigation.saved_searches') }}
                                            <span class="badge badge-sm badge-ghost">{{ $navSavedSearches->count() }}</span>
                                        </summary>
                                        <ul>
                                            @foreach ($navSavedSearches as $navSavedSearch)
                                                <li>
                                                    <a href="{{ route(config('ledgerleap.features.ledger_v2') ? 'ledgerV2.index' : 'ledger.index', ['tenant' => tenant()->id, 'ss' => $navSavedSearch->id]) }}"
                                                                @class(['menu-active' => request()->routeIs('ledger.index', 'ledgerV2.index') && (int) request()->query('ss') === $navSavedSearch->id])>
                                                        <x-mary-icon name="o-bookmark" class="w-4 h-4" />
                                                        <span class="truncate">{{ $navSavedSearch->name }}</span>
                                                    </a>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                </li>
                            @endif
                            {{-- 台帳定義の入口は、v2 では新一覧と同じ行き先になる。同じ行き先の項目を 2 つ並べない（G1-b #629）。 --}}
                            @if (! config('ledgerleap.features.ledger_v2') && $userService->canUserAccessSettings(Auth::user()))
                                <li>
                                    <a href="{{ \App\Support\LedgerListUrl::defineEntry() }}" @class(['menu-active' => request()->routeIs('ledgerDefine.*', 'ledgerDefinesByFolderId')])>
                                        <x-mary-icon name="o-document-plus" class="w-4 h-4" />
                                        {{ __('ledger.ledger_define') }}
                                    </a>
                                </li>
                            @endif
                            @if ($showDrawerButton ?? false)
                                {{-- NAV-05: オーバーレイ専用画面（app.blade.php, drawerAlwaysOverlay）では
                                     xl 以上でもドロワーが常設化しないため、開くボタンを常に表示する。 --}}
                                <li class="border-t border-base-content/10 my-2 !h-0 min-h-0 !p-0 {{ ($drawerAlwaysOverlay ?? false) ? '' : 'xl:hidden' }}"></li>
                                <li class="{{ ($drawerAlwaysOverlay ?? false) ? '' : 'xl:hidden' }}">
                                    <a href="#" onclick="event.preventDefault(); document.getElementById('app-drawer')?.click();">
                                        <x-mary-icon name="o-folder-open" class="w-4 h-4" />
                                        {{ __('ledger.navigation.open_folder_tree') }}
                                    </a>
                                </li>
                            @endif
                        </ul>
                    </details>

                    {{-- ワークフロードロップダウン --}}
                    <details class="dropdown" data-nav-group="workflow" name="nav-main-desktop">
                        <summary data-m="外枠: ワークフローメニュー" @class([
                            'btn btn-ghost btn-sm font-normal',
                            'btn-active' => request()->routeIs('notifications.index'),
                        ])>
                            <x-mary-icon name="o-clipboard-document-check" class="w-4 h-4" />
                            {{ __('ledger.navigation.workflow') }}
                            @php $wfCount = ($navPendingTaskCounts['inspection'] ?? 0) + ($navPendingTaskCounts['approval'] ?? 0); @endphp
                            @if ($wfCount > 0)
                                <span class="badge badge-sm badge-warning">{{ $wfCount > 99 ? '99+' : $wfCount }}</span>
                            @endif
                            <x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5" />
                        </summary>
                        <ul class="dropdown-content menu menu-sm bg-base-100 rounded-box z-60 mt-2 w-64 p-2 shadow">
                            <li>
                                <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'approval', 'tenant' => tenant()->id]) }}"
                                    @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'approval'])>
                                    <x-mary-icon name="o-clipboard-document-check" class="w-4 h-4" />
                                    {{ __('ledger.navigation.pending_approval') }}
                                    @php $approvalCount = $navPendingTaskCounts['approval'] ?? 0; @endphp
                                    {{-- 0 件時も明示表示（0 は ghost、1 件以上は warning） --}}
                                    <span class="badge badge-sm {{ $approvalCount > 0 ? 'badge-warning' : 'badge-ghost' }}">{{ $approvalCount > 99 ? '99+' : $approvalCount }}</span>
                                </a>
                            </li>
                            <li>
                                <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'inspection', 'tenant' => tenant()->id]) }}"
                                    @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'inspection'])>
                                    <x-mary-icon name="o-magnifying-glass" class="w-4 h-4" />
                                    {{ __('ledger.navigation.pending_inspection') }}
                                    @php $inspectionCount = $navPendingTaskCounts['inspection'] ?? 0; @endphp
                                    {{-- 0 件時も明示表示（0 は ghost、1 件以上は warning） --}}
                                    <span class="badge badge-sm {{ $inspectionCount > 0 ? 'badge-warning' : 'badge-ghost' }}">{{ $inspectionCount > 99 ? '99+' : $inspectionCount }}</span>
                                </a>
                            </li>
                            <li>
                                <a href="{{ route('notifications.index', ['tab' => 'tasks', 'type' => 'mine', 'tenant' => tenant()->id]) }}"
                                    @class(['menu-active' => request()->routeIs('notifications.index') && request()->query('tab') === 'tasks' && request()->query('type') === 'mine'])>
                                    <x-mary-icon name="o-paper-airplane" class="w-4 h-4" />
                                    {{ __('ledger.navigation.my_applications') }}
                                </a>
                            </li>
                        </ul>
                    </details>

                    {{-- 管理ドロップダウン (P3 設定権限者向け) --}}
                    @if ($userService->canUserAccessSettings(Auth::user()))
                        <details class="dropdown" data-nav-group="management" name="nav-main-desktop">
                            <summary data-m="外枠: 管理メニュー" @class([
                                'btn btn-ghost btn-sm font-normal',
                                'btn-active' => request()->routeIs('filament.admin.*'),
                            ])>
                                <x-mary-icon name="o-wrench-screwdriver" class="w-4 h-4" />
                                {{ __('ledger.navigation.management') }}
                                <x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5" />
                            </summary>
                            <ul class="dropdown-content menu menu-sm bg-base-100 rounded-box z-60 mt-2 w-64 p-2 shadow">
                                <li class="menu-title"><span>{{ __('role.navigation_project_label') }}</span></li>
                                <li>
                                    <a href="{{ \App\Filament\Resources\FolderResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.folders.*')])>
                                        <x-mary-icon name="o-folder" class="w-4 h-4" />
                                        {{ __('ledger.navigation.folder_management') }}
                                    </a>
                                </li>
                                @if (Auth::user()->can('viewAny', \App\Models\Role::class))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\RoleResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.roles.*')])>
                                            <x-mary-icon name="o-shield-check" class="w-3.5 h-3.5" />
                                            {{ __('ledger.settings.role_permission_management') }}
                                        </a>
                                    </li>
                                @endif
                                @if (\App\Filament\Pages\AdministeredRoles::shouldRegisterNavigation())
                                    <li>
                                        <a href="{{ \App\Filament\Pages\AdministeredRoles::getUrl(['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.pages.administered-roles')])>
                                            <x-mary-icon name="o-rectangle-group" class="w-3.5 h-3.5" />
                                            {{ __('role.participants.administered_roles_nav_label') }}
                                        </a>
                                    </li>
                                @endif
                                @if ($userService->hasPermission(Auth::user(), ['view_tags', 'manage_tags']))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\TagResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.tags.*')])>
                                            <x-mary-icon name="o-tag" class="w-3.5 h-3.5" />
                                            {{ __('tag.navigation_label') }}
                                        </a>
                                    </li>
                                @endif
                                <li>
                                    <details>
                                        <summary>
                                            <x-mary-icon name="o-language" class="w-4 h-4" />
                                            {{ __('synonym.navigation_label') }}
                                        </summary>
                                        <ul>
                                            <li>
                                                <a href="{{ \App\Filament\Resources\Synonym\TechnicalTermGroupResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                    @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.technical-term-groups.*')])>
                                                    <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                    {{ __('ledger.navigation.technical_term_management') }}
                                                </a>
                                            </li>
                                            @if (\App\Filament\Resources\Synonym\TansiResource::isDictionaryInstalled())
                                                <li>
                                                    <a href="{{ \App\Filament\Resources\Synonym\TansiResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.tansis.*')])>
                                                        <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                        {{ __('ledger.navigation.tansi_management') }}
                                                    </a>
                                                </li>
                                            @endif
                                            <li>
                                                <a href="{{ \App\Filament\Resources\Synonym\WordResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                                    @class(['menu-active' => request()->routeIs('filament.admin.resources.synonym.words.*')])>
                                                    <x-mary-icon name="o-rectangle-stack" class="w-3.5 h-3.5" />
                                                    {{ __('ledger.navigation.word_management') }}
                                                </a>
                                            </li>
                                        </ul>
                                    </details>
                                </li>
                                @if ($userService->hasPermission(Auth::user(), 'manage_auto_links'))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\AutoLinkResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.auto-links.*')])>
                                            <x-mary-icon name="o-link" class="w-3.5 h-3.5" />
                                            {{ __('ledger.settings.auto_link_management') }}
                                        </a>
                                    </li>
                                @endif
                                <div class="divider my-1"></div>
                                <li class="menu-title"><span>{{ __('ledger.navigation.management_section_organization') }}</span></li>
                                @if ($userService->hasPermission(Auth::user(), ['view_organizations', 'manage_organizations']))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\OrganizationResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.organizations.*')])>
                                            <x-mary-icon name="o-building-office-2" class="w-3.5 h-3.5" />
                                            {{ __('organization.navigation_label') }}
                                        </a>
                                    </li>
                                @endif
                                <li>
                                    <a href="{{ \App\Filament\Resources\UserResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.users.*')])>
                                        <x-mary-icon name="o-users" class="w-3.5 h-3.5" />
                                        {{ __('common.navigation_user_management') }}
                                    </a>
                                </li>
                                @if (\App\Filament\Resources\ApiKeyResource::canViewAny())
                                    <li>
                                        <a href="{{ \App\Filament\Resources\ApiKeyResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.api-keys.*')])>
                                            <x-mary-icon name="o-key" class="w-3.5 h-3.5" />
                                            {{ __('admin.api_keys') }}
                                        </a>
                                    </li>
                                @endif
                                @if ($userService->hasPermission(Auth::user(), ['view_tenants', 'manage_tenants']))
                                <li>
                                    <a href="{{ \App\Filament\Resources\TenantResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                        @class(['menu-active' => request()->routeIs('filament.admin.resources.tenants.*')])>
                                        <x-mary-icon name="o-building-office-2" class="w-3.5 h-3.5" />
                                        {{ __('ledger.settings.tenant_management') }}
                                    </a>
                                </li>
                                @endif
                                <div class="divider my-1"></div>
                                <li class="menu-title"><span>{{ __('ledger.navigation.management_section_system_owner') }}</span></li>
                                @if ($userService->hasPermission(Auth::user(), 'create_admin_announcements'))
                                    <li>
                                        <a href="{{ \App\Filament\Resources\AdminAnnouncementResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.admin-announcements.*')])>
                                            <x-mary-icon name="o-megaphone" class="w-3.5 h-3.5" />
                                            {{ __('ledger.navigation.admin_announcement_management') }}
                                        </a>
                                    </li>
                                @endif
                                @if (\App\Filament\Resources\HangingAttachedFileResource::canViewAny())
                                    <li>
                                        <a href="{{ \App\Filament\Resources\HangingAttachedFileResource::getUrl('index', ['tenant' => tenant()->id]) }}"
                                            @class(['menu-active' => request()->routeIs('filament.admin.resources.hanging-attached-files.*')])>
                                            <x-mary-icon name="o-exclamation-triangle" class="w-3.5 h-3.5" />
                                            {{ __('attached_file.hang_monitor.title') }}
                                        </a>
                                    </li>
                                @endif
                                @stack('filament-global-search')
                            </ul>
                        </details>
                    @endif
                </div>
            @else
                <div class="hidden lg:flex items-center gap-1 ml-2"></div>
            @endif
        </div>

        <div class="navbar-end w-auto gap-1">
            {{-- テナントスイッチャー --}}
            @livewire('tenant-switcher')

            {{-- 通知アイコン --}}
            <div class="dropdown dropdown-end">
                <livewire:notifications.icon />
            </div>

            {{-- QR・リンク共有 (デスクトップ: アイコンボタン) --}}
            <button x-data="{ qrLoading: false }"
                @click="qrLoading = true; window.dispatchEvent(new CustomEvent('open-page-qr-code'))"
                @page-qr-code-url-synced.window="qrLoading = false"
                data-m="外枠: QR と共有" class="btn btn-ghost btn-sm btn-circle tooltip tooltip-bottom hidden lg:inline-flex"
                :class="{ 'pointer-events-none opacity-50': qrLoading }"
                data-tip="{{ __('ledger.page_qr_code.modal_title') }}"
                aria-label="{{ __('ledger.page_qr_code.modal_title') }}">
                <span x-show="!qrLoading"><x-mary-icon name="o-qr-code" class="w-5 h-5" /></span>
                <span x-show="qrLoading" class="loading loading-spinner loading-xs" x-cloak></span>
            </button>

            {{-- ユーザーメニュー --}}
            {{-- 新一覧は表示設定を中に持つ。Livewire の morph は <details> の open を外すため、そのときだけ
                 wire:ignore.self で要素自身の属性を触らせない（子のセレクトは更新される）。旧画面には付けない。 --}}
            <details class="dropdown dropdown-end" data-nav-exclusive-peer @if ($listViewSettings ?? false) wire:ignore.self @endif>
                <summary class="btn btn-ghost btn-sm" data-m="外枠: 利用者メニュー" aria-label="{{ __('ledger.navigation.user_menu') }}">
                    <div class="avatar avatar-placeholder">
                        <div class="bg-neutral text-neutral-content w-6 rounded-full">
                            <span class="text-xs">{{ mb_substr(Auth::user()->name, 0, 1) }}</span>
                        </div>
                    </div>
                    <span class="hidden sm:inline text-sm font-normal">{{ Auth::user()->name }}</span>
                    <x-mary-icon name="o-chevron-down" class="w-3.5 h-3.5" />
                </summary>
                <ul class="dropdown-content menu menu-sm bg-base-100 rounded-box z-60 mt-2 w-64 p-2 shadow">
                    <li class="menu-title">{{ Auth::user()->name }}</li>
                    <li>
                        <a href="{{ route('profile.edit', tenant() ? ['tenant' => tenant()->id] : []) }}" @class(['menu-active' => request()->routeIs('profile.edit')])>
                            <x-mary-icon name="o-user-circle" class="w-4 h-4" />
                            {{ __('ledger.navigation.profile') }}
                        </a>
                    </li>
                    <li>
                        <a href="{{ route('notifications.settings', tenant() ? ['tenant' => tenant()->id] : []) }}" @class(['menu-active' => request()->routeIs('notifications.settings')])>
                            <x-mary-icon name="o-bell-alert" class="w-4 h-4" />
                            {{ __('ledger.navigation.notification_settings') }}
                        </a>
                    </li>
                    <li>
                        @include('components.theme-toggle')
                    </li>
                    @if ($listViewSettings ?? false)
                        @include('layouts.partials.list-view-settings', ['formSettingsOnly' => $formSettingsOnly ?? false])
                    @elseif ($standaloneViewSettings ?? false)
                        {{-- 親の Livewire 部品が無い画面（台帳定義とフォルダの単独画面）。自前の部品が値を持つ --}}
                        <livewire:ledger.v2.view-settings-menu />
                    @endif
                    <li class="border-t border-base-content/10 my-2 !h-0 min-h-0 !p-0"></li>
                    <li>
                        <form method="POST" action="{{ route('logout') }}" data-ll-logout data-ll-user-id="{{ auth()->id() }}">
                            @csrf
                            <a href="{{ route('logout') }}" class="text-error"
                                onclick="event.preventDefault(); this.closest('form').requestSubmit();">
                                <x-mary-icon name="o-arrow-right-start-on-rectangle" class="w-4 h-4" />
                                {{ __('ledger.navigation.logout') }}
                            </a>
                        </form>
                    </li>
                    <li class="menu-title mt-1">
                        <a href="https://github.com/torinky/LedgerLeap-oss/blob/main/CHANGELOG.md"
                            target="_blank" rel="noopener noreferrer"
                            class="text-xs text-base-content/30 link link-hover">
                            {{ config('ledgerleap.version', '0.0.0') }}
                        </a>
                    </li>
                </ul>
            </details>
        </div>
    </div>

    {{-- #582 / G1: ナビの <details> 型の▾ を、Esc と外側のクリックで閉じ、Esc では焦点を開いたボタンへ戻す（APG の Disclosure Navigation）。 --}}
    <script>
        (function () {
            if (window.__llNavDismiss) return;
            window.__llNavDismiss = true;
            var sel = 'nav[data-nav-state-key] details[open]';
            document.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape') return;
                var open = document.querySelectorAll(sel);
                if (!open.length) return;
                var last = open[open.length - 1];
                open.forEach(function (d) { d.removeAttribute('open'); });
                var s = last.querySelector(':scope > summary') || last.closest('details')?.querySelector('summary');
                var top = last;
                while (top.parentElement && top.parentElement.closest('details')) top = top.parentElement.closest('details');
                (top.querySelector(':scope > summary') || s)?.focus();
            });
            document.addEventListener('click', function (e) {
                document.querySelectorAll(sel).forEach(function (d) {
                    if (d.classList.contains('dropdown') && !d.contains(e.target)) d.removeAttribute('open');
                });
            });
        })();
    </script>

    {{-- PageQrCode（イベントリスナー＋モーダル。トリガーボタンは navbar-end とハンバーガーに配置） --}}
    @livewire('common.page-qr-code', ['hideTrigger' => true])
</nav>
