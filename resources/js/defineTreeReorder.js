// 台帳定義 v2 の構造の木（#542 X5 の後続、#569）。つかむ方式の並べ替えと、クリックとドラッグの区別。
// 画面（Alpine の llDefineStructure）が使う判定だけを、DOM なしで試せるよう切り出した。
//
// キーボードの並べ替えは「つかむ方式」にする。行にフォーカスして Space でつかみ、↑↓ で動かし、Space か Enter で置き、Esc で戻す。
// 根拠: dnd-kit の Keyboard sensor（開始と終了は Space と Enter、取り消しは Escape）、
// APG の並べ替えの例（動かしたあともフォーカスは同じ行に残し、結果を live region で読み上げる）、
// WAI-ARIA の第 3 の規則（Enter と Space の両方で動かせること）。
// Alt+↑↓（前の案）は macOS の Option+↑↓（段落の先頭と末尾へ）と重なる。修飾キーを伴うキーは、OS と入力欄の近道と重なるので一切使わない。

/** 新しい区切りの名前。既存の名前（taken）と重ならないよう、「新しい区切り」「新しい区切り 2」「新しい区切り 3」と番号を足す。 */
export function nextGroupName(taken, base) {
    const used = new Set(taken);
    let name = base;
    for (let n = 2; used.has(name); n++) name = base + ' ' + n;
    return name;
}

/** 押されたキーが、つかむ方式の何にあたるか。当たらなければ null（画面は何もせず、通常のキーに任せる）。 */
export function grabKeyAction({ key, grabbed, hasModifier = false, onRow = true }) {
    // 修飾キー付き、行以外（入力欄、メニューのボタン）で押されたキーは触らない。OS と入力欄の近道を奪わない。
    if (hasModifier || !onRow) return null;
    if (!grabbed) {
        if (key === ' ' || key === 'Spacebar') return 'grab';
        if (key === 'Enter') return 'pick';
        return null;
    }
    switch (key) {
        case ' ':
        case 'Spacebar':
        case 'Enter':
            return 'drop';
        case 'Escape':
            return 'cancel';
        case 'ArrowUp':
            return 'up';
        case 'ArrowDown':
            return 'down';
        case 'Home':
            return 'head';
        case 'End':
            return 'tail';
        default:
            return null;
    }
}

/**
 * 列を 1 つ、上か下へ 1 つ動かす。区切りの端を越えると、隣の区切りの末尾（上へ）か先頭（下へ）へ入る。
 * @param {{id:number, group:string}[]} cols 表示順の列
 * @returns {{flat:{id:number, group:string}[], group:string, position:number}|null} 動けなければ null。position は動いた先の区切りでの 1 始まりの位置
 */
export function stepColumn(cols, id, dir) {
    const groups = [];
    for (const c of cols) {
        let g = groups.find((x) => x.key === c.group);
        if (!g) groups.push((g = { key: c.group, cols: [] }));
        g.cols.push({ ...c });
    }
    const gi = groups.findIndex((g) => g.cols.some((c) => c.id === id));
    if (gi < 0) return null;
    const g = groups[gi];
    const i = g.cols.findIndex((c) => c.id === id);
    const j = i + dir;
    let target = g;
    if (j >= 0 && j < g.cols.length) {
        [g.cols[i], g.cols[j]] = [g.cols[j], g.cols[i]];
    } else {
        const next = groups[gi + dir];
        if (!next) return null;
        const [me] = g.cols.splice(i, 1);
        me.group = next.key;
        if (dir < 0) next.cols.push(me);
        else next.cols.unshift(me);
        target = next;
    }
    // 区切りが空になっても、残りの並びは変わらない。
    const flat = groups.flatMap((x) => x.cols);
    return { flat, group: target.key, position: target.cols.findIndex((c) => c.id === id) + 1 };
}

/** 区切りの先頭か末尾へ。 */
export function stepColumnToEnd(cols, id, head) {
    const g = cols.find((c) => c.id === id)?.group;
    const mine = cols.filter((c) => c.group === g);
    const rest = mine.filter((c) => c.id !== id), me = mine.find((c) => c.id === id);
    const block = head ? [me, ...rest] : [...rest, me];
    const at = cols.findIndex((c) => c.group === g);
    const others = cols.filter((c) => c.group !== g);
    others.splice(at, 0, ...block);
    const position = block.findIndex((c) => c.id === id) + 1;
    return { flat: others.map((c) => ({ ...c })), group: g, position };
}

/** つかんでいる間の状態。取り消しのために、つかんだ時点の並びと区切りを持つ。 */
export function createGrab() {
    let held = null;
    return {
        get active() { return held !== null; },
        get target() { return held?.target ?? null; },
        start(target, snapshot) { held = { target, snapshot }; },
        /** 置く。 */
        end() { held = null; },
        /** 戻す。つかんだ時点の並びを返す。 */
        cancel() { const s = held?.snapshot ?? null; held = null; return s; },
    };
}

/**
 * ドラッグのあとのクリックを捨てる番人。
 * 部品（SortableJS）は、マウスでは動かした距離が閾値（ブラウザ既定）を超えて初めてドラッグを始めるので、押しただけのクリックでは並びは動かない。
 * 念のため、ドラッグが終わった直後の click（ブラウザや部品によっては落とした行へ飛ぶ）は、右の詳細の切り替えとして扱わない。
 */
