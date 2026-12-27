/**
 * FileInspector Content Tab — Alpine.js コンポーネント
 *
 * ファイルインスペクタの「内容」タブの状態管理。
 * 展開ボタン、ソース切替、コピー/ダウンロード、overflow 検出などを担当。
 *
 * app-shared.js で Alpine.data('fileInspectorContentTab', ...) として登録。
 * Blade では x-data="fileInspectorContentTab({ contentAreaId: '...', ... })" で使用。
 */
export default function fileInspectorContentTab(config = {}) {
    return {
        contentAreaId: config.contentAreaId || '',
        swDiag: config.swDiag || false,

        viewMode: 'rendered',
        tableFormat: 'pipe',
        rawPreviewText: null,
        rawPreviewLoading: false,
        currentSource: null,
        isExpanded: {},
        overflowDetected: false,
        actionState: {
            copy:     { loading: false, success: false },
            download: { loading: false, success: false }
        },

        init() {
            this.currentSource = this.$wire.activeSource;
            this.tableFormat = this.$wire.tableFormat;
            if (this.swDiag) {
                console.log('[SW-DIAG] init()', { currentSource: this.currentSource, wireFileId: this.$wire.fileId });
                this.$watch('currentSource', (val, old) => console.log('[SW-DIAG] currentSource', old, '\u2192', val));
                this.$watch('viewMode', (val, old) => console.log('[SW-DIAG] viewMode', old, '\u2192', val));
            }

            this.$nextTick(() => {
                this.checkOverflow();
                this._observePanels();
            });

            // サーバ側の activeSource 追従（Issue #433）に表示ペインを合わせる。
            // 抽出中に開くと activeSource は後から VLM 等へ切り替わるが、currentSource は
            // init() と fileId 変更でしか同期していなかったため、表示中のペインだけが
            // 古いソースに取り残され、本文が空のままになっていた。
            this.$watch(() => this.$wire.activeSource, (source) => this.syncSourceFromServer(source));

            this.$watch(() => this.$wire.fileId, () => {
                this.$nextTick(() => {
                    if (this.swDiag) console.log('[SW-DIAG] fileId changed \u2192 reset state');
                    this._resetForFileChange();
                });
            });
        },

        /**
         * \u30d5\u30a1\u30a4\u30eb\u5207\u66ff\u6642\u306e\u72b6\u614b\u30ea\u30bb\u30c3\u30c8\u3002$watch \u306e\u30b3\u30fc\u30eb\u30d0\u30c3\u30af\u672c\u4f53\u3092\u72ec\u7acb\u30e1\u30bd\u30c3\u30c9\u306b
         * \u5207\u308a\u51fa\u3057\u3066\u3044\u308b\u306e\u306f\u3001Alpine \u7121\u3057\u306e\u30e6\u30cb\u30c3\u30c8\u30c6\u30b9\u30c8\u304b\u3089\u76f4\u63a5\u547c\u3079\u308b\u3088\u3046\u306b\u3059\u308b\u305f\u3081
         * \uff08$watch \u81ea\u4f53\u306f Alpine \u306e\u30e9\u30a4\u30d5\u30b5\u30a4\u30af\u30eb\u304c\u7121\u3044\u3068\u5f35\u308c\u306a\u3044\uff09\u3002
         */
        /**
         * サーバが activeSource を切り替えたときに表示ペインを追従させる（Issue #433）。
         *
         * switchTab() 由来の変更では currentSource が既に一致しているため何もしない。
         * $watch のコールバック本体を独立メソッドにしているのは、_resetForFileChange と
         * 同じく Alpine 無しのユニットテストから直接呼べるようにするため。
         */
        syncSourceFromServer(source) {
            // 追従の記録は init() の $watch('currentSource') が swDiag 時に出す
            if (!source || source === this.currentSource) return;

            if (!this.isExpanded[source]) this.overflowDetected = false;
            this.currentSource = source;
            this.viewMode = 'rendered';
            this.rawPreviewText = null;
            this.rawPreviewLoading = false;

            this.$nextTick(() => this.checkOverflow());
        },

        _resetForFileChange() {
            // contentAreaId \u306f init() \u6642\u306b config \u304b\u3089\u713c\u304d\u8fbc\u307e\u308c\u305f\u56fa\u5b9a\u5024\u306e\u307e\u307e\u3002
            // \u30eb\u30fc\u30c8\u8981\u7d20\u306f fileId \u5909\u66f4\u6642\u3082\u518d\u751f\u6210\u3055\u308c\u305a morph \u3055\u308c\u308b\u3060\u3051\u306a\u306e\u3067\u3001
            // \u3053\u3053\u3067 $wire.fileId \u304b\u3089\u660e\u793a\u7684\u306b\u518d\u8a08\u7b97\u3057\u306a\u3044\u3068\u65e7\u30d5\u30a1\u30a4\u30eb\u306e id \u3092
            // \u63a2\u3057\u7d9a\u3051\u30012 \u4ef6\u76ee\u4ee5\u964d\u306e\u30d5\u30a1\u30a4\u30eb\u3067 overflow \u691c\u51fa\u304c\u6a5f\u80fd\u3057\u306a\u304f\u306a\u308b\u3002
            this.contentAreaId = 'file-inspector-content-' + (this.$wire.fileId ?? '0');
            this.currentSource = this.$wire.activeSource;
            this.rawPreviewText = null;
            this.rawPreviewLoading = false;
            this.viewMode = 'rendered';
            this.tableFormat = this.$wire.tableFormat;
            this.isExpanded = {};
            this.overflowDetected = false;
            this.checkOverflow();
            this._observePanels();
        },

        checkOverflow() {
            // 展開中はコンテナがクランプされておらず、clientHeight が scrollHeight に
            // 一致してしまう（常に overflow なし判定になる）。この状態で測定した結果を
            // 書き込むと、折りたたみ後に再計測されるまで false が残り続けてしまう。
            if (this.isExpanded[this.currentSource]) return;
            const el = document.getElementById(this.contentAreaId);
            if (el) {
                this.overflowDetected = el.scrollHeight > el.clientHeight + 2;
            }
        },

        collapse() {
            this.isExpanded[this.currentSource] = false;
            this.$nextTick(() => this.checkOverflow());
        },

        /**
         * Livewire \u306e\u30e2\u30fc\u30d5\u51e6\u7406\u306f\u975e\u540c\u671f\u3067\u5b8c\u4e86\u3059\u308b\u305f\u3081\u3001$nextTick \u76f4\u5f8c\u306e DOM \u306f
         * \u307e\u3060 x-show \u306e\u53cd\u6620\uff08Markdown \u672c\u6587\u306e\u8868\u793a\u5207\u66ff\u306a\u3069\uff09\u304c\u7d42\u308f\u3063\u3066\u3044\u306a\u3044\u3053\u3068\u304c\u3042\u308b\u3002
         * \u305d\u306e\u72b6\u614b\u3067 checkOverflow() \u3092\u547c\u3076\u3068\u3001\u672c\u6765\u306f\u307f\u51fa\u3059\u306f\u305a\u306e\u5185\u5bb9\u91cf\u3067\u3082
         * scrollHeight \u304c\u53e4\u3044\uff08\u5c0f\u3055\u3044\uff09\u5024\u306e\u307e\u307e\u8a08\u6e2c\u3055\u308c\u3066\u3057\u307e\u3046\u3002
         * ResizeObserver \u3067\u5404\u30bd\u30fc\u30b9\u30d1\u30cd\u30eb\u306e\u5b9f\u30b5\u30a4\u30ba\u5909\u5316\u3092\u76e3\u8996\u3057\u3001
         * \u30e2\u30fc\u30d5\u306e\u5b8c\u4e86\u30bf\u30a4\u30df\u30f3\u30b0\u306b\u4f9d\u5b58\u305b\u305a\u518d\u8a08\u6e2c\u3059\u308b\u3002
         */
        _observePanels() {
            // コンテナが見つからない場合でも、旧パネルを指したままの observer を
            // 残すと解放されない。container の有無に関わらず必ず disconnect する。
            if (this._resizeObserver) {
                this._resizeObserver.disconnect();
                this._resizeObserver = null;
            }
            if (typeof ResizeObserver === 'undefined') return;
            const container = document.getElementById(this.contentAreaId);
            if (!container) return;
            this._resizeObserver = new ResizeObserver(() => this.checkOverflow());
            Array.from(container.children).forEach((child) => this._resizeObserver.observe(child));
        },

        isActive(source, mode = null) {
            if (mode !== null) return this.currentSource === source && this.viewMode === mode;
            return this.currentSource === source;
        },

        switchTab(source, mode = 'rendered') {
            if (this.currentSource === source && (source !== 'vlm' || this.viewMode === mode)) return;
            if (this.swDiag) console.log('[SW-DIAG] switchTab()', { source, mode, from: this.currentSource });
            // 切替先が既に展開済み（isExpanded 共有キー等）なら false を強制しない。
            // checkOverflow() は展開中は測定自体を skip するため、ここでリセットすると
            // 折りたたむまで false のまま固定されてしまう。
            if (!this.isExpanded[source]) this.overflowDetected = false;
            this.currentSource = source;
            this.viewMode = mode;

            this.$wire.switchSource(source);

            if (source === 'vlm' && mode === 'raw' && this.rawPreviewText === null) {
                this.rawPreviewLoading = true;
                this.$wire.requestPreviewText('raw');
            } else {
                this.$nextTick(() => this.checkOverflow());
            }
        },

        setTableFormat(format) {
            if (this.tableFormat === format) return;
            this.tableFormat = format;
            this.rawPreviewText = null;
            this.rawPreviewLoading = true;
            this.$wire.setTableFormat(format);
        },

        isTableFormat(format) {
            return this.tableFormat === format;
        },

        handlePreviewTextReady(event) {
            const { purpose, text } = event.detail || {};
            if (purpose === 'raw') {
                this.rawPreviewText = text || '';
                this.rawPreviewLoading = false;
                this.viewMode = 'raw';
                this.$nextTick(() => this.checkOverflow());
                return;
            }
            if (purpose === 'copy') {
                this.copyToClipboard(text || '');
                this._resetActionState('copy');
                return;
            }
            if (purpose && purpose.startsWith('download:')) {
                const type = purpose.split(':', 2)[1] || 'text';
                this.downloadText(text || '', type);
                this._resetActionState('download');
            }
        },

        copyText() {
            const text = this._getVisibleText();
            if (!text) return;
            this.actionState.copy.loading = true;
            this.actionState.copy.success = false;
            this.copyToClipboard(text).then(() => this._resetActionState('copy'));
        },

        downloadFile() {
            const text = this._getVisibleText();
            if (!text) return;
            const type = this.currentSource === 'vlm' ? 'markdown'
                : (this.currentSource === 'structured' ? 'json' : 'text');
            this.actionState.download.loading = true;
            this.actionState.download.success = false;
            this.downloadText(text, type);
            this._resetActionState('download');
        },

        _getVisibleText() {
            const contentBody = document.getElementById(this.contentAreaId);
            if (!contentBody) return '';
            if (this.currentSource === 'vlm' && this.viewMode === 'raw') {
                return this.rawPreviewText || '';
            }
            if (this.currentSource === 'vlm') {
                return contentBody.querySelector('[x-show*="isActive"][x-show*="vlm"][x-show*="rendered"]')?.textContent?.trim() || '';
            }
            if (this.currentSource === 'tika') {
                return contentBody.querySelector('[x-show="isActive(\'tika\')"] pre')?.textContent?.trim() || '';
            }
            if (this.currentSource === 'structured') {
                return contentBody.querySelector('[x-show="isActive(\'structured\')"] pre')?.textContent?.trim() || '';
            }
            return '';
        },

        _resetActionState(key) {
            this.actionState[key].loading = false;
            this.actionState[key].success = true;
            setTimeout(() => { this.actionState[key].success = false; }, 2000);
        },

        async copyToClipboard(text) {
            if (!text) return;
            if (navigator.clipboard) { await navigator.clipboard.writeText(text); return; }
            const ta = document.createElement('textarea');
            ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select(); document.execCommand('copy');
            document.body.removeChild(ta);
        },

        downloadText(text, type = 'text') {
            if (!text) return;
            const blob = new Blob([text], { type: type === 'json' ? 'application/json' : 'text/plain' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = (config.filename || 'extracted') + (type === 'json' ? '.json' : (type === 'markdown' ? '.md' : '.txt'));
            a.click();
            window.URL.revokeObjectURL(url);
        }
    };
}
