import { beforeEach, describe, expect, it } from 'vitest';

import fileInspectorContentTab from '../../resources/js/components/file-inspector-content-tab.js';

/**
 * ファイルインスペクタの内容タブ — overflow 検出の再計算漏れ (#不明).
 *
 * `currentSource` の変更を監視する `$watch` だけに `checkOverflow()` を委ねていたため、
 * VLM の「整形表示」⇔「Markdown」切替（同じ currentSource='vlm' のまま viewMode だけ変わる）
 * では watcher が発火せず、再計算されないまま `overflowDetected` が固定されていた。
 * さらに Markdown は非同期取得のため、取得完了時点でも再計算されていなかった。
 *
 * `init()` は `$wire` / `$watch` を要するため Alpine のライフサイクルは模さない。
 * `$nextTick` を同期スタブに差し替え、状態を直接操作してメソッドを呼ぶ。
 *
 * ## $nextTick 直後でも DOM が確定していないことがある（実機で発見）
 *
 * 上記を直接呼び出しに直しても実機では再現した。`switchSource()` の Livewire モーフと
 * `requestPreviewText()` のレスポンスがほぼ同時に走ると、`$nextTick`（1 回・2 回とも）の
 * 時点ではまだ Markdown 本文の x-show 反映が終わっておらず、`checkOverflow()` が
 * 古い（小さい）scrollHeight を掴んで `overflowDetected=false` に固定される。
 * `requestAnimationFrame` まで待つと正しい値が取れることを実機計測で確認した。
 * `$nextTick` の呼び出し回数を増やす対症療法ではなく、`_observePanels()` で各ソース
 * パネルの実サイズ変化を `ResizeObserver` で監視し、モーフの完了タイミングに
 * 依存せず再計算する。
 *
 * ## 展開中に checkOverflow() を呼ぶと false で確定してしまう（実機で発見）
 *
 * `isExpanded[currentSource]` が true の間、コンテナは `max-h-[40vh]` のクランプが外れ
 * `overflow-y-auto` になる。この状態で `checkOverflow()` を呼ぶと `clientHeight` が
 * `scrollHeight` に一致し、常に overflow なし（false）と判定される。
 * `_observePanels()` の ResizeObserver は展開中もサイズ変化のたびに発火するため、
 * 展開中に一度でも呼ばれると `overflowDetected=false` が書き込まれる。
 * 「折りたたみ」ボタンは `isExpanded[currentSource] = false` を直接代入するだけで
 * 再計測しないため、以降ずっと false のまま残り、実際には overflow しているのに
 * 「全文を表示」ボタンが出なくなる。
 * `checkOverflow()` は展開中は測定自体を skip し、折りたたみ操作（`collapse()`）で
 * 明示的に再計測する。
 */

/** contentAreaId に対応する DOM 要素のスタブ。scrollHeight/clientHeight を差し替え可能にする。 */
const stubContentEl = (scrollHeight, clientHeight) => ({ scrollHeight, clientHeight, children: [] });

const makeComponent = () => {
    const component = fileInspectorContentTab({ contentAreaId: 'content-area' });

    component.$wire = {
        activeSource: 'vlm',
        tableFormat: 'pipe',
        switchSource: () => {},
        requestPreviewText: () => {},
        setTableFormat: () => {},
    };
    component.$nextTick = (cb) => cb();

    return component;
};

let currentEl = null;

beforeEach(() => {
    currentEl = null;
    global.document = {
        getElementById: (id) => (id === 'content-area' ? currentEl : null),
    };
    // テストをまたいで ResizeObserver のグローバル差し替えが漏れないようにする。
    delete global.ResizeObserver;
});

describe('switchTab: currentSource が変わらない切替でも overflow を再計算する', () => {
    it('VLM 整形表示 → Markdown（同一 currentSource）で、テキスト到着後に overflow を検出する', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'rendered';
        component.overflowDetected = true; // 前のタブでの残留値（誤って残ると再現しない）

        component.switchTab('vlm', 'raw');

        // Markdown は非同期取得中。取得前は checkOverflow を呼ばない（本文が無いため無意味）。
        expect(component.rawPreviewLoading).toBe(true);
        expect(component.viewMode).toBe('raw');

        // テキスト到着 → はみ出す高さの要素を用意して検証する。
        currentEl = stubContentEl(800, 400);
        component.handlePreviewTextReady({ detail: { purpose: 'raw', text: 'a'.repeat(5000) } });

        expect(component.rawPreviewText).toBe('a'.repeat(5000));
        expect(component.overflowDetected).toBe(true);
    });

    it('Markdown → VLM 整形表示（同一 currentSource）に戻ったときも overflow を再計算する', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'raw';
        component.rawPreviewText = 'cached raw text';
        component.overflowDetected = false; // raw タブでの残留値（はみ出していない）

        // 整形表示ははみ出す高さを用意する。switchTab() 冒頭の事前リセット（false）の
        // ままだと見逃す組み合わせにして、明示的な checkOverflow() 呼び出しを検証する。
        currentEl = stubContentEl(900, 300);
        component.switchTab('vlm', 'rendered');

        expect(component.viewMode).toBe('rendered');
        expect(component.overflowDetected).toBe(true);
    });
});

