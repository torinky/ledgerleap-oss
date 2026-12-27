import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { copyRich, copyText } from '../../resources/js/lib/clipboard.js';

/**
 * クリップボードへ写す（#553 S4、計画 §4 の S4）。
 * 安全な接続でないときは execCommand に落ちること、失敗を握りつぶさないことを確かめる。
 * execCommand は非推奨だが、安全でない接続（社内の http）では ClipboardItem が使えないため、
 * 控えの経路を消さない（計画 §6 の可搬性）。
 */
function fakeDocument() {
    const area = {
        value: '',
        style: {},
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        select: vi.fn(),
        remove: vi.fn(),
    };
    const doc = {
        createElement: vi.fn(() => area),
        body: { appendChild: vi.fn() },
        execCommand: vi.fn(() => true),
    };

    return { doc, area };
}

describe('copyText', () => {
    beforeEach(() => {
        vi.stubGlobal('window', { isSecureContext: false });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('安全な接続でなければ、execCommand で写す', async () => {
        const { doc, area } = fakeDocument();
        vi.stubGlobal('document', doc);

        await expect(copyText('12.8 MPa')).resolves.toBe(true);
        expect(doc.createElement).toHaveBeenCalledWith('textarea');
        expect(area.value).toBe('12.8 MPa');
        expect(doc.body.appendChild).toHaveBeenCalledWith(area);
        expect(area.select).toHaveBeenCalled();
        expect(doc.execCommand).toHaveBeenCalledWith('copy');
        expect(area.remove).toHaveBeenCalled();
    });

    it('execCommand が偽を返したら、写せなかったことにする', async () => {
        const { doc } = fakeDocument();
        doc.execCommand = vi.fn(() => false);
        vi.stubGlobal('document', doc);

        await expect(copyText('失敗')).resolves.toBe(false);
    });

    it('空の文字列は写さない', async () => {
        const { doc } = fakeDocument();
        vi.stubGlobal('document', doc);

        await expect(copyText('')).resolves.toBe(false);
        expect(doc.createElement).not.toHaveBeenCalled();
    });
});

describe('copyRich', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('安全な接続では HTML も一緒に書く', async () => {
        const write = vi.fn(() => Promise.resolve());
        class ClipboardItemStub {
            constructor(parts) { this.parts = parts; }
        }
        vi.stubGlobal('window', { isSecureContext: true, ClipboardItem: ClipboardItemStub });
        vi.stubGlobal('navigator', { clipboard: { write } });
        const { doc } = fakeDocument();
        vi.stubGlobal('document', doc);

        const html = '<table border="1"><tr><th>項目</th><td>値</td></tr></table>';
        await expect(copyRich('項目: 値', html)).resolves.toBe(true);
        expect(write).toHaveBeenCalledTimes(1);
        const item = write.mock.calls[0][0][0];
        expect(Object.keys(item.parts).sort()).toEqual(['text/html', 'text/plain']);
        expect(item.parts['text/html'].type).toBe('text/html');
        expect(doc.execCommand).not.toHaveBeenCalled();
    });

    it('クリップボードの書き込みが断られたら、execCommand に落ちる', async () => {
        class ClipboardItemStub {
            constructor(parts) { this.parts = parts; }
        }
        vi.stubGlobal('window', { isSecureContext: true, ClipboardItem: ClipboardItemStub });
        vi.stubGlobal('navigator', { clipboard: { write: vi.fn(() => Promise.reject(new Error('denied'))) } });
        const { doc } = fakeDocument();
        vi.stubGlobal('document', doc);

        await expect(copyRich('項目: 値', '<table></table>')).resolves.toBe(true);
        expect(doc.execCommand).toHaveBeenCalledWith('copy');
    });

    it('HTML を書ける環境でも、安全でない接続なら execCommand を使う', async () => {
        const write = vi.fn(() => Promise.resolve());
        class ClipboardItemStub {
            constructor(parts) { this.parts = parts; }
        }
        // API は揃っているが isSecureContext が false（社内の http）。ここだけが分岐の根拠である。
        vi.stubGlobal('window', { isSecureContext: false, ClipboardItem: ClipboardItemStub });
        vi.stubGlobal('navigator', { clipboard: { write } });
        const { doc } = fakeDocument();
        vi.stubGlobal('document', doc);

        await expect(copyRich('項目: 値', '<table></table>')).resolves.toBe(true);
        expect(write).not.toHaveBeenCalled();
        expect(doc.execCommand).toHaveBeenCalledWith('copy');
    });
});

describe('キーボードのフォーカス', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('控えの textarea を消した後、元の要素へ戻す', async () => {
        const button = { focus: vi.fn() };
        const { doc } = fakeDocument();
        doc.activeElement = button;
        vi.stubGlobal('window', { isSecureContext: false });
        vi.stubGlobal('document', doc);

        await expect(copyText('点検番号')).resolves.toBe(true);
        expect(button.focus).toHaveBeenCalledTimes(1);
    });
});
