/**
 * フォルダツリーの絞り込み（IMP-10 / Issue #363）。
 *
 * 以前は各行の HTML へ「自身＋全祖先＋全子孫」を連結した branch 文字列を埋め、
 * 行ごとに `includes()` していた。1 つの名前がその行と全祖先の行に複製されるため、
 * 索引の総量がフォルダ数に対して線形にならず、341 フォルダで 153 KB、
 * ADD-20c の追加語を入れると 414 KB（最長行 88 KB）に達していた。
 * さらに Livewire の公開プロパティであるため、操作のたびに同じバイト列が
 * ブラウザからサーバーへも送り返されていた。
 *
 * 本コンポーネントは各行が「自分自身の語」だけを持つ索引を受け取り、
 * 祖先と子孫への波及を親子関係を辿って求める。索引は線形になり、
 * 一致判定は入力 1 回につき 1 度だけ走る（行ごとではない）。
 *
 * ## 骨格は先行実装に合わせている（2026-08-08 調査）
 *
 * 階層データの絞り込みは確立した手法があり、そこから外れていない。
 *
 * - **3 部構成の判定**: 自身が一致 / 祖先が一致 / 子孫が一致 を OR で結ぶ。
 *   Qt の `QSortFilterProxyModel::filterAcceptsRow()` を上書きする `LeafFilterProxyModel`
 *   が同じ 3 段で、既定の実装（親が一致しなければ子も出さない）が階層データでは
 *   役に立たないことへの定番の対処である。
 * - **不変条件**: 「ある行が見えるなら、その祖先はすべて見える」。
 *   angular-tree-component の `filterNodes` が明示している。
 * - **1 回の探索で結果をキャッシュする**: 行ごとに再帰的 DFS を回すと大きなデータで
 *   破綻する。本実装が `visibleIds` を Set として 1 度だけ作るのはこのためである。
 * - **一致時に祖先を自動展開する**: angular-tree-component の `filterNodes(text, true)`
 *   の第 2 引数に対応する。LedgerLeap では各行の `filterOverride` が担う（Issue #339）。
 *
 * ## ここだけが LedgerLeap 固有である
 *
 * 先行実装はいずれも、ノードが探索対象のラベルを 1 つだけ持つ前提に立つ。
 * LedgerLeap はフォルダ名と追加語（台帳定義名・タグ名）で波及の向きが違うため、
 * 索引を 2 つのフィールド（`t` と `x`）に分けている。下の表がその規則である。
 * ライブラリに対応物は無い。
 *
 * ## 波及の規則は 3 つあり、1 つに潰してはならない
 *
 * | 一致したもの | 見えるようになる行 | 根拠 |
 * |---|---|---|
 * | フォルダ名 | 自身＋**全子孫**＋全祖先（経路） | `SearchScopeCandidateService::resolveDefineIds()` がフォルダ名一致で `withDescendants()` を通す |
 * | 台帳定義名・タグ名（追加語） | 自身＋全祖先（経路）のみ。子孫へは波及しない | 同メソッドは枠組み名一致ではその枠組みだけを対象にする |
 *
 * 子孫へ波及させてしまうと、枠組み名で打った語がツリーでは部分木を丸ごと表示させ、
 * 検索カード（ADD-20b）の結果と食い違う。実装計画 §7.11。
 *
 * ## 正規化
 *
 * 索引側（`FolderBranchIndexBuilder`）と入力側で同じ規則を当てる。
 * 半角と全角の揺れを吸収しないと、「営業　日報」（全角空白）や「ﾚﾎﾟｰﾄ」（半角カナ）を
 * 画面表示どおり打った利用者に対して行が黙って消える。ADD-20c ではフォルダ名の側に
 * 合わせて小文字化のみに揃えていたが（揃えただけで直っていない状態）、
 * 本コンポーネントで NFKC を両側へ当てて解消する。
 *
 * ## 絞り込み中の件数（ADD-20c Phase 4）
 *
 * 行の件数バッジは、絞り込み中だけ母集団を「全件」から「一致した件数」へ切り替える
 * （実装計画 §7.1）。数える対象は `resolveDefineIds()` が定める在圏の規則と同じで、
 * 次の 3 つのいずれかに当たる台帳定義である。
 *
 * 1. 自身または祖先のフォルダ名が一致した（部分木が丸ごと在圏）
 * 2. 自身の名前が一致した
 * 3. 自身が持つタグ名のいずれかが一致した
 *
 * 3 が索引をフォルダ単位ではなく台帳定義単位にしている理由である。タグを定義から
 * 切り離すと、どの定義が在圏かを索引の側で辿れなくなる。
 *
 * @param {{
 *   terms: Object<string, {t: string, d: Array<{n: string, r: number, g: Array<string>}>}>,
 *   parents: Object<string, ?number>
 * }} index
 */
