// 台帳フォーム v2 の参考画像ビューア（#529 F7 の S3）。
// 倍率とページ送りの計算は純関数に切り出し、Vitest で押さえる（tests/js/ledger-form-reference.test.js）。
// 画面の操作（開閉、ドラッグ、ピンチ）は Alpine のデータ（llFormReferenceViewer）が受け持ち、サーバへ往復しない。

export const ZOOM_MIN = 1; // 1 は「全体が収まる」
export const ZOOM_MAX = 4;
export const ZOOM_STEP = 0.5; // ＋と－のボタン
export const WHEEL_STEP = 0.25; // Ctrl+ホイールの 1 目盛り
export const DOUBLE_CLICK_ZOOM = 2;

const round = (value) => Math.round(value * 100) / 100;

export function clampZoom(zoom) {
    if (!Number.isFinite(zoom)) return ZOOM_MIN;
    return round(Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, zoom)));
}

/** direction は +1（拡大）か -1（縮小）。 */
export function stepZoom(zoom, direction, step = ZOOM_STEP) {
    return clampZoom(zoom + (direction >= 0 ? step : -step));
}

/** Ctrl+ホイール。上へ回す（deltaY が負）と拡大、下へ回すと縮小。 */
export function wheelZoom(zoom, deltaY) {
    if (!deltaY) return clampZoom(zoom);
    return stepZoom(zoom, deltaY < 0 ? 1 : -1, WHEEL_STEP);
}

/** ピンチ。指の間隔の比率をそのまま倍率に掛ける。前の間隔が無い（0）ときは変えない。 */
export function pinchZoom(zoom, previousDistance, distance) {
    if (!previousDistance || !distance) return clampZoom(zoom);
    return clampZoom(zoom * (distance / previousDistance));
}

export function pinchDistance(touches) {
    if (!touches || touches.length < 2) return 0;
    return Math.hypot(touches[0].clientX - touches[1].clientX, touches[0].clientY - touches[1].clientY);
}

/** ダブルクリック。拡大中なら全体に戻し、全体なら 2 倍にする。 */
export function toggleZoom(zoom) {
    return zoom > ZOOM_MIN ? ZOOM_MIN : DOUBLE_CLICK_ZOOM;
}

export function clampPage(page, total) {
    const last = Math.max(1, Number(total) || 1);
    const n = Math.floor(Number(page));
    if (!Number.isFinite(n)) return 1;
    return Math.min(last, Math.max(1, n));
}

/** 端（1 ページ目の前、最終ページの次）では送れない。 */
export function canStepPage(page, direction, total) {
    return direction < 0 ? page > 1 : page < Math.max(1, Number(total) || 1);
}

export function stepPage(page, direction, total) {
    return canStepPage(page, direction, total) ? page + (direction < 0 ? -1 : 1) : page;
}

/** 現在のページの URL。画像は fullUrl、PDF は pageUrls の現在のページ。 */
export function currentUrl(item, page) {
    if (!item) return '';
    if (item.kind === 'pdf') return item.pageUrls?.[clampPage(page, item.pageUrls.length) - 1] ?? '';
    return item.fullUrl ?? '';
}

export function pageTotal(item) {
    return item?.kind === 'pdf' ? item.pageUrls.length : 1;
}

