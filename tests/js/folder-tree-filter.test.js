import { describe, expect, it } from 'vitest';

import folderTreeFilter from '../../resources/js/components/folder-tree-filter.js';

/**
 * フォルダツリーの絞り込みの波及規則を固定する（IMP-11 / Issue #364）。
 *
 * この 3 規則は IMP-10（#363）まで PHP 側にあり、
 * `TreeTest::it_does_not_propagate_extra_terms_to_descendants` が守っていた。
 * IMP-10 で判定が `resources/js/components/folder-tree-filter.js` へ移り、
 * PHP 側に残ったのは索引の形だけになったため、波及そのものは実機確認しか
 * 保護が無い状態だった。本ファイルがその保護を戻す。
 *
 * ## 索引の値はサーバー側で正規化済みである
 *
 * `App\Support\Folder\FolderBranchIndexBuilder::normalizeTerm()` が
 * NFKC + 小文字化 + 空白畳み込みを当てたうえで `terms` を作る。
 * したがって fixture の `t` と `d[].n` と `d[].g[]` は正規化後の形で書く。
 * 入力側の正規化だけがコンポーネントの責務であり、それを §3 で確かめる。
 *
 * ## Alpine のライフサイクルは模さない
 *
 * `init()` は `localStorage` を読み `$watch` を張るため、Alpine 無しでは動かない。
 * テストは `q` を直接入れて `recompute()` を呼び、`isVisible()` の結果を見る。
 */

/**
 * 検証用のツリー。値はすべて正規化済み（サーバーが渡す形）。
 *
 * `d` は台帳定義で、`n` が名前、`r` がレコード件数、`g` がその定義に付いたタグ名である。
 *
 * ```
 * 1 top
 * ├─ 2 営業部           商談記録(12)
 * │  └─ 3 日報          define 1(41)[顧客対応]
 * ├─ 4 全社共通
 * │  └─ 5 報告書        点検記録(7)[定期点検]
 * ├─ 6 営業 日報        （元のタイトルは全角空白の「営業　日報」）
 * └─ 7 レポート         （元のタイトルは半角カナの「ﾚﾎﾟｰﾄ」）
 * ```
 */
const index = {
    terms: {
        1: { t: 'top', d: [] },
        2: { t: '営業部', d: [{ n: '商談記録', r: 12, g: [] }] },
        3: { t: '日報', d: [{ n: 'define 1', r: 41, g: ['顧客対応'] }] },
        4: { t: '全社共通', d: [] },
        5: { t: '報告書', d: [{ n: '点検記録', r: 7, g: ['定期点検'] }] },
        6: { t: '営業 日報', d: [] },
        7: { t: 'レポート', d: [] },
    },
    parents: {
        1: null,
        2: 1,
        3: 2,
        4: 1,
        5: 4,
        6: 1,
        7: 1,
    },
};

/** Alpine を通さずにコンポーネントを 1 つ作り、絞り込みを 1 回走らせる。 */
const filterWith = (query, tree = index) => {
    const component = folderTreeFilter(tree);

    component.q = query;
    component.recompute();

    return component;
};

/** 与えたツリーのうち、実際に見えている ID を昇順で返す。 */
const visibleIds = (component, tree = index) => Object.keys(tree.terms)
    .filter((id) => component.isVisible(id))
    .map(Number)
    .sort((a, b) => a - b);

describe('規則 1: フォルダ名の一致は自身と全子孫と全祖先へ波及する', () => {
    it('一致したフォルダの部分木を丸ごと見せる', () => {
        const component = filterWith('営業部');

        // 2 = 自身、3 = 子孫、1 = 祖先（経路）
        expect(visibleIds(component)).toEqual([1, 2, 3]);
    });

    it('一致した葉では祖先だけが増える', () => {
        const component = filterWith('報告書');

        expect(visibleIds(component)).toEqual([1, 4, 5]);
    });

    it('一致しない部分木は出さない', () => {
        const component = filterWith('営業部');

        expect(component.isVisible(4)).toBe(false);
        expect(component.isVisible(5)).toBe(false);
    });
});

