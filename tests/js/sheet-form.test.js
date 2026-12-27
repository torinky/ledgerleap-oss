import { describe, expect, it } from 'vitest';

import { choicesLayer, baselineSnap, countChanged, folderSheetForm, hasOpenDialog, inForeignDialog, menuButton, sheetForm } from '../../resources/js/sheetForm.js';

/**
 * 作成のダイアログとフォルダーのシートの Esc（X13 の N1、N2）と、メニューボタンの作法（D3、APG の Menu Button）。
 * DOM は最小の偽物で模す。実機での重ね押しは `内部の設計メモ` に記録した。
 */
const key = (k) => ({ key: k, defaultPrevented: false, stopped: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; } });

function form({ openDialog = false, dirty = false } = {}) {
    const calls = [];
    const f = sheetForm();
    f.dirty = dirty;
    f.$el = { querySelector: (sel) => (sel === 'dialog[open]' && openDialog ? {} : null) };
    f.$wire = { close: () => calls.push('close') };
    return { f, calls };
}
const escEvent = (target = {}) => ({ defaultPrevented: false, target: { closest: () => null, ...target }, preventDefault() { this.defaultPrevented = true; } });

describe('sheetForm の Esc', () => {
    it('重なる dialog が開いていれば受けない（その dialog が自分で閉じる）', () => {
        const { f, calls } = form({ openDialog: true });
        const e = escEvent();
        f.onEscape(e);
        expect(calls).toEqual([]);
        expect(e.defaultPrevented).toBe(false);
    });

    it('何も重なっていなければ、入力が無いとき閉じる', () => {
        const { f, calls } = form();
        f.onEscape(escEvent());
        expect(calls).toEqual(['close']);
    });

    it('入力があれば、閉じずに捨てる確認を出す', () => {
        const { f, calls } = form({ dirty: true });
        f.onEscape(escEvent());
        expect(calls).toEqual([]);
        expect(f.ask).toBe(true);
    });

    it('開いたメニューの中の Esc（aria-expanded=true）と、確認が出ている間は受けない', () => {
        const a = form();
        a.f.onEscape(escEvent({ closest: () => ({}) }));
        expect(a.calls).toEqual([]);
        const b = form();
        b.f.ask = true;
        b.f.onEscape(escEvent());
        expect(b.calls).toEqual([]);
    });

    it('hasOpenDialog は root の下の dialog[open] を見る', () => {
        expect(hasOpenDialog({ querySelector: () => ({}) })).toBe(true);
        expect(hasOpenDialog({ querySelector: () => null })).toBe(false);
    });
});

function menu(count = 3) {
    const items = Array.from({ length: count }, (_, i) => ({ id: i, disabled: false, getClientRects: () => [1], focus() { active.el = this; }, setAttribute() {} }));
    const active = { el: null };
    globalThis.document = { get activeElement() { return active.el; } };
    const m = menuButton();
    const btn = { focus() { active.el = this; } };
    m.$refs = { btn, list: { querySelectorAll: () => items } };
    m.$nextTick = (fn) => fn();
    return { m, items, btn, active };
}

describe('menuButton（APG の Menu Button）', () => {
    it('ボタンで ↓ は先頭の項目、↑ は末尾の項目へ入る', () => {
        const a = menu();
        a.m.onButtonKey(key('ArrowDown'));
        expect(a.m.open).toBe(true);
        expect(a.active.el).toBe(a.items[0]);
        const b = menu();
        b.m.onButtonKey(key('ArrowUp'));
        expect(b.active.el).toBe(b.items[2]);
    });

    it('項目で ↓ ↑ は巡り、Home と End は端へ', () => {
        const { m, items, active } = menu();
        m.open = true;
        active.el = items[2];
        m.onListKey(key('ArrowDown'));
        expect(active.el).toBe(items[0]);
        m.onListKey(key('ArrowUp'));
        expect(active.el).toBe(items[2]);
        m.onListKey(key('Home'));
        expect(active.el).toBe(items[0]);
        m.onListKey(key('End'));
        expect(active.el).toBe(items[2]);
    });

    it('Esc は閉じてボタンへ戻り、window へ伝えない。Tab は閉じるがフォーカスを奪わない', () => {
        const { m, btn, active, items } = menu();
        m.open = true;
        active.el = items[1];
        const e = key('Escape');
        m.onListKey(e);
        expect(m.open).toBe(false);
        expect(active.el).toBe(btn);
        expect(e.stopped).toBe(true);

        m.open = true;
        active.el = items[1];
        m.onListKey(key('Tab'));
        expect(m.open).toBe(false);
        expect(active.el).toBe(items[1]);
    });

    it('項目を選ぶと閉じてボタンへ戻る', () => {
        const { m, btn, active } = menu();
        m.open = true;
        m.onItemClick({ target: { closest: () => ({}) } });
        expect(m.open).toBe(false);
        expect(active.el).toBe(btn);
    });
});

