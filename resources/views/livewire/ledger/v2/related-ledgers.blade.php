{{-- 関連レコード v2（#668、探し方の見直し #676 U4、関係の種類で分ける形 2026-12-26）。
     関係のはっきりしている順に、番号、名前、内容の近さの 3 つの群に分ける。1 件のレコードは 1 つの群にだけ出し、群の件数の合計はタブの件数と同じにする。
     群の中は台帳ごと（台帳リストの部品をそのまま使う。案 R5）。広い幅は表、狭い幅はカード。部品の箱の幅（container query）で切り替える。
     続けて、語 1 つだけで当たったレコード（たたんだ欄）と、読めないレコード。
     囲みは重ねない。外の枠はタブの面だけで、群は見出しと罫線で分ける。 --}}
@php
    $noClues = count($clues) === 0;
    $readableTotal = $discovery['counts']['items'];
    $weakTotal = $discovery['counts']['weak'];
@endphp
<div class="@container ll-related-list" data-ll-related-v2 data-m="関連: 部品の枠" x-data="{ howOpen: false }">
    <x-element.loading-overlay tier="2" target="showIdentifier,showWords,showSemantic,order,previousPage,nextPage,gotoPage,toggleWeak,moreSimilar" :delay="false" />
    <div class="grid gap-5">
    <div class="flex flex-wrap items-start gap-x-4 gap-y-2" data-m="関連: 見出し" data-ll-focus-dim>
        <div class="min-w-0 flex-1 basis-60">
            <h2 class="break-words text-lg font-bold">{{ __('ledger.v2_related.heading', ['name' => $sourceName->text()]) }}<span class="sr-only"> {{ __('ledger.v2_related.readable_count', ['count' => $readableTotal]) }}</span></h2>
            @if ($readableTotal > 0)<p class="text-sm opacity-70">{{ __('ledger.v2_related.heading_note') }}</p>@endif
        </div>
        <button type="button" class="btn btn-sm ll-tap-secondary" @click="howOpen = ! howOpen" :aria-expanded="howOpen ? 'true' : 'false'" aria-expanded="false" aria-controls="ll-related-how" data-ll-related-how>
            <x-mary-icon name="o-adjustments-horizontal" class="h-4 w-4" />{{ __('ledger.v2_related.how_button') }}
        </button>
    </div>

    <div id="ll-related-how" x-show="howOpen" x-cloak>
        <x-v2.related-band :clues="$clues" :rag-available="$ragUsable" :order="$order" />
    </div>

    @if ($noClues)
        <div class="flex items-start gap-2 rounded-box border border-base-300 px-4 py-4" data-ll-related-state="unavailable" data-m="関連: 手がかりが無い">
            <x-mary-icon name="o-information-circle" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" /><p class="text-sm">{{ __('ledger.v2_related.no_clues') }}</p>
        </div>
    @else
        <x-v2.related-kinds :summary="$summary" :rag-available="$ragUsable" :per-page="$paginator->perPage()" />
        @if ($readableTotal === 0)
            <div class="flex items-start gap-2 rounded-box border border-base-300 px-4 py-6" data-ll-related-state="zero" data-m="関連: 0 件">
                <x-mary-icon name="o-magnifying-glass" class="h-5 w-5 shrink-0" />
                <div><p class="font-semibold">{{ __('ledger.v2_related.zero_title') }}</p><p class="mt-1 text-sm opacity-70">{{ __('ledger.v2_related.zero_note') }}</p></div>
            </div>
        @endif

        @foreach (['num', 'name'] as $kind)
            @continue($sections[$kind]->isEmpty())
            <section class="grid scroll-mt-4 gap-3" id="ll-related-{{ $kind }}" data-ll-relgroup="{{ $kind }}" data-m="関連: 群">
                <x-v2.related-heading :kind="$kind" :summary="$summary[$kind]" />
                @include('livewire.ledger.v2.partials.related-group', ['scope' => $kind, 'groups' => $sections[$kind], 'totals' => $defineTotals[$kind]])
            </section>
        @endforeach

        @if ($paginator->lastPage() > 1)
            <div class="flex flex-wrap items-center gap-3" data-ll-related-pager data-m="関連: ページ送り">
                <span class="text-sm font-mono tabular-nums" data-ll-related-range>{{ __('ledger.v2_related.range', ['from' => $paginator->firstItem(), 'to' => $paginator->lastItem(), 'total' => $paginator->total()]) }}</span>
                <div class="join">
                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="previousPage('related_page')" @disabled($paginator->onFirstPage()) data-ll-related-prev aria-label="{{ __('ledger.v2_related.prev') }}"><x-mary-icon name="o-chevron-left" class="h-4 w-4" />{{ __('ledger.v2_related.prev') }}</button>
                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary join-item" wire:click="nextPage('related_page')" @disabled(! $paginator->hasMorePages()) data-ll-related-next aria-label="{{ __('ledger.v2_related.next') }}">{{ __('ledger.v2_related.next') }}<x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                </div>
            </div>
        @endif

        @if ($summary['similar']['count'] > 0)
            <section class="grid scroll-mt-4 gap-3" id="ll-related-similar" data-ll-relgroup="similar" data-m="関連: 群">
                <x-v2.related-heading kind="similar" :summary="$summary['similar']" :shown="$similarShownCount" :order="$order" />
                @include('livewire.ledger.v2.partials.related-group', ['scope' => 'similar', 'groups' => $sections['similar'], 'totals' => $similarRest > 0 ? null : $defineTotals['similar']])
                @if ($similarRest > 0)
                    <div><button type="button" class="btn btn-sm ll-tap-secondary" wire:click="moreSimilar" data-ll-related-more>{{ __('ledger.v2_related.similar_more', ['count' => number_format($similarRest)]) }}</button></div>
                @endif
            </section>
        @endif

        @if ($weakTotal > 0)
            {{-- 語 1 つだけで当たったレコード。開くまで描かない（開いたかは showWeak） --}}
            <section class="grid gap-3 border-t border-base-300 pt-4" data-ll-relgroup="weak" data-m="関連: 語 1 つだけ">
                <button type="button" class="flex w-full flex-wrap items-center gap-x-1.5 gap-y-1 text-left" wire:click="toggleWeak" aria-expanded="{{ $showWeak ? 'true' : 'false' }}" data-ll-weak-toggle>
                    <x-mary-icon name="o-chat-bubble-left" class="h-5 w-5 shrink-0" />
                    <h3 class="text-base font-bold">{{ __('ledger.v2_related.weak_heading') }}</h3>
                    <x-v2.count :value="$weakTotal" icon="o-document-text" :label="__('ledger.v2_related.weak_count', ['count' => $weakTotal])" />
                    {{-- 開閉の印は件数の隣に置く（右端へ離すと、見出しと印が散る。ui-gap-probe の scatter） --}}
                    <span aria-hidden="true"><x-mary-icon :name="$showWeak ? 'o-chevron-up' : 'o-chevron-down'" class="h-5 w-5" /></span>
                    <span class="basis-full text-sm opacity-70">{{ __('ledger.v2_related.weak_note') }}</span>
                </button>
                @if ($showWeak)
                    @include('livewire.ledger.v2.partials.related-group', ['scope' => 'weak', 'groups' => $sections['weak'], 'totals' => $defineTotals['weak']])
                @endif
            </section>
        @endif
    @endif

    <x-v2.related-unreadable :disclosed="$disclosed" :unreadable="$unreadable" :tenant-id="$currentTenantId" :has-clues="! $noClues && $searchedUnreadable" :active="$showIdentifier || $showWords" />
    </div>
</div>
