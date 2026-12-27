import { readDraft, readDraftSince, subscribeDraft } from './definePreviewChannel.js';

// 入力画面のプレビュー（#542 X8）の単独の画面。編集の画面が渡す未保存の定義を、Livewire の部品（FormPreview）に渡す。
// 渡すたびに往復が 1 回起きる。続けて届いたときは、最後の 1 つだけを送る。
function start() {
    const page = document.querySelector('[data-ll-define-preview-page]');
    const key = page?.dataset.key;
    if (!page || !key) { return; }

    let latest = null;
    let sending = false;
    let announced = false;

    // 編集の画面の枠（iframe）へ、最初の定義を描き終えたことを知らせる。読み込み中の表示を消す合図。
    const announceReady = () => {
        if (announced) { return; }
        announced = true;
        try { window.parent !== window && window.parent.postMessage({ llPreview: 'ready' }, window.location.origin); } catch { /* 親が読めない。表示は親の時間切れで消える */ }
    };

    const component = () => {
        const id = page.querySelector('[wire\\:id]')?.getAttribute('wire:id');
        return id ? window.Livewire.find(id) : null; // find は $wire を返す
    };

    const flush = async () => {
        if (sending || latest === null) { return; }
        const draft = latest;
        latest = null;
        sending = true;
        try {
            await component()?.applyDraft(draft.columns ?? {}, draft.title ?? null, draft.createDescription ?? null, draft.listDescription ?? null, draft.detailDescription ?? null);
        } finally {
            sending = false;
            announceReady();
            if (latest !== null) { flush(); }
        }
    };

    const receive = (draft) => {
        latest = draft;
        flush();
    };

    subscribeDraft(key, receive);
    // 先読み（?warm=1）は、編集の画面が開くときに渡す定義を待つ。古い下書きを読まず、描かない。
    // 直に開いた画面は、保存していない定義があればそれで、なければ保存済みの定義で描く。
    if (page.dataset.warm === '1') {
        // 開く合図が、この枠の購読より先に出ていたとき（枠の読み込み中に開いた）は、置かれた下書きで拾い直す。
        const missed = readDraftSince(key, performance.timeOrigin - 3000);
        if (missed) { receive(missed); }
    } else {
        const first = readDraft(key);
        if (first) { receive(first); } else { component()?.showSaved().then(announceReady); }
    }

    // 編集の画面でライトとダークを切り替えたとき、枠の中も合わせる（枠は別の文書なので、切替を localStorage の変更で受ける）。
    const applyTheme = () => {
        let stored = null;
        try { stored = window.localStorage.getItem('theme'); } catch { /* 読めないときは OS の設定 */ }
        const dark = stored === 'dark' || (!stored && window.matchMedia('(prefers-color-scheme: dark)').matches);
        const root = document.documentElement;
        const name = dark ? page.dataset.themeDark : page.dataset.themeLight;
        root.classList.toggle('dark', dark);
        if (name) { root.setAttribute('data-theme', name); }
    };
    window.addEventListener('storage', (event) => { if (event.key === 'theme' || event.key === null) { applyTheme(); } });
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', applyTheme);
}

document.addEventListener('livewire:initialized', start);