describe('規則 2: 追加語の一致は子孫へ波及しない', () => {
    /**
     * IMP-10 で失われた保護の本体。
     *
     * 台帳定義名・タグ名はその枠組みだけを対象にする
     * （`SearchScopeCandidateService::resolveDefineIds()` が枠組み名一致で
     * `withDescendants()` を通さない）。子孫へ波及させると、ツリーが
     * 検索カード（ADD-20b）の結果と食い違う。
     */
    it('追加語で当たったフォルダの子孫は見せない', () => {
        const component = filterWith('商談記録');

        // 2 = 追加語が当たった自身、1 = 祖先（経路）。3 は 2 の子だが出さない。
        expect(visibleIds(component)).toEqual([1, 2]);
        expect(component.isVisible(3)).toBe(false);
    });

    it('追加語で当たったフォルダの祖先は経路として見せる', () => {
        const component = filterWith('顧客対応');

        // 3 = 自身、2 と 1 = 祖先。到達できないと選べないため経路は必ず出す。
        expect(visibleIds(component)).toEqual([1, 2, 3]);
    });

    it('フォルダ名一致と追加語一致が同じ語で混ざっても、波及の向きは別々に決まる', () => {
        // 「日報」はフォルダ 3 のフォルダ名であり、フォルダ 6 のフォルダ名の一部でもある。
        // どちらもフォルダ名一致なので部分木が出る（3 は葉、6 も葉）。
        const component = filterWith('日報');

        expect(visibleIds(component)).toEqual([1, 2, 3, 6]);
    });
});

describe('規則 3: 索引と入力へ同じ NFKC 正規化を当てる', () => {
    it('全角空白で打っても、半角空白へ畳まれた索引に当たる', () => {
        // 元のフォルダ名は「営業　日報」。索引は「営業 日報」で入っている。
        const component = filterWith('営業　日報');

        expect(component.isVisible(6)).toBe(true);
    });

    it('半角カナで打っても、全角カナの索引に当たる', () => {
        // 元のフォルダ名は「ﾚﾎﾟｰﾄ」。索引は「レポート」で入っている。
        const component = filterWith('ﾚﾎﾟｰﾄ');

        expect(component.isVisible(7)).toBe(true);
    });

    it('全角英数と大文字で打っても、半角小文字の索引に当たる', () => {
        const component = filterWith('ＤＥＦＩＮＥ');

        expect(component.isVisible(3)).toBe(true);
    });

    it('normalize() が索引側と同じ規則である', () => {
        const { normalize } = folderTreeFilter(index);

        expect(normalize('ﾚﾎﾟｰﾄ')).toBe('レポート');
        expect(normalize('ＤＥＦＩＮＥ')).toBe('define');
        expect(normalize('  営業　　日報  ')).toBe('営業 日報');
        expect(normalize(null)).toBe('');
        expect(normalize(undefined)).toBe('');
    });
});

describe('絞り込みが空のとき', () => {
    it('全行を見せる', () => {
        const component = filterWith('');

        expect(visibleIds(component)).toEqual([1, 2, 3, 4, 5, 6, 7]);
        expect(component.isFiltering).toBe(false);
        expect(component.hasNoMatch).toBe(false);
    });

    it('空白だけの入力は絞り込みとして扱わない', () => {
        const component = filterWith('　 　');

        expect(component.isFiltering).toBe(false);
        expect(visibleIds(component)).toEqual([1, 2, 3, 4, 5, 6, 7]);
    });
});

describe('一致が 1 件も無いとき', () => {
    it('hasNoMatch が立ち、1 行も見せない', () => {
        const component = filterWith('存在しない語');

        expect(component.isFiltering).toBe(true);
        expect(component.hasNoMatch).toBe(true);
        expect(visibleIds(component)).toEqual([]);
    });
});

describe('ID の型', () => {
    it('数値でも文字列でも同じ判定になる', () => {
        // Blade は整数を、Alpine の x-show は文字列を渡しうる。
        const component = filterWith('営業部');

        expect(component.isVisible(2)).toBe(true);
        expect(component.isVisible('2')).toBe(true);
        expect(component.isVisible(5)).toBe(false);
        expect(component.isVisible('5')).toBe(false);
    });
});

/**
 * 絞り込み中の件数（ADD-20c Phase 4 / 実装計画 §7.1）。
 *
 * 数える対象は可視の規則と同じではない。可視は「経路として残る行」も含むが、
 * 件数は在圏の台帳定義だけを数える。両者がずれること自体が §7.11 の論点であり、
 * ここで固定しておかないと、どちらかを直したときにもう一方が黙って変わる。
 */
