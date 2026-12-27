<details class="dropdown dropdown-end" data-nav-exclusive-peer>
    <summary class="btn btn-ghost flex items-center" data-m="外枠: スペースの切り替え">
        <x-mary-icon name="o-building-office-2" class="w-5 h-5" />
        <span class="hidden sm:inline max-w-40 truncate">{{ $currentTenant?->name ?? __('ledger.navigation.no_tenant') }}</span>
        <x-mary-icon name="o-chevron-down" class="w-4 h-4 ml-1" />
    </summary>
    <ul class="menu menu-sm dropdown-content mt-3 z-60 p-2 shadow bg-base-100 rounded-box w-72 max-sm:fixed max-sm:left-2 max-sm:right-2 max-sm:top-14 max-sm:w-auto overflow-y-auto">
        <li class="menu-title"><span>{{ __('ledger.navigation.my_tenants') }}</span></li>
        @foreach($tenants->where('is_member', true) as $tenant)
            <li>
                @if($showFolders && !empty($tenant->folders_tree))
                    <details
                        x-data="{ open: localStorage.getItem('details-{{ $tenant->id }}') === 'true' }"
                        @toggle="localStorage.setItem('details-{{ $tenant->id }}', $el.open)"
                        x-bind:open="open"
                    >
                        <summary>
                            <a href="{{ route('my-portal', ['tenant' => $tenant->id]) }}" wire:navigate class="whitespace-normal break-words">{{ $tenant->name ?? $tenant->id }}</a>
                        </summary>
                        <ul>
                            <li><a href="{{ route('my-portal', ['tenant' => $tenant->id]) }}" wire:navigate>{{ __('ledger.navigation.go_to_my_portal') }}</a></li>
                            <div class="divider my-1"></div>
                            @include('livewire.tenant-switcher-daisyui-folder-tree', ['folders' => $tenant->folders_tree, 'tenant' => $tenant, 'currentFolderId' => $currentFolderId])
                        </ul>
                    </details>
                @elseif($inFilamentPanel)
                    {{-- Filamentパネル内: my-portalへ離脱せず、現在のリソース/ページを維持したまま切り替える（Issue #321） --}}
                    <a
                        href="#"
                        wire:click.prevent="switchToTenant('{{ $tenant->id }}')"
                        class="whitespace-normal break-words"
                        @class(['menu-active' => $currentTenant?->id === $tenant->id])
                    >
                        {{ $tenant->name ?? $tenant->id }}
                    </a>
                @else
                    <a href="{{ route('my-portal', ['tenant' => $tenant->id]) }}" wire:navigate class="whitespace-normal break-words">{{ $tenant->name ?? $tenant->id }}</a>
                @endif
            </li>
        @endforeach

        <div class="divider my-1"></div>

        <li class="menu-title"><span>{{ __('ledger.navigation.other_tenants') }}</span></li>
        @foreach($tenants->where('is_member', false) as $tenant)
            <li class="disabled">
                <a class="flex justify-between">
                    <span class="whitespace-normal break-words">{{ $tenant->name ?? $tenant->id }}</span>
                    <x-mary-icon name="o-lock-closed" class="w-4 h-4" />
                </a>
            </li>
        @endforeach

        @if($inFilamentPanel && $canSwitchToGlobal && $currentTenant)
            <div class="divider my-1"></div>
            <li>
                <a href="#" wire:click.prevent="switchToGlobal">
                    <x-mary-icon name="o-globe-alt" class="w-4 h-4" />
                    {{ __('ledger.navigation.switch_to_global') }}
                </a>
            </li>
        @endif
    </ul>
</details>