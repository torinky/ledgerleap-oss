/**
 * 検索つきの選択（台帳フォーム v2）の、絞り込みと強調の純粋関数。
 * 全角と半角、大文字と小文字は区別しない（NFKC と小文字化で比べる）。
 * 一致の位置は元の文字列の上で求め、区間ごとに HTML エスケープして連結する。
 * 正規化で長さが変わる文字（全角の英数字、合字、濁点の結合）は、基底文字と結合文字（半角の濁点、半濁点を含む）を 1 単位にして、元の位置へ戻す。
 */

const normalizeOne = (s) => s.normalize('NFKC').toLowerCase();

export const normalizeText = (s) => normalizeOne(String(s));

export const splitWords = (q) => normalizeText(q).split(/\s+/).filter(Boolean);

/** 元の文字列を、正規化した文字列と、その各位置から元の区間への対応へ変える。 */
function normalizeWithMap(src) {
    const units = String(src).match(/[^\p{M}\uFF9E\uFF9F][\p{M}\uFF9E\uFF9F]*|[\p{M}\uFF9E\uFF9F]+/gu) ?? [];
    let text = '';
    const starts = [];
    const ends = [];
    let pos = 0;
    for (const u of units) {
        const n = normalizeOne(u);
        for (let k = 0; k < n.length; k++) {
            starts.push(pos);
            ends.push(pos + u.length);
        }
        text += n;
        pos += u.length;
    }
    return { text, starts, ends };
}

/** 語がすべて含まれるか。 */
export const matchesAll = (src, words) => {
    const t = normalizeWithMap(src).text;
    return words.every((w) => t.includes(w));
};

/** 一致した区間 [開始, 終了) を、元の文字列の位置で返す。重なりや隣り合いはまとめる。 */
export function matchRanges(src, words) {
    const { text, starts, ends } = normalizeWithMap(src);
    const ranges = [];
    words.forEach((w) => {
        let i = text.indexOf(w);
        while (w && i >= 0) {
            ranges.push([starts[i], ends[i + w.length - 1]]);
            i = text.indexOf(w, i + w.length);
        }
    });
    ranges.sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const merged = [];
    ranges.forEach(([s, e]) => {
        const last = merged[merged.length - 1];
        if (last && s <= last[1]) { last[1] = Math.max(last[1], e); } else { merged.push([s, e]); }
    });
    return merged;
}

export const escapeHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** 候補を HTML にする。一致した区間を <mark> で包み、候補の文字列は HTML として扱わない。 */
export function markHtml(src, words, markClass = 'bg-warning/40 rounded-sm') {
    const s = String(src);
    let out = '';
    let cur = 0;
    matchRanges(s, words).forEach(([a, b]) => {
        out += escapeHtml(s.slice(cur, a)) + `<mark class="${markClass}">${escapeHtml(s.slice(a, b))}</mark>`;
        cur = b;
    });
    return out + escapeHtml(s.slice(cur));
}
