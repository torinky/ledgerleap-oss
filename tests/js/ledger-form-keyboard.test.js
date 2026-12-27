import { describe, expect, it } from 'vitest';

import { keyboardOpen } from '../../resources/js/ledgerFormKeyboard.js';

/**
 * 台帳フォーム v2 のモバイル: キーボードが出ているかの判定（#526 案 A）。
 * 入力欄にフォーカスがあり、見える高さが 150px 以上縮んだときだけ、キーボードありと見なす。
 */
const el = (tagName, extra = {}) => ({ tagName, ...extra });
const base = { innerHeight: 812 };

describe('keyboardOpen', () => {
    it('テキストの入力欄にフォーカスがあり、見える高さが 150px 以上縮めば、キーボードあり', () => {
        expect(keyboardOpen({ ...base, viewportHeight: 500, activeElement: el('INPUT', { type: 'text' }) })).toBe(true);
        expect(keyboardOpen({ ...base, viewportHeight: 500, activeElement: el('TEXTAREA') })).toBe(true);
        expect(keyboardOpen({ ...base, viewportHeight: 500, activeElement: el('SELECT') })).toBe(true);
    });

    it('縮みが 150px 未満なら、キーボードとは見なさない（アドレスバーの出入りなど）', () => {
        expect(keyboardOpen({ ...base, viewportHeight: 700, activeElement: el('INPUT', { type: 'text' }) })).toBe(false);
    });

    it('フォーカスが入力欄でなければ、縮んでいても見なさない（ピンチ拡大など）', () => {
        expect(keyboardOpen({ ...base, viewportHeight: 400, activeElement: el('BODY') })).toBe(false);
        expect(keyboardOpen({ ...base, viewportHeight: 400, activeElement: null })).toBe(false);
    });

    it('チェックボックス、ラジオ、ファイルは、キーボードを出さないので見なさない', () => {
        for (const type of ['checkbox', 'radio', 'file', 'button']) {
            expect(keyboardOpen({ ...base, viewportHeight: 400, activeElement: el('INPUT', { type }) })).toBe(false);
        }
    });

    it('contenteditable（マークダウン欄の編集面）は、入力欄として扱う', () => {
        expect(keyboardOpen({ ...base, viewportHeight: 450, activeElement: el('DIV', { isContentEditable: true }) })).toBe(true);
    });

    it('ピンチで拡大して見える高さが縮んだときは、入力欄にフォーカスがあっても、キーボードとは見なさない', () => {
        expect(keyboardOpen({ ...base, viewportHeight: 406, scale: 2, activeElement: el('INPUT', { type: 'text' }) })).toBe(false);
        expect(keyboardOpen({ ...base, viewportHeight: 500, scale: 1, activeElement: el('INPUT', { type: 'text' }) })).toBe(true);
    });
});
