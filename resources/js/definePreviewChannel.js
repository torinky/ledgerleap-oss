// 入力画面のプレビュー（#542 X8）。編集の画面から、プレビュー（iframe と新しいタブ）へ未保存の定義を渡す。
// 同じ端末の同じ origin の中だけで渡る。BroadcastChannel で合図し、あとから開いたプレビューのため、ローカルの領域にも置く。
// 鍵はサーバ（App\Support\DefinePreviewChannel）が決める。テナント、利用者、定義で分かれる。
// 台帳フォーム v2 の ledgerStoredChannel.js と同じ作り。

/** 置いたまま忘れた下書きを、あとから開いた保存済みの定義に被せない。 */
export const DRAFT_MAX_AGE_MS = 60 * 60 * 1000;

const storage = () => { try { return window.localStorage; } catch { return null; } };

/** @param {string} key @param {object} draft */
export function publishDraft(key, draft) {
    const st = storage();
    try { st?.setItem(key, JSON.stringify({ at: Date.now(), draft })); } catch { /* 容量や無効化。合図だけで続ける */ }
    try {
        const channel = new BroadcastChannel(key);
        channel.postMessage(draft);
        channel.close();
    } catch { /* BroadcastChannel の無い環境。ローカルの領域の変更で追う */ }
}

/** @returns {object|null} since（ミリ秒）以降に置かれた下書きだけ。先読みの枠が、開く合図を取りこぼしたときの拾い直しに使う。 */
export function readDraftSince(key, since) {
    try {
        const raw = storage()?.getItem(key);
        if (!raw) { return null; }
        const { at, draft } = JSON.parse(raw);
        return typeof at === 'number' && at >= since && draft && typeof draft === 'object' ? draft : null;
    } catch { return null; }
}

/** @returns {object|null} */
export function readDraft(key, now = Date.now()) {
    try {
        const raw = storage()?.getItem(key);
        if (!raw) { return null; }
        const { at, draft } = JSON.parse(raw);
        return typeof at === 'number' && now - at <= DRAFT_MAX_AGE_MS && draft && typeof draft === 'object' ? draft : null;
    } catch { return null; }
}

/** @returns {() => void} 購読をやめる関数 */
export function subscribeDraft(key, onDraft) {
    let channel = null;
    try {
        channel = new BroadcastChannel(key);
        channel.onmessage = (event) => { if (event.data && typeof event.data === 'object') { onDraft(event.data); } };
    } catch { /* storage イベントで追う */ }
    const onStorage = (event) => {
        if (event.key !== key) { return; }
        const draft = readDraft(key);
        if (draft) { onDraft(draft); }
    };
    window.addEventListener('storage', onStorage);
    return () => { channel?.close(); window.removeEventListener('storage', onStorage); };
}
