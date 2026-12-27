import { afterEach, describe, expect, it } from 'vitest';

import { initPeerDismiss } from '../../resources/js/nav-group-state.js';

/**
 * 利用者メニューとテナント選択を、Esc と外側の押下で閉じる（#582）。
 * DOM は最小の偽物で模す。実機での確認は #582 の記録にある。
 */
function fakeDoc({ dialogOpen = false } = {}) {
    const listeners = {};
    return {
        listeners,
        addEventListener(type, fn) { listeners[type] = fn; },
        querySelector: () => (dialogOpen ? {} : null),
    };
}

function fakePeer(open = false) {
    const summary = { focused: false, focus() { this.focused = true; } };
    const handlers = {};
    return {
        open,
        summary,
        inside: new Set(),
        addEventListener(type, fn) { handlers[type] = fn; },
        toggle() { handlers.toggle?.(); },
        querySelector: (sel) => (sel === 'summary' ? summary : null),
        contains(node) { return node === this || this.inside.has(node); },
    };
}

const esc = () => ({ key: 'Escape', defaultPrevented: false, isComposing: false, preventDefault() { this.defaultPrevented = true; } });
const signal = new AbortController().signal;

afterEach(() => {
    delete globalThis.Alpine;
});

describe('initPeerDismiss', () => {
    it('Esc で開いたメニューを閉じ、開いたボタンへフォーカスを戻す', () => {
        const doc = fakeDoc();
        const menu = fakePeer(true);
        initPeerDismiss([fakePeer(false), menu], signal, doc);

        const e = esc();
        doc.listeners.keydown(e);

        expect(menu.open).toBe(false);
        expect(menu.summary.focused).toBe(true);
        expect(e.defaultPrevented).toBe(true);
    });

    it('ネイティブの dialog が開いているときは Esc を受けない', () => {
        const doc = fakeDoc({ dialogOpen: true });
        const menu = fakePeer(true);
        initPeerDismiss([menu], signal, doc);

        doc.listeners.keydown(esc());

        expect(menu.open).toBe(true);
    });

    it('層の管理がある画面では、Esc を層の管理に任せ、開閉を知らせる', () => {
        const synced = [];
        globalThis.Alpine = { store: () => ({ sync: (id, isOpen, close) => synced.push({ id, isOpen, close }) }) };
        const doc = fakeDoc();
        const menu = fakePeer(true);
        initPeerDismiss([menu], signal, doc);

        doc.listeners.keydown(esc());
        expect(menu.open).toBe(true);

        menu.toggle();
        expect(synced.at(-1)).toMatchObject({ id: 'nav-peer-0', isOpen: true });

        synced.at(-1).close();
        expect(menu.open).toBe(false);
        expect(menu.summary.focused).toBe(true);
    });

    it('外側の押下で閉じ、内側の押下では閉じない', () => {
        const doc = fakeDoc();
        const menu = fakePeer(true);
        const item = {};
        menu.inside.add(item);
        initPeerDismiss([menu], signal, doc);

        doc.listeners.click({ target: item });
        expect(menu.open).toBe(true);

        doc.listeners.click({ target: {} });
        expect(menu.open).toBe(false);
        expect(menu.summary.focused).toBe(false);
    });
});
