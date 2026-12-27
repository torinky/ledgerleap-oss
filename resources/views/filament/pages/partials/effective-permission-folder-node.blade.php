{{--
    実効権限ビューアのフォルダツリーノード（#338、再帰パーシャル）。
    受け取るもの: $node = ['folder', 'entry', 'children', 'branch']、$depth = ネスト深さ。
    祖先スコープの Alpine 変数 q（キーワードフィルタ）を参照する。
    フィルタ入力中はヒットした枝を強制展開する（open の値は保持したまま x-show 側で上書き）。
--}}
@php
    use App\Filament\Resources\FolderResource;

    $folder = $node['folder'];
    $entry = $node['entry'];
    $hasChildren = $node['children'] !== [];
    $hasDirectGrant = $entry && collect($entry['contributions'])->contains(
        fn ($c) => $c['granting_folder']->id === $folder->id
    );
@endphp
<li x-data="{ open: true }"
    x-show="q.trim() === '' || @js($node['branch']).includes(q.trim().toLowerCase())"
    class="min-w-0">
    <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 rounded-lg px-1.5 py-1 hover:bg-base-200/60 {{ $hasDirectGrant ? 'border-l-2 border-primary' : '' }}"
         style="padding-inline-start: {{ $depth * 1.25 }}rem">
        @if ($hasChildren)
            <button type="button"
                    class="btn btn-ghost btn-xs btn-square shrink-0"
                    @click="open = ! open"
                    :aria-expanded="(open || q.trim() !== '') ? 'true' : 'false'"
                    aria-label="{{ __('ledger.effective_permissions.toggle_folder') }}">
                <span class="inline-flex transition-transform" :class="{ 'rotate-90': open || q.trim() !== '' }">
                    @svg('heroicon-o-chevron-right', 'h-3.5 w-3.5')
                </span>
            </button>
        @else
            <span class="inline-block h-6 w-6 shrink-0"></span>
        @endif
        @if ($hasDirectGrant)
            <div class="tooltip" data-tip="{{ __('ledger.effective_permissions.direct_grant_hint') }}">
                @svg('heroicon-s-folder', 'h-4 w-4 shrink-0 text-primary')
            </div>
        @else
            @svg('heroicon-o-folder', 'h-4 w-4 shrink-0 text-base-content/60')
        @endif
        @if ($entry)
            <a href="{{ FolderResource::getUrl('edit', ['record' => $folder->id, ...FolderResource::tenantContextParameters()]) }}"
               class="link link-hover text-sm font-medium">{{ $folder->title }}</a>
            <span class="badge badge-{{ $entry['level']->getColor() }} badge-sm inline-flex items-center gap-1">
                @svg('heroicon-'.$entry['level']->icon(), 'h-3.5 w-3.5')
                {{ $entry['level']->getLabel() }}
            </span>
            <div class="flex min-w-0 flex-wrap gap-1">
                @foreach ($this->groupContributions($entry['contributions']) as $contribution)
                    @php
                        $grantingFolders = $contribution['granting_folders'];
                        $linkTarget = $grantingFolders->first(fn ($gf) => $gf->id === $folder->id) ?? $grantingFolders->first();
                        $tooltipText = $grantingFolders->count() === 1
                            ? __('ledger.effective_permissions.granting_folder', ['folder' => $grantingFolders->first()->title])
                            : __('ledger.effective_permissions.granting_folders', ['folders' => $grantingFolders->pluck('title')->implode('、')]);
                    @endphp
                    <div class="tooltip"
                         data-tip="{{ $tooltipText }}">
                        <a href="{{ FolderResource::getUrl('edit', ['record' => $linkTarget->id, ...FolderResource::tenantContextParameters()]) }}"
                           class="badge badge-outline badge-sm hover:opacity-80">
                            {{ $contribution['role']->name }}
                            ({{ $contribution['level']->getLabel() }})
                        </a>
                    </div>
                @endforeach
            </div>
        @else
            <span class="text-sm text-base-content/50">{{ $folder->title }}</span>
        @endif
    </div>
    @if ($hasChildren)
        <ul x-show="open || q.trim() !== ''" class="min-w-0">
            @foreach ($node['children'] as $child)
                @include('filament.pages.partials.effective-permission-folder-node', ['node' => $child, 'depth' => $depth + 1])
            @endforeach
        </ul>
    @endif
</li>
