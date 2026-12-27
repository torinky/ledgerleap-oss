/**
 * 新一覧（#514）のフォルダドロワーのツリー表。
 *
 * モック v15 のツリー表のうち、端末の状態だけで決まるもの（開閉と名前で探す）を受け持つ。
 * サーバ（App\Livewire\Ledger\V2\FolderTree）は行の値と、照合用の正規化した名前を渡す。
 * 件数、最新、★、対象は操作のたびに Livewire が描き直す。
 *
 * 名前で探す:
 * - 自身の名前が一致する行と、一致する子孫を持つ祖先だけを見せる（モックの matches と同じ）。
 * - 一致のたびに祖先をたどり直すと行数に対して重くなるため、1 つの Set を 1 度だけ作る。
 * - 正規化（NFKC + 小文字）は PHP 側（FolderTree::normalize）と同じ規則にする。
 *
 * 対象のチェックは、押した分をここで溜め、1 通にまとめてサーバへ送る（#551）。押すたびに往復すると、
 * 複数入れるほど待ち時間が積み上がるためである。送るのは切り替えではなく、押した後に見えている状態
 * （入れたい / 外したい）にする。送る先は FolderTree::requestScopeToggles。
 *
 * @param {{search?: Object, parents?: Object, folders?: Object, defaults?: Array}} data
 * @returns {Object}
 */
