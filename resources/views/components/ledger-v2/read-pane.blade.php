@props([
    // 台帳の所属するテナントの ID。本文の口（ledgerV2.recordBodies）の URL に使う。
    'tenant',
    // 一覧の検索語。本文の印（ハイライト）に使う。無ければ空。
    'search' => '',
    // true なら下に操作の帯（承認申請、承認、戻す）を出す。押された操作を受けて実行する画面だけが true にする。一覧は false（既定）。
    'actions' => false,
    // true なら見出しに「関連レコード」を出す。関連のパネル（livewire:ledger.v2.related-panel）を持つ画面だけが true にする。
    'related' => false,
])
{{-- 部品: read-pane（G2-a #630 R6。一覧 index-manager から切り出した）。記録を読む右のドロワー。
     開く合図は window の ll-open-reader（detail: ledgerId、columnId）。行は data-ll-record-id、data-ll-record-version を持つ。
     本文は GET ledgerV2.recordBodies（variant=reader）から取り、記録 ID と版で覚える。
     呼ぶ側の画面は、行（data-ll-record-id）を .ll-shell の中に置く（前後の送りが行を DOM から拾う）。 --}}
{{-- 記事の「全文」を読むドロワー（#514、#553 S2。モック v5 の #dr）。
     本文は展開部と同じ口（GET ledgerV2.recordBodies、variant=reader）から取り、一覧の部品は描き直さない。
     開閉、前後の記録、絞り込みは Alpine が持ち、取った HTML は記録 ID と版で覚える（展開部と同じ覚え方）。
     開いたまま一覧が再描画されて版が替わったら取り直す。
     押した列の節は見える位置まで送る（§5-4。いまの振る舞いを残す）。
     `open` という名前は使わない（Safari の window.open と衝突する。blade-alpine.instructions.md）。
     節の開閉と見た目は S3 で仕上げる。ここではモック v5 の絞り込み（長文と添付 / すべての項目）まで。 --}}
