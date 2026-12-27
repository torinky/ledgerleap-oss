import { describe, expect, it } from 'vitest';

import {
    ZOOM_MAX, ZOOM_MIN, canStepPage, clampPage, clampZoom, currentUrl, pageTotal, pinchDistance, pinchZoom, referenceViewer, stepPage, stepZoom, toggleZoom, wheelZoom,
} from '../../resources/js/ledgerFormReference.js';

/**
 * 台帳フォーム v2 の参考画像ビューア（#529 F7 の S3）。
 * 倍率の刻みと上限、ページ送りの端、ピンチの比率、ダブルクリックでの切り替えを押さえる。
 */
describe('倍率', () => {
    it('下限は全体が収まる 1 倍、上限は 4 倍で止まる', () => {
        expect(clampZoom(0.2)).toBe(ZOOM_MIN);
        expect(clampZoom(9)).toBe(ZOOM_MAX);
        expect(clampZoom(NaN)).toBe(ZOOM_MIN);
    });

    it('ボタンは 0.5 刻みで、上限と下限を越えない', () => {
        expect(stepZoom(1, 1)).toBe(1.5);
        expect(stepZoom(1, -1)).toBe(1);
        expect(stepZoom(3.5, 1)).toBe(4);
        expect(stepZoom(4, 1)).toBe(4);
    });

    it('Ctrl+ホイールは上へ回すと拡大、下へ回すと縮小（0.25 刻み）', () => {
        expect(wheelZoom(1, -100)).toBe(1.25);
        expect(wheelZoom(2, 100)).toBe(1.75);
        expect(wheelZoom(1, 100)).toBe(1);
        expect(wheelZoom(2, 0)).toBe(2);
    });

    it('ピンチは指の間隔の比率を掛け、前の間隔が無ければ変えない', () => {
        expect(pinchZoom(1, 100, 200)).toBe(2);
        expect(pinchZoom(2, 200, 100)).toBe(1);
        expect(pinchZoom(2, 100, 900)).toBe(ZOOM_MAX);
        expect(pinchZoom(2, 0, 100)).toBe(2);
        expect(pinchDistance([{ clientX: 0, clientY: 0 }, { clientX: 3, clientY: 4 }])).toBe(5);
        expect(pinchDistance([{ clientX: 0, clientY: 0 }])).toBe(0);
    });

    it('ダブルクリックは、全体なら 2 倍、拡大中なら全体に戻す', () => {
        expect(toggleZoom(1)).toBe(2);
        expect(toggleZoom(1.5)).toBe(1);
        expect(toggleZoom(4)).toBe(1);
    });
});

describe('ページ送り', () => {
    it('端（1 ページ目の前、最終ページの次）は送れず、ページは動かない', () => {
        expect(canStepPage(1, -1, 3)).toBe(false);
        expect(canStepPage(3, 1, 3)).toBe(false);
        expect(canStepPage(2, -1, 3)).toBe(true);
        expect(stepPage(1, -1, 3)).toBe(1);
        expect(stepPage(3, 1, 3)).toBe(3);
        expect(stepPage(1, 1, 3)).toBe(2);
    });

    it('ページ番号は 1 から総数に収める', () => {
        expect(clampPage(0, 3)).toBe(1);
        expect(clampPage(9, 3)).toBe(3);
        expect(clampPage('2', 3)).toBe(2);
        expect(clampPage(undefined, 3)).toBe(1);
    });
});

describe('ビューアのデータ', () => {
    const image = { columnId: 1, title: '油圧計', kind: 'image', fullUrl: '/full/1', pageUrls: [] };
    const pdf = { columnId: 2, title: '振動値', kind: 'pdf', fullUrl: '/pdf/2', pageUrls: ['/p/1', '/p/2', '/p/3'] };
    const pending = { columnId: 3, title: '保護具', kind: 'pdf-pending', fullUrl: '/pdf/3', pageUrls: [] };

    it('画像は fullUrl、PDF は現在のページの URL を出す', () => {
        expect(currentUrl(image, 1)).toBe('/full/1');
        expect(currentUrl(pdf, 2)).toBe('/p/2');
        expect(currentUrl(pdf, 99)).toBe('/p/3');
        expect(pageTotal(image)).toBe(1);
        expect(pageTotal(pdf)).toBe(3);
    });

    it('開くと全体表示の 1 ページ目になり、ページ未作成の PDF と未知の列は開かない', () => {
        const v = referenceViewer([image, pdf, pending], { pageOf: ':page / :totalページ' });
        v.open({ columnId: 3, page: 1 });
        expect(v.isOpen).toBe(false);
        v.open({ columnId: 99 });
        expect(v.isOpen).toBe(false);
        v.open({ columnId: 2, page: 1 });
        expect(v.isOpen).toBe(true);
        expect(v.src).toBe('/p/1');
        expect(v.pageLabel).toBe('1 / 3');
        expect(v.pageAria).toBe('1 / 3ページ');
        expect(v.canStep(-1)).toBe(false);
        v.step(1);
        v.step(1);
        v.step(1);
        expect(v.page).toBe(3);
        expect(v.src).toBe('/p/3');
        expect(v.canStep(1)).toBe(false);
        v.close();
        expect(v.isOpen).toBe(false);
    });

    it('画像にはページ送りが無い', () => {
        const v = referenceViewer([image]);
        v.open({ columnId: 1, page: 1 });
        expect(v.isPdf).toBe(false);
        expect(v.canStep(1)).toBe(false);
    });
});
