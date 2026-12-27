// 台帳フォーム v2: 「⋯」のシートを、戻る操作（Android の戻る、ブラウザの戻る）で閉じる（#532 F10）。
// 慣例どおり、開くときに履歴へ 1 件積み（同じ URL。Livewire の `sheet` の状態は保つ）、戻るの popstate で閉じる。
// 手で閉じたときは、積んだ分を history.back() で戻す。戻るで閉じた場合は、戻した後なので何もしない。
// 戻るは、「⋯」だけを閉じる。背面のシート（`#[Url(history: true)]`）は、次の戻るで閉じる。
export function createMoreBack(win, close) {
    let pushed = false;
    const onPop = () => {
        if (! pushed) { return; }
        pushed = false;
        close();
    };
    win.addEventListener('popstate', onPop);

    return {
        opened() {
            if (pushed) { return; }
            win.history.pushState({ ...(win.history.state ?? {}), llMore: true }, '');
            pushed = true;
        },
        closed() {
            if (! pushed) { return; }
            pushed = false;
            if (win.history.state?.llMore) { win.history.back(); }
        },
        destroy() {
            win.removeEventListener('popstate', onPop);
            pushed = false;
        },
    };
}

if (typeof window !== 'undefined') {
    window.llMoreBack = { create: createMoreBack };
}
