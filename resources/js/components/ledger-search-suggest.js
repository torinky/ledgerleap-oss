const ledgerSearchSuggest = () => ({
    open: false,
    selectedIndex: -1,
    localSearch: '',
    searchUpdateTimer: null,
    lastCompositionEndAt: 0,
    compositionDepth: 0,
    commitDebounceMs: 250,

    dlog(event, payload) {
        if (!window.__ledgerSearchDebug) return;
        try {
            const ts = new Date().toISOString().slice(11, 23);
            console.log('[ledgerSearchSuggest ' + ts + '] ' + event, payload || {});
        } catch {
            // console がない環境では無視
        }
    },

    get localEmpty() {
        return !this.localSearch;
    },
    get recentCount() {
        return this.$wire.recentSearches?.length || 0;
    },
    get savedItems() {
        const result = [];
        for (const s of (this.$wire.savedSearches || [])) {
            const key = (s.name || '').trim();
            if (key === '') continue;
            result.push({
                key: 'sv-' + s.id,
                id: s.id,
                label: s.name,
                section: 'saved',
                conditions: s.conditions,
                scopeLabel: s.scope_label || '',
            });
        }
        return result;
    },
    get relatedCount() {
        return this.localEmpty ? 0 : (this.$wire.querySuggestions?.length || 0);
    },
    get showRecent() {
        if (this.recentCount === 0) return false;
        if (this.localSearch !== '' && this.relatedCount >= 2) return false;
        return true;
    },
    get showPopularFallback() {
        return !this.localEmpty && this.relatedCount === 0 && (this.$wire.popularKeywords?.length || 0) > 0;
    },

    _dlogPopularDiagnostics() {
        if (this._dlogRunning) return;
        this._dlogRunning = true;
        try {
            this.dlog('popular diagnostics', {
                localSearch: this.localSearch,
                localEmpty: this.localEmpty,
                wireSearch: this.$wire.search,
                wirePopularKeywords_length: (this.$wire.popularKeywords || []).length,
                wirePopularKeywords_sample: (this.$wire.popularKeywords || []).slice(0, 3).map(p => p.keyword),
                showRecent: this.showRecent,
                showPopularFallback: this.showPopularFallback,
                recentCount: this.recentCount,
                relatedCount: this.relatedCount,
            });
        } finally {
            this._dlogRunning = false;
        }
    },

    _buildRecentSeen() {
        const seen = new Set();
        if (this.showRecent) {
            for (const r of (this.$wire.recentSearches || [])) {
                const key = (r.label || '').trim();
                if (key !== '') seen.add(key);
            }
        }
        return seen;
    },

    _buildRelatedSeen() {
        const seen = this._buildRecentSeen();
        for (const q of (this.$wire.querySuggestions || [])) {
            const key = (q.query_text || '').trim();
            if (key !== '') seen.add(key);
        }
        return seen;
    },

    get recentItems() {
        if (!this.showRecent) return [];
        const result = [];
        for (const r of (this.$wire.recentSearches || [])) {
            const key = (r.label || '').trim();
            if (key === '') continue;
            result.push({
                key: 'r-' + (r.id || result.length),
                label: r.label,
                section: 'recent',
                searchCount: r.result_count || 0,
                conditions: r.conditions,
            });
        }
        return result;
    },

    get relatedItems() {
        const seen = this._buildRecentSeen();
        const result = [];
        for (const q of (this.$wire.querySuggestions || [])) {
            const key = (q.query_text || '').trim();
            if (key === '' || seen.has(key)) continue;
            result.push({
                key: 'q-' + result.length,
                label: q.query_text,
                section: 'related',
                searchCount: q.search_count || 0,
                queryText: q.query_text,
            });
        }
        return result;
    },

    get popularItems() {
        if (this.localSearch !== '') return [];
        const seen = this._buildRelatedSeen();
        const result = [];
        for (const p of (this.$wire.popularKeywords || [])) {
            const key = (p.keyword || '').trim();
            if (key === '' || seen.has(key)) continue;
            result.push({
                key: 'p-' + result.length,
                label: p.keyword,
                section: 'popular',
                searchCount: p.search_count || 0,
                keyword: p.keyword,
            });
        }
        return result;
    },

    get totalItems() {
        return this.recentItems.length + this.relatedItems.length + this.popularItems.length;
    },

    getUnifiedSuggestionsForNav() {
        const result = [];
        for (const r of (this.recentItems || [])) result.push(r);
        for (const q of (this.relatedItems || [])) result.push(q);
        for (const p of (this.popularItems || [])) result.push(p);
        return result;
    },

    get hasItems() {
        return this.totalItems > 0;
    },

    get popularStartIndex() {
        let start = 0;
        if (this.showRecent) start += this.recentCount;
        start += this.relatedCount;
        return start;
    },

    get inputTokens() {
        return (this.localSearch || '').split(/[\s\u3000]+/).filter(t => t.length > 0);
    },

    highlight(text) {
        if (!text || this.inputTokens.length === 0) {
            return this.escapeHtml(text || '');
        }
        const escaped = this.escapeHtml(text);
        const pattern = this.inputTokens
            .map(t => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
            .filter(t => t.length > 0)
            .join('|');
        if (!pattern) return escaped;
        const re = new RegExp('(' + pattern + ')', 'g');
        return escaped.replace(re, '<strong class="font-bold text-primary">$1</strong>');
    },

    escapeHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    },

    navigateDown() {
        if (this.totalItems > 0) {
            this.selectedIndex = (this.selectedIndex + 1) % this.totalItems;
        }
    },

    navigateUp() {
        if (this.totalItems > 0) {
            this.selectedIndex = this.selectedIndex <= 0 ? this.totalItems - 1 : this.selectedIndex - 1;
        }
    },

    selectCurrent() {
        if (this.selectedIndex < 0) return;
        event.preventDefault();
        const items = this.getUnifiedSuggestionsForNav();
        const item = items[this.selectedIndex];
        if (!item) return;
        this.selectUnified(item);
        this.open = false;
        this.selectedIndex = -1;
    },

    selectUnified(item) {
        if (!item) return Promise.resolve();
        if (item.section === 'recent') {
            return this.$wire.applySearch(item.conditions);
        } else if (item.section === 'related') {
            return this.$wire.applyQuerySuggestion(item.queryText);
        } else if (item.section === 'popular') {
            return this.$wire.applyKeywordSearch(item.keyword);
        }
        return Promise.resolve();
    },

    onEnterKey(e) {
        const isIMEEvent = e.isComposing
            || e.keyCode === 229
            || this.isComposing
            || this.compositionDepth > 0;
        const recentComposition = Date.now() - this.lastCompositionEndAt < 100;
        if (isIMEEvent) {
            return;
        }
        if (recentComposition) {
            return;
        }
        if (this.open && this.hasItems && this.selectedIndex >= 0) {
            console.log('[ledgerSearchSuggest] onEnterKey → selectCurrent', { selectedIndex: this.selectedIndex });
            this.selectCurrent();
        } else {
            console.log('[ledgerSearchSuggest] onEnterKey → sendSearchRequest', { open: this.open, hasItems: !!this.hasItems, selectedIndex: this.selectedIndex });
            this.sendSearchRequest();
        }
    },

    onSpaceKey(e) {
        const isIMEEvent = e.isComposing
            || e.keyCode === 229
            || this.isComposing
            || this.compositionDepth > 0;
        if (isIMEEvent) {
            this.dlog('onSpaceKey skip (IME)', { depth: this.compositionDepth, keyCode: e.keyCode });
            return;
        }
        this.dlog('onSpaceKey commit', {});
        setTimeout(() => {
            this.scheduleSuggestions();
        }, 0);
    },

    syncLocalFromInput() {
        this.localSearch = this.$wire.search || '';
    },

    /**
     * ツリーの絞り込みを検索窓へ映す（ADD-20c Phase 5 / §7.2、ツリー → 検索窓）。
     *
     * 置き換えるのは `#` の付いた語だけで、本文キーワードはそのまま残す。
     * 検索窓に打った本文の語がツリーを触るたびに消えると、2 つの入口が同じ 1 本の
     * 条件を編集しているという関係が壊れる。
     *
     * `$wire.search` は書き換えない。書き換えると検索が走ってしまう。
     * 未実行の状態は `localSearch !== $wire.search` で表され、確定の帯がそれを見る。
     */
    applyTreeScope(tokens, initial = false) {
        // **無視してよいのは初回の通知だけである。**
        //
        // ツリーは localStorage から絞り込みを復元するため、開いた時点で両側に値がありうる。
        // そのときは確定済みの検索を正とする（結果の一覧を出しているのはそちらだから）。
        //
        // 当初この判定を `localSearch === $wire.search` で書いたが、**確定後は常に
        // その状態になる**ため、ツリーの編集がすべて無視されるようになっていた。
        // ツリーの絞り込みをクリアしても検索窓の `#` が消えない、という形で表に出た
        // （2026-08-09 実機指摘）。初回かどうかは呼び出し側が知っているので、そちらから渡す。
        if (initial && (this.$wire.scopeActiveTokens || []).length > 0) {
            return;
        }

        const keywords = String(this.localSearch || '')
            .split(/\s+/)
            .filter((word) => word !== '' && !word.startsWith('#'));

        const next = [...(tokens || []), ...keywords].join(' ');

        // 値が同じなら書かない。ツリー側と同じ停止条件（往復の収束）。
        if (next === String(this.localSearch || '')) {
            return;
        }

        this.localSearch = next;
        this.scheduleSuggestions();
    },

    /**
     * 未反映かどうかを知らせる（ADD-20c Phase 6 / §7.4）。
     *
     * 帯はレコード一覧の直上に置くため、この Alpine スコープの外にある。
     * `localSearch` はクライアントにしか無い値なので、`window` のイベントで渡す。
     *
     * 判定は `localSearch !== $wire.search` の 1 本である。ツリーから入った語も
     * `applyTreeScope()` が `localSearch` へ書くため、同じ判定に乗る。
     */
    publishPending() {
        if (typeof window === 'undefined') {
            return;
        }

        const local = String(this.localSearch || '');

        window.dispatchEvent(
            new CustomEvent('ledger-search-pending-changed', {
                detail: { pending: local !== String(this.$wire.search || ''), value: local },
            })
        );
    },

    /**
     * 確定した検索範囲をツリーへ返す（検索窓 → ツリー）。
     *
     * 運ぶのは `scopeActiveTokens`（名前に一致したトークン）だけで、本文キーワードは運ばない。
     * ツリーの絞り込みは名前への部分一致なので、本文にしか無い語を流すとどのフォルダ名にも
     * 当たらずツリーが空になる。レコードは出ているのに構造が消えるという、最も読めない状態になる。
     */
    publishScopeToTree() {
        if (typeof window === 'undefined') {
            return;
        }

        window.dispatchEvent(
            new CustomEvent('ledger-search-scope-applied', {
                detail: { tokens: this.$wire.scopeActiveTokens || [] },
            })
        );
    },

    onLocalInput() {
        this.open = true;
        if (this.isComposing || this.compositionDepth > 0) {
            this.dlog('onLocalInput skipped (IME composing)', { depth: this.compositionDepth });
            return;
        }
        this.dlog('onLocalInput', { localSearch: this.localSearch });
        this.scheduleSuggestions();
    },

    scheduleSuggestions() {
        if (this.searchUpdateTimer) {
            clearTimeout(this.searchUpdateTimer);
        }
        this.searchUpdateTimer = setTimeout(() => {
            this.commitSuggestions();
        }, this.commitDebounceMs);
    },

    commitSuggestions() {
        if (this.searchUpdateTimer) {
            clearTimeout(this.searchUpdateTimer);
            this.searchUpdateTimer = null;
        }
        const newValue = String(this.localSearch == null ? '' : this.localSearch);
        // 新一覧では、値が前に送ったものと同じなら送らない。@click.away と @blur から、ページのどこを押しても呼ばれるため、
        // 送ると、そのたびに親の全描画（記録のセルを組み直す数秒の往復）が走る（#514 §5-21）。
        // 旧一覧は従来どおり送る（共有の部品。新一覧だけ絞る）。
        if (this.$el.closest('.ll-shell') && newValue === this.lastCommittedSuggestions) {
            return;
        }
        this.lastCommittedSuggestions = newValue;
        this.dlog('commitSuggestions', { local: newValue });
        this.$wire.updateSuggestions(newValue);
    },

    sendSearchRequest() {
        const newValue = String(this.localSearch == null ? '' : this.localSearch);
        console.log('[ledgerSearchSuggest] sendSearchRequest', { value: newValue, wire: !!this.$wire, executeSearch: typeof this.$wire.executeSearch });
        this.open = false;
        this.selectedIndex = -1;
        // 検索の実行で、サーバが候補も組み直す。直後の blur で同じ値を送り直さない。
        this.lastCommittedSuggestions = newValue;
        this.$wire.executeSearch(newValue);
    },

    init() {
        console.log('[ledgerSearchSuggest] init', { search: this.$wire.search });

        this.isComposing = false;
        this.localSearch = this.$wire.search || '';
        // 最初の値は、サーバが描画のときに候補を組んである。変わるまで送らない。
        this.lastCommittedSuggestions = this.localSearch;

        // Sync localSearch when server commits search (Enter, applySearch, applyKeywordSearch, etc.)
        this.$watch('$wire.search', val => {
            this.localSearch = val || '';
            // サーバが検索語を変えた（確定、保存した検索、タグを押す）あとは、サーバが候補も組み直している。
            // 直前に送った値を合わせておく（合わせないと、手で元の語へ戻したときの更新が抑止される）。
            this.lastCommittedSuggestions = this.localSearch;
            this.publishPending();
        });

        // ADD-20c Phase 6: 未反映の帯は両側の変化で出入りする。
        this.$watch('localSearch', () => {
            this.publishPending();
        });

        this.publishPending();

        // ADD-20c Phase 5: 検索が確定して検索範囲が決まったらツリーへ返す。
        // 監視するのが `$wire.search` ではなく `scopeActiveTokens` なのは、運ぶものが
        // 名前に一致したトークンだけだからである（§7.2）。
        this.$watch('$wire.scopeActiveTokens', () => {
            this.publishScopeToTree();
        });

        // 初期表示の優先順位（ADD-20c Phase 5）。
        //
        // ツリーの絞り込みは `localStorage` から復元されるため、ページを開いた時点で
        // 両側に値がありうる。どちらを正とするかを決めておかないと、片方が黙って消える。
        //
        // 確定済みの検索がある側を正とする。結果の一覧を出しているのはそちらだからである。
        // 検索範囲が空のときだけ、ツリーへ「今の絞り込みを送れ」と頼む。頼まないと、
        // ツリーだけが絞られていて検索窓は空、という食い違ったまま何の手掛かりも出ない状態になる。
        if ((this.$wire.scopeActiveTokens || []).length > 0) {
            this.publishScopeToTree();
        } else if (typeof window !== 'undefined') {
            window.dispatchEvent(new CustomEvent('ledger-search-scope-requested'));
        }

        // Window-level Escape handler
        this._escHandler = (e) => {
            if (e.key !== 'Escape') return;
            console.log('[ledgerSearchSuggest] Escape', { open: this.open, localSearch: this.localSearch });
            if (this.open) {
                // 1回目: パネル閉じるのみ (サーバ更新は不要)
                this.open = false;
                this.selectedIndex = -1;
            } else if (this.localSearch !== '') {
                // 2回目: 入力クリア
                this.localSearch = '';
                this.$wire.clearSearch();
            }
        };
        window.addEventListener('keydown', this._escHandler);

        this.$nextTick(() => {
            const input = this.$root.querySelector('input[type="search"]');
            console.log('[ledgerSearchSuggest] input found:', !!input, input?.type);
            if (!input) return;

            input.addEventListener('compositionstart', () => {
                this.compositionDepth += 1;
                this.isComposing = true;
            });

            input.addEventListener('compositionend', () => {
                this.compositionDepth = Math.max(0, this.compositionDepth - 1);
                if (this.compositionDepth === 0) {
                    this.isComposing = false;
                }
                this.lastCompositionEndAt = Date.now();
                requestAnimationFrame(() => {
                    this.localSearch = input.value || '';
                });
            });

            // Explicit Enter handler on the native input
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    console.log('[ledgerSearchSuggest] Enter keydown', { composing: e.isComposing, depth: this.compositionDepth, localSearch: this.localSearch });
                    e.preventDefault();
                    this.onEnterKey(e);
                }
            });
        });
    },
});

export default ledgerSearchSuggest;
