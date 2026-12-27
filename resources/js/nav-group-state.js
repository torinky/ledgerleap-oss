/**
 * ナビゲーション（モバイルハンバーガー内アコーディオン / デスクトップドロップダウン）
 * のグループ開閉状態をユーザー×テナント単位で localStorage に記憶し、再訪時に復元する。
 *
 * 対象は `[data-nav-group]` を持つ `<details>`（NAV-03 モバイルアコーディオンおよび
 * NAV-13 デスクトップドロップダウン）。
 *
 * 保存キー: `ll-nav-open:{userId}:{tenantId|global}`
 * ルート要素 `<nav data-nav-state-key="{userId}:{tenantId|global}">` から組み立てる。
 *
 * 既定の開閉状態: 未保存の初回訪問時は、`summary.btn-active` を持つグループを開く。
 * `btn-active` が無い場合は台帳グループのみ開く。
 *
 * Alpine ではなく素の DOM API で実装している。Alpine プロパティ名に `open` を使うと
 * Safari が `x-show="open"` を `window.open` と誤解釈する既知の問題があるため
 * （Issue #284）、この機能は Alpine を経由しない。
 */

const STORAGE_KEY_PREFIX = 'll-nav-open';

/**
 * 現在のページでアクティブなグループが特定できない場合のフォールバック。
 * `ledger-recent`（NAV-06「最近使ったフォルダ」）は台帳グループの入れ子サブグループとして
 * 常に既定展開とする。
 */
const FALLBACK_OPEN_GROUPS = ['ledger', 'ledger-recent'];

/**
 * ナビのルート要素が持つ `data-nav-state-key`（"{userId}:{tenantId|global}"）から
 * localStorage キーを組み立てる。
 *
 * @param {string} stateKey - `data-nav-state-key` の値。
 * @returns {string} `ll-nav-open:{userId}:{tenantId|global}` 形式のキー。
 */
export const buildStorageKey = (stateKey) => `${STORAGE_KEY_PREFIX}:${stateKey}`;

/**
 * 現在のページでアクティブとみなすグループ slug の配列を DOM から導出する。
 * `<summary class="... btn-active ...">` を持つ `[data-nav-group]` な `<details>` の
 * `data-nav-group` 値を返す。見つからなければフォールバック値を返す。
 *
 * アクティブなグループの内側に入れ子の `[data-nav-group]`（例: `ledger-recent`）が
 * あれば、それらの slug も合わせて返す。親グループがアクティブなときはサブグループも
 * 既定展開にするための挙動で、NAV-06 で `ledger` 内に追加された `ledger-recent` を
 * 特別扱いせず汎用的に扱う。
 *
 * @param {HTMLElement} navRoot - `[data-nav-state-key]` を持つナビルート要素。
 * @returns {string[]} 既定で開いているグループ slug の配列。
 */
export const detectActiveGroups = (navRoot) => {
    const activeSummary = navRoot.querySelector('[data-nav-group] summary.btn-active');
    if (activeSummary) {
        const details = activeSummary.closest('[data-nav-group]');
        if (details) {
            const slug = details.getAttribute('data-nav-group');
            if (slug) {
                const nestedSlugs = [...details.querySelectorAll('[data-nav-group]')]
                    .map((nested) => nested.getAttribute('data-nav-group'))
                    .filter(Boolean);
                return [slug, ...nestedSlugs];
            }
        }
    }
    return [...FALLBACK_OPEN_GROUPS];
};

/**
 * localStorage から保存済みの開閉状態を読み出す。未保存・壊れた値のときは既定値を返す。
 *
 * @param {string} stateKey - `data-nav-state-key` の値。
 * @param {HTMLElement} navRoot - ナビルート要素（初期表示時の既定値導出に使用）。
 * @param {Storage} [storage] - テスト用に差し替え可能な Storage 実装。既定は `window.localStorage`。
 * @returns {string[]} 開いているグループ slug の配列。
 */
