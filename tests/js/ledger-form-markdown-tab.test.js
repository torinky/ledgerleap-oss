import { describe, expect, it } from 'vitest';

import { neighbor, tabAction } from '../../resources/js/ledgerFormMarkdownTab.js';

/**
 * 台帳フォーム v2: マークダウンの編集欄で、Tab が欄に閉じ込めない（#532 F10、WCAG 2.1.2）。
 */
describe('tabAction', () => {
    it('箇条書きの行は字下げに使う', () => {
        expect(tabAction('- 項目')).toBe('indent');
        expect(tabAction('  * 項目')).toBe('indent');
        expect(tabAction('1. 項目')).toBe('indent');
        expect(tabAction('12) 項目')).toBe('indent');
    });

    it('普通の行、空の行は、次の項目へ移る', () => {
        expect(tabAction('本文')).toBe('leave');
        expect(tabAction('')).toBe('leave');
        expect(tabAction(undefined)).toBe('leave');
        expect(tabAction('-項目')).toBe('leave');
    });
});

describe('neighbor', () => {
    const list = ['a', 'b', 'c'];

    it('次と前を返す', () => {
        expect(neighbor(list, 'b')).toBe('c');
        expect(neighbor(list, 'b', true)).toBe('a');
    });

    it('端と、並びに無い項目では null を返す', () => {
        expect(neighbor(list, 'c')).toBeNull();
        expect(neighbor(list, 'a', true)).toBeNull();
        expect(neighbor(list, 'x')).toBeNull();
    });
});
