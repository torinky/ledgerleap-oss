import { describe, expect, it } from 'vitest';

import { createMoreBack } from '../../resources/js/ledgerFormMoreBack.js';

/**
 * 台帳フォーム v2: 「⋯」のシートを戻る操作で閉じる（#532 F10）。
 * 履歴の積み方と、手で閉じたときの戻し方を、模した window で確かめる。
 */
function fakeWindow(initialState = { livewire: 1 }) {
    const stack = [initialState];
    let index = 0;
    const listeners = new Set();
    const win = {
        history: {
            get state() { return stack[index]; },
            pushState(state) { stack.splice(index + 1); stack.push(state); index += 1; },
            back() { if (index > 0) { index -= 1; queueMicrotask(() => listeners.forEach((fn) => fn({ state: stack[index] }))); } },
        },
        addEventListener(type, fn) { if (type === 'popstate') { listeners.add(fn); } },
        removeEventListener(type, fn) { if (type === 'popstate') { listeners.delete(fn); } },
        userBack() { win.history.back(); },
        get depth() { return index; },
        get listenerCount() { return listeners.size; },
    };
    return win;
}

const tick = () => new Promise((resolve) => queueMicrotask(resolve));

describe('createMoreBack', () => {
    it('開くと履歴を 1 件積み、Livewire の状態を引き継ぐ', () => {
        const win = fakeWindow();
        const more = createMoreBack(win, () => {});
        more.opened();
        expect(win.depth).toBe(1);
        expect(win.history.state).toEqual({ livewire: 1, llMore: true });
    });

    it('戻る操作で「⋯」だけを閉じ、背面のシートの履歴は残す', async () => {
        const win = fakeWindow();
        let closed = 0;
        const more = createMoreBack(win, () => { closed += 1; });
        more.opened();
        win.userBack();
        await tick();
        expect(closed).toBe(1);
        expect(win.depth).toBe(0);
    });

    it('手で閉じると、積んだ分を戻し、閉じる処理は呼ばない', async () => {
        const win = fakeWindow();
        let closed = 0;
        const more = createMoreBack(win, () => { closed += 1; });
        more.opened();
        more.closed();
        await tick();
        expect(win.depth).toBe(0);
        expect(closed).toBe(0);
    });

    it('開いていないときの closed は、履歴を動かさない', async () => {
        const win = fakeWindow();
        const more = createMoreBack(win, () => {});
        more.closed();
        await tick();
        expect(win.depth).toBe(0);
    });

    it('二重に開いても、履歴は 1 件だけ', () => {
        const win = fakeWindow();
        const more = createMoreBack(win, () => {});
        more.opened();
        more.opened();
        expect(win.depth).toBe(1);
    });

    it('戻るで閉じたあと、もう一度開けて、また戻るで閉じられる', async () => {
        const win = fakeWindow();
        let closed = 0;
        const more = createMoreBack(win, () => { closed += 1; });
        more.opened();
        win.userBack();
        await tick();
        more.opened();
        win.userBack();
        await tick();
        expect(closed).toBe(2);
        expect(win.depth).toBe(0);
    });

    it('destroy でリスナーを外す', () => {
        const win = fakeWindow();
        const more = createMoreBack(win, () => {});
        more.destroy();
        expect(win.listenerCount).toBe(0);
    });
});
