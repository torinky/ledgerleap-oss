{{-- フォルダドロワーの再帰ツリー（S1 骨格。TODO(#510-S2): 実際の WritableFolderRepository のツリーへ置き換える） --}}
@foreach ($nodes as $node)
    <li>
        @if (isset($node['children']))
            <details>
                <summary class="flex items-center gap-2">
                    <i class="fa-solid fa-folder text-warning shrink-0"></i>
                    <span class="min-w-0 truncate" title="{{ $node['name'] }}">{{ $node['name'] }}</span>
                    <span class="ml-auto shrink-0 text-xs text-base-content/50">{{ $node['count'] ?? '' }}</span>
                </summary>
                <ul>
                    @include('ui-previews.partials.ledger-list-drawer-node', ['nodes' => $node['children']])
                </ul>
            </details>
        @else
            <a class="flex items-center gap-2">
                <i class="fa-solid {{ $node['type'] === 'ledger' ? 'fa-book text-base-content/60' : 'fa-folder text-warning' }} shrink-0"></i>
                <span class="min-w-0 truncate" title="{{ $node['name'] }}">{{ $node['name'] }}</span>
                <span class="ml-auto shrink-0 text-xs text-base-content/50">{{ $node['count'] ?? '' }}</span>
                <span class="shrink-0 text-xs text-base-content/40">{{ $node['latest'] ?? '' }}</span>
                @if (($node['fav'] ?? false) === true)
                    <i class="fa-solid fa-star text-warning text-xs shrink-0"></i>
                @endif
            </a>
        @endif
    </li>
@endforeach
