{{-- ロール 1 つ。付いた元と、権限の段ごとのフォルダー。 --}}
@php($t = 'ledger.portal_v2.roles.')
<li class="rounded-lg border border-base-300 p-2.5" data-m="ポータル: ロール">
    <div class="flex flex-wrap items-center gap-2 text-sm font-semibold">
        <x-mary-icon name="o-shield-check" class="h-4 w-4 flex-none text-base-content/70" />
        @if ($role['url'])<x-v2.text-link :href="$role['url']" arrow no-wire-navigate>{{ $role['name'] }}</x-v2.text-link>@else<span class="min-w-0 break-words">{{ $role['name'] }}</span>@endif
        @foreach ($role['sources'] as $source)
            <span class="tooltip tooltip-bottom" data-tip="{{ __($t.'source_'.$source['type']) }}" tabindex="0"><span class="flex items-center gap-1 rounded bg-base-300 px-1.5 py-0.5 text-xs font-normal"><x-mary-icon :name="$source['type'] === 'user' ? 'o-user' : 'o-building-office-2'" class="h-3.5 w-3.5 flex-none" />{{ $source['type'] === 'user' ? __($t.'personal') : $source['name'] }}</span></span>
        @endforeach
    </div>
    @if ($role['grants'] === [])
        <p class="mt-1 pl-6 text-xs text-base-content/70">{{ __($t.'no_grant') }}</p>
    @else
        <dl class="mt-1.5 space-y-1 border-l-2 border-base-300 pl-2.5">
            @foreach ($role['grants'] as $grant)
                <div class="flex items-start gap-2 text-sm">
                    <dt class="w-20 flex-none pt-0.5"><x-v2.permission-label :permission="\App\Enums\FolderPermissionType::from($grant['permission'])" tip="tooltip-right" /></dt>
                    <dd class="flex min-w-0 flex-1 flex-wrap gap-x-3 gap-y-1">
                        @foreach ($grant['folders'] as $folder)
                            <x-v2.text-link :href="$folder['url']" arrow>{{ $folder['name'] }}</x-v2.text-link>
                        @endforeach
                        @if ($grant['more'] > 0)
                            <span class="text-xs leading-5 text-base-content/70">{{ __($t.'more_folders', ['count' => $grant['more']]) }}</span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @endif
</li>