export default function ledgerV2FolderTree(data) {
    const searchIndex = (data && data.search) || {};
    const parents = (data && data.parents) || {};
    const folderIds = (data && data.folders) || {};
    const defaults = (data && data.defaults) || [];

    // 押した分を送る待ち時間（ミリ秒）。この 1 通は描き直しを含まない（軽い）ため、短くてよい。
    const OPS_QUIET_MS = 300;
    const OPS_MAX_MS = 1200;
    // 一覧を描き直すまでの待ち時間（ミリ秒）。押し続けている間は描き直さず、手が止まってから 1 回だけ描く。
    // 人が続けて押す間隔（1 秒前後）をこの待ちで吸収する。長くするほど描き直しは減り、一覧の反映は遅れる。
    const RENDER_QUIET_MS = 1200;
    const RENDER_MAX_MS = 5000;
    // 楽観表示を戻すまでの猶予（ミリ秒）。サーバーが受け付けなかったとき（権限で弾かれた）の保険。
    const FALLBACK_MS = 3000;

    return {
        q: '',
        cacheQuery: null,
        cacheSet: null,
        // チェックを押してからサーバの真値が返るまでの楽観表示（行キー => 'true'|'false'|'mixed'）。
        pending: {},
        pendingFrom: {},
        // まだ送っていない切り替え（#551）。押した順に溜め、1 通にまとめて送る（描き直しは含まない）。
        queue: [],
        opsTimer: null,
        opsFirstAt: 0,
        opsInFlight: false,
        // 最後の描き直しの後で、押下が変わったか。描き直しの 1 通を出す条件。
        dirty: false,
        renderTimer: null,
        renderFirstAt: 0,
        renderInFlight: false,
        // 最後の描き直しに含めた行（受け付けられなかったときに楽観表示を戻す保険の対象）。
        burstKeys: [],
        // 今いるフォルダの強調。押した瞬間に先に切り替え、サーバの値（$wire.currentFolderId）が変わったら任せる。
        cur: null,
        open: (function () {
            const state = {};
            defaults.forEach(function (id) { state[id] = true; });
            try {
                const stored = JSON.parse(localStorage.getItem('ll.v2.folderTree') || '{}');
                Object.keys(stored).forEach(function (id) { state[id] = stored[id]; });
            } catch (_e) { /* localStorage が使えない環境では既定の開閉だけを使う */ }
            return state;
        })(),

        init() {
            this.$wire.$watch('currentFolderId', () => { this.cur = null; });
            // 端末が隠れるとき（別のタブ、アプリの切り替え）と、ページを離れるときは、待たずに送る。
            // 溜めたままにすると、押した印がサーバーへ届かない。visibilitychange はページが生きているので届く。
            // pagehide の送信は、間に合うかどうかはブラウザ次第である。
            this.onHidden = () => { if (document.visibilityState === 'hidden') { this.flushNow(); } };
            this.onPageHide = () => { this.flushNow(); };
            document.addEventListener('visibilitychange', this.onHidden);
            window.addEventListener('pagehide', this.onPageHide);
            // サーバの真値（triMap）が返ったら楽観表示を消し、morph が描く真値へ戻す。消すのは次の 2 つ。
            // - 押した時点の値から変わった行（確定した）。
            // - 押した値と一致した行（見た目は同じなので、真値に任せられる）。これが無いと、真値が動かない行は
            //   応答の後も楽観表示を握り続け、次のクリックを受け付けない。
            // A、B と続けて押しても、B の楽観表示を A の応答で巻き戻さないため、行ごとに見る。
            this.$wire.$watch('triMap', () => {
                Object.keys(this.pending).forEach((key) => {
                    const server = this.$wire.triMap[key] || 'false';
                    if (server !== this.pendingFrom[key] || server === this.pending[key]) {
                        delete this.pending[key];
                        delete this.pendingFrom[key];
                    }
                });
            });
        },

        /**
         * 端末の合図を外す（ドロワーが描き直されるたびに付け直すため）。
         * 溜めた分が残っていれば、ここで送ってから外す。ドロワーが描き直されると Alpine の状態ごと
         * 作り直されるため、送らずに放っておくと、押した印がサーバーへ届かない。
         */
        destroy() {
            document.removeEventListener('visibilitychange', this.onHidden);
            window.removeEventListener('pagehide', this.onPageHide);
            try { this.flushNow(); } catch (_e) { /* 描き直しの途中は送れないことがある */ }
        },

        /** 今いるフォルダか。押した直後は押した行（cur）、以降はサーバの値。 */
        isCur(id) {
            const now = this.cur !== null ? this.cur : this.$wire.currentFolderId;
            return now !== null && now !== undefined && Number(now) === Number(id);
        },

        isFolder(id) {
            return !!folderIds[id];
        },

        /**
         * チェックの見た目（対象の三状態）。押した直後は pending を優先し、
         * サーバの真値（$wire.triMap）が返るまでは楽観表示を保つ。
         * @param {string} key 行のキー（f<ID> か d<ID>）
         * @returns {string} 'true' | 'false' | 'mixed'
         */
        checkTri(key) {
            if (this.pending[key] !== undefined) { return this.pending[key]; }
            return this.$wire.triMap[key] || 'false';
        },

        /**
         * チェックを押したとき。見た目を先に切り替え（楽観）、送る分を溜める（#551）。
         * 溜めた分は scheduleOps が 1 通にまとめて親へ送る。連打は pending が残る間は受け付けない。
         * @param {string} key
         * @param {boolean} isFolder
         * @param {number} id
         */
        toggleCheck(key, isFolder, id) {
            if (this.pending[key] !== undefined) { return; }
            const current = this.$wire.triMap[key] || 'false';
            const next = current === 'true' ? 'false' : 'true';
            this.pending[key] = next;
            this.pendingFrom[key] = current;
            // 送るのは切り替えではなく、押した後に見えている状態そのもの（入れたい / 外したい）。
            // 切り替えとして送ると、親と子を続けて外したときに、子が「外れている → 入れる」になって戻ってしまう。
            this.queue.push({ kind: isFolder ? 'folder' : 'define', id: id, on: next === 'true' });
            this.scheduleOps();
        },

        /**
         * 押した分を送る時刻を決める。この 1 通は描き直しを含まない（軽い）ため、待ちは短くてよい。
         * 押し続けても待たせすぎないよう、最初の 1 件から OPS_MAX_MS で必ず送る。
         */
        scheduleOps() {
            const now = Date.now();
            if (this.opsFirstAt === 0) { this.opsFirstAt = now; }
            if (this.opsTimer !== null) { clearTimeout(this.opsTimer); }
            const left = Math.max(0, this.opsFirstAt + OPS_MAX_MS - now);
            this.opsTimer = setTimeout(() => this.flushOps(), Math.min(OPS_QUIET_MS, left));
        },

        /**
         * 溜めた押下を 1 通にまとめて親へ送る。この 1 通は描き直しを伴わない（受け口が renderless）。
         * 送信中に押された分は、応答を待って次の 1 通へ回す。
         */
        flushOps() {
            this.opsTimer = null;
            if (this.opsInFlight || this.queue.length === 0) { return; }
            this.opsFirstAt = 0;

            const ops = this.queue.slice();
            this.queue.length = 0;
            const keys = ops.map((op) => (op.kind === 'folder' ? 'f' : 'd') + op.id);

            this.dirty = true;
            this.burstKeys = this.burstKeys.concat(keys);
            this.opsInFlight = true;
            const settle = () => {
                this.opsInFlight = false;
                if (this.queue.length > 0) { this.scheduleOps(); }
                this.scheduleRender();
            };
            Promise.resolve(this.$wire.requestScopeToggles(ops)).then(settle, settle);
        },

        /**
         * 一覧を描き直す時刻を決める。押し続けている間は描き直さず、手が止まってから 1 回だけ描く。
         * 押した回数だけ描き直すのを避けるための要である（描き直しが重い）。
         * 押し続けても古くならないよう、最初の 1 件から RENDER_MAX_MS で必ず描く。
         */
        scheduleRender() {
            if (!this.dirty || this.opsInFlight || this.renderInFlight) { return; }
            const now = Date.now();
            if (this.renderFirstAt === 0) { this.renderFirstAt = now; }
            if (this.renderTimer !== null) { clearTimeout(this.renderTimer); }
            const left = Math.max(0, this.renderFirstAt + RENDER_MAX_MS - now);
            this.renderTimer = setTimeout(() => this.flushRender(), Math.min(RENDER_QUIET_MS, left));
        },

        /**
         * 一覧を 1 回描き直す。ツリーの真値（triMap）と、後回しにした記録が、この往復で届く。
         * 受け付けられなかった行（権限で弾かれた、対象の台帳が変わらない）は triMap が動かないため、
         * この往復の後に一定時間で楽観表示を戻す。戻さないと、偽の見た目のまま固まり、再クリックも効かない。
         */
        flushRender() {
            this.renderTimer = null;
            if (this.renderInFlight || this.opsInFlight || !this.dirty) { return; }
            this.renderFirstAt = 0;
            this.dirty = false;

            const keys = this.burstKeys.slice();
            this.burstKeys = [];
            this.renderInFlight = true;
            const settle = () => {
                this.renderInFlight = false;
                keys.forEach((key) => {
                    const optimistic = this.pending[key];
                    setTimeout(() => {
                        // 待つ間に同じ行を押し直していれば、新しい印を消さない（古い応答で巻き戻さない）。
                        if (this.pending[key] !== optimistic) { return; }
                        delete this.pending[key];
                        delete this.pendingFrom[key];
                    }, FALLBACK_MS);
                });
                if (this.queue.length > 0) { this.scheduleOps(); }
                this.scheduleRender();
            };
            Promise.resolve(this.$wire.renderScopeChanges()).then(settle, settle);
        },

        /**
         * 待たずに、押した分と描き直しを今すぐ出す（端末を隠すとき、ページを離れるとき、ドロワーが
         * 描き直されるとき）。送信中なら、応答を待つ側（settle）が次の分を回す。
         */
        flushNow() {
            if (this.opsTimer !== null) { clearTimeout(this.opsTimer); this.opsTimer = null; }
            if (this.renderTimer !== null) { clearTimeout(this.renderTimer); this.renderTimer = null; }
            this.opsFirstAt = 0;
            this.renderFirstAt = 0;

            if (!this.opsInFlight && this.queue.length > 0) { this.flushOps(); }
            if (!this.opsInFlight && !this.renderInFlight && this.dirty) { this.flushRender(); }
        },

        norm(value) {
            try { return String(value).normalize('NFKC').toLowerCase(); }
            catch (_e) { return String(value).toLowerCase(); }
        },

        get nq() {
            return this.norm(this.q.trim());
        },

        /**
         * 名前で探すに一致する行の集合。自身の一致に加え、祖先へ伝播させたものを含む。
         * @returns {Set<number>|null}
         */
        matchingSet() {
            if (this.cacheQuery === this.nq && this.cacheSet !== null) {
                return this.cacheSet;
            }

            const visible = new Set();
            if (this.nq) {
                Object.keys(searchIndex).forEach((key) => {
                    if ((searchIndex[key] || '').indexOf(this.nq) !== -1) {
                        visible.add(key);
                    }
                });
                let changed = true;
                while (changed) {
                    changed = false;
                    Array.from(visible).forEach((key) => {
                        const parent = parents[key];
                        if (parent && !visible.has(parent)) {
                            visible.add(parent);
                            changed = true;
                        }
                    });
                }
            }

            this.cacheQuery = this.nq;
            this.cacheSet = visible;

            return visible;
        },

        isOpen(id) {
            if (this.nq) { return true; }
            return !!this.open[id];
        },

        ancestorsOpen(key) {
            let parent = parents[key];
            let guard = 0;
            while (parent && guard < 500) {
                if (!this.isOpen(parent)) { return false; }
                parent = parents[parent];
                guard++;
            }
            return true;
        },

        visible(id) {
            if (this.nq) { return this.matchingSet().has(id); }
            return this.ancestorsOpen(id);
        },

        /**
         * すべてたたむ（モックの #collapseAll）。全フォルダをたたみ、ルート直下の行だけ見せる。端末に保存する。
         */
        collapseAll() {
            Object.keys(folderIds).forEach((id) => { this.open['f' + id] = false; });
            Object.keys(this.open).forEach((key) => { this.open[key] = false; });
            try { localStorage.setItem('ll.v2.folderTree', JSON.stringify(this.open)); } catch (_e) { /* 保存できなくてもたたむ */ }
        },

        toggleOpen(id) {
            this.open[id] = !this.open[id];
            try { localStorage.setItem('ll.v2.folderTree', JSON.stringify(this.open)); } catch (_e) { /* 保存できなくても開閉は効く */ }
        },

        /**
         * 畳んだレールのアイコンから開いたときの行き先（モックの data-openrail と data-focusfilter）。
         * ドロワーが開いた後に親が ll-rail-focus を送る。押したアイコンに縁のある節まで送る。
         * @param {string} target 'current' | 'scope' | 'search' | 'favorites'
         */
        focusSection(target) {
            // ドロワーの hidden が外れた後に送る（外れる前は focus も scrollIntoView も空振りする）。
            this.$nextTick(() => this.revealSection(target));
        },

        revealSection(target) {
            if (target === 'search') {
                if (this.$refs.treeSearch) { this.$refs.treeSearch.focus(); }
                return;
            }
            let el = null;
            if (target === 'favorites') {
                el = this.$el.querySelector('[data-ll-fav-section]');
            } else if (target === 'scope') {
                el = this.$el.querySelector('[data-ll-scope-summary]');
            } else if (target === 'current') {
                const id = this.$wire.currentFolderId;
                el = id ? this.$el.querySelector('[data-ll-key="f' + id + '"]') : null;
            }
            if (el && el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
            // キーボードの利用者がドロワーの中へ入れるよう、縁のある節の操作できる部品へフォーカスを送る（#518）。
            // ドロワーは DOM でレールより前にあり、開いただけでは Tab がドロワーへ戻らない。
            if (el) {
                const focusable = el.matches('button, a[href], input') ? el : (el.querySelector('.ll-v2-tn-label') || el.querySelector('button, a[href], input'));
                if (focusable) { focusable.focus({ preventScroll: true }); }
            }
        },

        escapeHtml(text) {
            return String(text).replace(/[&<>"]/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
            });
        },

        /** 一致した部分を <mark> で囲む。名前は必ずエスケープしてから埋め込む。 */
        hl(text) {
            const raw = String(text);
            if (!this.nq) { return this.escapeHtml(raw); }
            const escaped = this.q.trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            let pattern;
            try { pattern = new RegExp('(' + escaped + ')', 'gi'); }
            catch (_e) { return this.escapeHtml(raw); }
            return raw.split(pattern).map(function (part, index) {
                const safe = String(part).replace(/[&<>"]/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
                });
                return index % 2 === 1 ? '<mark>' + safe + '</mark>' : safe;
            }).join('');
        },
    };
}
