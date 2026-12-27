{{-- 新一覧の関連案件のパネル（モック v15 の #relpanel、#514 §5-24）。右から出る面。
     開閉は Alpine（open）が持ち、行のボタンが送る open-related を受けて開く。中身は、開いたあとにサーバが描く。
     読むドロワー（#readpane）と同じ共通のアニメーション（ll-anim）を使う。Livewire のルート要素は 1 つ。 --}}
<div x-data="{ open: false, loading: false }" @open-related.window="open = true; loading = true" @related-loaded.window="loading = false"
     x-effect="$store.layers.sync('relpanel', open, () => { open = false; $wire.close() }, { el: $refs.panel, restore: true })"
     data-ll-relpanel>
    {{-- 非モーダルの脇の面（収束点検 K1、C6 の決定）。一覧を見ながら読めるよう、囲い込まない。aria-modal は付けない。
         Esc は層のストアが最前面だけに送り、閉じたら開いたボタンへフォーカスを戻す。 --}}
    <aside x-show="open" x-cloak x-ref="panel"
           x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-slide-from-right" x-transition:enter-end="ll-anim-slide-to"
           x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-slide-to" x-transition:leave-end="ll-anim-slide-from-right"
           class="ll-glass is-active fixed inset-y-0 right-0 z-[80] w-full overflow-hidden border-l border-base-300 shadow-2xl md:w-[460px]"
           role="dialog" aria-labelledby="ll-relpanel-title" tabindex="-1">
        <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
            <x-mary-icon name="o-link" class="h-5 w-5 shrink-0" />
            <span id="ll-relpanel-title" class="min-w-0 flex-1 truncate text-sm font-bold">{{ __('ledger.v2_related.title') }}</span>
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                    @click="open = false; $wire.close()" aria-label="{{ __('ledger.v2_related.close') }}" data-ll-relpanel-close>
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
        </div>

        <div class="h-[calc(100%-3rem)] overflow-y-auto px-4 py-3">
            {{-- 往復の間の待ち表示。前の記録の内容は、読み込みが終わるまで見せない。 --}}
            <div x-show="loading" class="space-y-2" aria-hidden="true">
                <div class="ll-skeleton h-5 w-2/3"></div>
                <div class="ll-skeleton h-12 w-full"></div>
                <div class="ll-skeleton h-12 w-full"></div>
            </div>

            <div x-show="! loading" class="@container">
                @if ($panel === null)
                    <p class="text-sm text-base-content/60" data-ll-relpanel-empty>{{ __('ledger.v2_related.unavailable') }}</p>
                @else
                    @php
                        $noClues = count($panel['clues']) === 0;
                        $tenantForLinks = $this->tenantId ?? tenant()?->id;
                    @endphp
                    <div class="mb-3 text-xs text-base-content/60" data-ll-relpanel-subtitle>
                        <span class="font-bold text-base-content/80"><x-ledger-v2.record-name :name="$panel['name']" mode="id" /></span>
                        <span> / {{ $panel['ledger']->define->title }}</span>
                    </div>

                    <div class="grid gap-3">
                    <div x-data="{ howOpen: false }" class="grid gap-2">
                        <div><button type="button" class="btn btn-sm ll-tap-secondary" @click="howOpen = ! howOpen" :aria-expanded="howOpen ? 'true' : 'false'" aria-expanded="false" aria-controls="ll-relpanel-how">
                            <x-mary-icon name="o-adjustments-horizontal" class="h-4 w-4" />{{ __('ledger.v2_related.how_button') }}
                        </button></div>
                        <div id="ll-relpanel-how" x-show="howOpen" x-cloak><x-v2.related-band :clues="$panel['clues']" :rag-available="$panel['ragAvailable']" :order="$panel['order']" /></div>
                    </div>

                    @if ($noClues)
                        <p class="flex items-start gap-2 text-sm text-base-content/60" data-ll-relpanel-nothing><x-mary-icon name="o-information-circle" class="mt-0.5 h-5 w-5 shrink-0" />{{ __('ledger.v2_related.no_clues') }}</p>
                    @else
                        @if ($panel['itemsTotal'] === 0)
                            <p class="text-sm text-base-content/50" data-ll-relpanel-zero>{{ __('ledger.v2_related.zero_title') }}</p>
                        @endif
                        @foreach ($panel['groups'] as $kind => $items)
                            @continue($items === [])
                            <section class="grid gap-1" data-ll-relgroup="{{ $kind }}">
                                <x-v2.related-heading compact :kind="$kind" :summary="$panel['summary'][$kind]" :shown="count($items)" :order="$panel['order']" />
                                @foreach ($items as $item)
                                    @include('livewire.ledger.v2.partials.related-panel-item', ['item' => $item, 'group' => $kind, 'tenantForLinks' => $tenantForLinks])
                                @endforeach
                            </section>
                        @endforeach

                        @if ($panel['weakTotal'] > 0)
                            <section class="grid gap-1" data-ll-relgroup="weak">
                                <button type="button" class="flex w-full flex-wrap items-center gap-x-1.5 gap-y-1 text-left" wire:click="toggleWeak" aria-expanded="{{ $showWeak ? 'true' : 'false' }}" data-ll-weak-toggle>
                                    <x-mary-icon name="o-chat-bubble-left" class="h-4 w-4 shrink-0" />
                                    <h4 class="text-sm font-bold">{{ __('ledger.v2_related.weak_heading') }}</h4>
                                    <x-v2.count :value="$panel['weakTotal']" icon="o-document-text" :label="__('ledger.v2_related.weak_count', ['count' => $panel['weakTotal']])" />
                                    {{-- 開閉の印は件数の隣に置く（右端へ離すと、見出しと印が散る。ui-gap-probe の scatter） --}}
                                    <span aria-hidden="true"><x-mary-icon :name="$showWeak ? 'o-chevron-up' : 'o-chevron-down'" class="h-4 w-4" /></span>
                                    <span class="basis-full text-xs text-base-content/60">{{ __('ledger.v2_related.weak_note') }}</span>
                                </button>
                                @if ($showWeak)
                                    @foreach ($panel['weak'] as $item)
                                        @include('livewire.ledger.v2.partials.related-panel-item', ['item' => $item, 'group' => 'weak', 'tenantForLinks' => $tenantForLinks])
                                    @endforeach
                                @endif
                            </section>
                        @endif
                    @endif

                    <x-v2.related-unreadable :disclosed="$panel['disclosed']" :unreadable="$panel['unreadable']" :tenant-id="$tenantForLinks" :has-clues="! $noClues && $panel['searchedUnreadable']" :active="$showIdentifier || $showWords" sheet-id="ll-relpanel-contact" compact />
                    </div>
                @endif
            </div>
        </div>
    </aside>
</div>
