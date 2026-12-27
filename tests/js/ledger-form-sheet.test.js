import { describe, expect, it } from 'vitest';

import { backgroundTargets, clampWidth, widthBounds, dragWidth, isResizable, keyWidth, loadWidth, rememberOpener, saveWidth, setInert, takeOpener, widthKey, sheetSpec } from '../../resources/js/ledgerFormSheet.js';

/**
 * 台帳フォーム v2: サイドシートの入れ物の純関数（#530 F8 S4）。
 */
// DOM は使わず、必要な部分（parentElement、children、setAttribute、removeAttribute）だけの代役で確かめる。
const el = (id, tagName = 'DIV') => {
    const attrs = new Map();
    return { id, tagName, attrs, setAttribute: (k, v) => attrs.set(k, v), removeAttribute: (k) => attrs.delete(k), hasAttribute: (k) => attrs.has(k) };
};
const build = () => {
    const [shell, list, rail, host] = ['shell', 'list', 'rail', 'host'].map((id) => el(id));
    const dialog = el('dialog', 'DIALOG');
    const style = el('style', 'STYLE');
    shell.children = [style, list, rail, host, dialog];
    [style, list, rail, host, dialog].forEach((c) => { c.parentElement = shell; });
    return { shell, list, rail, host, dialog, style };
};

describe('backgroundTargets と setInert', () => {
    it('ホストの兄弟だけを対象にし、祖先とホスト自身は対象にしない', () => {
        const { host } = build();
        const ids = backgroundTargets(host).map((e) => e.id);
        expect(ids).toEqual(['list', 'rail']);
        expect(ids).not.toContain('shell');
        expect(ids).not.toContain('host');
    });

    it('ダイアログと描画に関わらない要素は対象にしない（シートの中の操作から開く枠が動かなくなるため）', () => {
        const { host, dialog, style } = build();
        const targets = backgroundTargets(host);
        expect(targets).not.toContain(dialog);
        expect(targets).not.toContain(style);
    });

    it('すでに付いている要素には触らない（変化の監視が自分の書き込みで回らない）', () => {
        const { host, list } = build();
        let writes = 0;
        const set = list.setAttribute;
        list.setAttribute = (k, v) => { writes += 1; set(k, v); };
        setInert(backgroundTargets(host), true);
        setInert(backgroundTargets(host), true);
        expect(writes).toBe(1);
    });

    it('付けると背面だけが inert になり、シートは操作できる。外すと全部戻る', () => {
        const { shell, list, rail, host } = build();
        const targets = backgroundTargets(host);
        setInert(targets, true);
        expect(list.hasAttribute('inert')).toBe(true);
        expect(rail.hasAttribute('inert')).toBe(true);
        expect(host.hasAttribute('inert')).toBe(false);
        expect(shell.hasAttribute('inert')).toBe(false);
        setInert(targets, false);
        expect([list, rail, host, shell].some((e) => e.hasAttribute('inert'))).toBe(false);
    });

    it('親の無い要素でも落ちない', () => {
        expect(backgroundTargets(el('lone'))).toEqual([]);
        expect(backgroundTargets(null)).toEqual([]);
    });
});

describe('sheetSpec', () => {
    const base = { pathname: '/demo/ledger/edit/128', tenantId: 'demo' };

    it('一覧の編集と作成のリンクは、シートで開く指定を返す', () => {
        expect(sheetSpec(base)).toBe('edit:128');
        expect(sheetSpec({ ...base, pathname: '/demo/ledger/create/7' })).toBe('create:7');
    });

    it('target="_blank" のリンク（全画面で開く）は横取りしない', () => {
        expect(sheetSpec({ ...base, linkTarget: '_blank' })).toBeNull();
        expect(sheetSpec({ ...base, linkTarget: '_self' })).toBe('edit:128');
    });

    it('一覧の編集と新規追加の名前付き target（ledgerEdit_N、ledgerCreate_N）は、通常のクリックならシートで開く', () => {
        expect(sheetSpec({ ...base, linkTarget: 'ledgerEdit_7' })).toBe('edit:128');
        expect(sheetSpec({ ...base, linkTarget: 'ledgerCreate_7', pathname: '/demo/ledger/create/7' })).toBe('create:7');
        expect(sheetSpec({ ...base, linkTarget: 'ledgerEdit_7', ctrlKey: true })).toBeNull();
    });

    it('シートの中のリンクは横取りしない', () => {
        expect(sheetSpec({ ...base, inSheet: true })).toBeNull();
    });

    it('Ctrl、Cmd、Shift、Alt、中ボタン、既に止められたクリックは今のまま', () => {
        for (const mod of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }, { defaultPrevented: true }]) {
            expect(sheetSpec({ ...base, ...mod })).toBeNull();
        }
    });

    it('別のテナントや、編集と作成以外のリンクは対象外', () => {
        expect(sheetSpec({ ...base, tenantId: 'other' })).toBeNull();
        expect(sheetSpec({ ...base, pathname: '/demo/ledger/show/128' })).toBeNull();
    });
});