describe('choicesLayer（公開範囲などの選択肢、#589）', () => {
    function layer({ open }) {
        const cleared = [];
        const input = { focused: false, focus() { this.focused = true; } };
        const inner = { clear: () => cleared.push(1) };
        const options = { getClientRects: () => (open ? [1] : []), closest: () => 'inner' };
        const l = choicesLayer();
        l.$el = { querySelector: (sel) => (sel === '[x-ref=choicesOptions]' ? options : sel === '[x-ref=searchInput]' ? input : null) };
        globalThis.window = { Alpine: { $data: () => inner } };
        return { l, cleared, input };
    }

    it('一覧が開いているときの Esc は、一覧だけを閉じて検索欄へ戻り、既定の動作（ダイアログを閉じる）を止める', () => {
        const { l, cleared, input } = layer({ open: true });
        const e = escEvent();
        l.onEscape(e);
        expect(e.defaultPrevented).toBe(true);
        expect(cleared).toEqual([1]);
        expect(input.focused).toBe(true);
    });

    it('一覧が閉じていれば Esc に触れない（上の層のダイアログが受ける）', () => {
        const { l, cleared } = layer({ open: false });
        const e = escEvent();
        l.onEscape(e);
        expect(e.defaultPrevented).toBe(false);
        expect(cleared).toEqual([]);
    });
});

describe('choicesLayer の Enter（公開範囲に候補に無い名前を追加する、P7）', () => {
    function layer({ add = 'addScopeText', value = '協力会社 A 社', returned = { id: 'text:協力会社 A 社', name: '協力会社 A 社' } } = {}) {
        const calls = [];
        const input = { value, focused: false, focus() { this.focused = true; }, dispatchEvent() {} };
        const inner = { options: [{ id: 'org:1', name: '営業' }] };
        const options = { getClientRects: () => [1], closest: () => 'inner' };
        const l = choicesLayer(add);
        l.$el = { querySelector: (sel) => (sel === '[x-ref=choicesOptions]' ? options : sel === '[x-ref=searchInput]' ? input : null) };
        l.$wire = { addScopeText: (text) => { calls.push(text); return Promise.resolve(returned); } };
        globalThis.window = { Alpine: { $data: () => inner } };
        globalThis.Event = class { constructor(type) { this.type = type; } };
        return { l, calls, input, inner };
    }

    it('検索欄の Enter で打った名前を送り、返った候補を並びに加えて、検索欄を空にする', async () => {
        const { l, calls, input, inner } = layer();
        const e = { ...key('Enter'), target: input };
        l.onEnter(e);
        await Promise.resolve();
        await Promise.resolve();
        expect(e.defaultPrevented).toBe(true);
        expect(calls).toEqual(['協力会社 A 社']);
        expect(inner.options.map((o) => o.id)).toEqual(['org:1', 'text:協力会社 A 社']);
        expect(input.value).toBe('');
        expect(input.focused).toBe(true);
    });

    it('すでに並びにある候補（組織の名前と一致）は二重に加えない', async () => {
        const { l, inner, input } = layer({ value: '営業', returned: { id: 'org:1', name: '営業' } });
        l.onEnter({ ...key('Enter'), target: input });
        await Promise.resolve();
        await Promise.resolve();
        expect(inner.options).toHaveLength(1);
    });

    it('送り先が無い層（必須ロールの欄）と、空の検索欄では Enter に触れない', () => {
        const none = layer({ add: null });
        const e1 = { ...key('Enter'), target: none.input };
        none.l.onEnter(e1);
        expect(e1.defaultPrevented).toBe(false);
        expect(none.calls).toEqual([]);

        const blank = layer({ value: '   ' });
        const e2 = { ...key('Enter'), target: blank.input };
        blank.l.onEnter(e2);
        expect(e2.defaultPrevented).toBe(false);
        expect(blank.calls).toEqual([]);
    });
});

