import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { hasCamera, llFormFiles } from '../../resources/js/ledgerFormFiles.js';

/**
 * 台帳フォーム v2 の添付の一覧（#526 F5、モック v1.4）。
 * 並べ方（失敗、アップロード中、処理中や待ち、追加、保存済み）、件数、既定の表示、種類の札を押さえる。
 * FilePond と Livewire は触らない。init() は呼ばず、状態を直接入れて getter を見る。
 */
const row = (id, name, extra = {}) => ({ id, hash: `h${id}`, name, size: 1000, mime: '', group: null, thumb: null, ...extra });
const make = (rows, added = []) => {
    const c = llFormFiles({ columnId: 1, componentId: 'x', rows, t: {} });
    c.added = added;
    return c;
};
const names = (c) => c.items.map((i) => i.name);

describe('llFormFiles の並べ方', () => {
    it('失敗、アップロード中、処理中と待ち、今回の追加、保存済みの順に並べる', () => {
        const c = make(
            [row(1, 'saved.pdf'), row(2, 'busy.pdf', { group: 'busy' }), row(3, 'err.pdf', { group: 'err' }), row(4, 'wait.pdf', { group: 'wait' })],
            [
                { key: 'n:a', name: 'new.png', isNew: true, pct: null, failed: false, group: null },
                { key: 'n:b', name: 'uploading.png', isNew: true, pct: 40, failed: false, group: null },
                { key: 'n:c', name: 'upload-failed.png', isNew: true, pct: null, failed: true, group: null },
            ],
        );

        // 失敗は同じ重み。今回の追加（アップロードの失敗）が、保存済みの失敗より先に来る。
        expect(names(c)).toEqual(['upload-failed.png', 'err.pdf', 'uploading.png', 'busy.pdf', 'wait.pdf', 'new.png', 'saved.pdf']);
    });

    it('同じ重みの行は、元の並びを保つ', () => {
        const c = make([row(1, 'a.pdf'), row(2, 'b.pdf'), row(3, 'c.pdf')]);

        expect(names(c)).toEqual(['a.pdf', 'b.pdf', 'c.pdf']);
    });
});

describe('llFormFiles の件数', () => {
    it('保存済み、追加、処理中と待ち、失敗を別々に数える', () => {
        const c = make(
            [row(1, 'a.pdf'), row(2, 'b.pdf', { group: 'busy' }), row(3, 'c.pdf', { group: 'wait' }), row(4, 'd.pdf', { group: 'err' })],
            [{ key: 'n:a', name: 'new.png', isNew: true, pct: null, failed: false, group: null }],
        );

        expect(c.counts).toEqual({ saved: 4, added: 1, busy: 2, err: 1 });
    });

    it('アップロードに失敗した追加は、追加の件数に入れず、失敗に数える', () => {
        const c = make([], [{ key: 'n:a', name: 'x.png', isNew: true, pct: null, failed: true, group: null }]);

        expect(c.counts).toMatchObject({ added: 0, err: 1 });
    });
});

describe('llFormFiles の表示と札', () => {
    it('画像だけの項目は、サムネイルを並べる表示を既定にする', () => {
        const c = make([row(1, 'a.jpg'), row(2, 'b.png')]);

        expect(c.currentView).toBe('grid');
    });

    it('画像以外が混じれば一覧を既定にする。利用者が選んだ表示は、それを優先する', () => {
        const c = make([row(1, 'a.jpg'), row(2, 'b.pdf')]);
        expect(c.currentView).toBe('list');

        c.view = 'grid';
        expect(c.currentView).toBe('grid');
    });

    it('表示数は一覧が 5 件、並べる表示が 8 件。もっと見るで全部を出す', () => {
        const many = Array.from({ length: 12 }, (_, i) => row(i + 1, `f${i}.csv`));
        const c = make(many);

        expect(c.shown).toHaveLength(5);
        c.view = 'grid';
        expect(c.shown).toHaveLength(8);
        c.more = true;
        expect(c.shown).toHaveLength(12);
    });

    it('ファイルの種類を拡張子で札に分ける', () => {
        const c = make([]);
        const kind = (name, mime = '') => c.kind({ name, mime });

        expect(kind('a.JPG')).toBe('image');
        expect(kind('noext', 'image/png')).toBe('image');
        expect(kind('a.pdf')).toBe('pdf');
        expect(kind('a.xlsx')).toBe('xls');
        expect(kind('a.csv')).toBe('csv');
        expect(kind('a.docx')).toBe('doc');
        expect(kind('a.zip')).toBe('zip');
        expect(kind('noext')).toBe('other');
    });

    it('拡張子の無い名前は、札の文字を出さない', () => {
        const c = make([]);

        expect(c.extLabel({ name: '見積書' })).toBe('');
        expect(c.extLabel({ name: '見積書.pdf' })).toBe('PDF');
    });

    it('初期処理の前後は、サムネイルが無く、札を明滅させる', () => {
        const c = make([]);

        expect(c.isSkeleton({ status: 'initial_processing' })).toBe(true);
        expect(c.isSkeleton({ status: 'pending_initial_processing' })).toBe(true);
        expect(c.isSkeleton({ status: 'completed' })).toBe(false);
    });
});