/** Alpine のデータ。x-data="llFormReferenceViewer(@js($referenceItems), @js($labels))" で使う。 */
export function referenceViewer(items, labels = {}) {
    return {
        items,
        labels,
        isOpen: false,
        item: null,
        page: 1,
        zoom: ZOOM_MIN,
        loading: false,
        failed: false,
        _pinch: 0,
        _drag: null,

        get total() { return pageTotal(this.item); },
        get isPdf() { return this.item?.kind === 'pdf'; },
        get src() { return currentUrl(this.item, this.page); },
        get atMinZoom() { return this.zoom <= ZOOM_MIN; },
        get atMaxZoom() { return this.zoom >= ZOOM_MAX; },
        get percent() { return `${Math.round(this.zoom * 100)}%`; },
        get pageLabel() { return `${this.page} / ${this.total}`; },
        get pageAria() { return (this.labels.pageOf ?? ':page / :total').replace(':page', this.page).replace(':total', this.total); },

        open(detail) {
            const item = this.items.find((i) => i.columnId === Number(detail?.columnId));
            if (!item || (item.kind !== 'image' && item.kind !== 'pdf')) return;
            this.item = item;
            this.page = clampPage(detail?.page ?? 1, pageTotal(item));
            this.zoom = ZOOM_MIN;
            this.failed = false;
            this.loading = true;
            this.isOpen = true;
        },
        close() { this.isOpen = false; this._drag = null; this._pinch = 0; },

        canStep(direction) { return this.isPdf && canStepPage(this.page, direction, this.total); },
        step(direction) {
            if (!this.canStep(direction)) return;
            this.page = stepPage(this.page, direction, this.total);
            this.zoom = ZOOM_MIN;
            this.failed = false;
            this.loading = true;
        },
        onKey(event) {
            if (!this.isOpen || !this.isPdf) return;
            if (event.key === 'ArrowLeft') { event.preventDefault(); this.step(-1); }
            if (event.key === 'ArrowRight') { event.preventDefault(); this.step(1); }
        },

        // 拡大は、いま見ている範囲の中心を保つ。
        setZoom(next) {
            const stage = this.$refs.stage;
            const before = this.zoom;
            const after = clampZoom(next);
            if (after === before) return;
            const cx = stage ? (stage.scrollLeft + stage.clientWidth / 2) / (stage.scrollWidth || 1) : 0.5;
            const cy = stage ? (stage.scrollTop + stage.clientHeight / 2) / (stage.scrollHeight || 1) : 0.5;
            this.zoom = after;
            this.$nextTick(() => {
                if (!stage) return;
                stage.scrollLeft = cx * stage.scrollWidth - stage.clientWidth / 2;
                stage.scrollTop = cy * stage.scrollHeight - stage.clientHeight / 2;
            });
        },
        zoomIn() { this.setZoom(stepZoom(this.zoom, 1)); },
        zoomOut() { this.setZoom(stepZoom(this.zoom, -1)); },
        fit() { this.setZoom(ZOOM_MIN); },
        onDoubleClick() { this.setZoom(toggleZoom(this.zoom)); },
        onWheel(event) {
            if (!event.ctrlKey && !event.metaKey) return; // 通常のホイールは、拡大中のスクロールに使う
            event.preventDefault();
            this.setZoom(wheelZoom(this.zoom, event.deltaY));
        },
        onTouchStart(event) { this._pinch = event.touches.length === 2 ? pinchDistance(event.touches) : 0; },
        onTouchMove(event) {
            if (event.touches.length !== 2) return;
            event.preventDefault();
            const distance = pinchDistance(event.touches);
            this.setZoom(pinchZoom(this.zoom, this._pinch, distance));
            this._pinch = distance;
        },
        onTouchEnd() { this._pinch = 0; },

        // 拡大中は、マウスのドラッグでも動かせる（タッチは標準のスクロール）。
        onPointerDown(event) {
            if (event.pointerType !== 'mouse' || event.button !== 0 || this.zoom <= ZOOM_MIN) return;
            this._drag = { x: event.clientX, y: event.clientY };
        },
        onPointerMove(event) {
            if (!this._drag) return;
            const stage = this.$refs.stage;
            stage.scrollLeft -= event.clientX - this._drag.x;
            stage.scrollTop -= event.clientY - this._drag.y;
            this._drag = { x: event.clientX, y: event.clientY };
        },
        onPointerUp() { this._drag = null; },
    };
}

if (typeof window !== 'undefined') {
    window.llFormReferenceViewer = referenceViewer;
}
