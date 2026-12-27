{{-- v2 部品: disclosed-identities（#661、ADR 10 §4）。識別番号の完全一致のとき、列の印を付けた識別番号と題だけを、鍵つきで出す。
     リンクは出さない（記録の詳細への遷移は中身のまま）。モック 2026-11-29_r4-small の「識別番号の完全一致の行」（lookIdent）の形。
     `rows` は [['identifier' => 識別番号, 'title' => 題, 'units' => 情報オーナー（任意）], ...]。 --}}
@props([
    'rows',
    'note' => null,
    'tenantId' => null,
    // ページ送り（#661）。total が null なら件数もページ送りも出さない。capped は「N 件以上」。
    // Livewire の部品の中では wire（前へ・次へを呼ぶメソッド名）、通常のページでは prevUrl と nextUrl（リンク）を渡す。
    'total' => null,
    'capped' => false,
    'offset' => 0,
    'limit' => 20,
    'wirePrev' => null,
    'wireNext' => null,
    'prevUrl' => null,
    'nextUrl' => null,
])
@php
    $hasPager = $total !== null && $total > 0;
    $from = $offset + 1;
    $to = min($total ?? 0, $offset + $limit);
    $canPrev = $offset > 0;
    $canNext = ($offset + $limit) < ($total ?? 0);
@endphp
@if (count($rows) > 0)
    <div {{ $attributes }} data-ll-ident-rows data-m="検索: 識別の行">
        <p class="flex items-start gap-1 text-xs font-semibold opacity-70"><x-mary-icon name="o-tag" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0 grow">{{ $note ?? __('ledger.identity_rows.note') }}</span>
            @if ($total !== null)
                <span class="badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm shrink-0 font-mono tabular-nums" title="{{ $capped ? __('ledger.identity_rows.count_capped_title', ['count' => number_format($total)]) : __('ledger.identity_rows.count_title') }}" data-ll-ident-count>{{ $capped ? __('ledger.identity_rows.count_capped', ['count' => number_format($total)]) : __('ledger.identity_rows.count', ['count' => number_format($total)]) }}</span>
            @endif
        </p>
        <ul class="mt-1">
            @foreach ($rows as $row)
                <li class="grid gap-x-3 gap-y-0.5 border-b border-base-300 py-2 text-sm last:border-b-0" data-ll-ident-row>
                    <span class="inline-flex items-center gap-1 font-semibold" title="{{ __('ledger.identity_rows.lock_title') }}"><x-mary-icon name="o-lock-closed" class="h-4 w-4 shrink-0 opacity-70" /><span class="min-w-0 break-all font-mono tabular-nums">{{ $row['identifier'] }}</span></span>
                    @if (($row['title'] ?? '') !== '')
                        <span class="min-w-0 break-words">{{ $row['title'] }}</span>
                    @endif
                    @if (! empty($row['units']))
                        {{-- 1 ページに 20 行ならぶので、情報オーナーは行ごとにたたむ。開くと 3 単位の連鎖が出る --}}
                        <details class="mt-1" data-m="検索: 識別の行の情報オーナー" data-ll-ident-owners>
                            <summary class="cursor-pointer select-none text-xs font-semibold opacity-70">{{ __('ledger.identity_rows.owners') }}</summary>
                            <x-v2.owner-chain :units="$row['units']" :tenant-id="$tenantId" :show-hint="false" />
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
        @if ($hasPager && $total > $limit)
            <nav class="mt-2 flex flex-wrap items-center gap-3" aria-label="{{ __('ledger.identity_rows.pager_label') }}" data-ll-ident-pager>
                <span class="text-xs font-mono tabular-nums" data-ll-ident-range>{{ __($capped ? 'ledger.identity_rows.range_capped' : 'ledger.identity_rows.range', ['from' => number_format($from), 'to' => number_format($to), 'total' => number_format($total)]) }}</span>
                <div class="join">
                    @if ($wirePrev)
                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="{{ $wirePrev }}" @disabled(! $canPrev) data-ll-ident-prev aria-label="{{ __('ledger.identity_rows.prev') }}"><x-mary-icon name="o-chevron-left" class="h-4 w-4" />{{ __('ledger.identity_rows.prev') }}</button>
                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="{{ $wireNext }}" @disabled(! $canNext) data-ll-ident-next aria-label="{{ __('ledger.identity_rows.next') }}">{{ __('ledger.identity_rows.next') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                    @else
                        <a @if ($canPrev && $prevUrl) href="{{ $prevUrl }}" @else aria-disabled="true" @endif class="btn btn-soft btn-sm ll-tap-secondary join-item {{ $canPrev ? '' : 'btn-disabled' }}" data-ll-ident-prev aria-label="{{ __('ledger.identity_rows.prev') }}"><x-mary-icon name="o-chevron-left" class="h-4 w-4" />{{ __('ledger.identity_rows.prev') }}</a>
                        <a @if ($canNext && $nextUrl) href="{{ $nextUrl }}" @else aria-disabled="true" @endif class="btn btn-soft btn-sm ll-tap-secondary join-item {{ $canNext ? '' : 'btn-disabled' }}" data-ll-ident-next aria-label="{{ __('ledger.identity_rows.next') }}">{{ __('ledger.identity_rows.next') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></a>
                    @endif
                </div>
            </nav>
        @endif
    </div>
@endif
