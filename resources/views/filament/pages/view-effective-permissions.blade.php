@php
    use App\Filament\Resources\FolderResource;
    use App\Filament\Resources\OrganizationResource;
    use App\Filament\Resources\PermissionResource;
@endphp

<x-filament-panels::page>
    <div class="space-y-4">
        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <p class="text-sm leading-6 text-base-content/70">{{ __('ledger.effective_permissions.description') }}</p>
            <p class="mt-2 text-xs text-base-content/50">{{ __('ledger.effective_permissions.live_computation_note') }}</p>
        </section>

        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.effective_permissions.role_sources_title') }}</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse ($permissionView['roleSources'] as $entry)
                    @php
                        $role = $entry['role'];
                        $roleUrl = $this->roleLinkUrl($role);
                        $roleTag = $roleUrl ? 'a' : 'span';
                    @endphp
                    @foreach ($entry['sources'] as $source)
                    @php
                        $orgUrl = $source['type'] === 'direct' ? null : OrganizationResource::getUrl('edit', ['record' => $source['via_ancestor'] ? $source['ancestor']->id : $source['organization']->id]);
                    @endphp
                        @if ($source['type'] === 'direct')
                            <div class="tooltip"
                                 data-tip="{{ __('ledger.effective_permissions.direct_role_hint') }}">
                                <{{ $roleTag }} @if($roleUrl) href="{{ $roleUrl }}" @endif class="badge badge-primary badge-sm inline-flex items-center gap-1 hover:opacity-80">
                                    @svg('heroicon-o-arrow-trending-up', 'h-3.5 w-3.5')
                                    {{ $role->name }}
                                </{{ $roleTag }}>
                            </div>
                        @else
                            <div class="tooltip"
                                 data-tip="{{ __('ledger.effective_permissions.inherited_role_hint') }}">
                                <{{ $roleTag }} @if($roleUrl) href="{{ $roleUrl }}" @endif class="badge badge-neutral badge-sm inline-flex items-center gap-1 hover:opacity-80">
                                    @svg('heroicon-o-link', 'h-3.5 w-3.5')
                                    {{ $role->name }}
                                    <span class="opacity-70">
                                        (<a href="{{ $orgUrl }}" class="hover:underline">{{ $source['via_ancestor']
                                            ? __('ledger.effective_permissions.via_ancestor_organization', ['organization' => $source['organization']->name, 'ancestor' => $source['ancestor']->name])
                                            : __('ledger.effective_permissions.via_organization', ['organization' => $source['organization']->name]) }}</a>)
                                    </span>
                                </{{ $roleTag }}>
                            </div>
                        @endif
                    @endforeach
                @empty
                    <span class="text-sm text-base-content/70">{{ __('ledger.no_roles_assigned') }}</span>
                @endforelse
            </div>
        </section>

        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.effective_permissions.folder_permissions_title') }}</h2>
            @if ($permissionView['folderPermissions']->isEmpty())
                <p class="mt-3 text-sm text-base-content/70">{{ __('ledger.effective_permissions.no_folder_permissions') }}</p>
            @else
                {{-- 台帳リストのフォルダツリーと同じ階層表現（折りたたみ + キーワードフィルタ、#338） --}}
                <div class="mt-3" x-data="{ q: '' }">
                    <label class="input input-sm flex w-full max-w-xs items-center gap-2">
                        @svg('heroicon-o-magnifying-glass', 'h-4 w-4 opacity-60')
                        <input type="text"
                               x-model="q"
                               placeholder="{{ __('ledger.effective_permissions.filter_placeholder') }}"
                               class="grow bg-transparent focus:outline-none" />
                    </label>
                    <ul class="mt-2 min-w-0">
                        @foreach ($this->folderPermissionTree as $node)
                            @include('filament.pages.partials.effective-permission-folder-node', ['node' => $node, 'depth' => 0])
                        @endforeach
                    </ul>
                    <p class="mt-2 text-sm text-base-content/70"
                       x-cloak
                       x-show="q.trim() !== '' && ! @js(collect($this->folderPermissionTree)->pluck('branch')->implode(' ')).includes(q.trim().toLowerCase())">
                        {{ __('ledger.effective_permissions.filter_no_match') }}
                    </p>
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.effective_permissions.functional_permissions_title') }}</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse ($permissionView['functionalPermissions'] as $entry)
                    @php
                        $permUrl = PermissionResource::getUrl('edit', ['record' => $entry['permission']->id]);
                    @endphp
                    <div class="tooltip"
                         data-tip="{{ collect($entry['contributions'])->contains('type', 'direct_to_user') ? __('ledger.effective_permissions.direct_to_user') : '' }}">
                        <a href="{{ $permUrl }}" class="badge badge-info badge-sm hover:opacity-80">
                            {{ __('permission.name.'.$entry['permission']->name) }}
                        </a>
                    </div>
                @empty
                    <span class="text-sm text-base-content/70">{{ __('ledger.effective_permissions.no_functional_permissions') }}</span>
                @endforelse
            </div>
        </section>

        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.effective_permissions.accessible_tenants_title') }}</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse ($permissionView['accessibleTenants'] as $tenant)
                    <a href="{{ \App\Filament\Resources\TenantResource::getUrl('edit', ['record' => $tenant->id]) }}" class="badge badge-secondary badge-sm hover:opacity-80">{{ $tenant->name ?: $tenant->id }}</a>
                @empty
                    <span class="text-sm text-base-content/70">{{ __('ledger.effective_permissions.no_accessible_tenants') }}</span>
                @endforelse
            </div>
        </section>
    </div>
</x-filament-panels::page>