const folderTreeFilter = (index) => ({
    q: '',

    /** 現在の絞り込みで見えている行の ID。空の絞り込みでは使わない。 */
    visibleIds: new Set(),

    /**
     * フォルダ ID => 絞り込みに一致した台帳定義の数とレコード件数。
     * `own` は直下、`subtree` は自身と配下の合計で、バッジの塗り分けが
     * 絞り込み前と同じ規則（塗り=直下 / 枠線=配下合計）を保てるようにする。
     */
    filteredCounts: {},

    /** 絞り込みに一致したタグ名の数。全体で 1 つの総計として出す（実装計画 §7.7）。 */
    filteredTagCount: 0,

    init() {
        try {
            this.q = localStorage.getItem('folderTreeFilterQuery') || '';
        } catch {
            this.q = '';
        }

        this.recompute();

        this.$watch('q', (value) => {
            try {
                localStorage.setItem('folderTreeFilterQuery', value);
            } catch {
                // localStorage が使えない環境（プライベートモード等）では保存を諦める。
            }

            this.recompute();
            this.publishScope();
        });

        // 復元した絞り込みを検索窓へ知らせる。`$watch` は値が変わったときしか走らないため、
        // localStorage から戻した初期値はここで送らないと届かない。
        //
        // 検索窓の側も init で「送れ」と頼んでくるが、どちらが先に初期化されるかは決まっていない。
        // 両側から出しておけば、どちらの順序でも 1 回は届く。受け手は確定済みの検索範囲が
        // あるときは無視するため、二重に届いても結果は変わらない。
        if (this.q !== '') {
            this.publishScope(true);
        }
    },

    /** 索引と入力へ共通に当てる正規化。両側で違うと一致が取れない。 */
    normalize(value) {
        return String(value ?? '')
            .normalize('NFKC')
            .toLowerCase()
            .replace(/\s+/g, ' ')
            .trim();
    },

    get isFiltering() {
        return this.normalize(this.q) !== '';
    },

    /** 入力を語へ割る。正規化が空白を 1 つに畳んであるため素の split で足りる。 */
    words() {
        return this.normalize(this.q).split(' ').filter((word) => word !== '');
    },

    /**
     * ツリー → 検索窓に渡すトークン列（ADD-20c Phase 5 / §7.2）。
     *
     * 各語へ `#` を付ける。`SearchScopeQuery::parse()` の `#` トークンは
     * `resolveDefineIds()` で 3 種の名前への部分一致になり、これはツリーの絞り込みが
     * やっていることそのものである。`#` を付けずに渡すと本文キーワードとして扱われ、
     * 別の検索になる。
     */
    scopeTokens() {
        return this.words().map((word) => '#' + word);
    },

    /**
     * 検索窓へ現在の絞り込みを知らせる。
     *
     * `window` のイベントにするのは、ツリーが 5 画面で描画され、そのうち検索窓を持つのが
     * `IndexManager` の 1 画面だけだからである（§7.3）。Alpine の `$store` はグローバルに
     * 1 つの状態を作るためこの構造と噛み合わない。イベントなら受け手のいない画面では
     * 誰も拾わず、5 画面の差が「反映の有無」だけに閉じる。
     */
    publishScope(initial = false) {
        if (typeof window === 'undefined') {
            return;
        }

        // `initial` は「localStorage から戻した値を初回に知らせているだけ」の意味。
        // 受け手はこのときだけ、確定済みの検索範囲を優先して無視してよい。
        // 利用者の編集（`initial` なし）は常に反映する。
        window.dispatchEvent(
            new CustomEvent('folder-tree-scope-changed', {
                detail: { tokens: this.scopeTokens(), initial },
            })
        );
    },

    /**
     * 絞り込み欄で Enter を押したときに確定を要求する（ADD-20c Phase 6 / §7.4）。
     *
     * Enter はツリーの絞り込み欄と検索窓の両方で同じ動作にする。
     * 実際に走らせるのは帯のほうで、ここは要求を出すだけである。
     * 検索窓を持たない 4 画面では誰も拾わず、何も起きない（§7.3）。
     */
    requestApply() {
        if (typeof window === 'undefined') {
            return;
        }

        window.dispatchEvent(new CustomEvent('ledger-search-apply-requested'));
    },

    /**
     * 検索窓から戻ってきた検索範囲のトークンを絞り込み欄へ映す（逆向きの同期）。
     *
     * **値が同じなら書かない。これが往復の停止条件である。**
     * ツリーが書く → 検索窓が受ける → 確定 → 検索窓が返す → ツリーが受ける、と巡ったとき、
     * 最後の値は最初と同じになるため、ここで止まる。同期を抑止するフラグは使わない。
     * Alpine の `$watch` は非同期に走るため、同期的なフラグでは取りこぼす
     * （開発規約 の `<details>` の `toggle` と同じ形の罠）。
     *
     * **名前に一致しなかった語もそのまま戻ってくる（2026-08-09 実測）。**
     * `IndexManager::$scopeActiveTokens` は `SearchScopeQuery::parse()` の `allTokens()`、
     * つまりクエリ文字列に書かれた `#` トークン全部であって、名前に一致したものだけではない。
     * したがって実装計画 §7.2 が言う「一致しなかった語は絞り込み欄から消える」は起きず、
     * W-7 の警告も要らない。語は残り、ツリーは「データなし」を出す。
     */
    applyScopeTokens(tokens) {
        const next = (tokens || [])
            .map((token) => this.normalize(String(token).replace(/^#/, '')))
            .filter((token) => token !== '')
            .join(' ');

        if (this.normalize(next) === this.normalize(this.q)) {
            return;
        }

        this.q = next;
    },

    /**
     * 一致集合を求める。入力 1 回につき 1 度だけ走る。
     *
     * ## 入力は空白で割り、語の AND として扱う（ADD-20c Phase 5 / §7.2）
     *
     * サーバー側の `SearchScopeCandidateService::resolveDefineIdsForQuery()` は、
     * 検索範囲のトークンをグループごとに台帳定義 ID の集合へ解決し、**積を取る**。
     * ツリーもこれに合わせる。合わせないと、ツリーに打った語を `#` 付きで検索窓へ
     * 渡したときに、2 つのペインが同じ入力から違う結果を出す。
     *
     * 判定の単位は台帳定義である。ある定義が在圏かどうかを語ごとに見て、
     * すべての語を満たすものだけを残す。1 つの語は次のいずれかで満たされる。
     *
     * | 満たし方 | 効き方 |
     * |---|---|
     * | 自身または祖先のフォルダ名に含まれる | その部分木の定義がすべてその語を満たす |
     * | 定義名に含まれる | その定義だけ |
     * | その定義が持つタグ名に含まれる | その定義だけ |
     *
     * **語が 1 つのときの結果は、Phase 4 までと完全に同じである。** 積の項が 1 つになるだけで、
     * 上の表は 3 規則（フォルダ名は部分木へ波及、追加語は波及しない、祖先は経路として残る）
     * をそのまま言い換えたものだからである。
     *
     * ## 空白を含む入力の扱いが変わった
     *
     * IMP-10（#363）は各行が自分の語だけを持つ形にした結果、`営業部 日報` のような
     * パス風の入力が当たらなくなり、それを Phase 5 の論点として #362 へ残していた。
     * 語の AND にすると再び当たる。`日報` は自身のフォルダ名で、`営業部` は祖先の
     * フォルダ名で満たされるためである。連結順への依存という旧実装の副産物ではなく、
     * サーバーと同じ規則から出てくる。
     */
    recompute() {
        const words = this.words();

        if (words.length === 0) {
            this.visibleIds = new Set();
            this.filteredCounts = {};
            this.filteredTagCount = 0;

            return;
        }

        const terms = index.terms || {};
        const parents = index.parents || {};

        // 語ごとに「自身または祖先のフォルダ名で満たされているか」を求める。
        // 部分木への波及はここに畳み込まれ、以降は行を単体で見られる。
        const titleSatisfied = {};

        for (const id in terms) {
            const satisfied = words.map(() => false);
            const seen = new Set();
            let current = String(id);

            while (current !== null && current !== undefined && !seen.has(current)) {
                seen.add(current);

                const title = (terms[current] || {}).t || '';

                words.forEach((word, i) => {
                    if (!satisfied[i] && title.includes(word)) {
                        satisfied[i] = true;
                    }
                });

                const parent = parents[current];
                current = parent === null || parent === undefined ? null : String(parent);
            }

            titleSatisfied[id] = satisfied;
        }

        // 在圏の定義。語をすべて満たすものだけが残る。
        const scopedDefines = {};

        for (const id in terms) {
            scopedDefines[id] = (terms[id].d || []).filter((define) =>
                words.every(
                    (word, i) =>
                        titleSatisfied[id][i] ||
                        (define.n || '').includes(word) ||
                        (define.g || []).some((tag) => tag.includes(word))
                )
            );
        }

        const anyHits = [];

        for (const id in terms) {
            // 定義を 1 つも持たないフォルダは、自身と祖先のフォルダ名だけで判定する。
            // これがフォルダ名一致の部分木がまるごと出る経路である。
            if (scopedDefines[id].length > 0 || titleSatisfied[id].every(Boolean)) {
                anyHits.push(id);
            }
        }

        const visible = new Set();

        // 一致した行そのもの
        for (const id of anyHits) {
            visible.add(String(id));
        }

        // 経路: 一致した行の祖先。消えると到達できない。
        for (const id of anyHits) {
            let parent = parents[id];

            while (parent !== null && parent !== undefined && !visible.has(String(parent))) {
                visible.add(String(parent));
                parent = parents[String(parent)];
            }
        }

        this.visibleIds = visible;
        this.recomputeCounts(terms, parents, scopedDefines);
    },

    /**
     * 絞り込み中の件数を求める。可視判定と同じ 1 回の入力につき 1 度だけ走る。
     *
     * 直下（`own`）と配下を含む合計（`subtree`）の両方を持たせるのは、バッジの塗り分けが
     * 絞り込み前と同じ規則（塗り=直下 / 枠線=配下合計）でなければ、同じ器の意味が
     * 絞り込みの有無で 2 度変わってしまうためである。
     *
     * **タグは「一致した名前」ではなく「在圏の定義が持つ名前」を数える。**
     * §7.7 の字面は「一致した名前の数」だが、定義のバッジが在圏で数えている以上、
     * タグだけ名前一致で数えると同じ画面の中で 2 つの数え方が混ざる。
     * 在圏で数えれば、確定後に検索カードのタグのファセットと同じ値になり、
     * §7.7 が置こうとした「2 つのペインが対応する」がそのまま成り立つ。
     */
    recomputeCounts(terms, parents, scopedDefines) {
        const own = {};
        const tagNames = new Set();

        for (const id in terms) {
            const scoped = scopedDefines[id] || [];

            own[id] = {
                defines: scoped.length,
                records: scoped.reduce((total, define) => total + (define.r || 0), 0),
            };

            for (const define of scoped) {
                for (const tag of define.g || []) {
                    tagNames.add(tag);
                }
            }
        }

        const counts = {};

        for (const id in terms) {
            counts[id] = { own: own[id], subtree: { defines: 0, records: 0 } };
        }

        // 自身の値を自身と全祖先の subtree へ積む。子リストを組まずに済み、
        // 「見えている行の祖先は必ず見えている」という不変条件とも整合する。
        for (const id in terms) {
            const seen = new Set();
            let current = String(id);

            while (current !== null && current !== undefined && !seen.has(current)) {
                seen.add(current);

                if (counts[current]) {
                    counts[current].subtree.defines += own[id].defines;
                    counts[current].subtree.records += own[id].records;
                }

                const parent = parents[current];
                current = parent === null || parent === undefined ? null : String(parent);
            }
        }

        this.filteredCounts = counts;
        this.filteredTagCount = tagNames.size;
    },

    /** 各行の `x-show` から呼ぶ。絞り込みが空なら常に見える。 */
    isVisible(folderId) {
        return !this.isFiltering || this.visibleIds.has(String(folderId));
    },

    /**
     * 行のバッジが出す数。絞り込み中は一致した件数、それ以外はサーバーが渡した全件。
     *
     * `kind` は `defines` か `records`、`scope` は `own` か `subtree`。
     */
    countFor(folderId, kind, scope, fallback) {
        if (!this.isFiltering) {
            return fallback;
        }

        const entry = this.filteredCounts[String(folderId)];

        return entry ? entry[scope][kind] : 0;
    },

    /**
     * タグの総計。絞り込み中は一致した名前の数へ切り替える（実装計画 §7.7）。
     *
     * **総数もサーバーではなく同じ索引から数える。** 実装計画は
     * `FolderCountIndexBuilder` へタグの件数を足すとしていたが、そちらは権限を見ない
     * （ADD-19: 件数はメタデータ層）のに対し、索引の追加語は `readableFolderIds` で
     * 絞られている。別々の母集団から数えると、絞り込みの有無でバッジが 2 つの意味の
     * あいだを行き来する。同じ索引から数えれば母集団は常に 1 つである。
     */
    get totalTagCount() {
        if (this.cachedTotalTagCount === null) {
            const names = new Set();

            for (const id in index.terms || {}) {
                for (const define of index.terms[id].d || []) {
                    for (const tag of define.g || []) {
                        names.add(tag);
                    }
                }
            }

            this.cachedTotalTagCount = names.size;
        }

        return this.cachedTotalTagCount;
    },

    /** 索引は 1 リクエストのあいだ変わらないため、総数は 1 度だけ数える。 */
    cachedTotalTagCount: null,

    /** タグのバッジが出す数。 */
    tagCount() {
        return this.isFiltering ? this.filteredTagCount : this.totalTagCount;
    },

    /** 絞り込みの結果 1 行も残らなかったか。「データなし」の表示に使う。 */
    get hasNoMatch() {
        return this.isFiltering && this.visibleIds.size === 0;
    },
});

export default folderTreeFilter;
