// 台帳フォーム v2: マークダウンの編集欄（EasyMDE）で、Tab が欄の中に閉じ込めない（#532 F10、WCAG 2.1.2）。
// EasyMDE は Tab を字下げ（タブ文字の挿入）に使うため、キーボードだけの利用者は、この欄から出られない。
// 箇条書きの行では、今までどおり字下げに使う。それ以外の行では、普通の入力欄と同じく次（Shift なら前）の項目へ移る。

const LIST_LINE = /^\s*([-*+]|\d+[.)])\s/;

/** Tab を何に使うか。箇条書きの行は字下げ、それ以外は移動。 */
export function tabAction(lineText) {
    return LIST_LINE.test(String(lineText ?? '')) ? 'indent' : 'leave';
}

/** 並びの中で、いまの次（backward なら前）の項目。端では null（ブラウザの既定に任せる）。 */
export function neighbor(list, current, backward = false) {
    const i = list.indexOf(current);
    if (i < 0) { return null; }
    return list[backward ? i - 1 : i + 1] ?? null;
}

const TABBABLE = 'a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]';

function tabbables(doc) {
    return [...doc.querySelectorAll(TABBABLE)].filter((el) => el.tabIndex >= 0 && el.offsetParent !== null && ! el.closest('[inert]'));
}

/** CodeMirror のインスタンスに、Tab と Shift-Tab の振る舞いを足す。 */
export function applyMarkdownTab(cm, doc = document) {
    if (! cm || cm.__llTab) { return; }
    cm.__llTab = true;
    const handler = (backward) => (editor) => {
        const line = editor.getLine(editor.getCursor().line);
        if (tabAction(line) === 'indent') {
            editor.execCommand(backward ? 'shiftTabAndUnindentMarkdownList' : 'tabAndIndentMarkdownList');
            return;
        }
        const next = neighbor(tabbables(doc), editor.getInputField(), backward);
        if (next) { next.focus(); }
    };
    cm.setOption('extraKeys', { ...(cm.getOption('extraKeys') ?? {}), Tab: handler(false), 'Shift-Tab': handler(true) });
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    const scan = (root) => {
        root.querySelectorAll?.('.CodeMirror').forEach((el) => applyMarkdownTab(el.CodeMirror));
    };
    const start = () => {
        scan(document);
        new MutationObserver((muts) => {
            muts.forEach((m) => m.addedNodes.forEach((n) => {
                if (n.nodeType !== 1) { return; }
                if (n.matches?.('.CodeMirror')) { applyMarkdownTab(n.CodeMirror); } else { scan(n); }
            }));
        }).observe(document.body, { childList: true, subtree: true });
    };
    if (document.body) { start(); } else { document.addEventListener('DOMContentLoaded', start); }
}
