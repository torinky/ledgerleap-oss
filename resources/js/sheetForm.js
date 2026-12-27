// 作成のダイアログとフォルダーのシートの共通部品（X13、N2）と、メニューボタンの作法（D3）。
// 確認は native の <dialog>（showModal）にそろえてあるので、Esc は最前面の <dialog> が自分で受ける。
// フォームの Esc は、重なる <dialog> も開いたメニューも無いときだけ「閉じる」として働く。

// 開いた <dialog> が自分の下にあるか。シートの中の確認、全件の「アクセスと権限」がこれに当たる。
export function hasOpenDialog(root) {
    return !! root.querySelector('dialog[open]');
}

// 開いたシートやダイアログを閉じたあとに焦点を戻す先（#589）。
// 一番最後に焦点があった「ダイアログの外」の要素を覚える。メニューの項目は閉じると消えるので覚えない。
// 保存で木や一覧が描き直されると元の要素が外れるため、data-ll-* か id で同じ見えるものを探し直す。
let lastOutside = null;
function describe(el) {
    const attr = [...el.attributes].find((a) => a.name.startsWith('data-ll-') && a.value === '');
    return { el, sel: el.id ? `#${CSS.escape(el.id)}` : (attr ? `[${attr.name}]` : null) };
}
export function trackOpener(doc = document) {
    doc.addEventListener('focusin', (e) => {
        const t = e.target;
        if (! (t instanceof Element) || t.closest('dialog, [role=menu]') || t.matches('input, textarea, select')) { return; }
        lastOutside = describe(t);
    });
}
export function restoreOpener(doc = document) {
    const o = lastOutside;
    if (! o) { return false; }
    const el = o.el.isConnected ? o.el : (o.sel ? [...doc.querySelectorAll(o.sel)].find((x) => x.getClientRects().length > 0) : null);
    if (! el) { return false; }
    el.focus({ preventScroll: true });
    return true;
}

// 公開範囲などの Mary の選択肢（choices-offline）に付ける。
// 選択肢（約 100 個）を Tab の停止から外して、矢印キーだけで巡る（roving）。Esc は、開いた一覧だけを閉じて検索欄へ戻る。
// add を渡すと、検索欄で Enter を押したとき、打った名前をその Livewire の操作へ送り、候補に無い名前も追加できる（公開範囲、P7）。
export function choicesLayer(add = null) {
    return {
        onEnter(e) {
            const input = this.input();
            if (! add || e.target !== input) { return; }
            const text = input.value.trim();
            if (text === '') { return; }
            // フォームの送信と、Mary の検索欄の既定の動きを止める
            e.preventDefault();
            e.stopPropagation();
            this.$wire[add](text).then((option) => {
                // Mary の選択欄は候補の並び（options）を初期化のときにしか読まない。足した候補を並びに加えないと、選んでも札が出ない
                const inner = this.optionsEl()?.closest('[x-data]');
                const data = inner ? window.Alpine.$data(inner) : null;
                if (option && data && Array.isArray(data.options) && ! data.options.some((o) => String(o.id) === String(option.id))) {
                    data.options.push(option);
                }
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
            });
        },
        optionsEl() { return this.$el.querySelector('[x-ref=choicesOptions]'); },
        isOpen() { const el = this.optionsEl(); return !! el && el.getClientRects().length > 0; },
        input() { return this.$el.querySelector('[x-ref=searchInput]'); },
        init() {
            const el = this.optionsEl();
            if (! el) { return; }
            const rove = () => el.querySelectorAll('[search-value][tabindex]').forEach((o) => { if (o.getAttribute('tabindex') !== '-1') { o.setAttribute('tabindex', '-1'); } });
            rove();
            new MutationObserver(rove).observe(el, { childList: true, subtree: true, attributes: true, attributeFilter: ['tabindex'] });
        },
        onEscape(e) {
            if (! this.isOpen()) { return; }
            e.preventDefault();
            const input = this.input();
            if (input && document.activeElement !== input) { input.focus(); }
            const inner = this.optionsEl().closest('[x-data]');
            if (inner) { window.Alpine.$data(inner).clear(); }
        },
        onSpace(e) {
            if (e.target.matches?.('[search-value]')) { e.preventDefault(); e.target.click(); }
        },
    };
}

export function sheetForm() {
    return {
        dirty: false,
        ask: false,
        // 打ち始められるように、最初の入力欄へフォーカスを置く（D5）。囲い込みが先に見出しの × へ置くので、遅らせて上書きする。
        init() {
            this.$nextTick(() => setTimeout(() => {
                const el = this.$el.querySelector('[data-autofocus]');
                const active = document.activeElement;
                const typing = active && this.$el.contains(active) && active.matches('input, textarea, select');
                if (el && ! typing) { el.focus({ preventScroll: true }); }
            }, 80));
        },
        // 閉じて部品が外れたあと、焦点が体（body）へ落ちていたら、開いた元へ戻す（#589）
        destroy() {
            setTimeout(() => {
                const a = document.activeElement;
                if (document.querySelector('dialog[open]')) { return; }
                if (! a || a === document.body || ! a.isConnected) { restoreOpener(); }
            }, 60);
        },
        tryClose() {
            if (this.dirty) { this.ask = true; } else { this.$wire.close(); }
        },
        onEscape(e) {
            if (e.defaultPrevented || this.ask) { return; }
            if (e.target.closest?.('[aria-expanded=true]')) { return; }
            if (hasOpenDialog(this.$el)) { return; }
            // 自分の外で開いた <dialog>（上に重ねたフォルダーのシート）の中の Esc は、その面だけが受ける（R8b）。
            if (inForeignDialog(this.$el, e.target)) { return; }
            e.preventDefault();
            this.tryClose();
        },
    };
}

