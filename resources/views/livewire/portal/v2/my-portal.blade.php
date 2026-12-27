{{-- マイポータル v2 のシェル。3 つの列（今日の作業、台帳を開く、担当と権限）に、いつ見るかでカードを分ける。 --}}
@php
    $tenantId = tenant('id');
    $query = tenant() ? ['tenant' => tenant()->id] : [];
    $columns = ['today', 'open', 'duties'];
@endphp
@push('stylesheets')
    @vite(['resources/css/ledger-list-v2.css', 'resources/css/portal-v2.css'])
@endpush
<div class="ll-portal mx-auto max-w-[96rem] px-3 py-4 sm:px-4" data-m="ポータル: 画面">
    <header class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1">
        <h1 class="flex items-center gap-2 text-xl font-semibold" data-m="ポータル: 見出し"><x-mary-icon name="o-home-modern" class="h-5 w-5 flex-none" />{{ __('ledger.my_portal_title') }}</h1>
        {{-- R5 の W5 の決定: 旧ポータルのプロフィールと通知の設定は残す（MP-A02） --}}
        <a href="{{ route('profile.edit', $query) }}" class="btn btn-ghost btn-sm"><x-mary-icon :name="\App\Support\SectionIcon::of('account')" class="h-4 w-4 flex-none" />{{ __('ledger.portal_v2.profile') }}</a>
        <a href="{{ route('notifications.settings', $query) }}" class="btn btn-ghost btn-sm"><x-mary-icon :name="\App\Support\SectionIcon::of('notifications')" class="h-4 w-4 flex-none" />{{ __('ledger.portal_v2.notifications') }}</a>
    </header>

    <div class="space-y-5">
        {{-- tenantId は先に遅延読み込みのペイロードへ渡す。lazy の要求はテナントの経路を通らないため、
             ここで渡さないと部品の boot がテナントを復元できない（G2 の R6 の 1 点目と同じ）。 --}}
        <livewire:portal.v2.intro :tenant-id="$tenantId" />

        {{-- 中身が 1 つも無い列は出さず、残りの列が幅を使う（portal-v2.css の .ll-portal-columns）。 --}}
        <div class="ll-portal-columns">
            @foreach ($columns as $column)
                <section data-m="ポータル: 列 {{ $column }}" aria-labelledby="portal-column-{{ $column }}">
                    <h2 id="portal-column-{{ $column }}" class="flex items-center gap-2 text-base font-semibold"><x-mary-icon :name="\App\Support\SectionIcon::of($column)" class="h-5 w-5 flex-none" />{{ __('ledger.portal_v2.columns.'.$column) }}</h2>
                    @switch ($column)
                        @case ('today')
                            <livewire:portal.v2.waiting-tasks :tenant-id="$tenantId" />
                            <livewire:portal.v2.team-work :tenant-id="$tenantId" />
                            <livewire:portal.v2.continue-from :tenant-id="$tenantId" />
                            {{-- 件数は遅れて出す。画面の外にあっても読み、プロフィールからの #portal-owner で着けるようにする。 --}}
                            <livewire:portal.v2.information-owner :tenant-id="$tenantId" lazy="on-load" />
                            @break
                        @case ('open')
                            <livewire:portal.v2.favorite-folders :tenant-id="$tenantId" />
                            <livewire:portal.v2.folder-search :tenant-id="$tenantId" />
                            @break
                        @default
                            <livewire:portal.v2.roles-lines :tenant-id="$tenantId" />
                    @endswitch
                </section>
            @endforeach
        </div>
    </div>
    <livewire:portal.v2.access-dialog :tenant-id="$tenantId" />
</div>
