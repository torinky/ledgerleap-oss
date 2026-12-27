import { describe, expect, it } from 'vitest';

import { contentSig, createClickGuard, createGrab, errorList, groupOrderChanged, grabKeyAction, movedIds, nameErrorVisible, neighborId, nextGroupName, positions, stepColumn, stepColumnToEnd } from '../../resources/js/defineTreeReorder.js';

/**
 * 台帳定義 v2 の構造の木（#569 の後続）。つかむ方式の並べ替え、OS の近道と重ならないこと、クリックとドラッグの区別。
 */
const cols = (spec) => spec.flatMap(([group, ids]) => ids.map((id) => ({ id, group })));
const ids = (flat) => flat.map((c) => c.id);

describe('grabKeyAction（つかむ方式のキー）', () => {
    it('つかんでいないとき、Space でつかみ、Enter は右の詳細を開く', () => {
        expect(grabKeyAction({ key: ' ', grabbed: false })).toBe('grab');
        expect(grabKeyAction({ key: 'Enter', grabbed: false })).toBe('pick');
    });

    it('つかんでいる間、↑↓ で動かし、Space と Enter で置き、Esc で戻す', () => {
        expect(grabKeyAction({ key: 'ArrowUp', grabbed: true })).toBe('up');
        expect(grabKeyAction({ key: 'ArrowDown', grabbed: true })).toBe('down');
        expect(grabKeyAction({ key: ' ', grabbed: true })).toBe('drop');
        expect(grabKeyAction({ key: 'Enter', grabbed: true })).toBe('drop');
        expect(grabKeyAction({ key: 'Escape', grabbed: true })).toBe('cancel');
        expect(grabKeyAction({ key: 'Home', grabbed: true })).toBe('head');
        expect(grabKeyAction({ key: 'End', grabbed: true })).toBe('tail');
    });

    it('つかんでいないときの矢印と Esc は触らない（木の移動と、画面の Esc に任せる）', () => {
        for (const key of ['ArrowUp', 'ArrowDown', 'Escape', 'Home', 'End']) {
            expect(grabKeyAction({ key, grabbed: false })).toBeNull();
        }
    });

    it('Alt、Ctrl、Command を伴うキーは使わない（macOS の Option+↑↓ など OS の近道と重ならない）', () => {
        for (const grabbed of [false, true]) {
            for (const key of ['ArrowUp', 'ArrowDown', ' ', 'Enter', 'Escape']) {
                expect(grabKeyAction({ key, grabbed, hasModifier: true })).toBeNull();
            }
        }
    });

    it('行そのもの以外（区切りの名前の入力欄、検索欄、メニューのボタン）で押されたキーは触らない', () => {
        expect(grabKeyAction({ key: ' ', grabbed: false, onRow: false })).toBeNull();
        expect(grabKeyAction({ key: 'ArrowUp', grabbed: true, onRow: false })).toBeNull();
    });
});

describe('stepColumn（1 つ動かす）', () => {
    it('区切りの中で、上へ、下へ動く。位置は区切りの中の 1 始まり', () => {
        const r = stepColumn(cols([['A', [1, 2, 3]], ['B', [4]]]), 2, -1);
        expect(ids(r.flat)).toEqual([2, 1, 3, 4]);
        expect(r.position).toBe(1);
        expect(r.group).toBe('A');
        expect(ids(stepColumn(cols([['A', [1, 2, 3]]]), 2, 1).flat)).toEqual([1, 3, 2]);
    });

    it('区切りの先頭から上へ行くと、前の区切りの末尾に入る', () => {
        const r = stepColumn(cols([['A', [1, 2]], ['B', [3, 4]]]), 3, -1);
        expect(ids(r.flat)).toEqual([1, 2, 3, 4]);
        expect(r.group).toBe('A');
        expect(r.position).toBe(3);
    });

    it('区切りの末尾から下へ行くと、次の区切りの先頭に入る', () => {
        const r = stepColumn(cols([['A', [1, 2]], ['B', [3, 4]]]), 2, 1);
        expect(r.group).toBe('B');
        expect(r.position).toBe(1);
        expect(r.flat.map((c) => [c.id, c.group])).toEqual([[1, 'A'], [2, 'B'], [3, 'B'], [4, 'B']]);
    });

    it('全体の先頭から上へ、末尾から下へは動かない', () => {
        expect(stepColumn(cols([['A', [1, 2]]]), 1, -1)).toBeNull();
        expect(stepColumn(cols([['A', [1, 2]]]), 2, 1)).toBeNull();
    });

    it('列 ID は変わらず、並べ替えても全部そろっている', () => {
        const r = stepColumn(cols([['A', [0, 1]], ['B', [2]]]), 1, 1);
        expect(ids(r.flat).sort()).toEqual([0, 1, 2]);
    });
});

