@props([])
{{-- 検索の結果（v2、#669。承認したモック 2026-11-29_r4-small v5 の「検索の結果」）。ledger_v2 が ON のとき LedgerLookupController が返す。旧は results.blade.php と no-results.blade.php。
     スペースの外のルート（/l/{q}、/ledgers/lookup/{q?}）。入れる値: $query、$results（スペース ID ごとの完全一致の行）、$outside（OutsideSpaceHitService の戻り）。識別の行（#661）は、$outside の各スペースの identities に入る。
     左に、あなたが見られる結果。右に、読めない範囲（所属するスペースの読めない台帳、所属していないスペース）の件数と情報オーナー（中身とリンクは出さない）。広い幅（箱が 896px 以上）は 2 列、狭い幅は縦に積む。 --}}
@php
    $mineTotal = $results->flatten(1)->count();
    $spaces = $outside['spaces'] ?? [];
    $unreadable = $outside['unreadable'] ?? [];
    $hasOutside = count($spaces) + count($unreadable) > 0;
    $systemAdmin = ($mineTotal === 0 && ! $hasOutside && $query !== '') ? \App\Models\User::query()->whereHas('roles', fn ($q) => $q->where('name', \App\Models\Role::SUPER_ADMIN))->orderBy('id')->first() : null;
    // 問い合わせのメールの URL は、見ていたスペースを要る。所属するスペースが無ければメールのボタンは出さない。
    $mailTenant = $systemAdmin ? (string) (app(\App\Services\TenantAccessService::class)->getAccessibleTenants(auth()->user())->first()?->id ?? '') : '';
