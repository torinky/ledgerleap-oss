{{-- v2 部品: related-unreadable（#676 U4、モック 内部の設計メモ の下 2 つの段と「問い合わせ先」のドロワー）。
     読めないレコードの出し方を、詳細のタブと右のパネルで共有する。
     - 識別番号や名前が一致した、読めないレコード: 台帳ごとに、広い幅は表、狭い幅（パネル、375px）はカード。行かボタンでシート（問い合わせ先）を開く。
     - 関係しそうな、読めないレコード: 台帳ごとの件数と、当たった手がかりと、聞く先だけ。題は出さない。シートは単位 2 と 3 だけ。
     - 読めない側が 0 件のときの文。
     記録の ID とリンクは出さない。シートの中身は、描いたときに行ごとに置き、開く行は Alpine の `sel`（位置）で選ぶ。
     `disclosed` と `unreadable` は {@see \App\Livewire\Traits\DiscoversRelatedRecords} の戻り。 --}}
@props([
    'disclosed',
    'unreadable',
    'tenantId' => null,
    // 手がかりがあるか。無ければ、探していないので「見つかりませんでした」とは言わない。
    'hasClues' => true,
    // 読めない側のトグルが 1 つでも入っているか。
    'active' => true,
    // 前へ、次へを呼ぶ Livewire のメソッド名。
    'wirePrev' => 'identityPrev',
    'wireNext' => 'identityNext',
    'sheetId' => 'll-related-contact',
    // 右のパネル（460px）で使うか。パネルでは、読める側の段と同じく、見出しを小さくし、段を囲まない（モックのパネル）。
    'compact' => false,
])
@php
    $discRows = collect($disclosed['groups'])->sum(fn ($g) => count($g['rows']));
    $hasDisclosed = $discRows > 0;
    $showDisclosed = $hasDisclosed || $disclosed['limited'] || $disclosed['expired'];
    $hasCounts = count($unreadable['rows']) > 0;
    $showCounts = $hasCounts || $unreadable['pending'] || $unreadable['expired'] || ($unreadable['limited'] && ! $disclosed['limited']);
    $showZero = $hasClues && $active && ! $showDisclosed && ! $showCounts;
    $total = $disclosed['total'];
    $from = $disclosed['offset'] + 1;
    $to = min($total, $disclosed['offset'] + $disclosed['limit']);
    $sectionClass = $compact ? 'grid gap-1' : 'grid gap-2 border-t border-base-300 pt-4';
    $headingClass = $compact ? 'flex items-center gap-1.5 text-sm font-bold' : 'flex items-center gap-1.5 text-lg font-bold';
    $headingIcon = $compact ? 'h-4 w-4 shrink-0' : 'size-5 shrink-0';
