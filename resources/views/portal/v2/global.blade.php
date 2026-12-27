{{--
    全体のマイポータル v2（スペースを選ぶ画面、#648）。承認済みモック 内部の設計メモ。
    所属が 0 か 2 以上の人だけが見る（1 つなら GlobalMyPortalController がスペースのポータルへ転送する）。
    部品はスペースのポータル v2 と同じ節（x-v2.section）と行（x-portal.row）。
    待っている作業の件数は、上部バーと同じ数え方で、1 件以上のときだけ添える。
--}}
<x-app-layout :title="__('ledger.my_portal_title')">
    @push('stylesheets')
        @vite(['resources/css/portal-v2.css'])
    @endpush

    <div class="ll-portal mx-auto max-w-5xl px-3 py-4 sm:px-4" data-m="全体のポータル: 画面">
        <header class="mb-5" data-m="全体のポータル: 見出し">
            <h1 class="flex items-center gap-3 text-lg font-semibold leading-snug sm:text-xl">
                <span class="grid size-9 flex-none place-items-center rounded-xl bg-base-200/70 text-base-content/60">
                    <x-mary-icon name="o-home-modern" class="h-5 w-5" />
                </span>
                <span class="min-w-0 break-words">{{ __('ledger.my_portal_title') }}</span>
            </h1>
            <p class="mt-1 text-sm text-base-content/60 min-[480px]:pl-12">{{ __('ledger.portal_v2.global.hint') }}</p>
        </header>

        <x-v2.section kind="spaces" :title="__('ledger.portal_v2.global.spaces')"
                          :count="$spaces === [] ? null : count($spaces)" data-m="全体のポータル: スペース">
            @if ($spaces === [])
                <div class="flex flex-col items-center gap-1 rounded-lg border border-dashed border-base-300 px-4 py-6 text-center" data-m="全体のポータル: 所属なし">
                    <x-mary-icon name="o-user-plus" class="h-5 w-5 text-base-content/30" />
                    <p class="text-sm text-base-content/80">{{ __('tenant.no_membership') }}</p>
                    <p class="text-sm text-base-content/60">{{ __('ledger.portal_v2.global.ask_admin') }}</p>
                    <x-v2.membership-contact :contact="$contact" class="mt-1 justify-center" />
                </div>
            @else
                <ul class="-my-1 divide-y divide-base-200/70">
                    @foreach ($spaces as $space)
                        <li class="py-0.5" wire:key="global-space-{{ $space['id'] }}" data-ll-tenant-id="{{ $space['id'] }}">
                            <x-portal.row :href="$space['url']">
                                <span class="block truncate text-sm" title="{{ $space['name'] }}">{{ $space['name'] }}</span>
                                @if ($space['waiting'] > 0)
                                    <span class="mt-1 flex items-center gap-1 text-xs text-base-content/60">
                                        <x-mary-icon name="o-inbox" class="h-3.5 w-3.5 flex-none" />
                                        {{ __('ledger.portal_v2.global.waiting') }}
                                        <x-v2.count native :label="__('ledger.portal_v2.global.waiting_title')" show-zero :value="$space['waiting']" />
                                    </span>
                                @endif
                            </x-portal.row>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-v2.section>
    </div>
</x-app-layout>
