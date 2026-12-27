{{-- 参考画像の全画面ビューア（#529 F7 の S3、モック #ref-viewer）。
     開閉・拡大・ページ送りは Alpine（resources/js/ledgerFormReference.js）だけで閉じ、サーバへ往復しない。
     項目名の横のサムネイルと補助ペインの画像が、window へ ll-ref-open（columnId、page）を投げて開く。
     PDF はページ画像（webp）を 1 枚ずつ出す。<iframe> は使わない（iOS Safari は先頭ページしか見せない、§2-7）。
     画像はいま開いているページの 1 枚だけ取得する。 --}}
<div x-data="llFormReferenceViewer(@js($referenceItems), @js(['pageOf' => __('ledger.form_v2.reference_page_of')]))"
     @ll-ref-open.window="open($event.detail)" x-effect="$store.layers.sync('ref-viewer', isOpen, () => close())" @keydown.window="onKey($event)"
     @pointermove.window="onPointerMove($event)" @pointerup.window="onPointerUp()"
     data-ll-ref-viewer>
    <div x-show="isOpen" x-cloak x-trap.noscroll="isOpen"
         class="fixed inset-0 z-[240] flex flex-col bg-neutral text-neutral-content"
         role="dialog" aria-modal="true" aria-label="{{ __('ledger.form_v2.reference_viewer') }}" :aria-label="item ? item.title : '{{ __('ledger.form_v2.reference_viewer') }}'" tabindex="-1"
         data-ll-ref-viewer-dialog>
        <div class="flex flex-wrap items-center gap-2 border-b border-white/10 bg-neutral px-3 py-2">
            <x-mary-icon name="o-photo" class="h-5 w-5 shrink-0" />
            <span class="min-w-0 flex-1 truncate font-bold sm:flex-none" x-text="item ? item.title : ''"></span>

            <div class="join" x-show="isPdf" x-cloak data-ll-ref-pager>
                <button type="button" class="btn join-item btn-sm ll-tap-secondary" :disabled="! canStep(-1)" @click="step(-1)"
                        aria-label="{{ __('ledger.form_v2.reference_page_prev') }}" data-ll-ref-prev>
                    <x-mary-icon name="o-chevron-left" class="h-5 w-5" />
                </button>
                <span class="join-item flex items-center border border-white/20 px-3 font-mono text-sm tabular-nums" role="status"
                      :aria-label="pageAria" x-text="pageLabel" data-ll-ref-page></span>
                <button type="button" class="btn join-item btn-sm ll-tap-secondary" :disabled="! canStep(1)" @click="step(1)"
                        aria-label="{{ __('ledger.form_v2.reference_page_next') }}" data-ll-ref-next>
                    <x-mary-icon name="o-chevron-right" class="h-5 w-5" />
                </button>
            </div>

            <div class="flex items-center gap-1">
                <button type="button" class="btn btn-sm ll-tap-secondary" :disabled="atMinZoom" @click="zoomOut()"
                        aria-label="{{ __('ledger.form_v2.reference_zoom_out') }}" data-ll-ref-zoom-out>
                    <x-mary-icon name="o-magnifying-glass-minus" class="h-5 w-5" />
                </button>
                <span class="w-12 text-center font-mono text-sm tabular-nums" x-text="percent" data-ll-ref-zoom-label></span>
                <button type="button" class="btn btn-sm ll-tap-secondary" :disabled="atMaxZoom" @click="zoomIn()"
                        aria-label="{{ __('ledger.form_v2.reference_zoom_in') }}" data-ll-ref-zoom-in>
                    <x-mary-icon name="o-magnifying-glass-plus" class="h-5 w-5" />
                </button>
                <button type="button" class="btn btn-sm gap-1 ll-tap-secondary" @click="fit()" data-ll-ref-zoom-fit>
                    <x-mary-icon name="o-arrows-pointing-out" class="h-5 w-5" /><span class="hidden sm:inline">{{ __('ledger.form_v2.reference_zoom_fit') }}</span>
                    <span class="sr-only sm:hidden">{{ __('ledger.form_v2.reference_zoom_fit') }}</span>
                </button>
            </div>
            <button type="button" class="btn btn-sm btn-primary ml-auto gap-1 ll-tap-primary" data-gap-ok="閉じるは見出しの右端" @click="close()"
                    aria-label="{{ __('ledger.form_v2.reference_viewer_close') }}" data-ll-ref-close>
                <x-mary-icon name="o-x-mark" class="h-5 w-5" /><span class="hidden sm:inline">{{ __('ledger.form_v2.close') }}</span>
            </button>
        </div>

        {{-- 拡大中は、ドラッグかスクロールで動かす。ブラウザ自体の拡大は触れないよう、ここだけ touch-action を絞る。 --}}
        <div x-ref="stage" class="relative flex min-h-0 flex-1 overflow-auto bg-black/60"
             :class="zoom > 1 ? 'cursor-grab' : ''" style="touch-action: pan-x pan-y; overscroll-behavior: contain;"
             @wheel="onWheel($event)" @touchstart.passive="onTouchStart($event)" @touchmove="onTouchMove($event)"
             @touchend="onTouchEnd()" @touchcancel="onTouchEnd()" @pointerdown="onPointerDown($event)" @dblclick="onDoubleClick()"
             data-ll-ref-stage>
            <div class="m-auto flex-none transition-[width,height] duration-150" :style="`width:${zoom * 100}%;height:${zoom * 100}%`">
                <img x-show="src" :src="src" :alt="item ? item.title : ''" draggable="false" class="h-full w-full select-none object-contain"
                     @load="loading = false" x-on:error="loading = false; failed = true" data-ll-ref-image>
            </div>
            <div x-show="loading" x-cloak class="pointer-events-none absolute inset-0 grid place-items-center" aria-hidden="true">
                <span class="loading loading-spinner loading-lg"></span>
            </div>
            <p x-show="failed" x-cloak class="absolute inset-x-0 top-1/2 text-center text-sm" role="alert">{{ __('ledger.form_v2.reference_load_failed') }}</p>
        </div>
    </div>
</div>