describe('stepColumnToEnd（区切りの先頭、末尾へ）', () => {
    it('区切りの中で先頭へ、末尾へ動く', () => {
        const c = cols([['A', [1, 2, 3]], ['B', [4]]]);
        expect(ids(stepColumnToEnd(c, 3, true).flat)).toEqual([3, 1, 2, 4]);
        expect(ids(stepColumnToEnd(c, 1, false).flat)).toEqual([2, 3, 1, 4]);
    });
});

describe('createGrab（取り消し）', () => {
    it('Esc で、つかんだ時点の並びに戻る', () => {
        const g = createGrab();
        expect(g.active).toBe(false);
        g.start({ type: 'c', id: 2 }, { 2: { order: 2, group: 'A' } });
        expect(g.active).toBe(true);
        expect(g.cancel()).toEqual({ 2: { order: 2, group: 'A' } });
        expect(g.active).toBe(false);
    });

    it('置いたあとは取り消せない', () => {
        const g = createGrab();
        g.start({ type: 'c', id: 2 }, {});
        g.end();
        expect(g.cancel()).toBeNull();
    });
});

describe('createClickGuard（ドラッグのあとのクリック）', () => {
    it('ドラッグが終わった直後のクリックは捨て、少し経てば通す', () => {
        let t = 1000;
        const g = createClickGuard(() => t, 250);
        expect(g.shouldIgnoreClick()).toBe(false);
        g.dragEnded();
        expect(g.shouldIgnoreClick()).toBe(true);
        t += 249;
        expect(g.shouldIgnoreClick()).toBe(true);
        t += 2;
        expect(g.shouldIgnoreClick()).toBe(false);
    });

    it('ドラッグしていなければ、クリックは常に通す（クリックで並びは動かない）', () => {
        const g = createClickGuard(() => 5000);
        expect(g.shouldIgnoreClick()).toBe(false);
    });
});

describe('変更の印（#569 の後続）: 動かしただけで全部の列に印が付かない', () => {
    const base = cols([['A', [1, 2, 3, 4]], ['B', [5, 6]]]);
    const origPos = positions(base);
    const apply = (list, id, dir) => stepColumn(list, id, dir).flat;

    it('1 つ動かすと、動かした列だけが移動の印になる（押し出された列は含めない）', () => {
        const moved = apply(base, 1, 1);
        expect(ids(moved)).toEqual([2, 1, 3, 4, 5, 6]);
        expect(movedIds(origPos, [1], moved)).toEqual([1]);
    });

    it('元の位置へ戻すと、移動の印は消える', () => {
        const there = apply(base, 1, 1);
        const back = apply(there, 1, -1);
        expect(movedIds(origPos, [1], back)).toEqual([]);
    });

    it('別の区切りへ動かした列は印が付く。動かさなかった列は付かない', () => {
        const moved = apply(base, 4, 1);
        expect(movedIds(origPos, [4], moved)).toEqual([4]);
        expect(moved.find((c) => c.id === 5).group).toBe('B');
    });

    it('つかむ方式、ドラッグ、メニュー（moveEnd）のどれで動かしても、同じ位置なら同じ印になる', () => {
        const byKey = apply(base, 2, 1).slice();
        const byEnd = stepColumnToEnd(base, 2, false).flat;
        const toTail = stepColumn(stepColumn(base, 2, 1).flat, 2, 1).flat;
        expect(ids(byEnd)).toEqual(ids(toTail));
        expect(movedIds(origPos, [2], byEnd)).toEqual(movedIds(origPos, [2], toTail));
        expect(movedIds(origPos, [2], byKey)).toEqual([2]);
    });

    it('内容の署名は order と group を含まない（並びだけを変えても内容の変更にならない）', () => {
        const c = { name: 'a', type: 'text', required: false, unique: false, display_level: 1, hint: '' };
        expect(contentSig({ ...c, order: 3, group: 'X' })).toBe(contentSig({ ...c, order: 9, group: 'Y' }));
        expect(contentSig({ ...c, name: 'b' })).not.toBe(contentSig(c));
        // 種類ごとの設定（X9）の変更も、変えた列として数える。
        expect(contentSig({ ...c, placeholder: '例' })).not.toBe(contentSig(c));
        expect(contentSig({ ...c, options: { accept: 'pdf' } })).not.toBe(contentSig(c));
        expect(contentSig({ ...c, choices: [{ id: 'c1', label: 'a', description: '', retired: true }] })).not.toBe(contentSig({ ...c, choices: [{ id: 'c1', label: 'a', description: '', retired: false }] }));
        expect(contentSig({ ...c, file: { title: '題' } })).not.toBe(contentSig(c));
        expect(contentSig({ ...c, sort_index: 2 })).not.toBe(contentSig(c));
        expect(contentSig({ ...c, sort_index: null })).toBe(contentSig({ ...c }));
        expect(contentSig({ ...c, unique: true })).not.toBe(contentSig(c));
    });

    it('区切りの並びが変わったときだけ、区切りの並びの変更になる', () => {
        expect(groupOrderChanged(['A', 'B', 'C'], ['A', 'B', 'C'])).toBe(false);
        expect(groupOrderChanged(['A', 'B', 'C'], ['B', 'A', 'C'])).toBe(true);
        expect(groupOrderChanged(['A', 'B', 'C'], ['A', 'C'])).toBe(false);
    });
});

