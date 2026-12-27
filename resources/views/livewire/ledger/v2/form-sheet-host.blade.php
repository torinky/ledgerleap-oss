{{-- 台帳フォーム再設計 F3（#524）のサイドシートの入れ物。新一覧の上に開く（z-90）。モバイルの下部バー（85）が保存バーに被るため、関連案件パネルと読む面（80）より上に置く（F3 で測った）。
     一覧の「編集」と「新規」のリンクを横取りしてシートで開く。Ctrl、Cmd、Shift、中ボタンのクリックは今のまま新しいタブで開く（決定 6）。
     フォームの JS は開くときに読む（llLoadAssets）。 --}}
<div x-data="{
         isOpen: @js($target !== null),
         loading: false,
         sheetW: null,
         dragging: false,
         nowW: 0,
         _inertObserver: null,
         assets: null,
         llLoadAssets() {
             if (this.assets) { return this.assets; }
             if (window.FilePond && window.EasyMDE) { this.assets = Promise.resolve(); return this.assets; }
             const css = [@js(\Illuminate\Support\Facades\Vite::asset('resources/sass/ledgerEdit.scss')), @js(\Illuminate\Support\Facades\Vite::asset('resources/css/ledger-form-v2.css'))];
             css.forEach((href) => { const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = href; document.head.appendChild(l); });
             this.assets = import(@js(\Illuminate\Support\Facades\Vite::asset('resources/js/ledgerEdit.js')));
             return this.assets;
         },
         async openSheet(spec) {
             this.isOpen = true; this.loading = true;
             await this.llLoadAssets();
             await $wire.openSheet(spec);
             this.llRestoreWidth();
             this.loading = false;
             this.$nextTick(() => this.llFocusIn());
         },
         // 開いたら、シートの中の最初の入力欄へフォーカスを移す（なければシート自身）。背面は inert で、フォーカスが体（body）へ落ちるのを防ぐ（#532）。
         llFocusIn() {
             const sheet = this.$refs.sheet;
             const first = [...sheet.querySelectorAll('[data-ll-form] input:not([type=hidden]):not([type=file]):not([disabled]), [data-ll-form] select:not([disabled]), [data-ll-form] textarea:not([disabled])')].find((el) => el.offsetParent !== null);
             (first ?? sheet).focus({ preventScroll: true });
         },
         // Tab をシートの中で一巡させる。背面の inert は兄弟だけに付くので、最後の要素から Tab を続けると裏のヘッダーへ出る（#589）。
         llTrap(e) {
             const sheet = this.$refs.sheet;
             if (document.activeElement?.closest('dialog')) { return; }
             const els = [...sheet.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]')]
                 .filter((el) => ! el.disabled && el.tabIndex >= 0 && (el.offsetWidth > 0 || el.offsetHeight > 0) && getComputedStyle(el).visibility !== 'hidden' && ! el.closest('[inert], dialog:not([open])'));
             if (! els.length) { e.preventDefault(); sheet.focus(); return; }
             const first = els[0], last = els[els.length - 1], a = document.activeElement;
             if (e.shiftKey && (a === first || a === sheet)) { e.preventDefault(); last.focus(); }
             else if (! e.shiftKey && a === last) { e.preventDefault(); first.focus(); }
         },
         // 閉じたら、開いたリンクへフォーカスを戻す（覚える場所と、差し替わったリンクの探し方は ledgerFormSheet.js。#532）。
         llFocusBack() { window.llFormSheet.takeOpener(document)?.focus({ preventScroll: true }); },
         // 幅の変更（#530 F8 S7）。判定は ledgerFormSheet.js の純関数。保存はこの端末のローカル保存だけで、サーバへは送らない。
         // 保存できない環境（読み書きの例外）では、保存せずに動く。狭い幅（1023px 以下）は全画面のままで変えない。
         llStore() { try { return window.localStorage; } catch (e) { return null; } },
         llResizable() { return window.llFormSheet.isResizable(window.innerWidth); },
         llWidthKey() { const d = this.$refs.sheet?.dataset ?? {}; return window.llFormSheet.widthKey(this.$wire.tenantId, d.llUser, d.llDefine); },
         llRestoreWidth() { this.sheetW = window.llFormSheet.loadWidth(this.llStore(), window.innerWidth, this.llWidthKey()); },
         llCurrentWidth() { return this.sheetW ?? this.$refs.sheet.offsetWidth; },
         llSetWidth(w, persist) {
             if (w === null) { return; }
             this.sheetW = w; this.nowW = w;
             if (persist) { window.llFormSheet.saveWidth(this.llStore(), w, this.llWidthKey()); }
         },
         llResetWidth() { this.sheetW = null; window.llFormSheet.saveWidth(this.llStore(), null, this.llWidthKey()); this.$nextTick(() => { this.nowW = this.$refs.sheet.offsetWidth }); },
         llDragStart(e) {
             if (! this.llResizable() || e.button !== 0) { return; }
             e.preventDefault();
             e.currentTarget.focus();
             e.currentTarget.setPointerCapture(e.pointerId);
             this.dragging = true;
         },
         llDragMove(e) { if (this.dragging) { this.llSetWidth(window.llFormSheet.dragWidth(e.clientX, window.innerWidth), false); } },
         llDragEnd(e) {
             if (! this.dragging) { return; }
             this.dragging = false;
             if (e.currentTarget.hasPointerCapture?.(e.pointerId)) { e.currentTarget.releasePointerCapture(e.pointerId); }
             if (this.sheetW !== null) { window.llFormSheet.saveWidth(this.llStore(), this.sheetW, this.llWidthKey()); }
         },
         llKey(e) {
             if (! this.llResizable()) { return; }
             const w = window.llFormSheet.keyWidth({ key: e.key, shiftKey: e.shiftKey, current: this.llCurrentWidth(), viewport: window.innerWidth });
             if (w === null) { return; }
             e.preventDefault(); e.stopPropagation();
             this.llSetWidth(w, true);
         },
         // 窓の幅が変わったとき、最大を超えた幅は最大に収める。
         llOnResize() { if (this.sheetW !== null) { this.sheetW = window.llFormSheet.clampWidth(this.sheetW, window.innerWidth) ?? this.sheetW; } },
         // 閉じたあと、離れるアニメーションが終わらずに殻だけが残ることがある（Safari。「全画面で開く」で新しいタブが前に出ると、
         // 裏のタブでは transitionend が届かない）。閉じていれば、少し待って、またタブが戻ったときに、直接隠す（#530）。
         llHideIfClosed() { if (! this.isOpen) { [this.$refs.sheet, this.$refs.backdrop].forEach((el) => { if (el) { el.style.setProperty('display', 'none'); } }); } },
         closeSheet() { this.isOpen = false; $wire.closeSheet(); setTimeout(() => this.llHideIfClosed(), 600); },
         // 閉じる操作（背景、Esc、見出しの「✕」）は、直接閉じず、シートの中のフォームの tryLeave() に任せる（#530 F8 S1）。
         // フォームがまだ無い（読み込み中）ときだけ、ここで閉じる。フォームが確認を通った末に、ll-form-sheet-leave を送る。
         requestClose() {
             if (document.querySelector('[data-ll-form-sheet] [data-ll-form]')) { window.dispatchEvent(new CustomEvent('ll-form-sheet-close')); } else { this.closeSheet(); }
         },
         // Esc でシートを閉じてよいか。シートの中のモーダルか目次のシートが開いている間は、そちらを先に閉じる。
         escapable() {
             if (document.querySelector('dialog[open], .modal-open')) { return false; }
             // シートの中の確認（削除など）が開いている間は、その確認の Esc に任せる。閉じる前の確認は、tryLeave が確認を閉じる。シートごとは閉じない。
             if ([...document.querySelectorAll('[data-ll-form-sheet] [role=alertdialog]:not([data-ll-form-leave])')].some((el) => el.offsetParent !== null)) { return false; }
             return ! [...document.querySelectorAll('[data-ll-form-tocsheet]')].some((el) => el.offsetParent !== null);
         },
         intercept(e) {
             const a = e.target.closest('a[href]');
             if (! a || a.hasAttribute('data-ll-no-sheet')) { return; }
             // data-ll-no-sheet: 詳細画面の「編集する」など、今までどおり全画面で開くリンク（#668）。
             // 判定は ledgerFormSheet.js の sheetSpec。シートの中のリンク、target 付き（全画面で開くの新しいタブ）、修飾キー、別テナントは対象外。
             const spec = window.llFormSheet.sheetSpec({
                 defaultPrevented: e.defaultPrevented, button: e.button, ctrlKey: e.ctrlKey, metaKey: e.metaKey, shiftKey: e.shiftKey, altKey: e.altKey,
                 linkTarget: a.getAttribute('target') ?? '', inSheet: !! a.closest('[data-ll-form-sheet]'),
                 pathname: new URL(a.href, location.href).pathname, tenantId: this.$wire.tenantId,
             });
             if (! spec) { return; }
             e.preventDefault();
             window.llFormSheet.rememberOpener(a);
             this.openSheet(spec);
         },
         // 背面の一覧を操作できなくする（inert）。ホストの兄弟だけに付け、閉じるとき、消えるときに必ず外す。
         // 一覧の Livewire の描き直しで inert が外れるため、開いている間は変化を見て付け直す。
         llSyncInert() {
             const f = window.llFormSheet;
             f.setInert(f.backgroundTargets(this.$root), this.isOpen);
             if (this.isOpen && ! this._inertObserver && this.$root.parentElement) {
                 this._inertObserver = new MutationObserver(() => { if (this.isOpen) { f.setInert(f.backgroundTargets(this.$root), true) } });
                 this._inertObserver.observe(this.$root.parentElement, { childList: true });
                 this._inertObserver.observe(this.$root.parentElement, { attributes: true, attributeFilter: ['inert'], subtree: true });
             } else if (! this.isOpen && this._inertObserver) {
                 this._inertObserver.disconnect(); this._inertObserver = null;
             }
         },
         destroy() { this._inertObserver?.disconnect(); this._inertObserver = null; window.llFormSheet.setInert(window.llFormSheet.backgroundTargets(this.$root), false); },
     }"
     x-init="llRestoreWidth(); if (isOpen) { llLoadAssets() }; $watch('$wire.sheet', (v) => { if (v === null) { isOpen = false } }); $watch('isOpen', (open) => { llSyncInert(); if (! open) { $nextTick(() => llFocusBack()) } }); llSyncInert()"
     @click.window="intercept($event)"
     @resize.window="llOnResize()"
     @visibilitychange.document="llHideIfClosed()"
     @ll-form-sheet-leave.window="closeSheet()"
     x-effect="$store.layers.sync('form-sheet', isOpen, () => { if (escapable()) { requestClose() } })"
     data-ll-form-sheet-host>

    {{-- 背景（z-90。シートと同じ値で、DOM の順でシートが上）。押すと閉じる。 --}}
    <div class="fixed inset-0 z-[90] bg-black/40" x-ref="backdrop" x-show="isOpen" x-cloak @click="requestClose()" data-ll-form-sheet-backdrop></div>

    <aside class="fixed inset-y-0 right-0 z-[90] focus:outline-none w-full border-l border-base-300 bg-base-200 shadow-[-16px_0_40px_-8px_rgba(0,0,0,0.45)] lg:w-[var(--ll-sheet-w,min(54rem,64%))]"
           x-ref="sheet" data-ll-user="{{ auth()->id() }}" data-ll-define="{{ $target['define_id'] ?? '' }}" :style="sheetW !== null ? '--ll-sheet-w:' + sheetW + 'px' : ''" :class="dragging ? 'select-none' : ''"
           @keydown.tab="llTrap($event)" x-show="isOpen" x-cloak role="dialog" aria-modal="true" aria-label="{{ __('ledger.form_v2.sheet_label') }}" aria-labelledby="ll-sheet-title" tabindex="-1" data-ll-form-sheet
           x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-slide-from-right" x-transition:enter-end="ll-anim-slide-to"
           x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-slide-to" x-transition:leave-end="ll-anim-slide-from-right">
        {{-- 幅を変える縁（広い画面だけ）。ドラッグ中はポインタを縁に固定するので、背面（inert）の一覧は反応しない。 --}}
        <div class="group absolute inset-y-0 left-0 z-10 hidden w-3 -translate-x-1/2 cursor-col-resize touch-none items-center justify-center focus:outline-none lg:flex"
             role="separator" aria-orientation="vertical" tabindex="0"
             aria-label="{{ __('ledger.form_v2.sheet_resize') }}" title="{{ __('ledger.form_v2.sheet_resize') }}"
             :aria-valuenow="nowW" :aria-valuemin="window.llFormSheet.widthBounds(window.innerWidth)?.min" :aria-valuemax="window.llFormSheet.widthBounds(window.innerWidth)?.max"
             @pointerdown="llDragStart($event)" @pointermove="llDragMove($event)" @pointerup="llDragEnd($event)" @pointercancel="llDragEnd($event)"
             @keydown="llKey($event)" @dblclick="llResetWidth()" @focus="nowW = llCurrentWidth()"
             data-ll-form-sheet-resize>
            <span class="h-10 w-1 rounded-full bg-base-content/20 transition-colors group-hover:bg-primary group-focus-visible:bg-primary" :class="dragging ? '!bg-primary' : ''"></span>
        </div>
        <div class="space-y-3 p-6" x-show="loading" data-ll-form-sheet-skeleton>
            <div class="skeleton h-8 w-1/2"></div>
            <div class="skeleton h-40 w-full"></div>
            <div class="skeleton h-40 w-full"></div>
        </div>
        @if ($target)
            <div class="h-full" x-show="! loading">
                @if ($target['mode'] === 'edit')
                    <livewire:ledger.v2.form-edit :ledger-id="$target['id']" :in-sheet="true" :expected-tenant-id="$tenantId" :key="'ll-form-sheet-edit-'.$target['id']" />
                @else
                    <livewire:ledger.v2.form-create :ledger-define-id="$target['id']" :in-sheet="true" :expected-tenant-id="$tenantId" :key="'ll-form-sheet-create-'.$target['id'].'-'.$formEpoch" />
                @endif
            </div>
        @endif
    </aside>

    @if ($openedOnLoad)
        @push('stylesheets')
            @vite(['resources/sass/ledgerEdit.scss', 'resources/css/ledger-form-v2.css'])
        @endpush
        @push('scripts')
            @vite(['resources/js/ledgerEdit.js'])
        @endpush
    @endif
</div>
