// 台帳フォーム v2 のローカル下書き（#527 の段階 5、計画 §5.8）。
// 入力途中の値を、ブラウザの localStorage に残し、開いたときに戻すかを尋ねる。
//
// 決まっていること:
// - 鍵は「テナント、利用者、作成か編集か、台帳定義 ID か記録 ID」。別の利用者と別のテナントの下書きは読まない
// - 保持は 7 日。過ぎたものは読むときに消す
// - 添付の中身は残さない。名前だけを残し、戻したあと付け直してもらう
// - 保存に成功したら消す。ログアウトで、その利用者の下書きを全部消す
// - 残してよいかの判定は shouldKeepLocalDraft の 1 か所（今は常に残す。将来、秘密区分で分けるときはここだけ直す）
//
// 保存先（storage）は引数で受ける。localStorage は私的な窓や容量超過で例外を投げるので、呼び出しは握りつぶさずここで包む。

export const DRAFT_PREFIX = 'll-form-draft:v1:';
export const DRAFT_TTL_MS = 7 * 24 * 60 * 60 * 1000;

/**
 * 残してよい台帳か。今は常に残す（計画 §7 の問い 2 の回答）。
 * 台帳定義の実効の秘密区分を受け取る形にしてあり、分けるときはこの関数だけを直す。
 *
 * @param {unknown} _effectiveConfidentialityLevel
 */
export function shouldKeepLocalDraft(_effectiveConfidentialityLevel) {
    return true;
}

const part = (value) => encodeURIComponent(String(value ?? ''));

/** @param {{tenantId: string, userId: string|number, mode: 'create'|'edit', targetId: string|number}} scope */
export function draftKey({ tenantId, userId, mode, targetId }) {
    return `${DRAFT_PREFIX}${part(tenantId)}:${part(userId)}:${part(mode)}:${part(targetId)}`;
}

/** 添付の列を外した値（中身は残さない）。 */
export function stripFiles(values, fileColumnIds) {
    const skip = new Set((fileColumnIds ?? []).map(String));
    return Object.fromEntries(Object.entries(values ?? {}).filter(([id]) => !skip.has(String(id))));
}

const norm = (v) => (Array.isArray(v) ? v.filter((x) => x !== null && x !== '').map(String) : v == null ? '' : String(v).trim());
const same = (a, b) => JSON.stringify(norm(a)) === JSON.stringify(norm(b));

/**
 * 開いたときの値から変わった項目（添付の列は除く）。
 *
 * @returns {Array<{id: string, value: unknown}>}
 */
export function changedFields(values, original, fileColumnIds) {
    const current = stripFiles(values, fileColumnIds);
    const base = stripFiles(original, fileColumnIds);
    return Object.entries(current)
        .filter(([id, value]) => !same(value, base[id]))
        .map(([id, value]) => ({ id, value }));
}

/**
 * 残す下書き。値のうち、開いたときから変わった項目だけを持つ（残りは開き直せば同じ値が出る）。
 * 変わった項目も、添付の名前も無ければ null（残すものが無い）。
 *
 * @param {{values: object, original: object, fileColumnIds: Array<string|number>, fileNames: Record<string, string[]>, baseLatestDiffId: number|null, now: number}} input
 */
export function buildDraft({ values, original, fileColumnIds, fileNames, baseLatestDiffId, now }) {
    const fields = changedFields(values, original, fileColumnIds);
    const files = Object.fromEntries(Object.entries(fileNames ?? {}).filter(([, names]) => names?.length));
    if (fields.length === 0 && Object.keys(files).length === 0) {
        return null;
    }

    return { v: 1, savedAt: now, baseLatestDiffId: baseLatestDiffId ?? null, fields, files };
}

function safe(fn, fallback) {
    try {
        return fn();
    } catch {
        return fallback;
    }
}

/** @returns {boolean} 書けたか。書けなくても画面は止めない。 */
export function writeDraft(storage, key, draft) {
    return safe(() => {
        storage.setItem(key, JSON.stringify(draft));
        return true;
    }, false);
}

/**
 * 下書きを読む。保持期間を過ぎたもの、壊れたもの、形の違うものは、消して null を返す。
 *
 * @returns {{v: number, savedAt: number, baseLatestDiffId: number|null, fields: Array<{id: string, value: unknown}>, files: Record<string, string[]>}|null}
 */