describe('llFormFiles の外す予定', () => {
    it('外す予定にした保存済みの添付は、一覧と件数から外れ、「外す予定」の欄に移る', () => {
        const c = make([row(1, 'a.pdf'), row(2, 'b.pdf'), row(3, 'c.pdf')]);
        c.saved.find((r) => r.id === 2).removed = true;

        expect(names(c)).toEqual(['a.pdf', 'c.pdf']);
        expect(c.counts.saved).toBe(2);
        expect(c.removedItems.map((r) => r.name)).toEqual(['b.pdf']);
    });

    it('外すのをやめると、元の位置の一覧へ戻る', () => {
        const c = make([row(1, 'a.pdf'), row(2, 'b.pdf')]);
        const target = c.saved.find((r) => r.id === 2);
        target.removed = true;
        target.removed = false;

        expect(names(c)).toEqual(['a.pdf', 'b.pdf']);
        expect(c.removedItems).toHaveLength(0);
    });
});

describe('llFormFiles の送信中の件数（保存ボタンを止める元）', () => {
    it('送っている最中の追加だけを数える。失敗した追加と保存済みは数えない', () => {
        const c = make([row(1, 'saved.pdf')], [
            { key: 'n:a', name: 'sending.png', isNew: true, pct: 40, failed: false, group: null },
            { key: 'n:b', name: 'starting.png', isNew: true, pct: 0, failed: false, group: null },
            { key: 'n:c', name: 'done.png', isNew: true, pct: null, failed: false, group: null },
            { key: 'n:d', name: 'failed.png', isNew: true, pct: null, failed: true, group: null },
        ]);

        expect(c.uploadingCount).toBe(2);
    });

    it('取り消して一覧から外れれば、数えない', () => {
        const c = make([], [{ key: 'n:a', name: 'sending.png', isNew: true, pct: 10, failed: false, group: null }]);
        expect(c.uploadingCount).toBe(1);

        c.added = [];
        expect(c.uploadingCount).toBe(0);
    });
});

/**
 * 列の件数の上限（#565）。保存済みで外す予定でないものと、今回の追加を数える。
 */
describe('llFormFiles の件数の上限', () => {
    const limited = (rows, maxFiles) => llFormFiles({ columnId: 1, componentId: 'x', rows, maxFiles, t: { limit_too_many: '添付は:count件までです' } });
    const pondItem = { id: 'p1', filename: 'over.png', fileSize: 10, fileType: 'image/png' };

    it('上限が無ければ、いくつでも受ける', () => {
        const c = limited([row(1, 'a.pdf'), row(2, 'b.pdf')], null);

        expect(c.acceptsMore(pondItem)).toBe(true);
        expect(c.added).toHaveLength(0);
    });

    it('上限に届いたら断り、理由つきの行を残す', () => {
        const c = limited([row(1, 'a.pdf')], 2);
        c.added = [{ key: 'n:a', name: 'b.png', isNew: true, failed: false, rejected: false }];

        expect(c.acceptsMore(pondItem)).toBe(false);
        expect(c.added.at(-1)).toMatchObject({ name: 'over.png', fpId: null, rejected: true, reason: '添付は2件までです' });
    });

    it('外す予定の保存済みと、断られた追加は数えない', () => {
        const c = limited([row(1, 'a.pdf'), row(2, 'b.pdf')], 2);
        c.saved[1].removed = true;
        c.added = [{ key: 'n:x', name: 'bad.exe', isNew: true, failed: true, rejected: true }];

        expect(c.acceptsMore(pondItem)).toBe(true);
    });

    it('断った行を外しても、FilePond の別のファイルは消さない', () => {
        const c = limited([], 1);
        c.pond = { removeFile: vi.fn() };
        c.added = [{ key: 'n:p1', fpId: null, name: 'over.png', isNew: true, failed: true, rejected: true }];

        c.remove(c.added[0]);

        expect(c.pond.removeFile).not.toHaveBeenCalled();
        expect(c.added).toHaveLength(0);
    });
});

/**
 * 保存のあとの入れ替え、取り壊し、状態の取り直し（レビュー所見 #526）。
 * Livewire と FilePond は、必要な呼び出しだけを持つ偽物に差し替える。
 */