export const readOpenGroups = (stateKey, navRoot, storage = globalThis.localStorage) => {
    if (!stateKey || !storage) {
        return detectActiveGroups(navRoot);
    }

    try {
        const raw = storage.getItem(buildStorageKey(stateKey));
        if (raw === null) {
            return detectActiveGroups(navRoot);
        }

        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) {
            return detectActiveGroups(navRoot);
        }

        return parsed.filter((slug) => typeof slug === 'string');
    } catch {
        return detectActiveGroups(navRoot);
    }
};

/**
 * 開閉状態を localStorage へ保存する。
 *
 * @param {string} stateKey - `data-nav-state-key` の値。
 * @param {string[]} openGroups - 開いているグループ slug の配列。
 * @param {Storage} [storage] - テスト用に差し替え可能な Storage 実装。既定は `window.localStorage`。
 * @returns {void}
 */
const writeOpenGroups = (stateKey, openGroups, storage = globalThis.localStorage) => {
    if (!stateKey || !storage) {
        return;
    }

    try {
        storage.setItem(buildStorageKey(stateKey), JSON.stringify(openGroups));
    } catch {
        // localStorage が使えない環境（容量超過・プライベートモード等）では保存を諦める。
    }
};

/** 前回の初期化で張ったリスナーを解除するための AbortController。多重登録防止。 */
let navGroupStateAbortController = null;

/**
 * `[data-nav-state-key]` を持つナビ要素配下の `[data-nav-group]` な `<details>` に対し、
 * 保存済み状態を復元し、`toggle` イベントで保存するリスナーを張る。
 *
 * `DOMContentLoaded` と `livewire:navigated`（`wire:navigate` の SPA 遷移後）の
 * 両方から呼ばれる想定。多重リスナー登録を避けるため、呼び出しのたびに
 * 直前の AbortController を中断してから張り替える。
 *
 * @returns {void}
 */
export const initNavGroupState = () => {
    if (navGroupStateAbortController) {
        navGroupStateAbortController.abort();
    }
    navGroupStateAbortController = new AbortController();
    const { signal } = navGroupStateAbortController;

    const navRoot = document.querySelector('[data-nav-state-key]');
    if (!navRoot) {
        return;
    }

    const stateKey = navRoot.getAttribute('data-nav-state-key');
    const groupElements = navRoot.querySelectorAll('[data-nav-group]');
    if (groupElements.length === 0) {
        initPeerDismiss([...navRoot.querySelectorAll('[data-nav-exclusive-peer]')], signal);
        return;
    }

    const openGroups = readOpenGroups(stateKey, navRoot);

    groupElements.forEach((detailsEl) => {
        const slug = detailsEl.getAttribute('data-nav-group');
        detailsEl.open = openGroups.includes(slug);

        detailsEl.addEventListener('toggle', () => {
            const current = new Set(readOpenGroups(stateKey, navRoot));
            if (detailsEl.open) {
                current.add(slug);
            } else {
                current.delete(slug);
            }
            writeOpenGroups(stateKey, [...current]);
        }, { signal });
    });

    initCrossExclusiveDropdowns(navRoot, signal);
};

/**
 * トップレベルのナビドロップダウン（台帳▾/ワークフロー▾/管理▾）と、
 * テナント選択・プロフィールメニュー（`[data-nav-exclusive-peer]`）を
 * 相互排他制御する（Issue #316 追加報告）。
 *
 * 台帳▾/ワークフロー▾/管理▾ 同士（モバイル内・デスクトップ内それぞれ）は
 * HTML `<details name="...">` によるネイティブ排他制御に任せている。
 * テナント選択・プロフィールメニューはモバイル/デスクトップで複製されない
 * 単一インスタンスのため、ネイティブの `name` グループにはどちらか一方の
 * 画面幅用グループにしか参加できず、単独では両方の画面幅で排他制御できない。
 * ここで `toggle` イベントに「自分が開いたら他を閉じる」処理を追加し、
 * ネイティブ機構を補完する。
 *
 * 強制的に閉じた要素の `toggle` は抑制しない。閉じたという状態そのものが
 * 正しい永続化対象であり、Issue #315 で問題になった「一時的な見た目のためだけの
 * 強制クローズを抑制する」ケースとは異なる。抑制ロジックを持たないため、
 * `.open` 代入が `toggle` イベントを非同期で発火させることによる
 * タイミング競合は起こらない。
 *
 * ネストしたサブグループ（`ledger-recent`, `ledger-saved`）は対象外
 * （`[data-nav-group]` の祖先を持つ要素を除外して判定する）。
 *
 * @param {HTMLElement} navRoot - `[data-nav-state-key]` を持つナビルート要素。
 * @param {AbortSignal} signal - `initNavGroupState` 再実行時にリスナーを解除するための signal。
 * @returns {void}
 */
