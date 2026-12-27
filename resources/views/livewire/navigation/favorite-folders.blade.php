<li wire:key="nav-favorite-folders">
    @if ($folders->isNotEmpty())
        <details data-nav-group="ledger-fav">
            <summary>
                <x-mary-icon name="o-star" class="w-4 h-4" />
                {{ __('ledger.navigation.favorite_folders') }}
                <span class="badge badge-sm badge-ghost">{{ $folders->count() }}</span>
            </summary>
            <ul>
                @foreach ($folders as $favoriteFolder)
                    <li>
                        <a href="{{ \App\Support\LedgerListUrl::byFolder($favoriteFolder->id) }}"
                            @class(['menu-active' => request()->routeIs('ledgersByFolderId', 'ledgerV2.byFolder') && (string) request()->route('folderId') === (string) $favoriteFolder->id])>
                            <x-mary-icon name="s-star" class="w-4 h-4" />
                            <span class="truncate">
                                {{ $favoriteFolder->title }}
                                @if ($favoriteFolder->parent)
                                    <span class="text-xs opacity-60">{{ $favoriteFolder->parent->title }}</span>
                                @endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</li>