describe('規則 4: 絞り込み中の件数は在圏の台帳定義だけを数える', () => {
    it('フォルダ名が一致したら、その部分木の定義は名前が一致しなくても数える', () => {
        // 「営業部」に一致 → 配下の「define 1」は名前が一致していないが在圏になる。
        const component = filterWith('営業部');

        expect(component.countFor(2, 'defines', 'own', 999)).toBe(1);
        expect(component.countFor(3, 'defines', 'own', 999)).toBe(1);
        expect(component.countFor(2, 'records', 'subtree', 999)).toBe(12 + 41);
    });

    it('枠組み名だけが一致したら、その定義だけを数える', () => {
        const component = filterWith('商談記録');

        expect(component.countFor(2, 'defines', 'own', 999)).toBe(1);
        expect(component.countFor(2, 'records', 'own', 999)).toBe(12);

        // 3 は 2 の子だが在圏ではない。可視でもない。
        expect(component.countFor(3, 'defines', 'own', 999)).toBe(0);
        expect(component.countFor(2, 'records', 'subtree', 999)).toBe(12);
    });

    it('タグ名の一致でも、そのタグを持つ定義を数える', () => {
        // resolveDefineIds() の 3 番目の規則。ここを落とすと、タグ名で打った語が
        // ツリーでは 0 件、検索カードでは絞られる、という食い違いになる。
        const component = filterWith('顧客対応');

        expect(component.countFor(3, 'defines', 'own', 999)).toBe(1);
        expect(component.countFor(3, 'records', 'own', 999)).toBe(41);
    });

    it('経路として残るだけの行は 0 を出す', () => {
        // 「商談記録」で 1 は可視だが、1 自身は定義を持たない。
        const component = filterWith('商談記録');

        expect(component.isVisible(1)).toBe(true);
        expect(component.countFor(1, 'defines', 'own', 999)).toBe(0);

        // 配下合計には子の在圏ぶんが載る。バッジの塗り分けはこれで決まる。
        expect(component.countFor(1, 'records', 'subtree', 999)).toBe(12);
    });

    it('絞り込みが空ならサーバーが渡した値をそのまま出す', () => {
        const component = filterWith('');

        expect(component.countFor(2, 'defines', 'own', 7)).toBe(7);
        expect(component.countFor(2, 'records', 'subtree', 184)).toBe(184);
    });
});

/**
 * 語の AND（ADD-20c Phase 5 / §7.2）。
 *
 * サーバーの `resolveDefineIdsForQuery()` がトークンごとに定義 ID の集合を作って積を取る。
 * ツリーが同じ規則でないと、ツリーに打った語を `#` 付きで検索窓へ渡したときに
 * 2 つのペインが同じ入力から違う結果を出す。
 */
describe('規則 6: 空白で割った語は AND として扱う', () => {
    it('パス風の入力が当たる。祖先のフォルダ名と自身のフォルダ名で 1 語ずつ満たす', () => {
        // IMP-10 で当たらなくなり、Phase 5 の論点として #362 に残していたもの。
        const component = filterWith('営業部 日報');

        expect(component.isVisible(3)).toBe(true);
        expect(visibleIds(component)).toEqual([1, 2, 3]);
    });

    it('片方の語しか満たさない行は落ちる', () => {
        // 5 報告書 は「点検記録」を持つが「営業部」を満たさない。
        const component = filterWith('営業部 点検記録');

        expect(visibleIds(component)).toEqual([]);
        expect(component.hasNoMatch).toBe(true);
    });

    it('祖先のフォルダ名と自身の枠組み名の組み合わせでも満たせる', () => {
        // 3 日報 の定義「define 1」は、営業部 を祖先のフォルダ名で満たす。
        const component = filterWith('営業部 define');

        expect(component.isVisible(3)).toBe(true);
        expect(component.countFor(3, 'defines', 'own', 999)).toBe(1);
    });

    it('語が 1 つのときの結果は Phase 4 までと同じである', () => {
        // 積の項が 1 つになるだけで、3 規則はそのまま。既存の describe が全体を守るが、
        // ここでも 1 例だけ明示しておく。
        expect(visibleIds(filterWith('営業部'))).toEqual([1, 2, 3]);
        expect(visibleIds(filterWith('商談記録'))).toEqual([1, 2]);
    });

    it('件数も語の AND で数える', () => {
        // 「営業部 商談記録」→ 2 の定義だけが両方を満たす。3 の define 1 は商談記録を満たさない。
        const component = filterWith('営業部 商談記録');

        expect(component.countFor(2, 'defines', 'own', 999)).toBe(1);
        expect(component.countFor(3, 'defines', 'own', 999)).toBe(0);
        expect(component.countFor(1, 'records', 'subtree', 999)).toBe(12);
    });
});

/**
 * 検索窓との双方向同期（ADD-20c Phase 5 / §7.2）。
 *
 * イベントの配線そのものは Alpine と `window` を要するのでここでは見ない。
 * 見るのは往復で受け渡す値の変換と、往復が止まる条件である。
 */