describe('llFormFiles の保存のあと、取り壊し、取り直し', () => {
    let calls;
    let revoked;

    const stubWindow = (impl = {}) => {
        calls = [];
        revoked = [];
        globalThis.window = {
            dispatchEvent: vi.fn(),
            Livewire: {
                find: () => ({
                    call: (method, ...args) => {
                        calls.push([method, ...args]);
                        return impl[method] ? impl[method](...args) : Promise.resolve(null);
                    },
                }),
            },
        };
        globalThis.document = { hidden: false };
        globalThis.CustomEvent = class { constructor(name, init) { this.name = name; this.detail = init?.detail; } };
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation((url) => revoked.push(url));
    };

    beforeEach(() => stubWindow());
    afterEach(() => {
        vi.restoreAllMocks();
        delete globalThis.window;
        delete globalThis.document;
    });

    it('保存のあと、失敗した追加だけを残し、保存済みの行に入れ替える（失敗した画像のサムネイルは解放しない）', async () => {
        stubWindow({ formAttachmentRows: () => Promise.resolve([row(9, 'now-saved.png', { size: 2048 })]) });
        const removed = [];
        const c = make([], [
            { key: 'n:a', name: 'ok.png', isNew: true, pct: null, failed: false, local: 'blob:ok' },
            { key: 'n:b', name: 'ng.png', isNew: true, pct: null, failed: true, local: 'blob:ng' },
        ]);
        c.pond = {
            getFiles: () => [{ id: 'f1', status: 5 }, { id: 'f2', status: 8 }],
            removeFile: (id, opts) => removed.push([id, opts]),
        };

        await c.onSaved();

        expect(c.saved.map((r) => r.name)).toEqual(['now-saved.png']);
        expect(c.saved[0]).toMatchObject({ isNew: false, removed: false, sizeText: '2.0KB' });
        expect(c.added.map((a) => a.name)).toEqual(['ng.png']);
        expect(revoked).toEqual(['blob:ok']);
        expect(removed).toEqual([['f1', { revert: false }]]);
    });

    it('取り壊すとき、追加分の blob を解放し、タイマーを止め、この列の送信中を 0 に戻す', () => {
        const c = make([], [{ key: 'n:a', name: 'a.png', isNew: true, pct: 10, failed: false, local: 'blob:a' }]);
        c.pond = { destroy: vi.fn() };
        c.timer = setInterval(() => {}, 1000);

        c.destroy();

        expect(revoked).toEqual(['blob:a']);
        expect(c.timer).toBeNull();
        expect(c.pond.destroy).toHaveBeenCalled();
        expect(window.dispatchEvent.mock.calls[0][0].detail).toMatchObject({ component: 'x', column: 1, count: 0 });
    });

    it('待ちか処理中の行があるあいだだけ、取り直しのタイマーを持つ', () => {
        vi.useFakeTimers();
        const c = make([row(1, 'a.pdf', { group: 'busy' })]);

        c.schedulePoll();
        expect(c.timer).not.toBeNull();

        c.saved[0].group = null;
        c.schedulePoll();
        expect(c.timer).toBeNull();
        vi.useRealTimers();
    });

    it('取り直しは重ねない。失敗しても例外を出さず、次の回を受け付ける', async () => {
        let release;
        stubWindow({ refreshAttachmentStates: () => new Promise((resolve) => { release = resolve; }) });
        const c = make([row(1, 'a.pdf', { group: 'busy' })]);

        const first = c.poll();
        await c.poll();
        expect(calls.filter(([m]) => m === 'refreshAttachmentStates')).toHaveLength(1);

        release({ 1: { status: 'completed', group: null, label: null, tip: null, thumb: null } });
        await first;
        expect(c.saved[0].group).toBeNull();

        stubWindow({ refreshAttachmentStates: () => Promise.reject(new Error('session expired')) });
        c.saved[0].group = 'busy';
        await expect(c.poll()).resolves.toBeUndefined();
        expect(c.polling).toBe(false);
    });

    it('外す操作がサーバで失敗したら、画面を元に戻す', async () => {
        stubWindow({ handleFileRemoval: () => Promise.reject(new Error('offline')) });
        const c = make([row(1, 'a.pdf')]);

        c.remove(c.saved[0]);
        expect(c.saved[0].removed).toBe(true);
        await Promise.resolve();
        await Promise.resolve();

        expect(c.saved[0].removed).toBe(false);
    });
});


describe('hasCamera（撮影ボタンを出す判定）', () => {
    it('videoinput があれば true', async () => {
        expect(await hasCamera({ enumerateDevices: async () => [{ kind: 'audioinput' }, { kind: 'videoinput' }] })).toBe(true);
    });
    it('videoinput が無ければ false', async () => {
        expect(await hasCamera({ enumerateDevices: async () => [{ kind: 'audioinput' }] })).toBe(false);
    });
    it('mediaDevices が無ければ false', async () => {
        expect(await hasCamera(undefined)).toBe(false);
        expect(await hasCamera({})).toBe(false);
    });
    it('列挙が失敗したら false', async () => {
        expect(await hasCamera({ enumerateDevices: async () => { throw new Error('denied'); } })).toBe(false);
    });
});
