// 台帳フォーム v2: 日付カレンダーの月数の判定（#531 F9 S2）。
// 画面の幅ではなく、欄が置かれたフォームの container の幅で決める。
// サイドシートの中は、画面が広くてもフォームの幅が狭い。CSS の @container llform (max-width: 599px) と同じ境界。

export const WIDE_FORM_MIN = 600;

export function showMonthsFor(width) {
    const w = Number(width);
    if (!Number.isFinite(w) || w <= 0) return 1;
    return w >= WIDE_FORM_MIN ? 3 : 1;
}

// 欄から見て最も近い .ll-form の幅で決める。フォームが見つからないときは 1 か月。
export function showMonthsForElement(el) {
    const form = el?.closest?.('.ll-form');
    return showMonthsFor(form ? form.getBoundingClientRect().width : 0);
}

if (typeof window !== 'undefined') {
    window.llShowMonthsFor = showMonthsForElement;
}

// 狭い幅のカレンダーを画面の中へ寄せる（#531 F9 S2）。日のセルは 44px のまま（307px 幅）なので、幅は縮めず位置だけ直す。
export function clampLeft(left, width, viewportWidth, margin = 8) {
    if (![left, width, viewportWidth].every(Number.isFinite)) return left;
    const room = viewportWidth - width;
    if (room < margin * 2) return Math.max(0, room / 2);
    return Math.max(margin, Math.min(left, room - margin));
}

// 開いているカレンダー。Esc は、これを閉じるだけで、シートや確認など window の受け手へ渡さない。
// flatpickr は allowInput のとき、入力欄にフォーカスがある Esc を処理しない。自前で閉じる。
const pickers = new Set();

if (typeof document !== 'undefined') {
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        const open = [...pickers].filter((fp) => fp.isOpen);
        if (open.length === 0) return;
        open.forEach((fp) => fp.close());
        e.stopPropagation();
        e.preventDefault();
    }, true);
}

// flatpickr は枠、日の領域、内側の入れ物の幅を、最初に組んだ月数の値でインラインに固定する。
// 月数を後で変えると月だけが変わり、枠が前の幅のまま残る（3 か月分の枠に 1 か月、が左寄せで出る）。
// 一度インラインの幅を外して 1 か月分の幅（CSS）を測り、n 倍にして当て直す。
export function fitWidth(inst, n) {
    const els = [inst.calendarContainer, inst.innerContainer, inst.daysContainer].filter(Boolean);
    els.forEach((el) => { el.style.width = ''; });
    if (n <= 1) return;
    const one = inst.calendarContainer.getBoundingClientRect().width;
    if (! (one > 0)) return;
    const w = `${one * n}px`;
    els.forEach((el) => { el.style.width = w; });
}

// 日付欄の flatpickr を作る。開くたびに、フォーム幅で月数を決め、狭いときだけ画面内へ寄せて「閉じる」を出す。
export function initDatePicker(flatpickr, input, { withTime = false, closeLabel = '', closeIcon = '' } = {}) {
    let closeBtn = null;
    const fp = flatpickr(input, {
        locale: 'ja', allowInput: true, enableTime: withTime, time_24hr: true, disableMobile: true,
        dateFormat: withTime ? 'Y-m-d H:i' : 'Y-m-d',
        showMonths: showMonthsForElement(input),
        onReady: (d, s, inst) => {
            closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            // 既存の閉じるボタン（form.blade.php の data-ll-form-close-btn）と同じ、アイコン + 語。closeIcon はサーバーが描いた svg。
            closeBtn.innerHTML = closeIcon;
            closeBtn.append(closeLabel);
            closeBtn.setAttribute('aria-label', closeLabel);
            closeBtn.className = 'btn btn-ghost ll-tap-secondary w-full rounded-none border-b border-base-300';
            closeBtn.setAttribute('data-ll-date-close', '');
            closeBtn.addEventListener('click', () => inst.close());
            inst.calendarContainer.insertBefore(closeBtn, inst.calendarContainer.firstChild);
        },
        onOpen: (d, s, inst) => {
            const n = showMonthsForElement(input);
            // カレンダーは body の直下で .ll-shell の外。押す対象の段（二次操作の高さと文字の倍率）をフォームから写す。
            const shell = input.closest('.ll-shell');
            if (shell) {
                const cs = getComputedStyle(shell);
                ['--ll-tap-secondary', '--ll-font-scale'].forEach((k) => inst.calendarContainer.style.setProperty(k, cs.getPropertyValue(k)));
            }
            if (inst.config.showMonths !== n) {
                inst.set('showMonths', n);
                fitWidth(inst, n);
            }
            const narrow = n === 1;
            if (closeBtn) closeBtn.hidden = ! narrow || ! closeLabel;
            if (! narrow) return;
            requestAnimationFrame(() => {
                const c = inst.calendarContainer;
                const r = c.getBoundingClientRect();
                const target = clampLeft(r.left, r.width, document.documentElement.clientWidth);
                if (Math.abs(target - r.left) > 0.5) {
                    c.style.left = `${parseFloat(c.style.left || '0') + (target - r.left)}px`;
                    c.style.right = 'auto';
                }
            });
        },
    });
    pickers.add(fp);
    return fp;
}

if (typeof window !== 'undefined') {
    window.llInitDatePicker = initDatePicker;
}