export function readDraft(storage, key, now) {
    const raw = safe(() => storage.getItem(key), null);
    if (raw === null) {
        return null;
    }
    const draft = safe(() => JSON.parse(raw), null);
    const valid = draft && draft.v === 1 && typeof draft.savedAt === 'number' && Array.isArray(draft.fields)
        && now - draft.savedAt <= DRAFT_TTL_MS && draft.savedAt <= now + 60_000;
    if (!valid) {
        clearDraft(storage, key);

        return null;
    }

    return draft;
}

export function clearDraft(storage, key) {
    safe(() => storage.removeItem(key), undefined);
}

/** ログアウトで、その利用者の下書きを全部消す（どのテナントのものも）。 */
export function clearUserDrafts(storage, userId) {
    const keys = safe(() => Array.from({ length: storage.length }, (_, i) => storage.key(i)), []);
    const owner = part(userId);
    keys.filter((k) => k && k.startsWith(DRAFT_PREFIX) && k.slice(DRAFT_PREFIX.length).split(':')[1] === owner)
        .forEach((k) => clearDraft(storage, k));
}

if (typeof window !== 'undefined') {
    window.llLocalDraft = { draftKey, shouldKeepLocalDraft, buildDraft, writeDraft, readDraft, clearDraft, clearUserDrafts, changedFields, stripFiles };
}

const clone = (value) => JSON.parse(JSON.stringify(value ?? {}));
const show = (v) => (Array.isArray(v) ? v.filter((x) => x !== null && x !== '').join('、') : v == null ? '' : String(v));
const two = (n) => String(n).padStart(2, '0');
const stamp = (ms) => { const d = new Date(ms); return `${d.getMonth() + 1}/${d.getDate()} ${two(d.getHours())}:${two(d.getMinutes())}`; };

/**
 * 通信が届かなかった失敗のトースト（PM-H15）。サーバの応答のある失敗は、サーバ側の文で出す。
 * Livewire は、通信が届かなかったとき、状態 503 と中身 null で失敗を知らせる。入力が端末に残っているときだけ出す。
 *
 * @param {number} status
 * @param {unknown} content
 * @param {boolean} dirty 開いたときから値が変わっているか
 * @param {{title: string, icon: string}|undefined} netFail 表示の文と、アイコンの HTML
 * @returns {object|null} Mary の `toast()` に渡す値、出さないときは null
 */
export function netFailureToast(status, content, dirty, netFail) {
    if (!netFail || !dirty || status !== 503 || content !== null) { return null; }
    return { toast: { type: 'error', title: netFail.title, description: null, position: 'toast-top toast-end', icon: netFail.icon, css: 'alert-error', timeout: 6000 } };
}

/**
 * フォームの Alpine（x-data）へ混ぜる、ローカル下書きの状態と操作。
 * 書くのは、値の変化から少し待ってから（毎打鍵では書かない）。復元を尋ねている間は書かない（残っている下書きを、開いたままの値で上書きしないため）。
 *
 * @param {{tenantId: string, userId: string|number, mode: 'create'|'edit', targetId: string|number, baseLatestDiffId: number|null, fileColumnIds: number[], names: Record<string, string>, level: unknown}} cfg
 */