export function createClickGuard(now = () => Date.now(), windowMs = 250) {
    let until = 0;
    return {
        dragEnded() { until = now() + windowMs; },
        shouldIgnoreClick() { return now() < until; },
    };
}

// ---- 変更の印 ----
// 並べ替えると、押し出された列の order の番号も変わる。番号の差で「変更あり」にすると、動かしていない列まで印が付く。
// そこで、内容の変更（order と group を除く）と、利用者が自分で動かした列（移動の印）を分けて数える。

/** 内容の変更を見る署名。order と group は含めない（並びは移動の印、区切りの名前の変更は renamed が受け持つ）。 */
export function contentSig(c) {
    // 種類ごとの設定（X9）も変更として数える。options、選択肢、参考画像のタイトルとヒント、アップロード待ちは JSON にして比べる。
    return [c.name, c.type, c.required ? 1 : 0, c.unique ? 1 : 0, c.disclose_identity ? 1 : 0, c.display_level, c.hint || '', c.sort_index ?? '', c.placeholder || '', JSON.stringify(c.options ?? null), JSON.stringify(c.choices ?? null), c.file?.title || '', c.file?.note || '', c.file?.path || '', c.file?.pending || ''].join('|');
}

/** 表示順の列から、列ごとの区切りと、区切りの中の位置（0 始まり）を作る。 */
export function positions(cols) {
    const count = new Map();
    const out = {};
    for (const c of cols) {
        const n = count.get(c.group) ?? 0;
        out[c.id] = { group: c.group, idx: n };
        count.set(c.group, n + 1);
    }
    return out;
}

/** 利用者が動かした列のうち、元の区切りと位置から今も外れている列の ID。元へ戻した列は含めない。押し出されただけの列は、動かした列に入っていないので含めない。 */
export function movedIds(origPos, touched, cols) {
    const now = positions(cols);
    return touched.filter((id) => origPos[id] && now[id] && (now[id].group !== origPos[id].group || now[id].idx !== origPos[id].idx));
}

/** 区切りの並びが元と違うか。どちらにもある区切りだけを比べる（空になって消えた区切りや、名前を変えた区切りは並びの差に数えない）。 */
export function groupOrderChanged(origKeys, curKeys) {
    const both = (a, b) => a.filter((k) => b.includes(k));
    return both(origKeys, curKeys).join('\u0000') !== both(curKeys, origKeys).join('\u0000');
}

/** 木の表示順（区切りの順、区切りの中の順）の列 ID の並びで、id の前（dir -1）か次（dir 1）の列 ID。端と、並びに無い id は null。 */
export function neighborId(orderedIds, id, dir) {
    const i = orderedIds.indexOf(id);
    const j = i + dir;
    return i < 0 || j < 0 || j >= orderedIds.length ? null : orderedIds[j];
}

/**
 * 表示名が空の誤りを、いま出してよいか。触ってから出す（利用者の決定、2026-11-05）。
 * 新しい列の空の表示名は、その欄を一度離れるか、保存を押すまで出さない。保存のあとのサーバーの誤りがあれば出す。
 */
export function nameErrorVisible({ touched = false, attempted = false, serverHas = false } = {}) {
    return touched || attempted || serverHas;
}

/**
 * 誤りの一覧（画面の上の帯、保存バーの数、欄の下の文が同じ一覧を読む）。
 * 保存の前は、木の赤と同じ判定（表示名が空）の列から。保存のあとは、サーバーの検証の誤り（items）を足す。
 * 表示名が空の列は、サーバーの表示名の誤りと重なるので、先の 1 件だけにする。消えた列の誤りは出さない。
 *
 * @param {{ groups: Array<{ key: string, name: string, cols: Array<{ id: number, name?: string }> }>, items: Array<{ tab: string, id: number|null, field: string, message: string }>, labels: Record<string, string>, fmt: (t: string, v: Record<string, unknown>) => string }} a
 * @returns {Array<{ key: string, tab: string, id: number|null, field: string, text: string, message: string }>}
 */
export function errorList({ groups, items, labels, fmt, touched = {}, attempted = false }) {
    const out = [];
    const byId = new Map();
    for (const g of groups) {
        g.cols.forEach((c, i) => {
            byId.set(c.id, c);
            const serverHas = items.some((it) => it.id === c.id && it.field === 'name');
            if ((c.name || '').trim() === '' && nameErrorVisible({ touched: touched[c.id] === true, attempted, serverHas })) {
                out.push({ key: `c${c.id}.name`, tab: 'columns', id: c.id, field: 'name', message: labels.errNameRequired, text: fmt(labels.errNameEmpty, { group: g.name, pos: i + 1 }) });
            }
        });
    }
    for (const it of items) {
        if (it.id === null) {
            out.push({ key: `s.${it.field}`, tab: it.tab, id: null, field: it.field, message: it.message, text: it.message });
            continue;
        }
        const c = byId.get(it.id);
        if (!c || (it.field === 'name' && (c.name || '').trim() === '')) continue; // 空の表示名は上で 1 件にしてある
        out.push({ key: `c${it.id}.${it.field}`, tab: 'columns', id: it.id, field: it.field, message: it.message, text: fmt(labels.errItem, { name: c.name || labels.noName, message: it.message }) });
    }
    return out;
}

if (typeof window !== 'undefined') {
    window.llDefineTreeReorder = { neighborId, errorList, nameErrorVisible, nextGroupName, grabKeyAction, stepColumn, stepColumnToEnd, createGrab, createClickGuard, contentSig, positions, movedIds, groupOrderChanged };
}