describe('switchTab: currentSource が変わる切替でも従来どおり再計算する', () => {
    it('vlm → tika ではみ出す高さなら overflowDetected を立てる', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'rendered';

        currentEl = stubContentEl(900, 300);
        component.switchTab('tika');

        expect(component.currentSource).toBe('tika');
        expect(component.overflowDetected).toBe(true);
    });
});

describe('collapse: 展開中に汚染された overflowDetected を折りたたみ時に再計算する', () => {
    it('展開中の checkOverflow() 呼び出しは overflowDetected を書き換えない', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.isExpanded = { vlm: true };
        component.overflowDetected = true; // 展開前に検出済みの値

        // 展開中はクランプが外れているため scrollHeight === clientHeight で計測される。
        currentEl = stubContentEl(1538, 1538);
        component.checkOverflow();

        // false で汚染されず、展開前の true が保たれる。
        expect(component.overflowDetected).toBe(true);
    });

    it('collapse() は isExpanded を落とし、クランプ後の高さで再計測する', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.isExpanded = { vlm: true };
        component.overflowDetected = false; // 展開中に汚染された想定の初期値

        // 折りたたみ後はクランプが戻り、実際の overflow が測れる。
        currentEl = stubContentEl(1538, 446);
        component.collapse();

        expect(component.isExpanded.vlm).toBe(false);
        expect(component.overflowDetected).toBe(true);
    });

    it('AI解析 → Markdown 切替（isExpanded 共有キー）を経ても折りたたみで正しく再表示される', () => {
        // AI解析(vlm/rendered) と Markdown(vlm/raw) は isExpanded['vlm'] を共有する。
        // 展開 → 別タブ切替 → 折りたたみ、という実機の再現手順をそのまま再生する。
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'rendered';
        component.isExpanded = {};
        currentEl = stubContentEl(1214, 446);
        component.checkOverflow();
        expect(component.overflowDetected).toBe(true);

        // 「全文を表示」→ 展開。
        component.isExpanded[component.currentSource] = true;

        // Markdown へ切替（currentSource は 'vlm' のまま、キャッシュ済みテキストがある想定）。
        component.rawPreviewText = 'cached raw text';
        currentEl = stubContentEl(168, 168); // 展開中なのでクランプなし＝一致
        component.switchTab('vlm', 'raw');
        expect(component.overflowDetected).toBe(true); // 展開中の測定で書き換わっていない

        // 折りたたみ。
        currentEl = stubContentEl(1538, 446);
        component.collapse();

        expect(component.isExpanded.vlm).toBe(false);
        expect(component.overflowDetected).toBe(true);
    });
});

describe('_observePanels: モーフ完了タイミングに依存しない再計算', () => {
    /** ResizeObserver のテスト用スタブ。observe() された要素と発火用トリガーを保持する。 */
    class StubResizeObserver {
        constructor(callback) {
            this.callback = callback;
            this.observed = [];
        }

        observe(el) {
            this.observed.push(el);
        }

        disconnect() {
            this.observed = [];
        }
    }

    it('観測対象のサイズ変化をきっかけに checkOverflow を再実行する', () => {
        const component = makeComponent();
        const children = [{}, {}, {}];

        global.ResizeObserver = StubResizeObserver;
        currentEl = Object.assign(stubContentEl(168, 168), { children });

        component._observePanels();

        expect(component._resizeObserver.observed).toEqual(children);
        expect(component.overflowDetected).toBe(false); // まだ 168/168 なので検出しない

        // Livewire のモーフが完了し、Markdown 本文の実サイズが確定した想定。
        currentEl.scrollHeight = 1538;
        currentEl.clientHeight = 446;
        component._resizeObserver.callback();

        expect(component.overflowDetected).toBe(true);
    });

    it('ResizeObserver が無い環境では何もしない（他ブラウザで例外にしない）', () => {
        const component = makeComponent();

        delete global.ResizeObserver;
        currentEl = Object.assign(stubContentEl(900, 300), { children: [{}] });

        expect(() => component._observePanels()).not.toThrow();
        expect(component._resizeObserver).toBeUndefined();
    });

    it('コンテナが見つからない再呼び出しでも、直前の observer を解放する（実機で発見: リークしていた不具合）', () => {
        // ファイル切替直後などで contentAreaId の要素がまだ描画されていない時に
        // _observePanels() が呼ばれると、旧ファイルの observer を disconnect しないまま
        // return していた。旧パネルの observer が残り続け、以降 _observePanels() を
        // 呼び直すまで新しいファイルの overflow 再計算が一切効かなくなる。
        const component = makeComponent();
        global.ResizeObserver = StubResizeObserver;
        currentEl = Object.assign(stubContentEl(900, 300), { children: [{}] });

        component._observePanels();
        const firstObserver = component._resizeObserver;
        expect(firstObserver.observed.length).toBe(1);

        currentEl = null; // 新しいファイルの要素がまだ存在しない
        component._observePanels();

        expect(firstObserver.observed).toEqual([]); // disconnect() 済み
        expect(component._resizeObserver).toBeNull();
    });
});

