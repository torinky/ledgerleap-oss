import { describe, expect, it } from 'vitest';

import { createLayerStack } from '../../resources/js/layerStack.js';

/**
 * 重なる層の Esc を最前面だけが受ける（収束点検 K2、C6 の決定）。
 * DOM は最小の偽物で模す。実機での重ね押しは別途確かめる。
 */
function fakeDoc({ nativeDialog = false } = {}) {
    const body = { isConnected: true, contains: () => false };
    const doc = {
        body,
        activeElement: body,
        querySelector: () => (nativeDialog ? {} : null),
        addEventListener() {},
    };
    return doc;
}

const esc = () => ({ defaultPrevented: false, isComposing: false, preventDefault() { this.defaultPrevented = true; } });
const el = (extra = {}) => ({ isConnected: true, contains: () => false, focus() { this.focused = true; }, ...extra });

describe('createLayerStack', () => {
    it('Esc は最前面（最後に開いた層）だけを閉じる', () => {
        const layers = createLayerStack(fakeDoc());
        const closed = [];
        layers.sync('a', true, () => closed.push('a'));
        layers.sync('b', true, () => closed.push('b'));
        layers.handleEscape(esc());
        expect(closed).toEqual(['b']);
    });

    it('閉じた層は外れ、次の Esc は下の層を閉じる', () => {
        const layers = createLayerStack(fakeDoc());
        const closed = [];
        layers.sync('a', true, () => closed.push('a'));
        layers.sync('b', true, () => closed.push('b'));
        layers.sync('b', false, () => {});
        layers.handleEscape(esc());
        expect(closed).toEqual(['a']);
    });

    it('同じ層を開き直しても順番は変わらない（sync の再評価）', () => {
        const layers = createLayerStack(fakeDoc());
        layers.sync('a', true, () => {});
        layers.sync('b', true, () => {});
        layers.sync('a', true, () => {});
        expect(layers.ids()).toEqual(['a', 'b']);
    });

    it('層が無ければ Esc を奪わない', () => {
        const layers = createLayerStack(fakeDoc());
        const e = esc();
        expect(layers.handleEscape(e)).toBe(false);
        expect(e.defaultPrevented).toBe(false);
    });

    it('ネイティブの dialog や modal-open が開いている間は、背面の層を閉じない', () => {
        const layers = createLayerStack(fakeDoc({ nativeDialog: true }));
        const closed = [];
        layers.sync('a', true, () => closed.push('a'));
        expect(layers.handleEscape(esc())).toBe(false);
        expect(closed).toEqual([]);
    });

    it('すでに処理された Esc（内側のポップオーバー）は無視する', () => {
        const layers = createLayerStack(fakeDoc());
        const closed = [];
        layers.sync('a', true, () => closed.push('a'));
        const e = esc();
        e.defaultPrevented = true;
        layers.handleEscape(e);
        expect(closed).toEqual([]);
    });

    it('DOM から消えた面は、Esc の前に捨てる', () => {
        const layers = createLayerStack(fakeDoc());
        const closed = [];
        const gone = el();
        layers.sync('a', true, () => closed.push('a'));
        layers.sync('b', true, () => closed.push('b'), { el: gone });
        gone.isConnected = false;
        layers.handleEscape(esc());
        expect(closed).toEqual(['a']);
    });

    it('非モーダルの面を閉じたら、開いたボタンへフォーカスを戻す', () => {
        const doc = fakeDoc();
        const opener = el();
        doc.activeElement = opener;
        const layers = createLayerStack(doc);
        const panel = el();
        layers.sync('p', true, () => {}, { el: panel, restore: true });
        doc.activeElement = doc.body;
        layers.sync('p', false, () => {});
        expect(opener.focused).toBe(true);
    });

    it('利用者が別の場所へフォーカスを移していたら、戻さない', () => {
        const doc = fakeDoc();
        const opener = el();
        doc.activeElement = opener;
        const layers = createLayerStack(doc);
        layers.sync('p', true, () => {}, { el: el(), restore: true });
        doc.activeElement = el();
        layers.sync('p', false, () => {});
        expect(opener.focused).toBeUndefined();
    });

    it('restore を付けない面（モーダル。x-trap が戻す）には触れない', () => {
        const doc = fakeDoc();
        const opener = el();
        doc.activeElement = opener;
        const layers = createLayerStack(doc);
        layers.sync('m', true, () => {});
        doc.activeElement = doc.body;
        layers.sync('m', false, () => {});
        expect(opener.focused).toBeUndefined();
    });
});