@endphp
<x-v2.page :title="__('ledger.lookup.v2_title')">
    <main class="min-h-0 flex-1 overflow-y-auto p-4" data-ll-lookup>
        <div class="mx-auto w-full max-w-screen-2xl @container">
            <div class="flex items-center gap-2" data-m="検索: 見出し">
                <x-mary-icon name="o-magnifying-glass" class="h-5 w-5" />
                <h1 class="text-xl font-bold">{{ __('ledger.lookup.v2_title') }}</h1>
            </div>

            <form method="GET" action="{{ url('/ledgers/lookup') }}" class="mt-3 flex flex-wrap items-center gap-2" data-m="検索: 検索語の欄" role="search">
                <label class="input flex w-full max-w-xl items-center gap-2 sm:w-auto sm:grow">
                    <x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60" />
                    <input type="search" name="q" value="{{ $query }}" class="min-w-0 grow" aria-label="{{ __('ledger.lookup.v2_field_label') }}" aria-describedby="ll-lookup-hint" autocomplete="off">
                </label>
                <button type="submit" class="btn btn-primary ll-tap-secondary"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4" />{{ __('ledger.lookup.v2_submit') }}</button>
            </form>
            <p id="ll-lookup-hint" class="mt-1 text-xs opacity-60" data-m="検索: 欄のヒント">{{ __('ledger.lookup.v2_field_hint') }}</p>

            @if ($query !== '')
                @if ($outside['limited'] ?? false)
                    <p class="mt-3 text-sm opacity-70" data-ll-outside-limited>{{ __('ledger.lookup.v2_limited') }}</p>
                @elseif ($outside['identity_limited'] ?? false)
                    <p class="mt-3 text-sm opacity-70" data-ll-identity-limited>{{ __('ledger.outside_hits.identity_limited') }}</p>
                @endif

                <div class="mt-4 grid gap-4 @4xl:grid-cols-[minmax(0,1fr)_24rem] @4xl:items-start" data-m="検索: 結果の面">
                    <section class="min-w-0" data-m="検索: 見られるスペース">
                        @if ($mineTotal > 0)
                            <div class="flex items-center gap-2" data-m="検索: 見られる結果の見出し">
                                <x-mary-icon :name="\App\Support\SectionIcon::of('results')" class="h-4 w-4 flex-none" />
                                <h2 class="text-base font-semibold">{{ __('ledger.lookup.v2_mine') }}</h2>
                                <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" title="{{ __('ledger.lookup.v2_mine_count', ['count' => $mineTotal]) }}">{{ $mineTotal }}</span>
                            </div>
                            <div class="mt-2 space-y-3">
                                @foreach ($results as $tenantId => $rows)
                                    <div class="overflow-clip rounded-box border border-base-300" data-m="検索: スペースごとの結果" data-ll-lookup-group="{{ $tenantId }}">
                                        <div class="flex items-center gap-2 border-b border-base-300 bg-base-200/50 px-3 py-2">
                                            <x-mary-icon name="o-building-office-2" class="h-4 w-4 shrink-0" />
                                            <span class="min-w-0 truncate text-sm font-semibold">{{ $rows->first()['tenant_name'] }}</span>
                                            <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" title="{{ __('ledger.lookup.v2_group_count', ['space' => $rows->first()['tenant_name'], 'count' => $rows->count()]) }}">{{ $rows->count() }}</span>
                                        </div>
                                        <ul class="divide-y divide-base-300">
                                            @foreach ($rows as $row)
                                                <li class="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5" data-m="検索: 結果の行">
                                                    <x-mary-icon name="o-book-open" class="h-4 w-4 shrink-0 opacity-70" />
                                                    <div class="min-w-0 grow basis-32">
                                                        <p class="line-clamp-2 break-words text-sm font-semibold">{{ $row['ledger_title'] }}</p>
                                                        @if (($row['identifier'] ?? '') !== '' && $row['identifier'] !== $query)
                                                            <p class="mt-0.5 text-xs opacity-70">{{ __('ledger.lookup.v2_identifier') }} <span class="font-mono tabular-nums">{{ $row['identifier'] }}</span></p>
                                                        @endif
                                                    </div>
                                                    <a class="btn btn-soft btn-sm ll-tap-secondary whitespace-nowrap" href="{{ $row['url'] }}" data-m="検索: レコードを開く"><x-mary-icon name="o-arrow-right" class="h-4 w-4" />{{ __('ledger.lookup.v2_open') }}</a>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endforeach
                            </div>
                        @elseif ($hasOutside)
                            <div class="rounded-box border border-base-300 px-4 py-8 text-center" data-m="検索: 見られる範囲に無い">
                                <x-mary-icon name="o-lock-closed" class="mx-auto h-8 w-8 opacity-60" />
                                <h2 class="mt-2 text-base font-semibold">{{ __('ledger.lookup.v2_other_only_title') }}</h2>
                                <p class="mx-auto mt-1 max-w-md text-sm opacity-70">{{ __('ledger.lookup.v2_other_only_body') }}</p>
                            </div>
                        @else
                            <div class="rounded-box border border-base-300 px-4 py-8 text-center" data-m="検索: 0 件" data-ll-lookup-zero>
                                <x-mary-icon name="o-magnifying-glass" class="mx-auto h-8 w-8 opacity-60" />
                                <h2 class="mt-2 text-base font-semibold">{{ __('ledger.lookup.v2_zero_title') }}</h2>
                                <p class="mx-auto mt-1 max-w-md text-sm opacity-70">{{ __('ledger.lookup.v2_zero_body') }}</p>
                                @if ($systemAdmin)
                                    <div class="mx-auto mt-3 max-w-md text-left text-sm" data-m="検索: 0 件の問い合わせ先">
                                        <p class="flex items-start gap-2"><x-mary-icon name="o-user-group" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ __('ledger.lookup.v2_ask_admin') }}</span></p>
                                        <div class="ll-people mt-2">
                                            <x-v2.person :name="\App\Services\ChangeContactService::displayName($systemAdmin)" :email="$systemAdmin->email" :about="$mailTenant !== '' ? ['kind' => 'list', 'q' => $query] : null" :tenant-id="$mailTenant" />
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </section>

                    @if ($hasOutside)
                        <div class="grid min-w-0 gap-4 @4xl:sticky @4xl:top-2">
                            @if (count($unreadable) > 0)
                                @include('ledger.lookup.partials.hidden-hits', ['kind' => 'unreadable', 'spaces' => $unreadable, 'title' => __('ledger.outside_hits.own_title'), 'note' => __('ledger.outside_hits.own_note')])
                            @endif
                            @if (count($spaces) > 0)
                                @include('ledger.lookup.partials.hidden-hits', ['kind' => 'outside', 'spaces' => $spaces, 'title' => __('ledger.outside_hits.title'), 'note' => __('ledger.outside_hits.note')])
                            @endif
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </main>
</x-v2.page>
