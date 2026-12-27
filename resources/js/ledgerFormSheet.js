// 台帳フォーム v2: サイドシートの入れ物（form-sheet-host）の純関数（#530 F8 S4）。
// 背面の一覧を inert にする対象の選び方と、一覧のリンクをシートで開くかの判定。

// inert の対象にしない要素。ダイアログ（担当者、コメントなどの共通の枠。シートの中の操作からも開く）と、描画に関わらない要素。
const KEEP_TAGS = ['DIALOG', 'STYLE', 'SCRIPT', 'LINK', 'TEMPLATE'];

/**
 * 背面になる要素。ホストと同じ親の兄弟だけ。
 * ホストの祖先に inert を付けるとシートも操作できなくなるため、祖先は選ばない。
 * ダイアログは、シートの中の操作から開く枠なので対象にしない。
 */
export function backgroundTargets(host) {
    const parent = host?.parentElement;
    return parent ? [...parent.children].filter((el) => el !== host && !KEEP_TAGS.includes(String(el.tagName ?? '').toUpperCase())) : [];
}

/** inert を付ける、外す。閉じるときは必ず外す側で呼ぶ。すでにその状態なら触らない（変化の監視が自分の書き込みで回らないように）。 */
export function setInert(elements, on) {
    elements.forEach((el) => {
        if (on && !el.hasAttribute('inert')) { el.setAttribute('inert', ''); }
        if (!on && el.hasAttribute('inert')) { el.removeAttribute('inert'); }
    });
}

/**
 * 一覧のリンクを押したとき、シートで開く指定（'edit:12' か 'create:3'）を返す。シートで開かないときは null（リンクの既定の動作に任せる）。
 * 修飾キー付き、新しいタブの指定（target が _blank）、シートの中のリンク、別テナントのリンクは対象外。
 * 一覧の編集と新規追加のリンクは、名前付きの target（ledgerEdit_{id} など）を持つが、通常のクリックはシートで開く（修飾キー付きが新しいタブ）。
 */
export function sheetSpec({ defaultPrevented = false, button = 0, ctrlKey = false, metaKey = false, shiftKey = false, altKey = false, linkTarget = '', inSheet = false, pathname = '', tenantId = '' }) {
    if (defaultPrevented || button !== 0 || ctrlKey || metaKey || shiftKey || altKey) { return null; }
    if (inSheet || linkTarget === '_blank') { return null; }
    const m = String(pathname).match(/^\/([^/]+)\/ledger\/(edit|create)\/(\d+)$/);
    if (!m || decodeURIComponent(m[1]) !== tenantId) { return null; }
    return `${m[2]}:${m[3]}`;
}

// 幅の変更（#530 F8 S7）。単位は px。最小は 28rem、最大は画面の 90%。保存はブラウザのローカル保存だけ（サーバへは送らない）。
export const SHEET_WIDTH_KEY = 'll.formSheet.width';

/** 幅の保存キー。テナント、利用者、台帳定義ごと（同じ端末でも別々）。どれかが空なら null（保存しない）。旧の単一キーは読まない。 */
export function widthKey(tenantId, userId, defineId) {
    const parts = [tenantId, userId, defineId].map((v) => String(v ?? '').trim());
    return parts.some((v) => v === '') ? null : `${SHEET_WIDTH_KEY}.${parts.join('.')}`;
}
export const SHEET_MIN_REM = 28;
export const SHEET_MAX_RATIO = 0.9;
export const SHEET_KEY_STEP_REM = 1;
export const SHEET_KEY_STEP_SHIFT_REM = 4;
/** この幅以上でだけ幅を変えられる（Tailwind の lg）。これより狭いシートは全画面。 */
export const SHEET_RESIZABLE_MIN_VIEWPORT = 1024;