describe('規則 7: 検索窓とのあいだで受け渡す値', () => {
    it('ツリー → 検索窓は各語へ # を付ける', () => {
        // `#` を付けないと本文キーワードとして扱われ、別の検索になる。
        expect(filterWith('営業部 日報').scopeTokens()).toEqual(['#営業部', '#日報']);
        expect(filterWith('').scopeTokens()).toEqual([]);
    });

    it('初回の通知だけ initial が立つ', () => {
        // 受け手（`ledgerSearchSuggest.applyTreeScope`）は、確定済みの検索範囲があるとき
        // 初回の通知だけを無視する。利用者の編集を無視すると、ツリーの絞り込みを消しても
        // 検索窓の `#` が残る（2026-08-09 実機で踏んだ）。区別は呼び出し側が渡す。
        const events = [];
        const original = global.window;

        global.window = { dispatchEvent: (e) => events.push(e.detail) };

        try {
            const component = filterWith('営業部');

            component.publishScope(true);
            component.publishScope();

            expect(events[0].initial).toBe(true);
            expect(events[1].initial).toBe(false);
            expect(events[1].tokens).toEqual(['#営業部']);
        } finally {
            global.window = original;
        }
    });

    it('空にしたときは空のトークン列を送る', () => {
        // これが消えると、ツリーをクリアしても検索窓の `#` が残る。
        const component = filterWith('');

        expect(component.scopeTokens()).toEqual([]);
    });

    it('検索窓 → ツリーは # を外して空白で連結する', () => {
        const component = filterWith('営業部');

        component.applyScopeTokens(['#営業部', '#日報']);

        expect(component.q).toBe('営業部 日報');
    });

    it('同じ値が返ってきたら書かない。これが往復の停止条件である', () => {
        const component = filterWith('営業部');
        let writes = 0;

        // q への書き込みを数える。Alpine の $watch は使えないので差し替えで見る。
        Object.defineProperty(component, 'q', {
            get: () => '営業部',
            set: () => { writes += 1; },
        });

        component.applyScopeTokens(['#営業部']);

        expect(writes).toBe(0);
    });

    it('名前に一致しない語も戻ってきたぶんだけそのまま映す', () => {
        // `IndexManager::$scopeActiveTokens` はクエリに書かれた `#` トークン全部であり、
        // 名前に一致したものだけではない（2026-08-09 実測）。したがって一致しない語も
        // 戻ってきて絞り込み欄に残る。消えないので W-7 の警告は要らない。
        const component = filterWith('営業部 ざりがに');

        component.applyScopeTokens(['#営業部', '#ざりがに']);

        expect(component.q).toBe('営業部 ざりがに');
        expect(component.hasNoMatch).toBe(true);
    });
});

describe('規則 5: タグの総計は名前で重複排除する', () => {
    /** 同じ名前のタグが 2 つの定義に付いたツリー。 */
    const sharedTagTree = {
        terms: {
            1: { t: 'top', d: [] },
            2: { t: '営業部', d: [{ n: '営業日報', r: 41, g: ['営業', '日次'] }] },
            3: { t: '経理部', d: [{ n: '経費申請', r: 50, g: ['営業', '月次'] }] },
        },
        parents: { 1: null, 2: 1, 3: 1 },
    };

    it('絞り込みが空なら索引に出る名前の総数を出す', () => {
        const component = filterWith('', sharedTagTree);

        // 営業・日次・月次 の 3 種。「営業」が 2 つの定義に付いていても 1 と数える。
        expect(component.tagCount()).toBe(3);
    });

    it('絞り込み中は在圏の定義が持つタグの数へ切り替える', () => {
        // 「日次」は 営業日報 のタグ。その定義だけが在圏になり、
        // その定義が持つタグ（営業・日次）が数に入る。月次 は外れる。
        const component = filterWith('日次', sharedTagTree);

        expect(component.tagCount()).toBe(2);
    });

    it('数えるのは一致した名前ではなく在圏の定義が持つ名前である', () => {
        // 「営業」はフォルダ名・定義名・タグ名のどれにも当たり、2 つの定義がともに在圏になる。
        // 一致した名前だけを数えるなら 1（タグ「営業」）だが、それだと定義のバッジが
        // 在圏で数えているのと食い違い、同じ画面に 2 つの数え方が混ざる。
        const component = filterWith('営業', sharedTagTree);

        expect(component.tagCount()).toBe(3);
    });

    it('総数はサーバーの件数マップではなく同じ索引から数える', () => {
        // 索引は readableFolderIds で絞られているのに対し、FolderCountIndexBuilder は
        // 権限を見ない。別々の母集団から数えると絞り込みの有無で意味が入れ替わる。
        const component = filterWith('存在しない語', sharedTagTree);

        expect(component.tagCount()).toBe(0);
        expect(component.totalTagCount).toBe(3);
    });
});