@endphp
@if ($showDisclosed || $showCounts || $showZero)
<div {{ $attributes->class(['grid gap-3']) }} x-data="{ sel: null }" data-ll-related-locked data-m="関連: 読めないレコード">
    @if ($showDisclosed)
        {{-- 識別番号や名前が一致した、読めないレコード。記録の ID とリンクは出さない。件数と合計には入れない --}}
        <section class="{{ $sectionClass }}" data-ll-related-disclosed data-m="関連: 読めない当たり（識別の行）">
            <div class="flex flex-wrap items-center gap-1.5">
                <h3 class="{{ $headingClass }}"><x-mary-icon name="o-lock-closed" class="{{ $headingIcon }}" /><span>{{ __('ledger.v2_related.locked_match_heading') }}</span></h3>
                @if ($hasDisclosed)
                    <x-v2.count :value="$total" icon="o-document-text" :label="__('ledger.v2_related.locked_count', ['count' => number_format($total)])" />
                @endif
            </div>
            @if ($disclosed['limited'])
                <p class="text-sm opacity-70" data-ll-identity-limited>{{ __('ledger.identity_rows.limited') }}</p>
            @elseif ($disclosed['expired'])
                <p class="text-sm opacity-70" data-ll-identity-expired>{{ __('ledger.identity_rows.expired') }}</p>
            @else
                <p class="text-sm opacity-70">{{ __('ledger.v2_related.locked_match_note') }}</p>
                @foreach ($disclosed['groups'] as $group)
                    @php $define = $group['define']; @endphp
                    <div class="grid gap-1 rounded-box border border-base-300 bg-base-100" wire:key="related-locked-{{ $define->id }}" data-ll-ident-group data-m="関連: 読めない台帳のグループ">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-base-300 px-3 py-2">
                            <x-mary-icon name="o-book-open" class="h-4 w-4 shrink-0" />
                            @if ($group['path'] !== '')<span class="text-xs opacity-70">{{ $group['path'] }}</span>@endif
                            <strong class="text-sm">{{ $define->title }}</strong>
                            <x-v2.count :value="count($group['rows'])" icon="o-document-text" :label="__('ledger.v2_related.locked_count', ['count' => count($group['rows'])])" />
                        </div>
                        <table class="hidden w-full text-sm @2xl:table" data-ll-ident-table data-m="関連: 読めない一致の表">
                            <thead><tr class="text-left text-xs opacity-70">
                                <th scope="col" class="px-3 py-1.5 font-semibold">{{ __('ledger.v2_related.col_identifier') }}</th>
                                <th scope="col" class="px-3 py-1.5 font-semibold">{{ __('ledger.v2_related.col_title') }}</th>
                                <th scope="col" class="px-3 py-1.5 font-semibold">{{ __('ledger.v2_related.col_matched') }}</th>
                                <th scope="col" class="px-3 py-1.5 font-semibold">{{ __('ledger.v2_related.col_first') }}</th>
                                <th scope="col" class="px-3 py-1.5"><span class="sr-only">{{ __('ledger.v2_related.col_contact') }}</span></th>
                            </tr></thead>
                            <tbody>
                                @foreach ($group['rows'] as $row)
                                    <tr class="cursor-pointer border-t border-base-300 hover:bg-base-200/60" @click="sel = 'r{{ $row['i'] }}'" data-ll-ident-row>
                                        <td class="px-3 py-2"><span class="inline-flex items-center gap-1 font-mono" title="{{ __('ledger.identity_rows.lock_title') }}"><x-mary-icon name="o-lock-closed" class="h-4 w-4 shrink-0 opacity-70" />{{ $row['identifier'] }}</span></td>
                                        <td class="min-w-0 px-3 py-2">{{ $row['title'] }}</td>
                                        <td class="px-3 py-2">@if ($row['column'] !== '')<span class="badge ll-tag badge-ghost badge-sm">{{ $row['column'] }}</span>@endif</td>
                                        <td class="px-3 py-2">{{ $row['first'] }}</td>
                                        <td class="px-3 py-2 text-right"><button type="button" class="btn btn-soft btn-sm ll-tap-secondary" @click.stop="sel = 'r{{ $row['i'] }}'">{{ __('ledger.v2_related.contact_button') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <ul class="grid @2xl:hidden" data-ll-ident-cards data-m="関連: 読めない一致のカード">
                            @foreach ($group['rows'] as $row)
                                <li class="border-t border-base-300 first:border-t-0">
                                    <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-left" @click="sel = 'r{{ $row['i'] }}'" data-ll-ident-row data-gap-ok="一覧のカード。右端は開く印のシェブロンだけ（リストの通念）">
                                        <span class="grid min-w-0 grow gap-1">
                                            <span class="break-words text-sm font-semibold">{{ $row['title'] !== '' ? $row['title'] : $row['identifier'] }}</span>
                                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                                                <span class="inline-flex items-center gap-1 font-mono"><x-mary-icon name="o-lock-closed" class="h-3.5 w-3.5 shrink-0 opacity-70" />{{ $row['identifier'] }}</span>
                                                @if ($row['column'] !== '')<span class="badge ll-tag badge-ghost badge-sm">{{ $row['column'] }}</span>@endif
                                            </span>
                                            @if ($row['first'] !== '')<span class="text-xs opacity-70">{{ __('ledger.v2_related.col_first') }}: {{ $row['first'] }}</span>@endif
                                        </span>
                                        <x-mary-icon name="o-chevron-right" class="h-5 w-5 shrink-0 opacity-60" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
                @if ($total > $disclosed['limit'])
                    <nav class="flex flex-wrap items-center gap-3" aria-label="{{ __('ledger.identity_rows.pager_label') }}" data-ll-ident-pager>
                        <span class="text-sm font-mono tabular-nums" data-ll-ident-range>{{ __($disclosed['capped'] ? 'ledger.identity_rows.range_capped' : 'ledger.identity_rows.range', ['from' => number_format($from), 'to' => number_format($to), 'total' => number_format($total)]) }}</span>
                        <div class="join">
                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="{{ $wirePrev }}" @disabled($disclosed['offset'] <= 0) data-ll-ident-prev aria-label="{{ __('ledger.identity_rows.prev') }}"><x-mary-icon name="o-chevron-left" class="h-4 w-4" />{{ __('ledger.identity_rows.prev') }}</button>
                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="{{ $wireNext }}" @disabled(($disclosed['offset'] + $disclosed['limit']) >= $total) data-ll-ident-next aria-label="{{ __('ledger.identity_rows.next') }}">{{ __('ledger.identity_rows.next') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                        </div>
                    </nav>
                @endif
            @endif
        </section>
    @endif

    @if ($showCounts)
        {{-- 関係しそうな、読めないレコード。台帳ごとの件数と聞く先だけ（記録ごとの単位 1 と題は出さない） --}}
        <section class="{{ $sectionClass }}" data-ll-related-counts data-m="関連: 読めない件数（台帳ごと）">
            <div class="flex flex-wrap items-center gap-1.5">
                <h3 class="{{ $headingClass }}"><x-mary-icon name="o-lock-closed" class="{{ $headingIcon }}" /><span>{{ __('ledger.v2_related.locked_maybe_heading') }}</span></h3>
                @if ($hasCounts)
                    <x-v2.count :value="count($unreadable['rows'])" icon="o-book-open" :label="__('ledger.v2_related.locked_maybe_defines', ['count' => count($unreadable['rows'])])" />
                @endif
            </div>
            @if ($unreadable['pending'])
                {{-- 数える前。0 と読まれないよう、待ちの表示にする。1 回だけ呼ぶ --}}
                <div wire:init="loadUnreadableCounts" class="grid gap-2" role="status" data-ll-related-counts-pending>
                    <p class="text-sm opacity-70">{{ __('ledger.v2_related.locked_maybe_loading') }}</p>
                    <div class="ll-skeleton h-10 w-full"></div>
                </div>
            @elseif ($unreadable['expired'])
                <p class="text-sm opacity-70" data-ll-identity-expired>{{ __('ledger.identity_rows.expired') }}</p>
                <div><button type="button" class="btn btn-soft btn-sm ll-tap-secondary" wire:click="reloadUnreadableCounts" data-ll-related-counts-reload><x-mary-icon name="o-arrow-path" class="h-4 w-4" />{{ __('ledger.v2_related.locked_maybe_reload') }}</button></div>
            @elseif ($unreadable['limited'])
                <p class="text-sm opacity-70" data-ll-identity-limited>{{ __('ledger.identity_rows.limited') }}</p>
            @else
                <p class="text-sm opacity-70">{{ __('ledger.v2_related.locked_maybe_note') }}</p>
                <ul class="grid rounded-box border border-base-300 bg-base-100">
                    @foreach ($unreadable['rows'] as $k => $row)
                        <li class="grid gap-1 border-t border-base-300 px-3 py-2 first:border-t-0" wire:key="related-count-{{ $row['define']->id }}" data-ll-related-count-row>
                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <x-mary-icon name="o-book-open" class="h-4 w-4 shrink-0" />
                                @if ($row['path'] !== '')<span class="text-xs opacity-70">{{ $row['path'] }}</span>@endif
                                <strong class="text-sm">{{ $row['define']->title }}</strong>
                            </span>
                            <span class="flex flex-wrap items-center gap-1.5 text-xs">
                                @if ($row['numbers_and_names'] > 0)
                                    <span class="badge ll-tag badge-ghost badge-sm gap-1"><x-mary-icon name="o-hashtag" class="h-3.5 w-3.5" />{{ __('ledger.v2_related.hit_numbers_names', ['count' => number_format($row['numbers_and_names'])]) }}</span>
                                @endif
                                @if ($row['words'] > 0)
                                    <span class="badge ll-tag badge-ghost badge-sm gap-1"><x-mary-icon name="o-chat-bubble-left" class="h-3.5 w-3.5" />{{ __('ledger.v2_related.hit_words', ['count' => number_format($row['words'])]) }}</span>
                                @endif
                            </span>
                            <span class="flex flex-wrap items-center gap-3">
                                @if ($row['ask'] !== '')<span class="inline-flex items-center gap-1 text-xs opacity-80"><x-mary-icon name="o-user" class="h-4 w-4" />{{ __('ledger.v2_related.ask_whom', ['name' => $row['ask']]) }}</span>@endif
                                <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" @click="sel = 'c{{ $k }}'">{{ __('ledger.v2_related.contact_button') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if ($showZero)
        <div class="flex items-start gap-2 rounded-box border border-base-300 bg-base-100 px-4 py-4" data-ll-related-state="locked-none" data-m="関連: 読めない側が 0 件">
            <x-mary-icon name="o-lock-closed" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" /><p class="text-sm">{{ __('ledger.v2_related.locked_none') }}</p>
        </div>
    @endif

    @if ($hasDisclosed || $hasCounts)
        {{-- 問い合わせ先のシート。行ごとの中身を描いておき、`sel` で 1 つだけ見せる。記録の ID は持たない --}}
        <x-v2.sheet :id="$sheetId" open="sel !== null" close="sel = null" ignore-self box-class="overflow-hidden bg-base-100 sm:w-[28rem]" data-ll-contact-sheet>
            <div class="flex h-full min-h-0 w-full flex-col bg-base-100" role="group" aria-labelledby="{{ $sheetId }}-title">
                <header class="flex flex-none items-center gap-2 border-b border-base-300 px-4 py-3">
                    <x-mary-icon :name="\App\Support\SectionIcon::of('inquiry')" class="h-5 w-5 flex-none" />
                    <h2 id="{{ $sheetId }}-title" class="min-w-0 grow text-lg font-bold" data-gap-ok="閉じるは見出しの右端">{{ __('ledger.v2_related.sheet_title') }}</h2>
                    <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="sel = null" aria-label="{{ __('ledger.v2_related.sheet_close') }}"><x-mary-icon name="o-x-mark" class="h-5 w-5" /></button>
                </header>
                <div class="min-h-0 grow overflow-y-auto px-4 py-3">
                    @foreach ($disclosed['groups'] as $group)
                        @foreach ($group['rows'] as $row)
                            <div x-show="sel === 'r{{ $row['i'] }}'" x-cloak class="grid gap-3" data-ll-contact-row>
                                <div class="grid gap-1 rounded-box border border-base-300 bg-base-200/50 p-3">
                                    <span class="flex items-center gap-1 text-xs opacity-70"><x-mary-icon name="o-book-open" class="h-4 w-4" />{{ $group['path'] }} {{ $group['define']->title }}</span>
                                    <span class="font-semibold">{{ $row['title'] !== '' ? $row['title'] : $row['identifier'] }}</span>
                                    <span class="flex flex-wrap items-center gap-2 text-xs"><span class="font-mono">{{ $row['identifier'] }}</span>@if ($row['column'] !== '')<span class="badge ll-tag badge-ghost badge-sm">{{ $row['column'] }}</span>@endif</span>
                                    <span class="flex items-start gap-1 text-xs opacity-80"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.v2_related.sheet_locked_note') }}</span>
                                </div>
                                <x-v2.owner-chain :units="$row['units']" :tenant-id="$tenantId" :show-hint="false" />
                            </div>
                        @endforeach
                    @endforeach
                    @foreach ($unreadable['rows'] as $k => $row)
                        <div x-show="sel === 'c{{ $k }}'" x-cloak class="grid gap-3" data-ll-contact-count>
                            <div class="grid gap-1 rounded-box border border-base-300 bg-base-200/50 p-3">
                                <span class="flex items-center gap-1 text-xs opacity-70"><x-mary-icon name="o-book-open" class="h-4 w-4" />{{ $row['path'] }} {{ $row['define']->title }}</span>
                                <span class="font-semibold">{{ __('ledger.v2_related.sheet_count_title') }}</span>
                                <span class="flex items-start gap-1 text-xs opacity-80"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.v2_related.sheet_count_note') }}</span>
                            </div>
                            <x-v2.owner-chain :units="$row['units']" :tenant-id="$tenantId" :show-hint="false" />
                        </div>
                    @endforeach
                </div>
            </div>
        </x-v2.sheet>
    @endif
</div>
@endif