export function llFormLocalDraft(cfg) {
    const storage = () => { try { return window.localStorage; } catch { return null; } };

    return {
        restoreOpen: false,
        restoreDiff: false,
        draftInfo: null,
        localSavedAt: '',
        fileNames: {},
        ldKey: null,
        ldBase: null,
        ldTimer: null,
        ldLeaving: false,

        ldInit() {
            const st = storage();
            if (cfg.mode === 'preview' || !st || !shouldKeepLocalDraft(cfg.level)) { return; }
            this.ldKey = draftKey(cfg);
            this.ldBase = clone(this.$wire.content);
            const draft = readDraft(st, this.ldKey, Date.now());
            if (draft) {
                this.draftInfo = this.ldInfo(draft);
                this.restoreOpen = true;
            }
            this.$watch(() => JSON.stringify(stripFiles(this.$wire.content, cfg.fileColumnIds)), () => this.ldSchedule());
            // 未保存のまま離れるときの、ブラウザの警告。離れる前に、書き込みを済ませる。
            this._ldUnload = (event) => {
                if (this.ldLeaving || !this.ldDirty()) { return; }
                this.ldWrite();
                event.preventDefault();
                event.returnValue = '';
            };
            window.addEventListener('beforeunload', this._ldUnload);
            // 通信が届かなかったとき、入力が端末に残っていることを伝える。先に書き込みを済ませる。
            if (cfg.netFail && window.Livewire && typeof window.Livewire.hook === 'function') {
                this._ldUnhook = window.Livewire.hook('request', ({ fail }) => fail(({ status, content }) => {
                    const toast = netFailureToast(status, content, this.ldDirty(), cfg.netFail);
                    if (toast === null) { return; }
                    this.ldWrite();
                    if (typeof window.toast === 'function') { window.toast(toast); }
                }));
            }
        },

        ldDestroy() {
            // 待っている書き込みは、捨てずに流す（画面の遷移の直前の入力を失わない）。捨てて離れる、保存済みのときは書かない。
            if (!this.ldLeaving && this.ldDirty()) { this.ldWrite(); }
            clearTimeout(this.ldTimer);
            if (this._ldUnload) { window.removeEventListener('beforeunload', this._ldUnload); }
            if (typeof this._ldUnhook === 'function') { this._ldUnhook(); }
        },

        /** 開いたとき（または最後の保存）から、値が変わっているか。作成も含む（anyChanged は編集だけを見る）。 */
        ldDirty() {
            return this.ldBase !== null && changedFields(this.$wire.content, this.ldBase, cfg.fileColumnIds).length > 0;
        },

        ldInfo(draft) {
            return {
                savedAt: stamp(draft.savedAt),
                fields: draft.fields.map((f) => ({ id: f.id, name: cfg.names[f.id] ?? f.id, before: show(this.ldBase[f.id]), after: show(f.value), value: f.value })),
                files: Object.values(draft.files ?? {}).flat(),
                versionAdvanced: cfg.mode === 'edit' && draft.baseLatestDiffId !== null && cfg.baseLatestDiffId !== null && draft.baseLatestDiffId !== cfg.baseLatestDiffId,
            };
        },

        ldSchedule() {
            if (!this.ldKey || this.restoreOpen) { return; }
            clearTimeout(this.ldTimer);
            this.ldTimer = setTimeout(() => this.ldWrite(), 1200);
        },

        ldWrite() {
            const st = storage();
            if (!st || !this.ldKey || this.restoreOpen) { return; }
            clearTimeout(this.ldTimer);
            const now = Date.now();
            const draft = buildDraft({ values: this.$wire.content, original: this.ldBase, fileColumnIds: cfg.fileColumnIds, fileNames: this.fileNames, baseLatestDiffId: cfg.baseLatestDiffId, now });
            if (!draft) { clearDraft(st, this.ldKey); this.localSavedAt = ''; return; }
            if (writeDraft(st, this.ldKey, draft)) { const d = new Date(now); this.localSavedAt = `${two(d.getHours())}:${two(d.getMinutes())}`; }
        },

        restoreDraft() {
            (this.draftInfo?.fields ?? []).forEach((f) => this.$wire.$set(`content.${f.id}`, f.value, false));
            this.restoreOpen = false;
            this.restoreDiff = false;
            this.ldSchedule();
        },

        discardDraft() {
            clearTimeout(this.ldTimer);
            const st = storage();
            if (st && this.ldKey) { clearDraft(st, this.ldKey); }
            this.restoreOpen = false;
            this.draftInfo = null;
            this.localSavedAt = '';
        },

        /** 保存に成功した。端末の下書きを消し、「開いたときの値」を今の値へ進める（保存済みを変更とは見ない）。 */
        ldSaved() {
            const st = storage();
            if (st && this.ldKey) { clearDraft(st, this.ldKey); }
            clearTimeout(this.ldTimer);
            this.ldBase = clone(this.$wire.content);
            this.initial = clone(this.$wire.content);
            this.fileNames = {};
            this.localSavedAt = '';
        },

        /** 離れる前の確認から: 端末に残して離れる。 */
        ldKeepAndLeave() { this.ldLeaving = true; this.ldWrite(); },

        /** 離れる前の確認から: 捨てて離れる。 */
        ldDiscardAndLeave() { this.ldLeaving = true; this.discardDraft(); },
    };
}

if (typeof window !== 'undefined') {
    window.llFormLocalDraftData = llFormLocalDraft;
}
