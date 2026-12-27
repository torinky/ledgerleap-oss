{{-- 検索の結果（v2）の、読めない範囲の面。所属していないスペース（kind=outside）と、所属するスペースの読めない台帳（kind=unreadable）で同じ形にする。
     `spaces` は OutsideSpaceHitService の行。件数と情報オーナー、識別の行だけを出し、台帳名とリンクは出さない（ADR 10）。 --}}
<aside class="min-w-0 rounded-box border border-base-300 bg-base-100" data-m="{{ $kind === 'outside' ? '検索: 所属していないスペース' : '検索: 読めない範囲' }}" data-ll-{{ $kind }}-spaces>
    <div class="border-b border-base-300 px-3 py-2">
        <h2 class="flex items-center gap-1.5 text-base font-semibold"><x-mary-icon name="o-lock-closed" class="h-4 w-4" />{{ $title }}</h2>
        <p class="mt-1 text-xs opacity-70">{{ $note }}</p>
    </div>
    <ul class="divide-y divide-base-300">
        @foreach ($spaces as $space)
            <li class="grid gap-3 px-3 py-3" data-m="{{ $kind === 'outside' ? '検索: 所属していないスペースの行' : '検索: 読めない範囲の行' }}" data-ll-{{ $kind }}-space="{{ $space['tenant_id'] }}">
                <div class="flex items-center gap-2">
                    <x-mary-icon name="o-building-office-2" class="h-4 w-4 shrink-0" />
                    <span class="min-w-0 grow truncate text-sm font-semibold">{{ $space['name'] }}</span>
                    @if ($space['many'] ?? false)
                        <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm" title="{{ __('ledger.outside_hits.many_title', ['space' => $space['name'], 'max' => number_format((int) config('ledgerleap.outside_space_hits.max_count'))]) }}" data-ll-outside-many>{{ __('ledger.outside_hits.many') }}</span>
                    @else
                        <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" title="{{ __('ledger.outside_hits.count_title', ['space' => $space['name'], 'count' => $space['count']]) }}">{{ __('ledger.outside_hits.count', ['count' => $space['count']]) }}</span>
                    @endif
                </div>
                @php
                    $idLimit = max(1, (int) ($space['identity_limit'] ?? 20));
                    $idPage = intdiv((int) ($space['identity_offset'] ?? 0), $idLimit) + 1;
                    $idUrl = fn (int $page) => request()->fullUrlWithQuery(['ipage' => array_merge((array) request()->query('ipage', []), [$space['tenant_id'] => $page])]);
                @endphp
                <x-v2.disclosed-identities :rows="$space['identities'] ?? []"
                    :total="($space['identity_total'] ?? 0) > 0 ? $space['identity_total'] : null" :capped="$space['identity_capped'] ?? false"
                    :offset="(int) ($space['identity_offset'] ?? 0)" :limit="$idLimit"
                    :prev-url="$idUrl(max(1, $idPage - 1))" :next-url="$idUrl($idPage + 1)" />
                <div data-m="検索: 情報オーナー">
                    <p class="text-xs font-semibold opacity-70">{{ __('ledger.outside_hits.owners') }}</p>
                    <x-v2.owner-chain :units="$space['units']" :tenant-id="$space['tenant_id']" :show-hint="false"
                        :abouts="['record' => ['kind' => 'list', 'q' => $query], 'define' => ['kind' => 'list', 'q' => $query], 'folder' => ['kind' => 'list', 'q' => $query]]" />
                </div>
            </li>
        @endforeach
    </ul>
</aside>
