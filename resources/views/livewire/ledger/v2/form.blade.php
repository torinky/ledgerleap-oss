{{-- 台帳フォーム再設計の新しいフォーム（F3 の試作を F4 で土台に移した）。単独画面とシート（新一覧の上）で共有する。
     目的は実 DOM でしか測れない重なり、sticky、dvh、往復の重さを測ること。見た目の細部はモック v1.4 に従い F5 で作る。
     保存、検証、添付、担当者の選択は継承元（CreateColumn / ModifyColumn）の処理と部品をそのまま使う。
     値は項目を離れたときに送る（wireModelFor()、F3 の §8.1）。日付、長文、添付は既存の部品のまま。
     TODO(#526-F5): 項目の部品へ置き換える。 --}}
@php
    $requiredIds = collect($ledgerDefineRecord->column_define)
        ->filter(fn ($c) => $c->required && ! $c->isHidden())
        ->pluck('id')->all();
    $isFilled = function ($value): bool {
        if (is_array($value)) {
            return count(array_filter($value, fn ($v) => $v !== null && $v !== '')) > 0;
        }

        return trim((string) $value) !== '';
    };
    $filledRequired = collect($requiredIds)->filter(fn ($id) => $isFilled($content[$id] ?? ''))->count();
    $sections = $groupedColumns->map(function ($columns, $name) use ($isFilled, $content, $errorsByGroup) {
        $required = $columns->filter(fn ($c) => $c->required);

        return [
            'ids' => $columns->pluck('id')->values()->all(),
            'req' => $columns->filter(fn ($c) => $c->required)->pluck('id')->values()->all(),
            'name' => $name,
            'left' => $required->reject(fn ($c) => $isFilled($content[$c->id] ?? ''))->count(),
            'errors' => $errorsByGroup[$name] ?? 0,
        ];
    })->values();
    $status = $ledgerRecord?->status;
    $workflow = (bool) $ledgerDefineRecord->workflow_enabled;
    // ローカル下書き（#527 の段階 5）。鍵は テナント、利用者、作成か編集か、台帳定義か記録の ID。添付の列は残さない。
    $draftConfig = [
        'tenantId' => (string) $tenantId,
        'userId' => (string) Auth::id(),
        'mode' => $mode,
        'targetId' => (string) ($mode === 'edit' ? $ledgerId : $ledgerDefineId),
        'baseLatestDiffId' => $ledgerRecord?->latest_diff_id !== null ? (int) $ledgerRecord->latest_diff_id : null,
        'fileColumnIds' => collect($ledgerDefineRecord->column_define)->where('type', 'files')->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        'names' => collect($ledgerDefineRecord->column_define)->mapWithKeys(fn ($c) => [(string) $c->id => $c->name])->all(),
        'level' => $ledgerDefineRecord->confidentiality_level ?? null,
        // 通信が届かなかったときのトースト（PM-H15）。アイコンは Mary と同じ HTML。
        'netFail' => [
            'title' => __('ledger.form_v2.net_failed_kept'),
            'icon' => \Illuminate\Support\Facades\Blade::render("<x-mary-icon class='w-7 h-7' name='o-x-circle' />"),
        ],
    ];
@endphp

<div class="ll-shell ll-form relative w-full overflow-hidden bg-base-200 {{ $mode === 'preview' ? 'border-4 border-dashed border-info' : '' }}"
     @if ($mode === 'preview') style="--ll-topbar-h: calc(max(var(--ll-hit, 2rem), 2rem) + 1rem)" @endif
     @keydown.ctrl.enter.window="shortcutSave($event)" @keydown.meta.enter.window="shortcutSave($event)"
     data-density="{{ $density }}" data-text="{{ $textSize }}"
     data-ll-form="{{ $mode }}" data-in-sheet="{{ $inSheet ? '1' : '0' }}" :data-kbd="kbd ? '1' : null" @ll-form-sheet-close.window="{{ $inSheet ? 'tryLeave()' : 'void 0' }}" @ll-files-names.window="if ($event.detail.component === $wire.id) { fileNames[$event.detail.column] = $event.detail.names; ldSchedule(); }" @ll-attachments-saved.window="if ($event.detail.formId === $wire.id) ldSaved()" @ll-files-uploading.window="if ($event.detail.component === $wire.id) { uploading[$event.detail.column] = $event.detail.count; $wire.$set('uploadingCount', uploadingTotal(), false) }"
     x-data="Object.assign(validationErrorNavigator(), llFormLocalDraftData(@js($draftConfig)), {
         mode: @js($mode), current: 0, tocOpen: false, focusCol: null,
         // 参考画像の補助ペイン（F7）。切り替えは画面（Alpine）だけで閉じ、サーバへ往復しない。画像の無い項目へ移っても直前の画像を残す。
         refIds: @js(array_column($referenceItems, 'columnId')), refShown: null,
         refPick(id) { id = Number(id); if (this.refIds.includes(id)) { if (this.refShown !== id) { this.refPage = 1; } this.refShown = id; } },
         // 狭い幅（900px 以下、補助ペインが畳まれる幅と同じ。入れ物の幅で決める）では、画面を上下に分けて上に画像を出す。広い幅ではビューアを開く。
         refItems: @js($referenceItems), refNarrow: false, refSplitOpen: false, refSplitH: 34, refPage: 1,
         refSplitActive() { return this.refNarrow && this.refSplitOpen && this.refShown !== null; },
         refCur() { return this.refItems.find((i) => i.columnId === this.refShown) ?? null; },
         refTotal() { const i = this.refCur(); return i && i.kind === 'pdf' ? i.pageUrls.length : 1; },
         refSrc() { const i = this.refCur(); if (! i) { return ''; } if (i.kind === 'pdf') { return i.pageUrls[this.refPage - 1] ?? ''; } return i.kind === 'image' ? i.fullUrl : i.thumbUrl; },
         refStep(d) { this.refPage = Math.min(this.refTotal(), Math.max(1, this.refPage + d)); },
         refViewer(id, page) { window.dispatchEvent(new CustomEvent('ll-ref-open', { detail: { columnId: Number(id), page: page ?? 1 } })); },
         refOpen(id, el) {
             this.refPick(id);
             if (! this.refNarrow) { this.refViewer(id, 1); return; }
             this.refSplitOpen = true;
             this.$nextTick(() => el?.scrollIntoView({ block: 'nearest' }));
         },
         secIds: @js($sections->pluck('ids')->all()), secOpen: @js($sections->map(fn () => true)->all()), openMode: 'all', leaveOpen: false,
         secReq: @js($sections->pluck('req')->all()),
         submitted: false, celebrate: false,
         errKeys() { return Object.keys(this.$wire.validationErrors || {}).map((k) => Number(k.replace('content.', ''))); },
         // 区切りの「エラー n」は、入力のある項目の誤り（形式、範囲）だけ数える。空の必須は「あと n」が示すので、重ねて数えない。
         secErrors(i) { const k = this.errKeys(); return this.secIds[i].filter((id) => k.includes(id) && this.filled(id)).length; },
         allDone() { return this.reqTotal() > 0 && this.reqDone() === this.reqTotal(); },
         secLeft(i) { return this.secReq[i].filter((id) => ! this.filled(id)).length; },
         reqTotal() { return this.secReq.reduce((a, r) => a + r.length, 0); },
         reqDone() { return this.secReq.reduce((a, r) => a + r.filter((id) => this.filled(id)).length, 0); },
         secChanged(i) { return this.secIds[i].filter((id) => this.changed(id)).length; },
         changedTotal() { return this.secIds.reduce((a, _, i) => a + this.secChanged(i), 0); },
         anyChanged() { return this.secIds.some((_, i) => this.secChanged(i) > 0); },
         setOpenMode(m) {
             this.openMode = m;
             this.secOpen = this.secOpen.map((_, i) => m === 'all' ? true : (m === 'here' ? i === this.current : false));
         },
         toggleSec(i) { this.secOpen[i] = ! this.secOpen[i]; this.openMode = ''; },
         openSecOf(colId) {
             const i = this.secIds.findIndex((ids) => ids.includes(Number(colId)));
             if (i >= 0) { this.secOpen[i] = true; this.openMode = ''; }
         },
         // エラーを前後へたどるときの対象。validationErrorNavigator は旧の .validation-error-highlight を探すが v2 には無いので、
         // エラーのある項目を $wire.validationErrors から数え、上から順に並べる（#526 F5）。
         updateErrorList() {
             this.errorFields = Object.keys(this.$wire.validationErrors || {})
                 .map((key) => 'field-' + key.replace('.', '-'))
                 .filter((id) => document.getElementById(id))
                 .sort((a, b) => document.getElementById(a).getBoundingClientRect().top - document.getElementById(b).getBoundingClientRect().top);
         },
         leave() {
             if ({{ $inSheet ? 'true' : 'false' }}) { this.$dispatch('ll-form-sheet-leave'); return; }
             // 編集は、出発点（?from=）の画面へ戻る。履歴には頼らない。作成は今までどおり。
             @if (($returnUrl ?? null)) location.href = @js($returnUrl); return; @endif
             if (history.length > 1) { history.back(); } else { location.href = @js(\App\Support\LedgerListUrl::index((string) $tenantId)); }
         },
         isMac() { return /Mac|iPhone|iPad/.test(navigator.platform || ''); },
         shortcutLabel() { return this.isMac() ? '⌘↵' : 'Ctrl+Enter'; },
         shortcutKeys() { return this.isMac() ? 'Meta+Enter' : 'Control+Enter'; },
         shortcutSr() { return this.isMac() ? 'Command+Enter' : 'Ctrl+Enter'; },
         // Ctrl+Enter（Mac は ⌘+Enter）で、保存の入口（主ボタン）を押す。確認が開いていれば、確定を押す（PM-L06）。
         shortcutSave(e) {
             // 押しっぱなしの繰り返しは無視する。確認を開いた直後に、読まずに確定へ進ませない。
             if (e.isComposing || e.repeat) { return; }
             // 取り下げの確認が開いている間は、その確認を優先する（保存の確認を重ねない）。
             if (document.querySelector('[data-ll-pending-cancel-modal][open]')) { return; }
             if (this.$wire.confirmingEdit) {
                 const ok = document.querySelector('[data-ll-confirm-submit]');
                 if (ok && ! ok.disabled) { e.preventDefault(); ok.click(); }
                 return;
             }
             if (this.leaveOpen || this.deleteOpen || this.tocOpen || this.moreOpen || this.$wire.showEditConflict || this.$wire.showImportConfirm) { return; }
             const b = [...this.$root.querySelectorAll('[data-ll-save-primary]')].find((x) => x.offsetParent !== null && ! x.disabled);
             if (b) { e.preventDefault(); this.submitted = true; b.click(); }
         },
         // 閉じる操作はすべてここを通る。判定は ledgerFormLeave.js（確認が開いていれば閉じるだけ。未保存かアップロード中なら確認。それ以外は閉じる）。
         tryLeave() {
             const a = window.llLeaveAction({ changed: this.anyChanged(), dirty: this.ldDirty(), uploading: this.uploadingTotal(), confirmOpen: this.leaveOpen });
             if (a === 'dismiss') { this.leaveOpen = false; } else if (a === 'confirm') { this.leaveOpen = true; } else { this.leave(); }
         },
         // シートでは、確認の Esc もホストの Esc が ll-form-sheet-close で送り、ここ（tryLeave）が閉じる。確認自身の Esc の処理を持つと、開いた直後に閉じてしまう。
         // 確認を開いたら、最初のフォーカスは壊さない側（編集を続ける）へ置く。
         focusLeaveStay() { this.$nextTick(() => this.$root.querySelector('[data-ll-leave-stay]')?.focus()); },
         norm(v) { return Array.isArray(v) ? v.filter((x) => x !== null && x !== '').map(String) : (v == null ? '' : String(v)).trim(); },
         filled(id) { const v = this.norm(this.$wire.content[id]); return Array.isArray(v) ? v.length > 0 : v !== ''; },
         changed(id) { return this.mode === 'edit' && JSON.stringify(this.norm(this.$wire.content[id])) !== JSON.stringify(this.norm(this.initial[id])); },
         validationSummaryOpen: true, validationErrorCount: 0,
         // アップロード中の件数（添付の列ごと。ledgerFormFiles.js が ll-files-uploading で知らせる）。送っている間は保存できない（F6 のインターロック）。
         uploading: {},
         // 狭い幅の下部バー: 「⋯」のシートの開閉と、キーボードが出ているか（出ている間は下部バーを畳む）。
         moreOpen: false, kbd: false, deleteOpen: false,
         // 下部バーの収まり方。data-fit の段（狭い幅も広い幅も 0 から 4）を、入れ物の幅と中身から sbFitRun が決める。
         // 狭い幅: 1 目次の数字を外す、2 主ボタンのアイコンを外す、3 変更のバッジを外す（600px 未満だけ）、4 間隔を詰める（現場厚手など押す対象が最大の段）。
         // 広い幅: 1 続けて作成、2 削除、3 閉じる、4 副操作を「⋯」のシートへ送る。sbWide は、広い幅の下部バーが出ているか。
         sbFit: { narrow: 0, wide: 0 }, sbWide: false, sbRank: { cont: 1, del: 2, close: 3, sec: 4 },
         sheetHas(k) { return k === 'link' || ! this.sbWide || this.sbFit.wide >= this.sbRank[k]; },
         mustTitle() { return @js(__('ledger.form_v2.indicator_must_title')).replace(':done', this.reqDone()).replace(':total', this.reqTotal()); },
         sbFitRun() {
             this.sbWide = this.$root.clientWidth > 900;
             // 段を上げながら、バーの内側の左右からはみ出す子が無くなる最初の段を採る。隠れているバー（幅が 0）は触らない。
             const run = (bar, max) => {
                 if (! bar || bar.getClientRects().length === 0) { return 0; }
                 const cs = getComputedStyle(bar);
                 for (let lv = 0; lv <= max; lv++) {
                     bar.dataset.fit = String(lv);
                     const b = bar.getBoundingClientRect();
                     const left = b.left + parseFloat(cs.paddingLeft) - .5;
                     const right = b.right - parseFloat(cs.paddingRight) + .5;
                     const over = [...bar.children].some((c) => { const r = c.getBoundingClientRect(); return r.width > 0 && (r.right > right || r.left < left); });
                     if (! over) { return lv; }
                 }
                 return max;
             };
             this.sbFit.narrow = run(this.$root.querySelector('.ll-savebar-narrow'), 4);
             this.sbFit.wide = run(this.$root.querySelector('.ll-savebar-wide'), 4);
         },
         // getter にしない。Object.assign が getter を呼んで、その時の値（0）を固定してしまう。
         uploadingTotal() { return Object.values(this.uploading).reduce((sum, n) => sum + n, 0); },
         destroy() {
             // Object.assign で、validationErrorNavigator の destroy を上書きしているので、呼び直す。
             validationErrorNavigator().destroy.call(this);
             clearTimeout(this._kbdTimer);
             this._refRo?.disconnect();
             this._sbRo?.disconnect();
             this._sbMo?.disconnect();
             this._moreBack?.destroy();
             this.ldDestroy();
             if (window.visualViewport && this._kbdUpdate) { window.visualViewport.removeEventListener('resize', this._kbdUpdate); }
             this.$root?.removeEventListener('focusout', this._kbdFocusout);
         },
         init() {
             // 前のフォームが残した、固定したエラー一覧の高さを戻す（validation-summary が測り直す）。
             document.documentElement.style.removeProperty('--ll-sticky-top');
             // 保存バーの実際の高さ。ボタンが増えて段が増えても、内容の下の余白が追いつく。ledger-form-v2.css の --ll-savebar-live。
             document.documentElement.style.removeProperty('--ll-savebar-live');
             // 広い幅と狭い幅で別の下部バーを持つ。見えている方の高さを採る（隠れている方は 0）。
             const bars = [...this.$root.querySelectorAll('[data-ll-form-savebar]')];
             if (bars.length) {
                 const ro = new ResizeObserver(() => document.documentElement.style.setProperty('--ll-savebar-live', Math.max(...bars.map((b) => b.offsetHeight)) + 'px'));
                 bars.forEach((b) => ro.observe(b));
             }
             // キーボードが出ている間は、狭い幅の下部バーを畳んで入力の面積を取る（iOS は resize を起こさないので visualViewport で見る）。
             if (window.visualViewport) {
                 // 解除できるよう、関数を持っておく（visualViewport は画面と同じ寿命で、シートを開くたびにリスナーが残らないように）。
                 this._kbdUpdate = () => { this.kbd = window.llKeyboardOpen({ innerHeight: window.innerHeight, viewportHeight: window.visualViewport.height, scale: window.visualViewport.scale, activeElement: document.activeElement }); };
                 this._kbdFocusout = () => { clearTimeout(this._kbdTimer); this._kbdTimer = setTimeout(this._kbdUpdate, 150); };
                 window.visualViewport.addEventListener('resize', this._kbdUpdate);
                 this.$root.addEventListener('focusout', this._kbdFocusout);
             }
             // 「⋯」のシート: 開いたら最初の操作へ、閉じたら「⋯」へフォーカスを移す。
             const shown = (list) => [...list].find((b) => b.offsetParent !== null && ! b.disabled);
             // 戻る操作で「⋯」だけを閉じる（#532）。履歴は「⋯」を開いたときだけ 1 件積む。
             this._moreBack = window.llMoreBack.create(window, () => { this.moreOpen = false; });
             this.$watch('moreOpen', (open) => { if (open) { this._moreBack.opened(); } else { this._moreBack.closed(); } });
             this.$watch('moreOpen', (open) => this.$nextTick(() => {
                 const target = open ? shown(this.$root.querySelectorAll('[data-ll-form-moresheet] li button')) : shown(this.$root.querySelectorAll('[data-ll-form-more-open]'));
                 target?.focus();
             }));
             // 下部バーの収まり: 入れ物の幅、表示 5 段と文字の大きさ、バーの中身（数字や出し入れ）が変わるたびに測り直す。
             const fit = () => this.sbFitRun();
             this._sbRo = new ResizeObserver(fit);
             this._sbRo.observe(this.$root);
             this._sbMo = new MutationObserver(fit);
             this._sbMo.observe(this.$root, { attributes: true, attributeFilter: ['data-density', 'data-text'] });
             this.$watch(() => [this.reqDone(), this.reqTotal(), this.errKeys().length, this.validationErrorCount, this.validationSummaryOpen, this.submitted, (this.initial ? this.changedTotal() : 0), this.uploadingTotal(), this.localSavedAt, this.current].join(','), () => this.$nextTick(fit));
             document.fonts?.ready.then(fit);
             this.$nextTick(fit);
             // 参考画像の分割を出す幅。CSS の @container llform (max-width: 900px) と同じ境界で、入れ物の幅を見る。
             if (this.refIds.length) {
                 const measureNarrow = () => { this.refNarrow = this.$root.clientWidth <= 900; };
                 measureNarrow();
                 this._refRo = new ResizeObserver(measureNarrow);
                 this._refRo.observe(this.$root);
             }
             // 変更の判定に使う、開いたときの値。x-data に焼き込むと、値が変わるたびに x-data の属性が変わって
             // Alpine が部品を作り直し、保存を試みたかや区切りの開き方がリセットされる（#526 F5）。init で 1 度だけ拾う。
             this.initial = JSON.parse(JSON.stringify(this.$wire.content || {}));
             this.ldInit();
             // エラーをたどる処理の受け口（scroll-to-error、navigate-error）を受け取る。
             // Object.assign でこの init が validationErrorNavigator の init を上書きするので、ここで呼び直す（#526 F5）。
             validationErrorNavigator().init.call(this);
             // 目次の今の区切り。スクロールの面の上端に近い区切りを今とする。
             const root = this.$refs.scroll;
             const io = new IntersectionObserver((entries) => {
                 entries.forEach((e) => { if (e.isIntersecting) { this.current = Number(e.target.dataset.llSec); } });
             }, { root, rootMargin: '0px 0px -70% 0px' });
             root.querySelectorAll('[data-ll-sec]').forEach((el) => io.observe(el));
             // 保存を試みた後に、エラーのある区切りを自動で開く。
             // 誤りが全部直ったら一覧を畳むのは、一覧自身の x-show（errorCount > 0）が受ける。ここで submitted を false に戻すと、
             // 項目を 1 つ直した往復の途中でエラーが空に見えたときに一覧が消える（#526 F5）。
             // フォーカスは一覧へ移す（2026-10-12 の決定。GOV.UK と NHS のガイダンス）。一覧の中の項目へ飛ぶ操作は残る。
             this.$watch(() => this.errKeys().join(','), (keys) => {
                 const ids = keys.split(',').filter(Boolean);
                 if (ids.length === 0 || ! this.submitted) { return; }
                 ids.forEach((id) => this.openSecOf(id));
             });
             // 入力済みになった必須の項目の棒が満ちる。必須がすべてそろった瞬間に、保存バーを短く強調する。
             this.$watch(() => this.secIds.flat().map((id) => (this.filled(id) ? 1 : 0)).join(''), (now, before) => {
                 if (before === undefined) { return; }
                 const flat = this.secIds.flat();
                 flat.forEach((id, k) => {
                     if (now[k] === '1' && before[k] === '0') {
                         const bar = root.querySelector(`[data-ll-req-id='${id}']`);
                         if (bar) { bar.classList.add('ll-just-done'); setTimeout(() => bar.classList.remove('ll-just-done'), 400); }
                     }
                 });
             });
             this.$watch(() => this.allDone(), (v, was) => {
                 if (v && ! was) { this.celebrate = true; setTimeout(() => { this.celebrate = false; }, 1000); }
             });
             // 最初の入力欄へフォーカスを移す（日付は、フォーカスでカレンダーが開くので除く）。マウスのある環境の単独画面だけ（モバイルとシートでは移さない。F5 の決定）。
             if ({{ $inSheet ? 'false' : 'true' }} && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
                 this.$nextTick(() => root.querySelector('[data-ll-field]:not([data-ll-type=YMD]):not([data-ll-type=YMDHM]):not([data-ll-type=files]) input:not([readonly]):not([type=radio]):not([type=checkbox]):not([type=hidden])')?.focus({ preventScroll: true }));
             }
         },
         goSection(i) {
             this.tocOpen = false;
             if (this.openMode === 'here') { this.setOpenMode('none'); this.openMode = 'here'; }
             this.secOpen[i] = true;
             this.$refs.scroll.querySelector(`[data-ll-sec='${i}']`)?.scrollIntoView({ block: 'start' });
         },
     })"
     @validation-summary-status.window="validationSummaryOpen = $event.detail.open; validationErrorCount = $event.detail.errorCount;">

    {{-- 保存中の全面の読み込み表示（Tier 1。編集画面も同じ）。 --}}
    <x-element.loading-overlay tier="1" target="saveDirectly,saveDraft,saveChanges,requestInspection,store" :delay="false" />

    {{-- 上部バー（単独画面）かシートの見出し（z-60）。シートでは状態を見出しだけに出す（決定 17）。 --}}
    @if ($mode === 'preview')
        @include('livewire.ledger-define.v2.preview-band')
    @elseif ($inSheet)
        <header class="ll-glass absolute inset-x-0 top-0 z-[60] flex items-center gap-2 border-b border-base-300 px-3"
                style="height: var(--ll-topbar-h)" data-ll-form-sheet-head>
            {{-- 狭い幅（1023px 以下。シートは全画面）は、見出しの左に「✕」だけを置く（#530 F8 S4、計画 §2-2。「←」は足さない）。広い幅は右に置く。どれも tryLeave の確認を通る。 --}}
            <button type="button" class="btn btn-ghost btn-sm btn-square -ml-1 shrink-0 ll-tap-secondary lg:hidden" data-ll-form-close-narrow
                    @click="tryLeave()" aria-label="{{ __('ledger.form_v2.close') }}">
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
            <x-mary-icon :name="$mode === 'edit' ? 'o-pencil-square' : 'o-plus'" class="h-5 w-5 shrink-0" />
            <h2 id="ll-sheet-title" class="min-w-0 truncate font-bold" style="font-size: 1.25rem">{{ $ledgerDefineRecord->title }}</h2>
            @if ($status)
                <span class="badge ll-tag badge-soft badge-sm {{ $status->colorClass() }}">{{ $status->label() }}</span>
            @endif
            <span class="flex-1" data-gap-ok="全画面と閉じるは見出しの右端"></span>
            {{-- 幅 600px 未満では、題を残すため「全画面で開く」の文字を畳む（F3 で測ると題が幅 0 になった）。「試作」の札は、F3 の名残りなので外した（#532）。 --}}
            {{-- 新しいタブで開く（§2-7）。押したら、入力途中の値を下書きへ今すぐ書き（何も変えていなければ書かない）、元のタブのシートは確認なしで閉じる。リンクの既定の動作は止めない。幅の広いシートだけに出す。 --}}
            <a class="btn btn-ghost btn-sm ll-tap-secondary hidden lg:inline-flex" data-ll-form-open-full target="_blank" rel="noopener"
               @click="if (ldDirty()) { ldWrite() } ; ldLeaving = true; $dispatch('ll-form-sheet-leave')" aria-label="{{ __('ledger.form_v2.open_full') }}"
               href="{{ $mode === 'edit'
                    ? route('ledger.edit', ['tenant' => $tenantId, 'ledgerId' => $ledgerId])
                    : route('ledger.create', ['tenant' => $tenantId, 'ledgerDefineId' => $ledgerDefineId]) }}">
                <x-mary-icon name="o-arrows-pointing-out" class="h-4 w-4" /><span class="hidden @[600px]:inline">{{ __('ledger.form_v2.open_full') }}</span>
            </a>
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary hidden lg:inline-flex" data-ll-form-close
                    @click="tryLeave()" aria-label="{{ __('ledger.form_v2.close') }}">
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
        </header>
    @else
        <x-v2.topbar :nav="['listViewSettings' => true, 'formSettingsOnly' => true, 'navLedgerActive' => true]" />
        <x-v2.announcements :overlay="true" />
    @endif

    @if ($referenceItems !== [])
        @include('livewire.ledger.v2.partials.reference-split')
    @endif

    <div class="ll-form-scroll" x-ref="scroll" data-ll-form-scroll :style="refSplitActive() ? '--ll-split-h:' + refSplitH + '%' : null">
        {{-- ヘッダ（単独画面）。経路、題、機密区分、状態、版と最終更新、作成ガイド（決定 17）。 --}}
        @if ($mode === 'preview')
            @include('livewire.ledger-define.v2.preview-head')
        @elseif (! $inSheet)
            @include('livewire.ledger.v2.partials.header')
        @else
            {{-- シートの上部（#532 F10）。入力の中身に関わる 2 つだけを出す。機密区分のスタンプと、作成ガイド。
                 経路、版と最終更新、詳細画面へのリンクは出さない（一覧が見えている。版は保存前の確認が示す。「全画面で開く」で全部出る）。 --}}
            @if ($confidentiality || $ledgerDefineRecord->create_description)
                <div class="mx-auto max-w-[80rem] px-4 pt-3 @[900px]:px-6" data-ll-form-sheet-notes>
                    @if ($confidentiality)
                        <div class="flex flex-wrap items-center gap-1.5">
                            <x-ledger.confidentiality-stamp
                                :level="$confidentiality['level']"
                                :label="$confidentiality['label']"
                                :scopes="$confidentiality['scope_labels']"
                                :tenant-id="tenant('id')"
                                :source-type="$canEditConfidentiality ? ($confidentiality['source']['type'] ?? null) : null"
                                :source-name="$confidentiality['source']['name'] ?? null"
                                :source-id="$canEditConfidentiality ? ($confidentiality['source']['id'] ?? null) : null"
                                :source-path="$confidentiality['source_path'] ?? null"
                                :inherited="$confidentiality['inherited']" />
                        </div>
                    @endif
                    @include('livewire.ledger.v2.partials.guide', ['define' => $ledgerDefineRecord])
                </div>
            @endif
        @endif

        {{-- 端末の下書きの復元（#527 の段階 5、計画 §5.8）。開いたとき自動では戻さず、いつの値かを示して尋ねる。 --}}
        <div data-ll-banner class="mx-auto max-w-[80rem] px-4 pt-4 @[900px]:px-6" x-show="restoreOpen" x-cloak>
        <div role="status" class="alert alert-info alert-soft grid-flow-row grid-cols-[auto_1fr] items-start text-start text-sm @[900px]:grid-cols-[auto_1fr_auto]" data-ll-restore>
            <x-mary-icon name="o-archive-box-arrow-down" class="mt-0.5 h-5 w-5 shrink-0" />
            <div class="min-w-0 flex-1">
                <div class="font-bold">{{ __('ledger.form_v2.restore_title') }}<span x-text="draftInfo && draftInfo.savedAt"></span>{{ __('ledger.form_v2.restore_title_count') }}<span x-text="draftInfo && draftInfo.fields.length"></span>{{ __('ledger.form_v2.restore_title_end') }}</div>
                <div class="mt-0.5" x-show="draftInfo && draftInfo.versionAdvanced" data-ll-restore-advanced>
                    <x-mary-icon name="o-exclamation-triangle" class="inline h-4 w-4 text-warning" />{{ __('ledger.form_v2.restore_advanced') }}
                </div>
                <div class="mt-0.5 opacity-80">
                    <span x-show="draftInfo && draftInfo.files.length" data-ll-restore-files>{{ __('ledger.form_v2.restore_files') }}<span x-text="draftInfo && draftInfo.files.join('、')"></span>{{ __('ledger.form_v2.restore_files_end') }}</span>
                    {{ __('ledger.form_v2.restore_expiry') }}
                </div>
                <details class="mt-1" x-show="restoreDiff">
                    <summary class="cursor-pointer">{{ __('ledger.form_v2.restore_values') }}</summary>
                    <ul class="mt-1 space-y-0.5 text-xs">
                        <template x-for="f in (draftInfo && draftInfo.fields) || []" :key="f.id">
                            <li><b x-text="f.name"></b>: <span class="opacity-70" x-text="f.before || '{{ __('ledger.form_v2.confirm_empty') }}'"></span> → <span x-text="f.after || '{{ __('ledger.form_v2.confirm_empty') }}'"></span></li>
                        </template>
                    </ul>
                </details>
            </div>
            <div class="col-span-full flex shrink-0 flex-wrap gap-2 @[900px]:col-span-1">
                <button type="button" class="btn btn-sm btn-primary ll-tap-secondary" @click="restoreDraft()" data-ll-restore-apply><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" />{{ __('ledger.form_v2.restore_apply') }}</button>
                <button type="button" class="btn btn-sm btn-outline ll-tap-secondary" @click="restoreDiff = ! restoreDiff"><x-mary-icon name="o-arrows-right-left" class="h-4 w-4" />{{ __('ledger.form_v2.restore_diff') }}</button>
                <button type="button" class="btn btn-sm btn-outline btn-error ll-tap-secondary" @click="discardDraft()" data-ll-restore-discard><x-mary-icon name="o-trash" class="h-4 w-4" />{{ __('ledger.form_v2.restore_discard') }}</button>
            </div>
        </div>
        </div>

        {{-- 取り込みの実行中の注意（#501、SC5）。旧の modify-column.blade.php と同じ文と data-testid を使う。
             モック ①では 2 列の上に出る。 --}}
        @if ($activeImportId)
            <div data-ll-banner class="mx-auto max-w-[80rem] px-4 pt-4 @[900px]:px-6">
                <div role="alert" class="alert alert-warning alert-soft items-start text-sm" data-testid="import-edit-banner">
                    <x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-5 w-5 shrink-0" />
                    <span>{{ __('ledger.import_edit.banner', ['id' => $activeImportId]) }}</span>
                </div>
            </div>
        @endif

        {{-- 承認済みの編集ロック（B2、モックの `#bn-locked`）。入力欄は inert（partials/field）で止め、理由と次の手を先に示す。 --}}
        @if ($ledgerRecord?->isLocked())
            <div data-ll-banner class="mx-auto max-w-[80rem] px-4 pt-4 @[900px]:px-6">
                <div role="status" class="alert alert-success alert-soft items-start text-sm" data-ll-form-locked>
                    <x-mary-icon name="o-lock-closed" class="mt-0.5 h-5 w-5 shrink-0" />
                    <div><b>{{ __('ledger.workflow.cannot_edit_approved') }}</b>{{ __('ledger.form_v2.locked_body') }}</div>
                </div>
            </div>
        @endif

        <div class="ll-form-grid">
            <div class="min-w-0 space-y-4" data-ll-form-main>
                {{-- 検証のエラーの一覧。モック ①では左の列の上に出る。保存を試みたときだけ。 --}}
                <div x-show="submitted" x-cloak data-ll-form-summary class="contents">
                    @include('livewire.ledger.v2.partials.validation-summary', [
                        'errors' => $validationErrors,
                        'ledgerDefineRecord' => $ledgerDefineRecord,
                    ])
                </div>
                @foreach ($groupedColumns as $groupName => $columnsInGroup)
                    @php $section = $sections[$loop->index]; @endphp
                    <section class="rounded-box border border-base-300 bg-base-100" data-ll-sec="{{ $loop->index }}"
                             wire:key="ll-sec-{{ md5($groupName) }}">
                        <h2 class="m-0">
                            <button type="button" class="ll-sec-head flex w-full items-center gap-2 rounded-t-box border-b border-base-300 bg-base-300 px-4 text-left font-bold"
                                    :class="! secOpen[{{ $loop->index }}] && 'rounded-b-box border-b-0'"
                                    @click="toggleSec({{ $loop->index }})" :aria-expanded="secOpen[{{ $loop->index }}]" data-ll-sec-toggle>
                                <x-mary-icon name="o-chevron-right" class="h-4 w-4 shrink-0 transition-transform" x-bind:class="secOpen[{{ $loop->index }}] && 'rotate-90'" />
                                <span class="min-w-0 truncate">{{ $groupName }}</span>
                                <span class="badge border-base-content/20 bg-base-100 text-base-content badge-sm tabular-nums" x-show="secChanged({{ $loop->index }}) > 0" x-cloak data-ll-sec-changed>
                                    {{ __('ledger.form_v2.chip_changed') }} <span x-text="secChanged({{ $loop->index }})"></span></span>
                                <span class="badge badge-error badge-sm gap-1 whitespace-nowrap tabular-nums" x-show="submitted && secErrors({{ $loop->index }}) > 0" x-cloak data-ll-sec-errors>
                                    <x-mary-icon name="o-exclamation-triangle" class="h-3.5 w-3.5 shrink-0" />{{ __('ledger.form_v2.chip_error') }} <span x-text="secErrors({{ $loop->index }})"></span></span>
                                @if ($section['req'] !== [])
                                    <span class="inline-flex items-center gap-0.5" aria-hidden="true" data-ll-ticks>
                                        @foreach ($section['req'] as $reqId)
                                            <span class="ll-tick" :class="filled({{ $reqId }}) && 'is-done'"></span>
                                        @endforeach
                                    </span>
                                    <span class="badge border-base-content/20 bg-base-100 text-base-content badge-sm tabular-nums" x-show="secLeft({{ $loop->index }}) > 0" x-cloak data-ll-sec-left>
                                        {{ __('ledger.form_v2.required_left_prefix') }}<span x-text="secLeft({{ $loop->index }})"></span></span>
                                    <span class="text-xs font-medium" style="color: var(--ll-req-done-text)" x-show="secLeft({{ $loop->index }}) === 0" x-cloak data-ll-sec-done>
                                        <x-mary-icon name="o-check-circle" class="inline h-4 w-4" />{{ __('ledger.form_v2.required_done') }}</span>
                                @endif
                            </button>
                        </h2>
                        <div class="ll-sec-body" x-show="secOpen[{{ $loop->index }}]" data-ll-sec-body>
                            @foreach ($columnsInGroup as $column)
                                @include('livewire.ledger.v2.partials.field', [
                                    'column' => $column,
                                    'cid' => $column->id,
                                    'err' => $validationErrors['content.'.$column->id] ?? null,
                                    'prefilled' => $mode === 'create' && array_key_exists($column->id, $prefillParams ?? []),
                                ])
                            @endforeach
                        </div>
                    </section>
                @endforeach
            </div>

            {{-- 補助ペイン（幅 900px 超）。上に目次、下に参考画像（§5.2、決定 24）。 --}}
            <aside class="ll-form-aside space-y-3" data-ll-form-aside>
                <nav class="rounded-box border border-base-300 bg-base-100 p-2" aria-label="{{ __('ledger.form_v2.toc') }}">
                    @include('livewire.ledger.v2.partials.toc', ['variant' => 'card'])
                </nav>
                @if ($referenceItems !== [])
                    <div class="rounded-box border border-base-300 bg-base-100 p-3" data-ll-form-reference>
                        <div class="mb-2 font-bold">{{ __('ledger.form_v2.reference_image') }}</div>
                        <p class="text-sm text-base-content/60" x-show="refShown === null" data-ll-ref-hint>{{ __('ledger.form_v2.reference_hint') }}</p>
                        @foreach ($referenceItems as $item)
                            <div x-show="refShown === {{ $item['columnId'] }}" x-cloak data-ll-ref-item="{{ $item['columnId'] }}">
                                <p class="mb-1 text-sm break-words">{{ $item['title'] }}</p>
                                @if ($item['kind'] === 'pdf-pending')
                                    <img src="{{ $item['thumbUrl'] }}" alt="{{ $item['title'] }}" loading="lazy" class="max-h-80 w-full rounded object-contain">
                                    <p class="mt-1 text-sm text-base-content/60" data-ll-ref-pending>{{ __('ledger.form_v2.reference_pending') }}</p>
                                @else
                                    <button type="button" class="relative block w-full cursor-zoom-in rounded border border-base-300 bg-base-200 p-0"
                                            @click="window.dispatchEvent(new CustomEvent('ll-ref-open', { detail: { columnId: {{ $item['columnId'] }}, page: 1 } }))"
                                            aria-label="{{ __('ledger.form_v2.reference_open', ['name' => $item['title']]) }}" data-ll-ref-open-image>
                                        <img src="{{ $item['kind'] === 'pdf' ? $item['pageUrls'][0] : $item['fullUrl'] }}" alt="{{ $item['title'] }}" loading="lazy" class="max-h-80 w-full rounded object-contain">
                                        <span class="absolute bottom-2 right-2 grid h-9 w-9 place-items-center rounded-full bg-neutral/80 text-neutral-content" aria-hidden="true">
                                            <x-mary-icon name="o-magnifying-glass-plus" class="h-5 w-5" />
                                        </span>
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </aside>
        </div>
    </div>

    {{-- 保存バー（z-85）。#531 の最終案（内部の設計メモ）。
         どちらも 1 行。フォーム幅 900px 以下は狭い幅の下部バー（目次、インジケータ、「⋯」、主ボタン）、900px 超は広い幅の下部バー
         （左に閉じると削除、中央にインジケータ、右に「⋯」、副操作、主ボタン）。主ボタンは 1 つで右端。
         収まらない副操作は「⋯」のシートへ送る（sbFitRun が data-fit を決める）。進捗は表示中の必須列（決定 9、14）。 --}}
    @if ($mode === 'preview')
        @include('livewire.ledger-define.v2.preview-savebar')
    @else
    @php
        $isLockedRecord = (bool) $ledgerRecord?->isLocked();
        $canDelete = $mode === 'edit' && $ledgerRecord && Gate::allows('delete', $ledgerRecord);
        $pendingReview = in_array($status, [\App\Enums\WorkflowStatus::PENDING_INSPECTION, \App\Enums\WorkflowStatus::PENDING_APPROVAL], true);
        if ($workflow) {
            $canRequest = $mode === 'create' || $status === \App\Enums\WorkflowStatus::DRAFT;
            // 保存の入口は openSaveConfirm に集める（#527 の段階 2）。種類を渡さなければ、今の状態の保存へ振り分ける。
            $primary = $canRequest
                ? ['call' => "openSaveConfirm('request')", 'label' => __('ledger.form_v2.request_short'), 'icon' => 'o-paper-airplane', 'request' => true]
                : ['call' => 'openSaveConfirm', 'label' => $pendingReview ? __('ledger.form_v2.save_back_to_draft') : __('ledger.form_v2.save'), 'icon' => 'o-pencil', 'request' => false];
            // 副操作: 作成は「下書き保存」、作成中の編集は「保存」（承認待ちなどの編集は、主ボタンが保存を担う）。
            $secondary = $canRequest
                ? ($mode === 'create'
                    ? ['call' => "openSaveConfirm('draft')", 'label' => __('ledger.save_draft')]
                    : ['call' => 'openSaveConfirm', 'label' => __('ledger.form_v2.save')])
                : null;
        } else {
            $primary = ['call' => "openSaveConfirm('save')", 'label' => __('ledger.form_v2.save'), 'icon' => 'o-pencil', 'request' => false];
            $secondary = null;
        }
        $primaryDisabled = 'uploadingTotal() > 0 || '.($isLockedRecord ? 'true' : 'false');
    @endphp
    <x-v2.savebar class="ll-savebar-wide" data-ll-form-savebar ::data-fit="sbFit.wide">
        <span class="ll-sb-grp ll-sb-left">
            <button type="button" class="btn btn-ghost ll-tap-secondary" @click="tryLeave()" data-fit-item="close" data-ll-form-close-btn
                    aria-label="{{ __('ledger.form_v2.close') }}" title="{{ __('ledger.form_v2.close') }}">
                <x-mary-icon name="o-x-mark" class="h-5 w-5" /><span class="ll-lbl-xl">{{ __('ledger.form_v2.close') }}</span>
            </button>
            @if ($canDelete)
                {{-- 削除。承認済みでも、権限があれば出す（決定 19。LedgerDefinePolicy::ledgerDelete は状態を見ない）。 --}}
                <button type="button" class="btn btn-ghost text-error ll-tap-secondary" @click="deleteOpen = true" data-fit-item="del" data-ll-form-delete
                        aria-label="{{ __('ledger.form_v2.delete') }}" title="{{ __('ledger.form_v2.delete') }}">
                    <x-mary-icon name="o-trash" class="h-5 w-5" /><span class="ll-lbl-xl">{{ __('ledger.form_v2.delete') }}</span>
                </button>
            @endif
        </span>
        <span class="ll-sb-sp"></span>
        @include('livewire.ledger.v2.partials.savebar-indicators', ['narrow' => false])
        <span class="ll-sb-note" x-show="localSavedAt" x-cloak data-ll-local-saved :title="@js(__('ledger.form_v2.local_saved')) + localSavedAt">
            <x-mary-icon name="o-archive-box-arrow-down" class="h-4 w-4" />{{ __('ledger.form_v2.local_saved_short') }} <span class="font-mono" x-text="localSavedAt"></span>
        </span>
        <span class="ll-sb-sp"></span>
        <span class="ll-sb-grp ll-sb-right">
            <button type="button" class="btn btn-ghost btn-square ll-tap-secondary" @click="tocOpen = false; moreOpen = ! moreOpen" aria-label="{{ __('ledger.form_v2.menu') }}" title="{{ __('ledger.form_v2.menu') }}"
                    aria-haspopup="dialog" :aria-expanded="moreOpen" data-ll-form-more-open>
                <x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5" />
            </button>
            <span class="ll-sb-gapx" aria-hidden="true"></span>
            @if ($secondary)
                <button type="button" class="btn btn-secondary ll-tap-primary" data-fit-item="sec" @click="submitted = true" wire:click.prevent="{{ $secondary['call'] }}"
                        x-bind:disabled="{!! $primaryDisabled !!}" data-ll-save-action data-ll-form-draft>
                    <span class="loading loading-spinner loading-xs" wire:loading wire:target="{{ $secondary['call'] }}"></span>
                    <x-mary-icon name="o-pencil" class="h-5 w-5" wire:loading.remove wire:target="{{ $secondary['call'] }}" />{{ $secondary['label'] }}
                </button>
            @endif
            @if ($mode === 'create')
                {{-- 保存して続けて作成（決定 4）。収まらなければ、最初に「⋯」のシートへ送る。 --}}
                <button type="button" class="btn btn-outline ll-tap-secondary" data-fit-item="cont" @click="submitted = true" wire:click.prevent="openSaveConfirm('continue')"
                        x-bind:disabled="uploadingTotal() > 0" data-ll-form-continue data-ll-save-action>
                    <span class="loading loading-spinner loading-xs" wire:loading wire:target="openSaveConfirm('continue')"></span>
                    <x-mary-icon name="o-plus" class="h-5 w-5" wire:loading.remove wire:target="openSaveConfirm('continue')" />{{ __('ledger.form_v2.confirm_ok_continue') }}
                </button>
            @endif
            <button type="button" class="btn btn-primary ll-tap-primary" @click="submitted = true" wire:click.prevent="{{ $primary['call'] }}"
                    x-bind:disabled="{!! $primaryDisabled !!}" data-ll-save-action data-ll-save-primary data-ll-form-primary :title="@js($primary['label']) + '（' + shortcutLabel() + '）'" :aria-keyshortcuts="shortcutKeys()" @if ($primary['request']) data-ll-form-request-inspection @endif>
                <span class="loading loading-spinner loading-xs" wire:loading wire:target="{{ $primary['call'] }}"></span>
                <span class="loading loading-spinner loading-xs" x-show="uploadingTotal() > 0" x-cloak></span>
                <span class="inline-flex" x-show="uploadingTotal() === 0"><x-mary-icon name="{{ $primary['icon'] }}" class="h-5 w-5" wire:loading.remove wire:target="{{ $primary['call'] }}" /></span>
                <span x-show="uploadingTotal() === 0">{{ $primary['label'] }}</span>
                <span x-show="uploadingTotal() > 0" x-cloak>{{ __('ledger.form_v2.upload_sending_short') }} <span x-text="uploadingTotal()"></span></span>
            </button>
        </span>
    </x-v2.savebar>

    <x-v2.savebar class="ll-savebar-narrow" data-ll-form-savebar data-ll-form-savebar-narrow ::data-fit="sbFit.narrow">
        <button type="button" class="btn btn-outline ll-tap-secondary gap-1 px-2.5" @click="moreOpen = false; tocOpen = true" data-ll-form-toc-open-m
                aria-label="{{ __('ledger.form_v2.toc') }}" title="{{ __('ledger.form_v2.toc') }}">
            <x-mary-icon name="o-list-bullet" class="h-5 w-5" /><span class="tabular-nums ll-fit-toc-num" x-text="`${current + 1}/{{ $sections->count() }}`"></span>
        </button>
        @include('livewire.ledger.v2.partials.savebar-indicators', ['narrow' => true])
        <span class="ll-sb-sp"></span>
        <button type="button" class="btn btn-ghost btn-square ll-tap-secondary" @click="tocOpen = false; moreOpen = ! moreOpen" aria-label="{{ __('ledger.form_v2.menu') }}" title="{{ __('ledger.form_v2.menu') }}"
                aria-haspopup="dialog" :aria-expanded="moreOpen" data-ll-form-more-open>
            <x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5" />
        </button>
        <button type="button" class="btn btn-primary ll-tap-primary gap-1.5 whitespace-nowrap" @click="submitted = true" wire:click.prevent="{{ $primary['call'] }}"
                x-bind:disabled="{!! $primaryDisabled !!}" data-ll-save-action data-ll-save-primary data-ll-form-primary-m :title="@js($primary['label']) + '（' + shortcutLabel() + '）'" :aria-keyshortcuts="shortcutKeys()">
            <span class="loading loading-spinner loading-xs" wire:loading wire:target="{{ $primary['call'] }}"></span>
            <span class="loading loading-spinner loading-xs" x-show="uploadingTotal() > 0" x-cloak></span>
            <span class="inline-flex ll-fit-prim-icon" x-show="uploadingTotal() === 0"><x-mary-icon name="{{ $primary['icon'] }}" class="h-5 w-5" wire:loading.remove wire:target="{{ $primary['call'] }}" /></span>
            <span x-show="uploadingTotal() === 0">{{ $primary['label'] }}</span>
            <span x-show="uploadingTotal() > 0" x-cloak role="status" data-ll-upload-block-m>{{ __('ledger.form_v2.upload_sending_short') }} <span x-text="uploadingTotal()"></span></span>
        </button>
    </x-v2.savebar>

    {{-- 「⋯」のシート（下から出る。z-90）。下部バーの上に出し、バーは隠さない（「⋯」をもう一度押すと閉じる。重ねない）。外側の押下と Esc でも閉じる。
         先頭にバーに出せなかった状態（変更、送信中、ローカル下書きの保存済み）、続けて、副操作の縦のリスト。削除は末尾で赤。
         広い幅では、バーへ出せなかった副操作だけを出す（sheetHas）。 --}}
    <div class="ll-form-moresheet" x-show="moreOpen" x-cloak role="dialog" aria-modal="true" aria-label="{{ __('ledger.form_v2.menu') }}"
         data-ll-form-moresheet x-trap="moreOpen" x-effect="$store.layers.sync('form-more', moreOpen, () => { moreOpen = false })">
        <div class="absolute inset-0 bg-black/40" @click="moreOpen = false"></div>
        <div class="absolute inset-x-0 bottom-0 max-h-full overflow-y-auto rounded-t-box border-t border-base-300 bg-base-100 p-2 shadow-2xl">
            <div class="mx-auto mb-1 h-1 w-9 rounded-full bg-base-300" aria-hidden="true"></div>
            <div class="flex flex-col gap-1 px-3 text-sm empty:hidden" data-ll-form-moresheet-info>
                <div class="flex items-center gap-2 font-bold text-info" x-show="changedTotal() > 0" x-cloak data-ll-sheet-changed>
                    <x-mary-icon name="o-pencil" class="h-4 w-4" />{{ __('ledger.form_v2.indicator_changed') }} <span class="tabular-nums" x-text="changedTotal()"></span>
                </div>
                <div class="flex items-center gap-2 font-bold text-info" x-show="uploadingTotal() > 0" x-cloak role="status" data-ll-sheet-upload>
                    <span class="loading loading-spinner loading-xs shrink-0"></span>
                    <span x-text="@js(__('ledger.form_v2.upload_block')).replace(':count', uploadingTotal())"></span>
                </div>
                <div class="flex items-center gap-2 opacity-80" x-show="localSavedAt" x-cloak data-ll-sheet-local-saved>
                    <x-mary-icon name="o-archive-box-arrow-down" class="h-4 w-4" />{{ __('ledger.form_v2.local_saved') }}<span class="font-mono" x-text="localSavedAt"></span>
                </div>
            </div>
            <ul class="menu w-full gap-3 p-0 pt-2 text-base">
                @if ($secondary)
                    <li x-show="sheetHas('sec')"><button type="button" class="ll-tap-primary flex items-center gap-3" x-bind:disabled="{!! $primaryDisabled !!}"
                                @click="submitted = true; moreOpen = false" wire:click.prevent="{{ $secondary['call'] }}" data-ll-save-action data-ll-form-draft-m>
                        <x-mary-icon name="o-pencil" class="h-5 w-5" />{{ $secondary['label'] }}</button></li>
                @endif
                @if ($mode === 'create')
                    <li x-show="sheetHas('cont')"><button type="button" class="ll-tap-primary flex items-center gap-3" x-bind:disabled="uploadingTotal() > 0"
                                @click="submitted = true; moreOpen = false" wire:click.prevent="openSaveConfirm('continue')" data-ll-save-action data-ll-form-continue-m>
                        <x-mary-icon name="o-plus" class="h-5 w-5" />{{ __('ledger.form_v2.confirm_ok_continue') }}</button></li>
                @endif
                <li><button type="button" class="ll-tap-primary flex items-center gap-3" @click="moreOpen = false" wire:click.prevent="generatePrefillLink">
                    <x-mary-icon name="o-qr-code" class="h-5 w-5" />{{ __('ledger.form_v2.prefill_link') }}</button></li>
                <li x-show="sheetHas('close')"><button type="button" class="ll-tap-primary flex items-center gap-3" @click="moreOpen = false; tryLeave()" data-ll-form-close-m>
                    <x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.form_v2.close') }}</button></li>
                @if ($canDelete)
                    <li class="mt-1 border-t border-base-300 pt-3" x-show="sheetHas('del')"><button type="button" class="ll-tap-primary flex items-center gap-3 text-error" @click="moreOpen = false; deleteOpen = true" data-ll-form-delete-m>
                        <x-mary-icon name="o-trash" class="h-5 w-5" />{{ __('ledger.form_v2.delete') }}</button></li>
                @endif
            </ul>
        </div>
    </div>

    @endif

    {{-- 目次のシート（幅 900px 以下、z-90）。 --}}
    <div class="ll-form-tocsheet" x-show="tocOpen" x-cloak role="dialog" aria-modal="true" aria-label="{{ __('ledger.form_v2.toc') }}"
         data-ll-form-tocsheet x-trap="tocOpen" x-effect="$store.layers.sync('form-toc', tocOpen, () => { tocOpen = false })">
        <div class="absolute inset-0 bg-black/40" @click="tocOpen = false"></div>
        <div class="absolute inset-x-0 bottom-0 max-h-[75%] overflow-y-auto rounded-t-box bg-base-100 p-3 shadow-2xl"
             style="padding-bottom: max(.5rem, env(safe-area-inset-bottom))">
            @include('livewire.ledger.v2.partials.toc', ['variant' => 'sheet'])
        </div>
    </div>

    @if ($mode !== 'preview')
    {{-- 閉じる前の確認（未保存の変更があるときだけ。z-90 の目次シートより上）。
         見出しとボタンのアイコンはモック（内部の設計メモ の #leave-modal）と ui-writing-ja の辞書に合わせる。
         並びは利用者の決定（2026-10-18）で、主（入力に戻る）を最右に、捨てるを中ほどに置く。モックも実行のボタンを最右に置く（モックの主は
         端末に残して閉じる、この画面の主は入力に戻る。見方は同じで、当てるボタンが違う）。
         机は flex-row + justify-end、携帯は flex-col-reverse で反転し主が上に来る（他の確認と同じ）。並びは DOM の順で決まる。 --}}
    <x-v2.confirm id="ll-form-leave" open="leaveOpen" close="leaveOpen = false" title="{{ __('ledger.form_v2.leave_title') }}" data-ll-form-leave>
        {{-- 確認の枠は x-mary-modal（native の <dialog>。showModal が囲い込みと背後の inert を持つ。#575 K3）。
             破棄を含むので persistent（背景の押下と枠の × は無い）。Esc は dialog 自身が閉じる = 「入力に戻る」と同じ。
             シートの中でも同じ: ホストの Esc は dialog[open] を見て譲る（form-sheet-host の escapable）ので、確認だけが閉じ、シートごとは閉じない。 --}}
        <p class="text-sm">{{ __('ledger.form_v2.leave_body') }}</p>
        <x-slot:actions>
            <div class="flex w-full flex-col-reverse gap-2 @[600px]:flex-row @[600px]:flex-wrap @[600px]:justify-end">
                <button type="button" class="btn btn-outline w-full ll-tap-secondary @[600px]:w-auto" @click="leaveOpen = false; ldKeepAndLeave(); leave()" data-ll-leave-keep><x-mary-icon name="o-archive-box-arrow-down" class="h-5 w-5" />{{ __('ledger.form_v2.leave_keep') }}</button>
                <button type="button" class="btn btn-ghost w-full text-error ll-tap-secondary @[600px]:w-auto" @click="leaveOpen = false; ldDiscardAndLeave(); leave()" data-ll-leave-discard><x-mary-icon name="o-trash" class="h-5 w-5" />{{ __('ledger.form_v2.leave_discard') }}</button>
                <button type="button" class="btn btn-primary w-full ll-tap-secondary @[600px]:w-auto" @click="leaveOpen = false" data-ll-leave-stay autofocus><x-mary-icon name="o-arrow-left" class="h-5 w-5" />{{ __('ledger.form_v2.leave_stay') }}</button>
            </div>
        </x-slot:actions>
    </x-v2.confirm>

    {{-- 削除の確認（編集だけ）。旧画面と同じ ledger.destroy へ送る（アーカイブと活動記録はコントローラが行う。決定 19）。 --}}
    @if ($mode === 'edit' && $ledgerRecord && Gate::allows('delete', $ledgerRecord))
        <x-v2.confirm id="ll-form-delete" open="deleteOpen" close="deleteOpen = false" title="{{ __('ledger.form_v2.delete_title') }}" data-ll-form-delete-dialog>
            <p class="text-sm">{{ __('ledger.form_v2.delete_body') }}</p>
            <x-slot:actions>
                <form method="POST" action="{{ route('ledger.destroy', ['tenant' => $this->tenantId, 'ledger' => $ledgerRecord]) }}" class="flex flex-wrap justify-end gap-2" @submit="ldDiscardAndLeave()">
                    @csrf
                    @method('DELETE')
                    <button type="button" class="btn ll-tap-secondary" @click="deleteOpen = false" data-ll-form-delete-cancel autofocus><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.form_v2.delete_cancel') }}</button>
                    <button type="submit" class="btn btn-error ll-tap-secondary" data-ll-form-delete-submit>
                        <x-mary-icon name="o-trash" class="h-5 w-5" />{{ __('common.delete') }}</button>
                </form>
            </x-slot:actions>
        </x-v2.confirm>
    @endif

    {{-- 既存のモーダル。担当者の選択と点検依頼のコメント、版の衝突（#501）。 --}}
    @livewire('workflow.workflow-assignee-modal', [], ['key' => 'assignee-modal-'.$mode.'-'.($ledgerId ?? $ledgerDefineId)])
    <x-ledger.edit-conflict-dialogs :conflict="$editConflict" :active-import-id="$activeImportId" :request-dropped="$requestDroppedByConflict" />

    {{-- 保存前の確認（点検待ちと承認待ちで作成中に戻る）。旧画面にはあったが v2 に無く、
         保存を押しても何も起きなかった（#527 の N1、照合の B1）。 --}}
    @include('livewire.ledger.v2.partials.save-confirm')
    @include('livewire.ledger.v2.partials.prefill-modal')
    @endif
    @if ($referenceItems !== [])
        @include('livewire.ledger.v2.partials.reference-viewer')
    @endif
    @if ($mode !== 'preview')
    @livewire('workflow.workflow-comment-modal', ['ledgerId' => $ledgerId], ['key' => 'workflow-comment-modal-'.$mode.'-'.($ledgerId ?? $ledgerDefineId)])
    @endif

    @unless ($inSheet || $mode === 'preview')
        @push('stylesheets')
            @vite(['resources/sass/ledgerEdit.scss', 'resources/css/ledger-form-v2.css'])
        @endpush
        @push('scripts')
            @vite(['resources/js/ledgerEdit.js'])
        @endpush
        <livewire:attached-file.file-inspector wire:key="file-inspector-ledger-form-v2" />
    @endunless
</div>
