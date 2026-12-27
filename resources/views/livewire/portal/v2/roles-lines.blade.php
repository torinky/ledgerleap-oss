{{--
    「あなたのロールと権限」と「ロールの参加者」。
    権限はロールに付くので、ロールごとの枠に、付いた元とフォルダーの権限を出す。3 つまで見せ、残りは開閉する。
    根は display: contents にし、2 つの欄を列に並べる。管理するロールが無い人には、参加者の欄を出さない。
--}}
@php
    $t = 'ledger.portal_v2.roles.';
    $top = 3;
    $boxes = fn (array $list) => view('livewire.portal.v2.partials.role-boxes', ['list' => $list]);
@endphp
<div class="contents">
    <x-v2.section id="portal-roles" kind="permissions" :title="__($t.'title')" :level="3" :count="$roles === [] ? null : count($roles)" data-m="ポータル: あなたのロールと権限" class="ll-jump-target">
        @if ($primaryOrganization !== null || $otherOrganizations !== [])
            <p class="mb-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm" data-m="ポータル: 所属"><x-mary-icon name="o-building-office-2" class="h-4 w-4 flex-none text-base-content/70" /><span class="text-base-content/70">{{ __($t.'affiliation') }}</span>
                @if ($primaryOrganization !== null)<span class="font-medium">{{ $primaryOrganization }}</span><span class="rounded bg-base-300 px-1.5 py-0.5 text-xs">{{ __($t.'primary') }}</span>@endif
                @foreach ($otherOrganizations as $name)<span>{{ $name }}</span>@endforeach
            </p>
        @endif
        @if ($roles === [])
            <p class="flex items-start gap-2 text-sm"><x-mary-icon name="o-exclamation-circle" class="mt-0.5 h-4 w-4 flex-none text-warning" />{{ __($t.'no_role') }}</p>
        @else
            {{ $boxes(array_slice($roles, 0, $top)) }}
            @if (count($roles) > $top)
                @include('livewire.portal.v2.partials.fold', ['title' => __($t.'other_roles'), 'count' => count($roles) - $top, 'body' => $boxes(array_slice($roles, $top))])
            @endif
        @endif
        @if ($can !== [])
            @include('livewire.portal.v2.partials.fold', ['title' => __($t.'can'), 'count' => count($can), 'body' => view('livewire.portal.v2.partials.can-list', ['can' => $can])])
        @endif
        @unless ($isSuper)
            <div class="mt-3" data-m="ポータル: 権限を依頼">
                @if ($contact)
                    <span class="tooltip tooltip-right" data-tip="{{ __($t.'ask_tip', ['name' => $contact['name']]) }}"><a class="btn btn-soft btn-sm" href="mailto:{{ $contact['email'] }}?subject={{ rawurlencode(__($t.'ask_subject')) }}"><x-mary-icon name="o-envelope" class="h-4 w-4 flex-none" />{{ __($t.'ask') }}</a></span>
                @else
                    <p class="text-sm">{{ __($t.'ask_none') }}</p>
                @endif
            </div>
        @endunless
    </x-v2.section>

    @if ($administered !== [])
        <x-v2.section kind="participants" :title="__($t.'administered')" :level="3" :count="$administeredTotal" data-m="ポータル: ロールの参加者">
            <x-v2.list-table :head="[[__($t.'column_role')], [__($t.'column_description')], [__($t.'column_people'), 'text-right']]">
                @foreach ($administered as $role)
                    <tr wire:key="portal-administered-{{ $role['id'] }}">
                        {{-- 参加者の画面を開けないロールは、押せる形にしない。 --}}
                        <td>@if ($role['url'])<x-v2.text-link :href="$role['url']" no-wire-navigate>{{ $role['name'] }}</x-v2.text-link>@else{{ $role['name'] }}@endif</td>
                        <td class="text-xs text-base-content/70">{{ $role['description'] }}</td>
                        <td class="whitespace-nowrap text-right text-xs tabular-nums">{{ __($t.'people', ['count' => $role['participants']]) }}</td>
                    </tr>
                @endforeach
            </x-v2.list-table>
            @if ($administeredTotal > count($administered))
                <x-v2.text-link :href="\App\Filament\Pages\AdministeredRoles::getUrl()" arrow class="mt-1 px-1.5 text-sm" no-wire-navigate>{{ __($t.'administered_all', ['count' => $administeredTotal]) }}</x-v2.text-link>
            @endif
        </x-v2.section>
    @endif
</div>