/** 最小と最大に収める。最小が最大を超える画面（極端に狭い窓）では最大を優先する。数でない値は null。 */
export function clampWidth(px, viewport, rem = 16) {
    const n = Number(px);
    const vw = Number(viewport);
    if (! Number.isFinite(n) || ! Number.isFinite(vw) || vw <= 0) { return null; }
    const max = Math.floor(vw * SHEET_MAX_RATIO);
    const min = Math.min(SHEET_MIN_REM * rem, max);
    return Math.round(Math.min(Math.max(n, min), max));
}

/** 縁の aria-valuemin / aria-valuemax。clampWidth と同じ値。 */
export function widthBounds(viewport, rem = 16) {
    const vw = Number(viewport);
    if (! Number.isFinite(vw) || vw <= 0) { return null; }
    const max = Math.floor(vw * SHEET_MAX_RATIO);
    return { min: Math.min(SHEET_MIN_REM * rem, max), max };
}

/** 幅を変えられる画面か。 */
export function isResizable(viewport) {
    return Number(viewport) >= SHEET_RESIZABLE_MIN_VIEWPORT;
}

/** ドラッグ中の幅。シートは右端に付くので、ポインタの x から画面の右端までが幅。 */
export function dragWidth(pointerX, viewport, rem = 16) {
    return clampWidth(Number(viewport) - Number(pointerX), viewport, rem);
}

/** 縁にフォーカスしたときのキー操作。左で広げ、右で狭める（左の縁を左へ動かすと広がる）。Shift は大きく。Home と End は最小と最大。対象外のキーは null。 */
export function keyWidth({ key, shiftKey = false, current, viewport, rem = 16 }) {
    const step = (shiftKey ? SHEET_KEY_STEP_SHIFT_REM : SHEET_KEY_STEP_REM) * rem;
    const cur = Number(current);
    if (key === 'ArrowLeft') { return clampWidth(cur + step, viewport, rem); }
    if (key === 'ArrowRight') { return clampWidth(cur - step, viewport, rem); }
    if (key === 'Home') { return clampWidth(0, viewport, rem); }
    if (key === 'End') { return clampWidth(Number(viewport), viewport, rem); }
    return null;
}

/** 保存した幅を読む。無い、壊れている、保存が使えない（例外）ときは null（既定の幅）。 */
export function loadWidth(storage, viewport, key, rem = 16) {
    if (! key) { return null; }
    try {
        const raw = storage?.getItem(key);
        if (raw === null || raw === undefined || raw === '') { return null; }
        return clampWidth(Number(raw), viewport, rem);
    } catch (_e) {
        return null;
    }
}

/** 幅を保存する。null は保存した値を消す（既定へ戻す）。保存できなくても例外を出さない。成功したかを返す。 */
export function saveWidth(storage, width, key) {
    if (! key) { return false; }
    try {
        if (width === null) { storage.removeItem(key); } else { storage.setItem(key, String(Math.round(width))); }
        return true;
    } catch (_e) {
        return false;
    }
}

// シートを開いたリンクを覚え、閉じたときにフォーカスを戻す（#532）。
// 覚える場所は Alpine の状態ではなく、ここ。ホストが再描画されると、Alpine の状態（x-data）が作り直されて消えるため。
let opener = null;
export function rememberOpener(el) { opener = el ?? null; }
/** 覚えたリンク（外れていれば、同じ行き先の見えるリンク）を返し、忘れる。なければ null。 */
export function takeOpener(doc) {
    const el = opener;
    opener = null;
    if (! el) { return null; }
    if (el.isConnected) { return el; }
    const href = el.href;
    return [...doc.querySelectorAll('a[href]')].find((a) => a.href === href && a.offsetParent !== null) ?? null;
}

if (typeof window !== 'undefined') {
    window.llFormSheet = { rememberOpener, takeOpener, backgroundTargets, setInert, sheetSpec, clampWidth, widthBounds, isResizable, dragWidth, keyWidth, loadWidth, saveWidth, widthKey };
}
