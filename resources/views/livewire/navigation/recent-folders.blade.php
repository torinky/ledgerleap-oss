<ul>
    @forelse ($folders as $recentFolder)
        <li wire:key="rf-{{ $recentFolder->id }}">
            <a href="{{ \App\Support\LedgerListUrl::byFolder($recentFolder->id) }}"
                @class(['menu-active' => request()->routeIs('ledgersByFolderId', 'ledgerV2.byFolder') && (string) request()->route('folderId') === (string) $recentFolder->id])>
                <x-mary-icon name="o-folder" class="w-4 h-4" />
                <span class="truncate">
                    {{ $recentFolder->title }}
                    @if ($recentFolder->parent)
                        <span class="text-xs opacity-60">{{ $recentFolder->parent->title }}</span>
                    @endif
                </span>
            </a>
        </li>
    @empty
        <li wire:key="rf-empty">
            <a href="{{ route(config('ledgerleap.features.ledger_v2') ? 'ledgerV2.index' : 'ledger.index', ['tenant' => tenant()->id]) }}"
                @class(['menu-active' => request()->routeIs('ledger.*', 'ledgersByFolderId', 'ledgersByDefineId', 'ledgerV2.*') && !request()->routeIs('ledgerDefine.*')])>
                <x-mary-icon name="o-book-open" class="w-4 h-4" />
                {{ __('ledger.navigation.ledger_list') }}
            </a>
        </li>
    @endforelse
</ul>
