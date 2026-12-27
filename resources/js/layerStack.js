// 重なる層（ドロワー、パネル、シート、確認）の Esc を一元管理する（収束点検 K2、C6 の決定）。
// 面は開閉に合わせて sync(id, isOpen, close, opts) を呼ぶ。Esc は window で 1 か所だけ受け、開いた順の最後（最前面）だけを閉じる。
// 非モーダルの面は opts.restore で、閉じたとき開いたボタンへフォーカスを戻す。モーダルは x-trap が戻すので restore を付けない。
// スタックは Alpine のリアクティブな外に置く。x-effect の中で読み書きしても、再評価の輪にならない。
export function createLayerStack(doc = document) {
    let stack = [];
    let lastTrigger = null;

    const isLive = (layer) => ! layer.el || layer.el.isConnected;

    // 開く操作をした要素。Safari はクリックしたボタンにフォーカスが乗らないので、activeElement だけに頼らない。
    const rememberTrigger = (e) => {
        const t = e.target;
        if (! t || ! t.closest) { return; }
        lastTrigger = t.closest('button, a[href], [role=button], [tabindex]') ?? t;
    };

    // 開いたボタンが、閉じたあと見えない（展開した行が閉じて、中のボタンが隠れた）なら、fallback が返す要素へ戻す。
    const usable = (node) => !! node && node.isConnected && (typeof node.getClientRects !== 'function' || node.getClientRects().length > 0);

    const restoreFocus = (layer) => {
        if (! layer.restore) { return; }
        const active = doc.activeElement;
        // 利用者が一覧の別の場所へ移っていたら、奪わない。面の中か、どこにも無い（body）ときだけ戻す。
        if (active && active !== doc.body && ! (layer.el && layer.el.contains(active))) { return; }
        let target = usable(layer.opener) ? layer.opener : (layer.fallback ? layer.fallback() : null);
        if (! target) { return; }
        if (! target.matches?.('a[href], button, input, select, textarea, [tabindex]')) { target.setAttribute?.('tabindex', '-1'); }
        target.focus?.();
    };

    const api = {
        sync(id, isOpen, close, opts = {}) {
            const at = stack.findIndex((l) => l.id === id);
            if (isOpen) {
                if (at >= 0) { stack[at].close = close; return; }
                const active = doc.activeElement;
                stack.push({
                    id, close, el: opts.el ?? null, restore: !! opts.restore, fallback: opts.fallback ?? null,
                    opener: lastTrigger && lastTrigger.isConnected ? lastTrigger : (active && active !== doc.body ? active : null),
                });
                return;
            }
            if (at < 0) { return; }
            const [layer] = stack.splice(at, 1);
            restoreFocus(layer);
        },
        top() { return stack.length ? stack[stack.length - 1] : null; },
        ids() { return stack.map((l) => l.id); },
        // window の keydown から呼ぶ。閉じたら true。
        handleEscape(e) {
            if (e.defaultPrevented || e.isComposing) { return false; }
            stack = stack.filter(isLive);
            const top = api.top();
            if (! top) { return false; }
            // x-mary-modal（ネイティブの dialog）と手作りの modal-open は、自分で Esc を受ける。背面の層を巻き込まない。
            if (doc.querySelector('dialog[open], .modal-open')) { return false; }
            e.preventDefault();
            top.close();
            return true;
        },
        install(win = window) {
            doc.addEventListener('click', rememberTrigger, true);
            doc.addEventListener('focusin', rememberTrigger, true);
            win.addEventListener('keydown', (e) => { if (e.key === 'Escape') { api.handleEscape(e); } });
        },
    };
    return api;
}

export function registerLayerStack(Alpine) {
    const layers = createLayerStack();
    layers.install();
    Alpine.store('layers', layers);
}
