import { describe, expect, it } from 'vitest';

import { markHtml, matchesAll, splitWords } from '../../resources/js/choiceMark.js';

/**
 * 台帳フォーム v2 の検索つきの選択の強調（#526）。
 * 位置は元の文字列で求め、区間ごとにエスケープする。語が amp、lt、gt でも実体参照の中へ入らない。
 */
const M = (s) => `<mark class="bg-warning/40 rounded-sm">${s}</mark>`;
const mark = (src, q) => markHtml(src, splitWords(q));

describe('markHtml の強調', () => {
    it('語が amp でも、&amp; の中に mark を入れない', () => {
        expect(mark('A & B', 'amp')).toBe('A &amp; B');
        expect(mark('amp & B', 'amp')).toBe(`${M('amp')} &amp; B`);
    });

    it('語が lt、gt でも、&lt; と &gt; の中に mark を入れない', () => {
        expect(mark('a<b>c', 'lt')).toBe('a&lt;b&gt;c');
        expect(mark('a<b>c', 'gt')).toBe('a&lt;b&gt;c');
        expect(mark('<lt>', 'lt')).toBe(`&lt;${M('lt')}&gt;`);
    });

    it('語に & や < を含めて探すと、その文字を強調してエスケープする', () => {
        expect(mark('A & B', '&')).toBe(`A ${M('&amp;')} B`);
        expect(mark('<b>', '<b>')).toBe(M('&lt;b&gt;'));
    });

    it('HTML の文字列を注入しない', () => {
        expect(mark('<img src=x onerror=1>', 'img')).toBe(`&lt;${M('img')} src=x onerror=1&gt;`);
    });

    it('全角の候補に、半角の語で当たる', () => {
        expect(mark('ＡＢＣ１２３', 'abc')).toBe(`${M('ＡＢＣ')}１２３`);
        expect(mark('ＡＢＣ１２３', '12')).toBe(`ＡＢＣ${M('１２')}３`);
    });

    it('半角の候補に、全角の語で当たる', () => {
        expect(mark('abc 123', 'ＡＢＣ')).toBe(`${M('abc')} 123`);
    });

    it('合字は 1 文字ぶんの区間で当たる', () => {
        expect(mark('ﬁle', 'fi')).toBe(`${M('ﬁ')}le`);
        expect(mark('ﬁle', 'i')).toBe(`${M('ﬁ')}le`);
    });

    it('濁点が結合した文字（か + ゛）と、半角カナにも当たる', () => {
        expect(mark('がき', 'が')).toBe(`${M('が')}き`);
        expect(mark('ｶﾞｷ', 'ガ')).toBe(`${M('ｶﾞ')}ｷ`);
    });

    it('複数の語を、それぞれ強調する', () => {
        expect(mark('東京 本社 ビル', '本社 東京')).toBe(`${M('東京')} ${M('本社')} ビル`);
    });

    it('重なる、隣り合う区間は 1 つにまとめる', () => {
        expect(mark('abcd', 'ab bc')).toBe(`${M('abc')}d`);
        expect(mark('abcd', 'ab cd')).toBe(M('abcd'));
    });

    it('同じ語が複数回出れば、すべて強調する', () => {
        expect(mark('aXaXa', 'a')).toBe(`${M('a')}X${M('a')}X${M('a')}`);
    });

    it('一致しなければ、エスケープだけして返す', () => {
        expect(mark('A & <B>', 'zzz')).toBe('A &amp; &lt;B&gt;');
    });

    it('語が空なら、エスケープだけして返す', () => {
        expect(mark('A & B', '   ')).toBe('A &amp; B');
    });
});

describe('matchesAll の絞り込み', () => {
    it('すべての語を含む候補だけが通る（全角、半角、大文字小文字は区別しない）', () => {
        expect(matchesAll('ＴＯＫＹＯ 本社', splitWords('tokyo 本社'))).toBe(true);
        expect(matchesAll('ＴＯＫＹＯ 本社', splitWords('tokyo 支社'))).toBe(false);
    });
});