describe('ファイル切替時も overflow を再計算する', () => {
    it('activeSource が変わらないファイル切替でも checkOverflow を呼ぶ', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.$wire.activeSource = 'vlm'; // 新しいファイルも同じ既定ソース
        component.$wire.fileId = 37;

        const el = stubContentEl(700, 200);
        global.document = { getElementById: (id) => (id === 'file-inspector-content-37' ? el : null) };

        component._resetForFileChange();

        expect(component.overflowDetected).toBe(true);
    });

    it('contentAreaId を新しい fileId から再計算する（実機で発見: 焼き込み値のまま固定される不具合）', () => {
        // ルート要素の x-data は Blade の値を初期化時に一度だけ読む。fileId が変わって
        // morph されても x-data の式は再評価されないため、contentAreaId を明示的に
        // $wire.fileId から作り直さないと、2 件目以降のファイルで
        // document.getElementById(this.contentAreaId) が旧 ID を探し続け、
        // 常に null（要素なし）を返して overflow 検出が機能しなくなる。
        const component = makeComponent();
        component.contentAreaId = 'file-inspector-content-37'; // 1 件目のファイル
        component.$wire.fileId = 42; // 2 件目のファイルへ切替
        component.$wire.activeSource = 'vlm';

        // 新しい ID の要素だけを用意する（旧 ID の要素はもう存在しない想定）。
        global.document = {
            getElementById: (id) => (id === 'file-inspector-content-42' ? stubContentEl(900, 300) : null),
        };

        component._resetForFileChange();

        expect(component.contentAreaId).toBe('file-inspector-content-42');
        expect(component.overflowDetected).toBe(true);
    });
});

/**
 * Issue #433: 抽出中にインスペクターを開くと、サーバ側の activeSource は後から
 * VLM へ切り替わるのに、表示ペインを決める currentSource は init() と fileId 変更でしか
 * 同期していなかった。結果、本文が空のペインに取り残されたままになる。
 * Livewire のコンポーネントテストは Alpine を動かさないため、ここで担保する。
 */
describe('サーバ主導のソース切替に表示ペインを追従させる', () => {
    it('activeSource が変わったら currentSource も追従する', () => {
        const component = makeComponent();
        component.currentSource = 'tika';
        component.viewMode = 'rendered';
        currentEl = stubContentEl(700, 200);

        component.syncSourceFromServer('vlm');

        expect(component.currentSource).toBe('vlm');
        expect(component.overflowDetected).toBe(true);
    });

    it('同じソースなら何もしない（switchTab 由来の echo で状態を壊さない）', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'raw';
        component.rawPreviewText = 'already-loaded';

        component.syncSourceFromServer('vlm');

        expect(component.viewMode).toBe('raw');
        expect(component.rawPreviewText).toBe('already-loaded');
    });

    it('null では切り替えない', () => {
        const component = makeComponent();
        component.currentSource = 'tika';

        component.syncSourceFromServer(null);

        expect(component.currentSource).toBe('tika');
    });

    it('追従時は raw 表示の残骸を持ち越さない', () => {
        const component = makeComponent();
        component.currentSource = 'vlm';
        component.viewMode = 'raw';
        component.rawPreviewText = 'stale-raw-text';
        component.rawPreviewLoading = true;
        currentEl = stubContentEl(700, 200);

        component.syncSourceFromServer('tika');

        expect(component.viewMode).toBe('rendered');
        expect(component.rawPreviewText).toBeNull();
        expect(component.rawPreviewLoading).toBe(false);
    });
});

describe('init() が activeSource の watcher を張る', () => {
    it('$wire.activeSource の変化で syncSourceFromServer が呼ばれる', () => {
        const component = makeComponent();
        const watchers = [];
        component.$watch = (getter, cb) => watchers.push({ getter, cb });
        component.$nextTick = () => {};
        component.$wire.fileId = 1;
        component.$wire.activeSource = 'tika';

        component.init();

        // getter が $wire.activeSource を読む watcher を特定する
        component.$wire.activeSource = 'vlm';
        const sourceWatcher = watchers.find((w) => w.getter() === 'vlm');
        expect(sourceWatcher, 'activeSource を監視する watcher が登録されていない').toBeDefined();

        currentEl = stubContentEl(700, 200);
        component.$nextTick = (cb) => cb();
        sourceWatcher.cb('vlm');

        expect(component.currentSource).toBe('vlm');
    });
});
