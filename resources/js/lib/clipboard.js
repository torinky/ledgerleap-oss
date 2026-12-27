/**
 * クリップボードへ写す（#553 S4、計画 §2.5・§3 S4）。
 *
 * 安全な接続（https か localhost）では navigator.clipboard.write と ClipboardItem を使い、
 * テキストと HTML を 1 回で書く。Excel や Numbers は HTML を 2 列の表として貼る。
 * 安全でない接続や、クリップボードの API が無い環境では textarea と document.execCommand('copy') に落とす。
 * 落としたときは HTML を書けないので、テキストだけが写る。
 */

/**
 * 安全な接続で、HTML も書けるクリップボードの API が使えるか。
 *
 * @returns {boolean}
 */
function secureClipboard() {
    return typeof window !== 'undefined'
        && window.isSecureContext
        && typeof navigator !== 'undefined'
        && Boolean(navigator.clipboard)
        && typeof navigator.clipboard.write === 'function'
        && typeof window.ClipboardItem === 'function';
}

/**
 * 安全でない接続での控え。textarea を選んで execCommand('copy') を呼ぶ。
 *
 * @param {string} text
 * @returns {boolean} 写せたら true
 */
function fallbackCopy(text) {
    if (typeof document === 'undefined' || ! document.body) { return false; }

    // 選ぶとフォーカスが控えの textarea へ移る。消した後に body へ落ちると、
    // 次の Tab が文書の先頭へ飛ぶので、元の要素へ戻す。
    var previous = document.activeElement;

    var area = document.createElement('textarea');
    area.value = text;
    // 画面を動かさず、選択の見た目も出さない。iOS で拡大しないよう 16px にする。
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.top = '0';
    area.style.left = '-9999px';
    area.style.fontSize = '16px';
    document.body.appendChild(area);

    var copied;
    try {
        area.select();
        copied = document.execCommand('copy');
    } catch (_e) {
        copied = false;
    }
    area.remove();
    if (previous && typeof previous.focus === 'function' && previous !== document.body) {
        previous.focus({ preventScroll: true });
    }

    return copied;
}

/**
 * テキスト（と、あれば HTML）をクリップボードへ写す。写せたら true。
 *
 * @param {string} text プレーンテキスト
 * @param {string|null} html 表として貼るための HTML。無ければテキストだけを書く
 * @returns {Promise<boolean>}
 */
export async function copyRich(text, html) {
    if (typeof text !== 'string' || text === '') { return false; }

    if (secureClipboard()) {
        try {
            var parts = { 'text/plain': new Blob([text], { type: 'text/plain' }) };
            if (typeof html === 'string' && html !== '') {
                parts['text/html'] = new Blob([html], { type: 'text/html' });
            }
            await navigator.clipboard.write([new window.ClipboardItem(parts)]);

            return true;
        } catch (_e) {
            // 権限が無い、利用者が断った。下の控えへ落とす。
        }
    }

    return fallbackCopy(text);
}

/**
 * テキストだけをクリップボードへ写す。写せたら true。
 *
 * @param {string} text
 * @returns {Promise<boolean>}
 */
export async function copyText(text) {
    return copyRich(text, null);
}
