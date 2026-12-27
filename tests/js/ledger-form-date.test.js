import { describe, expect, it } from 'vitest';

import { clampLeft, showMonthsFor, showMonthsForElement } from '../../resources/js/ledgerFormDate.js';

/**
 * 台帳フォーム v2: 日付カレンダーの月数（#531 F9 S2）。フォームの幅 600px 以上で 3 か月、未満で 1 か月。
 */
describe('showMonthsFor', () => {
    it('600 未満は 1 か月、600 以上は 3 か月', () => {
        expect(showMonthsFor(375)).toBe(1);
        expect(showMonthsFor(599)).toBe(1);
        expect(showMonthsFor(599.9)).toBe(1);
        expect(showMonthsFor(600)).toBe(3);
        expect(showMonthsFor(1374)).toBe(3);
    });

    it('無効な値は 1 か月', () => {
        for (const v of [0, -5, NaN, undefined, null, 'abc', Infinity]) {
            expect(showMonthsFor(v)).toBe(1);
        }
    });
});

describe('showMonthsForElement', () => {
    it('最も近い .ll-form の幅で決め、無ければ 1 か月', () => {
        const el = (width) => ({ closest: () => ({ getBoundingClientRect: () => ({ width }) }) });
        expect(showMonthsForElement(el(700))).toBe(3);
        expect(showMonthsForElement(el(450))).toBe(1);
        expect(showMonthsForElement({ closest: () => null })).toBe(1);
        expect(showMonthsForElement(null)).toBe(1);
    });
});

describe('clampLeft', () => {
    it('画面内に収まる位置はそのまま、はみ出すときは右端から余白を残して寄せる', () => {
        expect(clampLeft(58, 308, 375)).toBe(58);
        expect(clampLeft(100, 308, 375)).toBe(59);
        expect(clampLeft(2, 308, 375)).toBe(8);
    });

    it('画面が狭くて余白が取れないときは中央に置く', () => {
        expect(clampLeft(58, 308, 320)).toBe(6);
        expect(clampLeft(58, 308, 300)).toBe(0);
    });

    it('無効な値は触らない', () => {
        expect(clampLeft(NaN, 308, 375)).toBeNaN();
    });
});