// target の一番近い開いた <dialog> が、root の外で、root を含みもしないとき true。
// 作成のダイアログの上にフォルダーのシートを重ねたとき、window で受ける Esc が下の面まで閉じないようにする。
export function inForeignDialog(root, target) {
    const d = target?.closest?.('dialog[open]');
    if (! d || typeof root?.contains !== 'function') { return false; }
    return ! root.contains(d) && ! d.contains(root);
}

// フォルダーのシート用。sheetForm に、開いたときの値からの「変更 N」を足す（定義の編集の保存バーと同じ印）。
// 数えるのは入力の欄の数で、文字数ではない。保存したあと（justSaved の変化）は今の値を基準に取り直す。
export const FOLDER_FIELDS = ['title', 'parentId', 'confidentialityLevel', 'confidentialityScopes', 'selectedInspectorRoleIds', 'selectedApproverRoleIds'];
export function countChanged(orig, now) {
    if (! orig) { return 0; }
    return FOLDER_FIELDS.filter((k) => orig[k] !== now[k]).length;
}
// サーバーの元の値（data-baseline の JSON）を、snap() と同じ形（欄ごとの JSON 文字列）にする。
export function baselineSnap(raw) {
    let b;
    try { b = JSON.parse(raw); } catch { return null; }
    if (! b || typeof b !== 'object') { return null; }
    const out = {};
    FOLDER_FIELDS.forEach((k) => { out[k] = JSON.stringify(b[k] ?? null); });
    return out;
}
export function folderSheetForm() {
    const base = sheetForm();
    return {
        ...base,
        orig: null,
        snap() {
            const out = {};
            FOLDER_FIELDS.forEach((k) => { out[k] = JSON.stringify(this.$wire[k] ?? null); });
            return out;
        },
        changed() { return countChanged(this.orig, this.snap()); },
        // 変更の数も見る（引き継いだ入力は dirty を立てないので）
        tryClose() {
            if (this.dirty || this.changed() > 0) { this.ask = true; } else { this.$wire.close(); }
        },
        // 全画面の × など、リンクで離れるとき。変更があれば止めて、破棄の確認を出す
        leave(e) {
            if (this.changed() > 0 && ! (e.ctrlKey || e.metaKey || e.shiftKey)) { e.preventDefault(); this.ask = true; }
        },
        init() {
            base.init.call(this);
            // 基準はサーバーの元の値。引き継いだ下書きも「変更」に数える。読めなければ、開いた時点の値
            this.$nextTick(() => { this.orig = baselineSnap(this.$el.dataset.baseline) ?? this.snap(); });
            this.$watch('$wire.justSaved', () => this.$nextTick(() => { this.orig = this.snap(); this.dirty = false; }));
        },
    };
}

// APG の Menu Button。x-ref="btn" のボタンと x-ref="list" のメニュー（role=menu、中は role=menuitem）に付ける。
// 矢印キーで項目を巡り、Home と End で端へ、Esc はこの要素で受けて閉じてボタンへ戻る。Tab で離れるときは奪わない。
export function menuButton() {
    return {
        open: false,
        items() {
            return [...this.$refs.list.querySelectorAll('[role=menuitem]')].filter((el) => ! el.disabled && el.getClientRects().length > 0);
        },
        show(at = 0) {
            this.open = true;
            // 描画が重いと、nextTick の時点でメニューがまだ見えず、項目が 0 件になって焦点が動かない。見えるまで数フレーム待って付け直す（#589）
            const focusItem = (tries) => {
                const items = this.items();
                if (! items.length && tries > 0 && this.open) { requestAnimationFrame(() => focusItem(tries - 1)); return; }
                items.forEach((el) => el.setAttribute('tabindex', '-1'));
                (at === 'last' ? items[items.length - 1] : items[at])?.focus();
            };
            this.$nextTick(() => focusItem(30));
        },
        hide(refocus = true) {
            const wasOpen = this.open;
            this.open = false;
            if (refocus && wasOpen) { this.$refs.btn.focus(); }
        },
        toggle() {
            if (this.open) { this.hide(true); } else { this.show(0); }
        },
        onButtonKey(e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); this.show(0); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); this.show('last'); }
            else if (e.key === 'Escape' && this.open) { e.preventDefault(); e.stopPropagation(); this.hide(true); }
        },
        onListKey(e) {
            const items = this.items();
            const at = items.indexOf(document.activeElement);
            const go = (n) => { e.preventDefault(); items[(n + items.length) % items.length]?.focus(); };
            if (e.key === 'ArrowDown') { go(at + 1); }
            else if (e.key === 'ArrowUp') { go(at - 1); }
            else if (e.key === 'Home') { go(0); }
            else if (e.key === 'End') { go(items.length - 1); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.hide(true); }
            else if (e.key === 'Tab') { this.hide(false); }
        },
        onItemClick(e) {
            if (e.target.closest('[role=menuitem]')) { this.hide(true); }
        },
    };
}

export function registerSheetForm(alpine) {
    alpine.data('llSheetForm', sheetForm);
    alpine.data('llFolderSheetForm', folderSheetForm);
    alpine.data('llMenuButton', menuButton);
    alpine.data('llChoicesLayer', choicesLayer);
    trackOpener();
}