describe('nextGroupName（区切りを追加の既定の名前）', () => {
    it('重ならなければ、そのまま', () => {
        expect(nextGroupName(['', 'A'], '新しい区切り')).toBe('新しい区切り');
    });
    it('重なれば、番号を 2 から足す', () => {
        expect(nextGroupName(['新しい区切り'], '新しい区切り')).toBe('新しい区切り 2');
        expect(nextGroupName(['新しい区切り', '新しい区切り 2'], '新しい区切り')).toBe('新しい区切り 3');
    });
    it('飛び番は埋める', () => {
        expect(nextGroupName(['新しい区切り', '新しい区切り 3'], '新しい区切り')).toBe('新しい区切り 2');
    });
});

describe('neighborId（前の列、次の列）', () => {
    it('木の表示順で前後の列へ移り、端と、並びに無い列は null', () => {
        const order = [3, 1, 2];
        expect(neighborId(order, 1, -1)).toBe(3);
        expect(neighborId(order, 1, 1)).toBe(2);
        expect(neighborId(order, 3, -1)).toBeNull();
        expect(neighborId(order, 2, 1)).toBeNull();
        expect(neighborId(order, 9, 1)).toBeNull();
    });
});

describe('errorList（誤りの帯、欄の文、保存バーの数）', () => {
    const labels = { errNameEmpty: ':group の :pos 番目の表示名が空', errNameRequired: '必須', errItem: '「:name」:message', noName: '（なし）' };
    const fmt = (t, v) => Object.entries(v).reduce((a, [k, x]) => a.replaceAll(':' + k, x), t);
    const groups = [{ key: 'G', name: 'グループ', cols: [{ id: 1, name: 'A' }, { id: 2, name: '' }] }];

    it('保存の前は、表示名が空の列だけを区切りと位置で示す', () => {
        const l = errorList({ groups, items: [], labels, fmt, attempted: true });
        expect(l).toHaveLength(1);
        expect(l[0]).toMatchObject({ id: 2, field: 'name', text: 'グループ の 2 番目の表示名が空' });
    });

    it('サーバーの誤りを足す。表示名が空の列の表示名の誤りは重ねない。消えた列の誤りは出さない', () => {
        const items = [
            { tab: 'columns', id: 2, field: 'name', message: 'x' },
            { tab: 'columns', id: 1, field: 'sort_index', message: '1 以上' },
            { tab: 'columns', id: 9, field: 'hint', message: 'y' },
            { tab: 'settings', id: null, field: 'title', message: '台帳名は必須' },
        ];
        const l = errorList({ groups, items, labels, fmt, attempted: true });
        expect(l.map((e) => e.key)).toEqual(['c2.name', 'c1.sort_index', 's.title']);
        expect(l[1].text).toBe('「A」1 以上');
        expect(l[2]).toMatchObject({ tab: 'settings', text: '台帳名は必須' });
    });
});

describe('触ってから出す（空の表示名の誤り）', () => {
    const labels = { errNameEmpty: ':group :pos', errNameRequired: '必須', errItem: ':name:message', noName: '' };
    const fmt = (t, v) => Object.entries(v).reduce((a, [k, x]) => a.replaceAll(':' + k, x), t);
    const groups = [{ key: 'G', name: 'g', cols: [{ id: 1, name: '' }] }];

    it('触っていない新しい列の空の表示名は、保存を押すまで数えない', () => {
        expect(nameErrorVisible({})).toBe(false);
        expect(errorList({ groups, items: [], labels, fmt })).toHaveLength(0);
    });

    it('欄を離れたか、保存を押したか、サーバーの誤りがあれば数える', () => {
        expect(errorList({ groups, items: [], labels, fmt, touched: { 1: true } })).toHaveLength(1);
        expect(errorList({ groups, items: [], labels, fmt, attempted: true })).toHaveLength(1);
        expect(errorList({ groups, items: [{ tab: 'columns', id: 1, field: 'name', message: 'x' }], labels, fmt })).toHaveLength(1);
    });
});