describe('幅の変更', () => {
    const K = 'll.formSheet.width.demo.5.3';

    it('最小 28rem、最大 画面の 90% に収める', () => {
        expect(clampWidth(100, 1440)).toBe(448);
        expect(clampWidth(5000, 1440)).toBe(1296);
        expect(clampWidth(800, 1440)).toBe(800);
        expect(clampWidth(100, 1440, 20)).toBe(560);
        const b = widthBounds(1440);
        expect(b).toEqual({ min: 448, max: 1296 });
        expect(clampWidth(0, 1440)).toBe(b.min);
        expect(clampWidth(99999, 1440)).toBe(b.max);
        expect(widthBounds(0)).toBeNull();
    });

    it('最小が最大を超える窓では最大を優先し、数でない値は null', () => {
        expect(clampWidth(300, 400)).toBe(360);
        expect(clampWidth('abc', 1440)).toBeNull();
        expect(clampWidth(800, 0)).toBeNull();
    });

    it('1024px 以上でだけ変えられる', () => {
        expect(isResizable(1024)).toBe(true);
        expect(isResizable(1023)).toBe(false);
    });

    it('ドラッグ中の幅は、画面の右端からポインタまで', () => {
        expect(dragWidth(640, 1440)).toBe(800);
        expect(dragWidth(1400, 1440)).toBe(448);
        expect(dragWidth(10, 1440)).toBe(1296);
    });

    it('矢印で 1rem、Shift で 4rem。左で広がり、右で狭まる。端で止まる', () => {
        expect(keyWidth({ key: 'ArrowLeft', current: 800, viewport: 1440 })).toBe(816);
        expect(keyWidth({ key: 'ArrowRight', current: 800, viewport: 1440 })).toBe(784);
        expect(keyWidth({ key: 'ArrowLeft', shiftKey: true, current: 800, viewport: 1440 })).toBe(864);
        expect(keyWidth({ key: 'ArrowLeft', current: 1296, viewport: 1440 })).toBe(1296);
        expect(keyWidth({ key: 'ArrowRight', current: 448, viewport: 1440 })).toBe(448);
        expect(keyWidth({ key: 'Home', current: 800, viewport: 1440 })).toBe(448);
        expect(keyWidth({ key: 'End', current: 800, viewport: 1440 })).toBe(1296);
        expect(keyWidth({ key: 'a', current: 800, viewport: 1440 })).toBeNull();
    });

    it('保存と読み込み。窓が縮んだら最大に収める', () => {
        const store = new Map();
        const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) };
        expect(loadWidth(storage, 1440, K)).toBeNull();
        expect(saveWidth(storage, 900.4, K)).toBe(true);
        expect(loadWidth(storage, 1440, K)).toBe(900);
        expect(loadWidth(storage, 1000, K)).toBe(900);
        expect(loadWidth(storage, 800, K)).toBe(720);
        expect(saveWidth(storage, null, K)).toBe(true);
        expect(loadWidth(storage, 1440, K)).toBeNull();
    });

    it('保存が使えない（例外、無い）環境でも落ちない', () => {
        const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); }, removeItem: () => { throw new Error('denied'); } };
        expect(loadWidth(broken, 1440, K)).toBeNull();
        expect(saveWidth(broken, 800, K)).toBe(false);
        expect(saveWidth(broken, null, K)).toBe(false);
        expect(loadWidth(undefined, 1440, K)).toBeNull();
        expect(saveWidth(undefined, 800, K)).toBe(false);
    });

    it('壊れた保存値は既定へ', () => {
        expect(loadWidth({ getItem: () => 'abc' }, 1440, K)).toBeNull();
        expect(loadWidth({ getItem: () => '' }, 1440, K)).toBeNull();
    });

    it('保存キーはテナント、利用者、台帳定義ごと。欠けたら保存しない', () => {
        expect(widthKey('demo', 5, 3)).toBe('ll.formSheet.width.demo.5.3');
        expect(widthKey('demo', 5, 4)).not.toBe(widthKey('demo', 5, 3));
        expect(widthKey('demo', 6, 3)).not.toBe(widthKey('demo', 5, 3));
        expect(widthKey('other', 5, 3)).not.toBe(widthKey('demo', 5, 3));
        expect(widthKey('demo', '', 3)).toBeNull();
        expect(widthKey('demo', 5, undefined)).toBeNull();
        expect(saveWidth({ setItem() { throw new Error('no'); } }, 800, null)).toBe(false);
        expect(loadWidth({ getItem: () => '900' }, 1440, null)).toBeNull();
    });

    it('旧の単一キーの値は読まない', () => {
        const storage = { getItem: (k) => (k === 'll.formSheet.width' ? '900' : null) };
        expect(loadWidth(storage, 1440, widthKey('demo', 5, 3))).toBeNull();
    });
});

describe('rememberOpener と takeOpener（#532 F10。閉じたあとにフォーカスを戻す）', () => {
    const link = (href, { connected = true, visible = true } = {}) => ({ href, isConnected: connected, offsetParent: visible ? {} : null });
    const docWith = (links) => ({ querySelectorAll: () => links });

    it('覚えたリンクが残っていれば、それを返し、一度で忘れる', () => {
        const a = link('http://x/ledger/edit/1');
        rememberOpener(a);
        expect(takeOpener(docWith([]))).toBe(a);
        expect(takeOpener(docWith([]))).toBeNull();
    });

    it('リンクが差し替わっていれば、同じ行き先の見えるリンクを返す', () => {
        const old = link('http://x/ledger/edit/1', { connected: false });
        const hidden = link('http://x/ledger/edit/1', { visible: false });
        const fresh = link('http://x/ledger/edit/1');
        rememberOpener(old);
        expect(takeOpener(docWith([hidden, fresh]))).toBe(fresh);
    });

    it('何も覚えていない、または見つからなければ null', () => {
        expect(takeOpener(docWith([]))).toBeNull();
        rememberOpener(link('http://x/ledger/edit/9', { connected: false }));
        expect(takeOpener(docWith([link('http://x/ledger/edit/1')]))).toBeNull();
    });
});