const initCrossExclusiveDropdowns = (navRoot, signal) => {
    const topLevelGroups = [...navRoot.querySelectorAll('[data-nav-group]')]
        .filter((detailsEl) => !detailsEl.parentElement?.closest('[data-nav-group]'));
    const peers = [...navRoot.querySelectorAll('[data-nav-exclusive-peer]')];
    const exclusiveElements = [...topLevelGroups, ...peers];

    exclusiveElements.forEach((detailsEl) => {
        detailsEl.addEventListener('toggle', () => {
            if (!detailsEl.open) {
                return;
            }

            exclusiveElements.forEach((other) => {
                if (other !== detailsEl && other.open) {
                    other.open = false;
                }
            });
        }, { signal });
    });

    initPeerDismiss(peers, signal);
};

/** 層の管理（`layerStack.js`）。Filament の画面には無いので、そのときは自前で Esc を受ける。 */
const layerStore = () => globalThis.Alpine?.store?.('layers') ?? null;

/**
 * テナント選択と利用者メニュー（`[data-nav-exclusive-peer]`）を、Esc と外側の押下で閉じる（#582）。
 *
 * 層の管理があれば、開閉を `sync` で知らせ、Esc は最前面の層だけが受ける（収束点検の層の規則）。
 * 閉じたら開いたボタン（`<summary>`）へフォーカスを戻す。
 * 外側の押下では、押した先へ移ったフォーカスを奪わない。
 *
 * @param {HTMLDetailsElement[]} peers - 閉じる対象の `<details>`。
 * @param {AbortSignal} signal - 再初期化のときにリスナーを外す signal。
 * @param {Document} [doc] - テスト用に差し替える Document。
 * @returns {void}
 */
export const initPeerDismiss = (peers, signal, doc = globalThis.document) => {
    if (peers.length === 0) {
        return;
    }

    peers.forEach((detailsEl, index) => {
        const id = `nav-peer-${index}`;
        detailsEl.addEventListener('toggle', () => {
            // 層の restore は押した子要素（アバターの span）を開いたボタンと取り違えるので、summary へは自分で戻す。
            layerStore()?.sync(id, detailsEl.open, () => {
                detailsEl.open = false;
                detailsEl.querySelector('summary')?.focus();
            }, { el: detailsEl });
        }, { signal });
    });

    doc.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing || layerStore()) {
            return;
        }
        // ネイティブの dialog は自分で Esc を受ける。背面のメニューを巻き込まない。
        if (doc.querySelector('dialog[open], .modal-open')) {
            return;
        }
        const open = peers.find((detailsEl) => detailsEl.open);
        if (!open) {
            return;
        }
        e.preventDefault();
        open.open = false;
        open.querySelector('summary')?.focus();
    }, { signal });

    doc.addEventListener('click', (e) => {
        peers.forEach((detailsEl) => {
            if (detailsEl.open && !detailsEl.contains(e.target)) {
                detailsEl.open = false;
            }
        });
    }, { signal, capture: true });
};

// vitest（DOM の無い環境）で import できるよう、ブラウザでだけ張る
if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', initNavGroupState, { once: true });
    document.addEventListener('livewire:navigated', initNavGroupState);

    window.addEventListener('favorite-folders-updated', () => {
        setTimeout(initNavGroupState, 0);
    });
}
