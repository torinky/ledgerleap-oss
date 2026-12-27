{{-- 参考画像の分割（#529 F7 の S4、モック #ref-split）。幅 900px 以下で、画面を上下に分け、上に画像、下に入力欄を残す。
     入口は項目名の横のサムネイル（form.blade.php の refOpen）。広い幅では出ず、ビューアが開く。
     別の項目へフォーカスが移ると画像が切り替わり、画像の無い項目では直前を残す（refPick）。サーバへ往復しない。
     入力欄が隠れないよう、下の面（.ll-form-scroll）は --ll-split-h だけ下がる。 --}}
<div x-show="refSplitActive()" x-cloak
     class="absolute inset-x-0 z-[70] flex flex-col border-b border-base-300 bg-base-100 shadow-md"
 :style="`top: var(--ll-topbar-h); height: ${refSplitH}%`"
     role="region" aria-label="{{ __('ledger.form_v2.reference_image') }}" data-ll-ref-split>
    <div class="flex min-h-0 items-center gap-2 border-b border-base-300 px-3 py-1">
        <x-mary-icon name="o-photo" class="h-4 w-4 shrink-0" />
        <span class="min-w-0 flex-1 truncate text-sm font-bold" x-text="refCur() ? refCur().title : ''" data-ll-ref-split-title></span>
        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary" @click="refSplitH = refSplitH >= 44 ? 30 : refSplitH + 7"
                aria-label="{{ __('ledger.form_v2.reference_split_resize') }}" data-ll-ref-split-resize>
            <x-mary-icon name="o-arrows-up-down" class="h-5 w-5" />
        </button>
        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary" @click="refSplitOpen = false"
                aria-label="{{ __('ledger.form_v2.reference_split_close') }}" data-ll-ref-split-close>
            <x-mary-icon name="o-x-mark" class="h-5 w-5" />
        </button>
    </div>

    {{-- 画像を押すとビューアが開く（ページは今のページ）。画像のない項目へ移った間は、直前の画像のまま。 --}}
    <div class="relative min-h-0 flex-1 overflow-hidden bg-base-200">
        <button type="button" class="absolute inset-0 block cursor-zoom-in p-0" x-show="refCur() && refCur().kind !== 'pdf-pending'"
                @click="refViewer(refShown, refPage)"
                :aria-label="refCur() ? @js(__('ledger.form_v2.reference_open', ['name' => '__NAME__'])).replace('__NAME__', refCur().title) : ''" data-ll-ref-split-open>
            <img :src="refSrc()" :alt="refCur() ? refCur().title : ''" draggable="false" class="h-full w-full select-none object-contain" data-ll-ref-split-image>
        </button>
        <div x-show="refCur() && refCur().kind === 'pdf-pending'" x-cloak class="absolute inset-0 flex flex-col items-center justify-center gap-1 p-2">
            <img :src="refCur() ? refCur().thumbUrl : ''" alt="" class="min-h-0 flex-1 object-contain">
            <p class="text-sm text-base-content/70">{{ __('ledger.form_v2.reference_pending') }}</p>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2 border-t border-base-300 px-3 py-1" x-show="refCur() && refCur().kind !== 'pdf-pending'" data-ll-ref-split-bar>
        <div class="join" x-show="refCur() && refCur().kind === 'pdf'" x-cloak data-ll-ref-split-pager>
            <button type="button" class="btn join-item btn-sm ll-tap-secondary" :disabled="refPage <= 1" @click="refStep(-1)"
                    aria-label="{{ __('ledger.form_v2.reference_page_prev') }}" data-ll-ref-split-prev>
                <x-mary-icon name="o-chevron-left" class="h-5 w-5" />
            </button>
            <span class="join-item flex items-center border border-base-300 px-3 font-mono text-sm tabular-nums" role="status"
                  x-text="`${refPage} / ${refTotal()}`" data-ll-ref-split-page></span>
            <button type="button" class="btn join-item btn-sm ll-tap-secondary" :disabled="refPage >= refTotal()" @click="refStep(1)"
                    aria-label="{{ __('ledger.form_v2.reference_page_next') }}" data-ll-ref-split-next>
                <x-mary-icon name="o-chevron-right" class="h-5 w-5" />
            </button>
        </div>
        <button type="button" class="btn btn-sm gap-1 ll-tap-secondary" @click="refViewer(refShown, refPage)" data-ll-ref-split-expand>
            <x-mary-icon name="o-magnifying-glass-plus" class="h-5 w-5" />{{ __('ledger.form_v2.reference_zoom_in') }}
        </button>
    </div>
</div>