<aside id="ll-readpane" data-ll-readpane
       data-ll-base-tenant="{{ $tenant }}"
       data-ll-full-url="{{ route('ledger.show', ['tenant' => $tenant, 'ledgerId' => 0]) }}"
       data-ll-reader-url="{{ route('ledgerV2.recordBodies', ['tenant' => $tenant]) }}"
       data-ll-reader-highlight="{{ $search }}"
       x-data="{
           readOpen: false,
           recordId: null,
           columnId: null,
           // 見出しの名前。本文の根の属性から読む { label, define, no, unnamed }。呼び名が無い記録は台帳名とレコード ID を出す。
           name: null,
           body: '',
           // 操作の帯に出す操作（request_approval、approve、return）。本文の取得先がこの利用者向けに返す。
           actions: [],
           // 記録の所属するテナント（スペース）。スペースをまたぐ画面（通知とタスク）では行が持つ値を合図で受ける。無ければ引数の tenant。
           tenantId: null,
           loading: false,
           failed: false,
           filter: 'long',
           cache: {},
           orderIds: [],
           observer: null,
           // 取得中の鍵（記録 ID と検索語）。同じ鍵の取得を重ねない。
           fetching: null,
           markQueued: false,
           // この部品の要素。Alpine のメソッドは押された要素の文脈でも呼ばれるため、そのときの
           // this.$el と this.$refs は押された要素（ボタンなど）を指す。init() で根と本文の入れ物を控える。
           rootEl: null,
           bodyEl: null,
           init() {
               this.rootEl = this.$el;
               this.bodyEl = this.$refs.body;
               this.$nextTick(() => this.watchVersions());
           },
           destroy() { if (this.observer) { this.observer.disconnect(); } },
           rootElement() {
               if (! this.rootEl || ! this.rootEl.isConnected) { this.rootEl = document.getElementById('ll-readpane'); }
               return this.rootEl;
           },
           shellElement() {
               const root = this.rootElement();
               return root ? root.closest('.ll-shell') : null;
           },
           bodyElement() {
               if (! this.bodyEl || ! this.bodyEl.isConnected) {
                   const root = this.rootElement();
                   this.bodyEl = root ? root.querySelector('[data-ll-readpane-body]') : null;
               }
               return this.bodyEl;
           },
           // いまのページの記録を、画面に出ている順（表の行、無ければカード）で並べる。前後の送りに使う。
           recordOrder() {
               const shell = this.shellElement();
               if (! shell) { return []; }
               const rows = Array.from(shell.querySelectorAll('[data-ll-record-id]'));
               // 展開した行の本文（record-body）も同じ属性を持つので、同じ記録が 2 度並ばないよう重複を除く。
               if (rows.length) { return [...new Set(rows.map((el) => Number(el.dataset.llRecordId)))]; }
               const cards = Array.from(shell.querySelectorAll('[id^=ledger-card-]'));
               return cards.map((el) => Number(el.id.replace('ledger-card-', '')));
           },
           // 行（カードは版を持たない）が示す版。取った版と食い違えば取り直す。
           versionOf(id) {
               const shell = this.shellElement();
               if (! shell) { return null; }
               const rows = Array.from(shell.querySelectorAll('[data-ll-record-id]'));
               const row = rows.find((el) => el.dataset.llRecordId === String(id));
               return row ? row.dataset.llRecordVersion : null;
           },
           // 一覧の再描画で開いている記録の版が替わったら取り直す（展開部の監視と同じ規則）。
           watchVersions() {
               const shell = this.shellElement();
               if (! shell || ! window.MutationObserver) { return; }
               this.observer = new MutationObserver((mutations) => {
                   if (! this.readOpen || this.recordId === null) { return; }
                   // 一覧の再描画で行の目印（class）が落ちる。行が差し替わったら付け直す。
                   if (mutations.some((m) => m.type === 'childList')) { this.queueMark(); }
                   mutations.forEach((m) => {
                       if (m.type !== 'attributes' || m.target.dataset.llRecordId !== String(this.recordId)) { return; }
                       const hit = this.cache[this.recordId];
                       if (! hit) { return; }
                       if (this.versionOf(this.recordId) !== String(hit.version)) { this.show(true); }
                   });
               });
               this.observer.observe(shell, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-ll-record-version', 'data-ll-record-id'] });
           },
           // 読んでいる記録の行に目印を付け続ける（行の data-ll-reading）。前後の送りで移し、閉じたら外す。
           // 展開の本文（data-ll-record-body）と展開の行（data-ll-detail-row）は目印の対象にしない。
           readingRow(id) {
               const shell = this.shellElement();
               if (! shell) { return null; }
               // 一覧の行（#ledger-row-、カードは #ledger-card-）。通知の画面の行は data-ll-record-id を持つ。
               const own = shell.querySelector('#ledger-row-' + id + ', #ledger-card-' + id);
               if (own) { return own; }
               return Array.from(shell.querySelectorAll('[data-ll-record-id=&quot;' + id + '&quot;]'))
                   .find((el) => ! el.matches('[data-ll-record-body], [data-ll-detail-row]')) || null;
           },
           markRow(scroll) {
               const shell = this.shellElement();
               if (! shell) { return; }
               shell.querySelectorAll('[data-ll-reading]').forEach((el) => el.removeAttribute('data-ll-reading'));
               if (! this.readOpen || this.recordId === null) { return; }
               const row = this.readingRow(this.recordId);
               if (! row) { return; }
               row.setAttribute('data-ll-reading', '');
               if (scroll) {
                   // パネルが右を覆うので、行が画面の縦に収まらないときだけ、収まる位置まで一覧を送る。
                   const rect = row.getBoundingClientRect();
                   if (rect.top < 0 || rect.bottom > window.innerHeight) { row.scrollIntoView({ block: 'center', inline: 'nearest' }); }
               }
           },
           queueMark() {
               if (this.markQueued) { return; }
               this.markQueued = true;
               window.requestAnimationFrame(() => { this.markQueued = false; this.markRow(false); });
           },
           // テナントをまたぐ画面で、取得先と全画面の URL のテナントの部分を、開いている記録のテナントに替える。
           tenantUrl(base) {
               const root = this.rootElement();
               const baseTenant = root ? root.dataset.llBaseTenant : '';
               if (! base || ! this.tenantId || ! baseTenant || this.tenantId === baseTenant) { return base; }
               return base.replace('/' + baseTenant + '/', '/' + this.tenantId + '/');
           },
           openRecord(id, columnId, tenantId) {
               this.tenantId = tenantId ? String(tenantId) : null;
               const recordId = Number(id);
               if (! recordId) { return; }
               this.orderIds = this.recordOrder();
               this.recordId = recordId;
               this.columnId = columnId === null || columnId === undefined ? null : Number(columnId);
               const wasOpen = this.readOpen;
               this.readOpen = true;
               // 開くたびに絞り込みを決め直す。長文の欄の「全文」（列を持つ）は絞った状態、「詳細を表示」は すべての項目。
               this.filter = this.columnId === null ? 'all' : 'long';
               this.markRow(true);
               // 狭い幅では、ドロワーが一覧を覆う。開いた直後に焦点をドロワーの中へ移す（#604）。
               // 開いたままの差し替え（wasOpen）では動かさない。層の記憶（x-effect の sync）の後に移すため $nextTick。
               if (! wasOpen && window.matchMedia('(max-width: 767px)').matches) {
                   this.$nextTick(() => { const root = this.rootElement(); if (root) { root.focus({ preventScroll: true }); } });
               }
               // 同じ本文を左の展開と右のドロワーに二重に出さない。展開を閉じる（焦点の抑えも解ける）。
               window.dispatchEvent(new CustomEvent('ll-close-row', { detail: { id: recordId } }));
               this.show(false);
           },
           show(force) {
               const id = this.recordId;
               if (id === null) { return; }
               const root = this.rootElement();
               const url = root ? this.tenantUrl(root.dataset.llReaderUrl) : null;
               if (! url) { this.loading = false; this.failed = true; return; }
               const highlight = root.dataset.llReaderHighlight || '';
               // 鍵は記録 ID と検索語。検索語も覚えないと、検索を変えて開き直したときに、
               // 前の検索語で付けた印の本文を返してしまう（展開部と同じ覚え方。計画 §3 の S1 の裁定）。
               const key = id + '|' + highlight;
               const hit = this.cache[id];
               const version = this.versionOf(id);
               if (! force && hit && hit.highlight === highlight && (version === null || String(hit.version) === String(version))) {
                   this.name = hit.name;
                   this.actions = hit.actions || [];
                   this.body = hit.html;
                   this.loading = false;
                   this.failed = false;
                   this.afterBody();
                   return;
               }
               if (this.fetching === key) { return; }
               const query = url + '?ids[]=' + encodeURIComponent(id) + '&variant=reader'
                   + (highlight === '' ? '' : '&highlight=' + encodeURIComponent(highlight));
               this.name = null;
               this.body = '';
               this.actions = [];
               this.loading = true;
               this.failed = false;
               this.fetching = key;
               fetch(query, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                   .then((res) => { if (! res.ok) { throw new Error('HTTP ' + res.status); } return res.json(); })
                   .then((json) => {
                       if (this.fetching === key) { this.fetching = null; }
                       // 取得の途中で前後の記録へ送った（または閉じた）。遅れて返った応答は捨てる。
                       if (this.recordId !== id) { return; }
                       const body = json && json.bodies ? json.bodies[id] : null;
                       this.loading = false;
                       if (! body) {
                           // 閲覧できない・見つからない記録は bodies から外れる。中身の無いドロワーを残さない。
                           this.close();
                           return;
                       }
                       const name = this.nameFrom(body.html);
                       this.cache[id] = { version: body.version, highlight: highlight, html: body.html, name: name, actions: body.actions || [] };
                       this.name = name;
                       this.body = body.html;
                       this.actions = body.actions || [];
                       this.afterBody();
                   })
                   .catch(() => {
                       if (this.fetching === key) { this.fetching = null; }
                       if (this.recordId !== id) { return; }
                       this.loading = false;
                       this.failed = true;
                   });
           },
           // 差し込む HTML から見出しの名前を読む（本文の根の data-ll-record-name / -define / -no / -unnamed。§2.8 の見出し）。
           nameFrom(html) {
               const parsed = new DOMParser().parseFromString(html, 'text/html');
               const root = parsed.querySelector('[data-ll-record-name]');
               if (! root) { return null; }
               return {
                   label: root.getAttribute('data-ll-record-name') || '',
                   define: root.getAttribute('data-ll-record-define') || '',
                   no: root.getAttribute('data-ll-record-no') || '',
                   unnamed: root.getAttribute('data-ll-record-unnamed') === '1',
               };
           },
           // 絞り込み（§2.8）。モック v5 と同じく、長文（textarea）と添付（file / files）のうち
           // 空でない項目だけを残し、残る項目の無い節を隠す。節と項目は消さずに hidden を付ける。
           applyFilter() {
               const root = this.bodyElement();
               if (! root) { return; }
               const long = this.filter === 'long';
               root.querySelectorAll('[data-ll-record-section]').forEach((section) => {
                   let visible = 0;
                   section.querySelectorAll('[data-ll-field-id]').forEach((field) => {
                       const wide = ['textarea', 'file', 'files'].indexOf(field.dataset.llFieldType) >= 0
                           && field.dataset.llFieldEmpty === '0';
                       const show = ! long || wide;
                       field.hidden = ! show;
                       if (show) { visible++; }
                   });
                   section.hidden = visible === 0;
                   // 節の見出しの件数は、絞り込んだ後に見えている項目数へ数え直す（S3、モック v5）。
                   const count = section.querySelector('[data-ll-section-count]');
                   if (count) { count.textContent = String(visible); }
                   // 目次も同じ節を隠し、件数を合わせる。見える節が 1 つ以下なら目次ごと隠す（決定 J）。
                   const item = root.querySelector('[data-ll-toc-section=&quot;' + section.dataset.llSectionIndex + '&quot;]');
                   if (item) {
                       item.hidden = section.hidden;
                       const tocCount = item.querySelector('[data-ll-toc-count]');
                       if (tocCount) { tocCount.textContent = String(visible); }
                   }
               });
               const toc = root.querySelector('[data-ll-readtoc]');
               if (toc) { toc.hidden = root.querySelectorAll('[data-ll-record-section]:not([hidden])').length < 2; }
           },
           // 押した列の節を見える位置へ送る（§2.8。いまの振る舞いを残す）。
           // 節が畳まれているときは、本文（llRecordBody）へ合図を送って開かせ、送りも任せる（S3）。
           focusPressed() {
               if (this.columnId === null) { return; }
               const root = this.bodyElement();
               if (! root) { return; }
               const fields = Array.from(root.querySelectorAll('[data-ll-field-id]'));
               const field = fields.find((el) => el.dataset.llFieldId === String(this.columnId));
               const section = field ? field.closest('[data-ll-record-section]') : null;
               if (! field || ! section) { return; }
               const bodyRoot = field.closest('[data-ll-record-body]');
               if (bodyRoot && ! section.classList.contains('is-open')) {
                   bodyRoot.dispatchEvent(new CustomEvent('ll-reveal-field', {
                       detail: { fieldId: Number(this.columnId) },
                       bubbles: false,
                   }));
                   return;
               }
               // 節の手前の余白（scroll-margin-top）を効かせて送る。読むドロワーでは
               // 表の見出しが無いので、その余白は 0.5rem に縮めてある（CSS）。
               const scroller = root.closest('.ll-m-main') || root.closest('[data-ll-readpane-body]');
               const margin = parseFloat(getComputedStyle(section).scrollMarginTop) || 0;
               if (scroller) {
                   scroller.scrollTop += Math.round(section.getBoundingClientRect().top - scroller.getBoundingClientRect().top - margin);
               } else {
                   section.scrollIntoView({ block: 'start' });
               }
           },
           afterBody() {
               this.$nextTick(() => {
                   this.applyFilter();
                   this.focusPressed();
               });
           },
           setFilter(value) {
               this.filter = value;
               this.$nextTick(() => this.applyFilter());
           },
           go(delta) {
               const index = this.orderIds.indexOf(this.recordId);
               const next = index + delta;
               if (index < 0 || next < 0 || next >= this.orderIds.length) { return; }
               this.recordId = this.orderIds[next];
               this.columnId = null;
               this.markRow(true);
               // 移った先の記録の展開が開いていれば閉じる（決定 N。ほかの行は閉じない）。
               window.dispatchEvent(new CustomEvent('ll-close-row', { detail: { id: this.recordId } }));
               this.show(false);
           },
           retry() { this.show(true); },
           close() { this.readOpen = false; this.markRow(false); },
           // 記録の詳細の URL（ルートの {ledgerId} を 0 で作った URL の末尾を、開いている記録に替える）。
           fullUrl() {
               const root = this.rootElement();
               const base = root ? this.tenantUrl(root.dataset.llFullUrl) : '';
               return base && this.recordId !== null ? base.replace(/\/0$/, '/' + this.recordId) : '#';
           },
           get canPrev() { return this.orderIds.indexOf(this.recordId) > 0; },
           get canNext() {
               const index = this.orderIds.indexOf(this.recordId);
               return index >= 0 && index < this.orderIds.length - 1;
           },
       }"
       @ll-open-reader.window="openRecord($event.detail.ledgerId, $event.detail.columnId, $event.detail.tenantId)"
       @ll-reader-refresh.window="if (readOpen && recordId === Number($event.detail.ledgerId)) { show(true); }"
       x-show="readOpen" x-cloak x-effect="$store.layers.sync('readpane', readOpen, () => close(), { el: $el, restore: true, fallback: () => { const row = document.querySelector('[data-ll-record-id=&quot;' + recordId + '&quot;]'); return row ? ([...row.querySelectorAll('button, a[href]')].find((b) => b.getClientRects().length) ?? row) : null } })"
       x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-slide-from-right" x-transition:enter-end="ll-anim-slide-to"
       x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-slide-to" x-transition:leave-end="ll-anim-slide-from-right"
       class="ll-glass is-active fixed inset-y-0 right-0 z-[80] flex w-full flex-col overflow-hidden border-l border-base-300 shadow-2xl"
       role="dialog" aria-labelledby="ll-readpane-title" tabindex="-1">
    {{-- 幅のつまみ（左の縁）。フォルダーのパネルのつまみと同じ部品（ledger-list-v2.js の data-ll-resize）。引く、または焦点を当てて ← →。幅は利用者ごとに保存する（setReadWidth）。狭い幅では CSS で隠す。 --}}
    <span class="ll-drawer-resize ll-drawer-resize--left" data-ll-resize data-ll-resize-var="--ll-rp-w" data-ll-resize-target="[data-ll-readpane]"
          data-ll-resize-edge="left" data-ll-resize-save="setReadWidth"
          data-ll-resize-min="{{ \App\Services\Ledger\LedgerListPreferences::READ_WIDTH_MIN }}" data-ll-resize-max="{{ \App\Services\Ledger\LedgerListPreferences::READ_WIDTH_MAX }}"
          role="separator" aria-orientation="vertical" tabindex="0"
          aria-valuemin="{{ \App\Services\Ledger\LedgerListPreferences::READ_WIDTH_MIN }}" aria-valuemax="{{ \App\Services\Ledger\LedgerListPreferences::READ_WIDTH_MAX }}"
          aria-label="{{ __('ledger.v2_grid.readpane_resize') }}"></span>
    <header class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-base-300 px-3 py-2">
        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                :disabled="! canPrev" @click="go(-1)"
                data-ll-readpane-prev aria-label="{{ __('ledger.v2_grid.read_prev') }}" title="{{ __('ledger.v2_grid.read_prev') }}">
            <x-mary-icon name="o-chevron-left" class="h-5 w-5" />
        </button>
        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                :disabled="! canNext" @click="go(1)"
                data-ll-readpane-next aria-label="{{ __('ledger.v2_grid.read_next') }}" title="{{ __('ledger.v2_grid.read_next') }}">
            <x-mary-icon name="o-chevron-right" class="h-5 w-5" />
        </button>
        <span id="ll-readpane-title" class="min-w-0 flex-1 truncate text-sm font-bold" data-ll-readpane-title>
            <template x-if="name && ! name.unnamed"><span x-text="name.label"></span></template>
            {{-- 呼び名が無い記録は、詳細の見出しと同じ台帳名とレコード ID（本の絵と # の絵は、モックの見出しと同じ）。 --}}
            <template x-if="name && name.unnamed">
                <span class="inline-flex max-w-full items-center gap-x-2" data-ll-record-name-unnamed>
                    <span class="inline-flex min-w-0 items-center gap-1"><x-mary-icon name="o-book-open" class="h-4 w-4 shrink-0" /><span class="truncate" x-text="name.define"></span></span>
                    <span class="inline-flex shrink-0 items-center gap-0.5 font-mono tabular-nums"><x-mary-icon name="o-hashtag" class="h-3.5 w-3.5 shrink-0" /><span class="sr-only">{{ __('ledger.v2_grid.record_id') }}</span><span x-text="name.no"></span></span>
                </span>
            </template>
        </span>
        @if ($related)
        {{-- 関連レコード。行の操作の列から、ここへ移した（2026-11-21）。関連のパネルを開く。 --}}
        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary flex-none" data-ll-readpane-related data-m="読む: 関連レコード"
                @click="$dispatch('open-related', { ledgerId: recordId })">
            <x-mary-icon name="o-link" class="h-4 w-4" />{{ __('ledger.v2_related.button') }}
        </button>
        @endif
        {{-- 詳細ページを開く（記録の詳細。同じタブで開く。R4-1 の案 C）。見出しの右、×の左。 --}}
        <a class="btn btn-soft btn-sm ll-tap-secondary flex-none" :href="fullUrl()" data-ll-readpane-full data-m="読む: 全画面">
            <x-mary-icon name="o-arrows-pointing-out" class="h-4 w-4" />{{ __('ledger.v2_grid.open_detail_page') }}
        </a>
        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                @click="close()" data-ll-readpane-close aria-label="{{ __('ledger.v2_grid.read_close') }}">
            <x-mary-icon name="o-x-mark" class="h-5 w-5" />
        </button>
        {{-- 2 段目: 絞り込み（§2.8）。既定は「長文と添付」。1 段目の右端は、全画面と閉じる（ボタンの並びの規則、buttons-and-icons）。
             幅が広くても 1 段目に上がらないよう、行いっぱいの枠（w-full）に入れる。 --}}
        <div class="w-full">
        {{-- 切り替えは、詳細の表示レベルと同じ形（外枠、選んだものを反転。design-detail §15）。 --}}
        <div class="ll-seg w-max" role="group" aria-label="{{ __('ledger.v2_grid.read_filter') }}" data-ll-readpane-filter>
            <button type="button" class="ll-seg-btn" :class="filter === 'long' ? 'is-active' : ''"
                    :aria-pressed="filter === 'long' ? 'true' : 'false'"
                    @click="setFilter('long')">{{ __('ledger.v2_grid.read_filter_long') }}</button>
            <button type="button" class="ll-seg-btn" :class="filter === 'all' ? 'is-active' : ''"
                    :aria-pressed="filter === 'all' ? 'true' : 'false'"
                    @click="setFilter('all')">{{ __('ledger.v2_grid.read_filter_all') }}</button>
        </div>
        </div>
    </header>
    <div class="min-h-0 flex-1 overflow-y-auto px-4 py-3" x-ref="body" data-ll-readpane-body>
        <div class="space-y-2 py-1" x-show="loading" x-cloak aria-busy="true" data-ll-readpane-loading>
            <span class="sr-only" role="status">{{ __('ledger.v2_grid.records_loading') }}</span>
            <div class="ll-skeleton" style="width: 55%; height: 1.25rem"></div>
            <div class="ll-skeleton" style="width: 100%"></div>
            <div class="ll-skeleton" style="width: 85%"></div>
            <div class="ll-skeleton" style="width: 92%"></div>
        </div>
        <div class="text-sm" x-show="failed" x-cloak>
            <span class="text-base-content/70">{{ __('ledger.v2_grid.records_load_failed') }}</span>
            <button type="button" class="link link-primary" @click="retry()">{{ __('ledger.v2_grid.records_retry') }}</button>
        </div>
        <div x-show="! loading && ! failed" x-html="body" data-ll-readpane-content></div>
    </div>
    @if ($actions)
    {{-- 操作の帯。出す操作は本文の取得先が返す（actions）。押すと window に ll-reader-action（action、ledgerId）を送る。
         実行は呼ぶ側の画面が受けて行う（一覧は受けないので、実行されない。操作が出る台帳では一覧にも帯が出る点は R7 で決める）。
         状態が替わったら、呼ぶ側が show(true) で取り直す。 --}}
    <footer class="ll-glass flex flex-none items-center justify-end gap-2 border-t border-base-300 px-3 py-2" x-show="actions.length > 0 && ! loading && ! failed" x-cloak data-m="読む: 操作の帯">
        <template x-for="a in actions" :key="a">
            <button type="button" class="btn ll-tap-primary"
                    :class="a === 'return' ? 'btn-warning' : 'btn-success'"
                    :data-m="{ return: '読む: 戻す', approve: '読む: 承認', claim: '読む: 引き受ける', request_approval: '読む: 承認申請' }[a]"
                    @click="$dispatch('ll-reader-action', { action: a, ledgerId: recordId, tenantId: tenantId })"
                    x-text="{ request_approval: @js(__('ledger.workflow.request_approval_short')), approve: @js(__('ledger.workflow.approve')), return: @js(__('ledger.workflow.return_to_draft_short')), claim: @js(__('ledger.workflow.claim_action')) }[a]"></button>
        </template>
    </footer>
    @endif
</aside>