describe('重ねたシートの Esc（R8b、#568）', () => {
    const root = { contains: (n) => n === inner };
    const inner = {};
    it('root の外で、root を含まない開いた dialog の中の Esc は、下の面が受けない', () => {
        const other = { contains: () => false };
        expect(inForeignDialog(root, { closest: () => other })).toBe(true);
    });
    it('root を含む dialog（作成のダイアログ自身の枠）、root の中の dialog、dialog の外は受ける', () => {
        expect(inForeignDialog(root, { closest: () => ({ contains: (n) => n === root }) })).toBe(false);
        expect(inForeignDialog(root, { closest: () => inner })).toBe(false);
        expect(inForeignDialog(root, { closest: () => null })).toBe(false);
    });
    it('sheetForm.onEscape は外の dialog の中では閉じない', () => {
        const calls = [];
        const f = sheetForm();
        f.$el = { querySelector: () => null, contains: () => false };
        f.$wire = { close: () => calls.push('close') };
        f.onEscape({ defaultPrevented: false, target: { closest: (sel) => (sel === 'dialog[open]' ? { contains: () => false } : null) }, preventDefault() {} });
        expect(calls).toEqual([]);
    });
});

describe('フォルダーのシートの「変更 N」', () => {
    const base = { title: '""', parentId: '1', confidentialityLevel: '""', confidentialityScopes: '[]', selectedInspectorRoleIds: '[]', selectedApproverRoleIds: '[]' };
    it('基準が無ければ 0、同じなら 0、変えた欄の数だけ数える', () => {
        expect(countChanged(null, base)).toBe(0);
        expect(countChanged(base, { ...base })).toBe(0);
        expect(countChanged(base, { ...base, title: '"a"', confidentialityScopes: '["x"]' })).toBe(2);
    });
});

describe('変更の基準はサーバーの元の値（引き継いだ入力も変更に数える）', () => {
    const raw = JSON.stringify({ title: 'Child', parentId: 3, confidentialityLevel: '', confidentialityScopes: [], selectedInspectorRoleIds: [], selectedApproverRoleIds: [] });
    const now = (over = {}) => ({ title: '"Child"', parentId: '3', confidentialityLevel: '""', confidentialityScopes: '[]', selectedInspectorRoleIds: '[]', selectedApproverRoleIds: '[]', ...over });
    it('baselineSnap は欄ごとの JSON 文字列にし、読めなければ null', () => {
        expect(baselineSnap(raw).title).toBe('"Child"');
        expect(countChanged(baselineSnap(raw), now())).toBe(0);
        expect(baselineSnap('x')).toBeNull();
    });
    it('引き継いだ値が基準と違えば「変更 N」に数え、離れるときに確認を出す', () => {
        const f = folderSheetForm();
        f.orig = baselineSnap(raw);
        f.snap = () => now({ title: '"持ち越し"', confidentialityLevel: '"internal"' });
        f.$wire = { close: () => { throw new Error('closed'); } };
        expect(f.changed()).toBe(2);
        f.tryClose();
        expect(f.ask).toBe(true);
        const e = { ctrlKey: false, metaKey: false, shiftKey: false, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        f.ask = false;
        f.leave(e);
        expect(e.defaultPrevented).toBe(true);
        expect(f.ask).toBe(true);
    });
    it('変更が無ければ、そのまま閉じ、離れる', () => {
        const f = folderSheetForm();
        const calls = [];
        f.orig = baselineSnap(raw);
        f.snap = () => now();
        f.$wire = { close: () => calls.push('close') };
        f.tryClose();
        const e = { preventDefault() { calls.push('prevented'); } };
        f.leave(e);
        expect(calls).toEqual(['close']);
        expect(f.ask).toBe(false);
    });
});
