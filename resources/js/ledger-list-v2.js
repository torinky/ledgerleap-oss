/**
 * 台帳リスト再設計（#503）の新一覧のシェル。
 * 実高さを CSS 変数に渡す。トップバーと検索バンドは既存のナビや検索の部品を流用するため、
 * 高さは中身で決まる。折り返しや Livewire の再描画のあとも測り直す。
 * 変数は <html> に書く。ルート要素の style は Livewire の morph で既定値へ戻るため。
 */
// 別タブで保存したことを受ける（#530 F8 S3）。受け手は index-manager.blade.php。
import './ledgerStoredChannel.js';
// 記録の本文のコピー（#553 S4）。安全でない接続では execCommand に落ちる。
import { copyRich, copyText } from './lib/clipboard.js';

// Safari（WebKit）だけに当てる調整の目印。Chrome と Edge は除外する。
// @supports の -webkit-touch-callout はデスクトップ Safari で当たらないため、UA で見分ける。
(function () {
    var ua = navigator.userAgent || '';
    if (/Safari/.test(ua) && !/Chrome|Chromium|CriOS|Edg|OPR|Android/.test(ua)) {
        document.documentElement.classList.add('ll-safari');
    }
})();

(function () {
    var ro = window.ResizeObserver ? new ResizeObserver(function () { sync(); }) : null;

    function observe() {
        if (!ro) { return; }
        // 描画のたびに台帳ヘッダが増減するため、見つかったものを都度観測する（観測は重複しない）。
        ['ll-topbar', 'll-searchband', 'll-foot'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { ro.observe(el); }
        });
        var head = document.querySelector('.ll-define-head');
        if (head) { ro.observe(head); }
        var main = document.querySelector('.ll-m-main');
        if (main) { ro.observe(main); }
    }

    /**
     * 台帳ヘッダが帯の下へ隠れたら、その台帳に data-ll-head-out を付ける（モバイル、案 M1）。
     * 縮小した 2 行目（.ll-define-mini）は、台帳ヘッダの全体が見える間は隠し、見えなくなってから張り付く。
     * 属性は morph で消えることがあるため、描画のたびと、スクロールのたびに付け直す。
     */
    function syncHeadOut() {
        var main = document.querySelector('.ll-m-main');
        if (!main) { return; }
        var bandEl = document.querySelector('.ll-folderband');
        var edge = main.getBoundingClientRect().top + (bandEl ? bandEl.offsetHeight : 0);
        main.querySelectorAll('.ll-define-section').forEach(function (section) {
            var head = section.querySelector('.ll-define-head');
            var out = !!head && head.getBoundingClientRect().bottom <= edge + 1;
            if (out !== section.hasAttribute('data-ll-head-out')) { section.toggleAttribute('data-ll-head-out', out); }
        });
    }
    var headOutQueued = false;
    document.addEventListener('scroll', function (event) {
        if (headOutQueued || !event.target || !event.target.classList || !event.target.classList.contains('ll-m-main')) { return; }
        headOutQueued = true;
        window.requestAnimationFrame(function () { headOutQueued = false; syncHeadOut(); });
    }, true);

    function sync() {
        if (!document.querySelector('.ll-shell')) { return; }
        var root = document.documentElement;
        syncTextScale();
        var topbar = document.getElementById('ll-topbar');
        var band = document.getElementById('ll-searchband');
        // 関連レコード（詳細画面の中、data-ll-related）の台帳ヘッダと列見出しは張り付かないので、高さの変数の元にしない。
        var head = document.querySelector('.ll-define-head:not([data-ll-related])');
        var foot = document.getElementById('ll-foot');
        var topH = topbar ? topbar.offsetHeight : 0;
        root.style.setProperty('--ll-topbar-h', topH + 'px');
        // モバイルでは検索バンドが下から開くシートで、一覧の上端を押し下げない。
        var mobile = window.matchMedia && window.matchMedia('(max-width: 1023px)').matches;
        root.style.setProperty('--ll-chrome-h', (topH + (!mobile && band ? band.offsetHeight : 0)) + 'px');
        // 下部バーの実高さ（セーフエリアを含む）。モバイルのシートとドロワーがバーの上で止まる位置になる。
        if (foot && foot.offsetHeight) { root.style.setProperty('--ll-foot-h', foot.offsetHeight + 'px'); }
        // 階層の帯（.ll-folderband）の高さ。台帳ヘッダと列見出しは、その直下に付く。ドロワーが開いて帯が隠れる間は 0（display: none の高さ）。
        var bandEl = document.querySelector('.ll-folderband');
        var bandH = bandEl ? bandEl.offsetHeight : 0;
        root.style.setProperty('--ll-band-h', bandH + 'px');
        // 列見出しは、台帳ヘッダの直下に付く。モバイルでは台帳ヘッダは張り付かず、縮小した 2 行目（.ll-define-mini）が付く。
        if (mobile) {
            var mini = document.querySelector('.ll-define-mini-in');
            root.style.setProperty('--ll-sec-head-h', (bandH + (mini ? mini.offsetHeight : 0)) + 'px');
        } else if (head) {
            root.style.setProperty('--ll-sec-head-h', (bandH + head.offsetHeight) + 'px');
        }
        syncHeadOut();
        // 台帳ヘッダの幅。横スクロールでも見える幅で左端に留めるため、main の見える幅（スクロールバーを除く）を渡す。
        var main = document.querySelector('.ll-m-main');
        if (main) {
            root.style.setProperty('--ll-main-cw', main.clientWidth + 'px');
            // 記録の本文（#553 S3）は、横スクロールでもこの幅で左端に留める。
            root.style.setProperty('--ll-visible-w', main.clientWidth + 'px');
        }
        // 列見出しの高さ。貼り付く記録の見出しは、その直下に置く（#553 S3）。
        // 表ごとではなく画面で 1 つの値にする（表は Livewire の根で、morph が要素の style を差し替えるため）。
        var thead = document.querySelector('.ll-shell .ll-table:not([data-ll-related]) thead');
        if (thead) { root.style.setProperty('--ll-thead-h', thead.offsetHeight + 'px'); }
        applyPins();
        stackActions();
        syncTableStops();
        observe();
    }

    /**
     * 横に送ったとき、台帳ごとの表が止まる位置（見える幅から表の幅を引いた値、0 以下）。
     * 広い表と並んでいても、ほかの表は右端が見える所で止まり、画面の外へ流れない。
     * 属性は morph で消えることがあるため、描画のたびに入れ直す。
     */
    function syncTableStops() {
        var main = document.querySelector('.ll-m-main');
        if (!main) { return; }
        main.querySelectorAll('.ll-folder-run .ll-table:not([data-ll-related])').forEach(function (table) {
            table.style.setProperty('--ll-table-stop', Math.min(0, main.clientWidth - table.offsetWidth) + 'px');
        });
    }

    /**
     * 操作の列を縦に積めるか（#514 §5-20）。
     * 記録の行が、ボタンを縦に並べられるほど高い表では、操作の列を細くして縦に積み、データの列の幅を稼ぐ。
     * 積んで 1 つでも行が伸びるなら、横のままにする（縦に積むために高さを犠牲にしない）。
     * 横幅と行数と密度が変わらない間は測り直さない。morph が属性を消した場合は、前の判断をそのまま付け直す。
     */
    var STACK_ATTR = 'data-ll-actions-stack';
    function stackActions() {
        document.querySelectorAll('.ll-shell .ll-table:not(.ll-task-table)').forEach(function (table) {
            var rows = table.querySelectorAll('tbody tr.ll-data-row');
            if (!rows.length) { return; }
            var shell = table.closest('.ll-shell');
            var sig = [table.offsetWidth, table.offsetHeight, rows.length, shell.getAttribute('data-density'), shell.getAttribute('data-text')].join('|');
            if (table.__llStackSig === sig) {
                if (table.__llStack) { table.setAttribute(STACK_ATTR, ''); }
                return;
            }
            table.__llStackSig = sig;
            var heights = function () { return Array.prototype.map.call(rows, function (r) { return r.offsetHeight; }); };
            table.removeAttribute(STACK_ATTR);
            var before = heights();
            table.setAttribute(STACK_ATTR, '');
            var after = heights();
            var grew = after.some(function (h, i) { return h > before[i] + 1; });
            table.__llStack = !grew;
            if (grew) { table.removeAttribute(STACK_ATTR); }
        });
    }

    /**
     * 文字の大きさ（#514）。本文にも効かせるため、ルート（html）の font-size を変える。
     * .ll-shell に font-size を置いても、rem 指定の Tailwind クラスは親の font-size を見ないため効かない。
     */
    function syncTextScale() {
        var shell = document.querySelector('.ll-shell');
        document.documentElement.style.fontSize = shell && shell.getAttribute('data-text') === 'large' ? '115%' : '';
    }


    /**
     * 先頭から N 列（data-pin）を、操作列の右に固定する。列の幅は中身で決まるため、
     * 実際の幅を測って左の位置を積み上げる（操作列、固定する列の順）。N が 0 なら固定を外す。
     */
    function applyPins() {
        document.querySelectorAll('.ll-shell .ll-table').forEach(function (table) {
            var pin = parseInt(table.getAttribute('data-pin') || '0', 10);
            // 状態の列はワークフローがある台帳だけ。無い台帳はデータ列が 0 番から始まる。
            var hasStatus = table.getAttribute('data-has-status') !== '0';
            var headCells = table.querySelectorAll('thead tr:first-child > *');
            var rows = table.querySelectorAll('tbody tr');
            var left = 0;
            // 状態の列（あれば 0 番）は CSS が固定済み。その幅を起点に、固定するデータ列を積む。
            for (var i = 0; i < headCells.length; i++) {
                var width = headCells[i].offsetWidth;
                if (hasStatus && i === 0) { left = width; continue; }
                var dataIndex = hasStatus ? i - 1 : i;
                var pinned = dataIndex < pin;
                setPinned(headCells[i], pinned, left, true);
                for (var r = 0; r < rows.length; r++) {
                    var cell = rows[r].children[i];
                    if (cell) { setPinned(cell, pinned, left, false); }
                }
                if (pinned) { left += width; }
            }
        });
    }

    function setPinned(cell, pinned, left, isHead) {
        if (pinned) {
            cell.style.position = 'sticky';
            cell.style.left = left + 'px';
            cell.style.zIndex = isHead ? '31' : '25';
            cell.style.background = isHead ? 'var(--color-base-200)' : 'var(--color-base-100)';
            cell.classList.add('ll-pinned');
        } else if (cell.classList.contains('ll-pinned')) {
            ['position', 'left', 'zIndex', 'background'].forEach(function (k) { cell.style[k] = ''; });
            cell.classList.remove('ll-pinned');
        }
    }

    /**
     * 列幅のリサイズ。つまみを引くあいだ、その列の見出しの幅を変え、離したときに幅を保存する。
     * 保存は Livewire のメソッド（setColumnWidth）で、範囲は LedgerListPreferences が丸める。
     */
    document.addEventListener('pointerdown', function (event) {
        var handle = event.target.closest && event.target.closest('[data-ll-resize]');
        if (!handle) { return; }
        event.preventDefault();
        var th = handle.closest('th');
        var table = handle.closest('table');
        var startX = event.clientX;
        var startWidth = th.offsetWidth;
        // 引くあいだの揺れを抑えるため、全列の見出しの幅を固定してから 1 列だけ変える。
        table.querySelectorAll('thead th').forEach(function (cell) { cell.style.width = cell.offsetWidth + 'px'; });
        table.style.tableLayout = 'fixed';
        handle.setPointerCapture(event.pointerId);
        // 保存済みの幅があると表は colgroup を持ち、固定レイアウトでは col の幅が th のインライン幅に勝つ。
        // 見出しと同じ並びの col と、表全体の幅も一緒に変える。
        var cols = table.querySelectorAll('colgroup > col');
        var col = cols[Array.prototype.indexOf.call(th.parentElement.children, th)];
        var startTableWidth = table.offsetWidth;

        function move(e) {
            var w = Math.max(60, Math.min(800, startWidth + e.clientX - startX));
            th.style.width = w + 'px';
            if (col) {
                col.style.width = w + 'px';
                table.style.width = (startTableWidth + w - startWidth) + 'px';
            }
        }
        function up() {
            handle.removeEventListener('pointermove', move);
            handle.removeEventListener('pointerup', up);
            handle.removeEventListener('pointercancel', up);
            var root = handle.closest('[wire\\:id]');
            if (root && window.Livewire) {
                // Livewire.find() は $wire（そのコンポーネントのプロキシ）を返す。
                var wire = window.Livewire.find(root.getAttribute('wire:id'));
                var widths = {};
                table.querySelectorAll('thead th[data-column]').forEach(function (cell) {
                    widths[cell.getAttribute('data-column')] = cell.offsetWidth;
                });
                // 引くあいだに仮で付けたインライン幅を外し、保存した幅（colgroup）へ委ねる。
                table.querySelectorAll('thead th').forEach(function (cell) { cell.style.width = ''; });
                table.style.tableLayout = '';
                if (wire && typeof wire.setColumnWidths === 'function') {
                    wire.setColumnWidths(parseInt(handle.dataset.define, 10), widths);
                } else if (wire && typeof wire.setColumnWidth === 'function') {
                    wire.setColumnWidth(parseInt(handle.dataset.define, 10), parseInt(handle.dataset.column, 10), th.offsetWidth);
                }
            }
        }
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', up);
        handle.addEventListener('pointercancel', up);
    });

    /**
     * 幅のつまみ（フォルダドロワーと読むパネルで共用。#514、#636）。
     * つまみの data-ll-resize-* が、変える CSS 変数（var）、測る要素（target）、範囲（min、max）、
     * つまみの付く縁（edge。right は右の縁で右へ引くと広がり、left は左の縁で左へ引くと広がる）、保存の Livewire メソッド（save）を持つ。
     * 引くあいだ :root の変数を変え、離したときと、キー（← →、Shift で大きく、Home と End で最小と最大）で変えたときに、
     * メソッドで利用者ごとに保存する。範囲はサーバ（LedgerListPreferences）が丸める。
     * 幅は保存だけして描き直さない（skipRender）ため、次に開いたときも、この :root の値が効く。
     */
    function resizeSpec(handle) {
        return {
            cssVar: handle.getAttribute('data-ll-resize-var'),
            target: handle.closest(handle.getAttribute('data-ll-resize-target') || ''),
            min: parseInt(handle.getAttribute('data-ll-resize-min'), 10),
            max: parseInt(handle.getAttribute('data-ll-resize-max'), 10),
            sign: handle.getAttribute('data-ll-resize-edge') === 'left' ? -1 : 1,
            save: handle.getAttribute('data-ll-resize-save'),
        };
    }
    function resizeApply(handle, spec, width) {
        document.documentElement.style.setProperty(spec.cssVar, width + 'px');
        handle.setAttribute('aria-valuenow', String(width));
    }
    function resizeSave(handle, spec, width) {
        var el = handle.closest('[wire\\:id]');
        if (el && window.Livewire) {
            // Livewire.find() は $wire（そのコンポーネントのプロキシ）を返す。
            var wire = window.Livewire.find(el.getAttribute('wire:id'));
            if (wire && typeof wire[spec.save] === 'function') { wire[spec.save](width); }
        }
    }
    document.addEventListener('pointerdown', function (event) {
        var handle = event.target.closest && event.target.closest('[data-ll-resize]');
        if (!handle) { return; }
        var spec = resizeSpec(handle);
        if (!spec.target) { return; }
        event.preventDefault();
        var startX = event.clientX;
        var startWidth = spec.target.offsetWidth;
        var lastWidth = startWidth;
        try { handle.setPointerCapture(event.pointerId); } catch { /* 取れなくても、つまみの上の動きは追える */ }

        function move(e) {
            lastWidth = Math.max(spec.min, Math.min(spec.max, Math.round(startWidth + spec.sign * (e.clientX - startX))));
            resizeApply(handle, spec, lastWidth);
        }
        function up() {
            handle.removeEventListener('pointermove', move);
            handle.removeEventListener('pointerup', up);
            handle.removeEventListener('pointercancel', up);
            resizeApply(handle, spec, lastWidth);
            resizeSave(handle, spec, lastWidth);
        }
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', up);
        handle.addEventListener('pointercancel', up);
    });
    document.addEventListener('keydown', function (event) {
        var handle = event.target.closest && event.target.closest('[data-ll-resize]');
        if (!handle || ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) { return; }
        var spec = resizeSpec(handle);
        if (!spec.target) { return; }
        event.preventDefault();
        var step = event.shiftKey ? 96 : 24;
        var width = spec.target.offsetWidth;
        // 右の縁は → で広がり、左の縁は ← で広がる（つまみを動かす向きと、広がる向きがそろう）。
        if (event.key === 'ArrowRight') { width += spec.sign * step; }
        else if (event.key === 'ArrowLeft') { width -= spec.sign * step; }
        else if (event.key === 'Home') { width = spec.min; }
        else { width = spec.max; }
        width = Math.max(spec.min, Math.min(spec.max, Math.round(width)));
        resizeApply(handle, spec, width);
        resizeSave(handle, spec, width);
    });

    // Livewire の更新で台帳ヘッダや検索バンドの中身が差し替わったとき、描画の完了後に測り直す。
    // morph の hook は版で名前が変わり、commit の成功は描画より先に呼ばれるため、DOM の変化を直接見る。
    var scheduled = false;
    function scheduleSync() {
        if (scheduled) { return; }
        scheduled = true;
        window.requestAnimationFrame(function () { scheduled = false; sync(); });
    }

    // スクリプトが DOMContentLoaded より後に実行されることがある（その場合、待っても来ない）。読み込み済みならすぐ始める。
    function startSync() {
        sync();
        var shell = document.querySelector('.ll-shell');
        if (shell && window.MutationObserver) {
            new MutationObserver(scheduleSync).observe(shell, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['data-text', 'data-density'],
            });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startSync);
    } else {
        startSync();
    }
    window.addEventListener('resize', sync);
    document.addEventListener('livewire:navigated', sync);

    // ファイルインスペクタで添付を選んだら、その記録の行（カード）を強調して送る（#514）。
    // 新一覧は選択で描き直さない（V2\IndexManager::rendersOnInspectorSelection）ので、強調はここで付け替える。
    // 次に描き直したときは、サーバが同じ選択（selectedLedgerId）から同じ強調を出す。
    var SELECTED = ['ring-2', 'ring-primary/40', 'bg-primary/5'];
    window.addEventListener('file-inspector-selection-applied', function (event) {
        var detail = event.detail || {};
        window.requestAnimationFrame(function () {
            document.querySelectorAll('.ll-shell [id^="ledger-row-"].ring-2, .ll-shell [id^="ledger-card-"].ring-2').forEach(function (el) {
                SELECTED.forEach(function (c) { el.classList.remove(c); });
            });
            if (!detail.selectedLedgerId) { return; }
            var el = document.getElementById('ledger-row-' + detail.selectedLedgerId) || document.getElementById('ledger-card-' + detail.selectedLedgerId);
            if (!el) { return; }
            SELECTED.forEach(function (c) { el.classList.add(c); });
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            el.focus({ preventScroll: true });
        });
    });

    // 詳細から「リストに戻る」で来たとき、元の記録の行へ送り、フォーカスを当て、少しのあいだ目立たせる。
    // 番号は ?focus=。一覧に出ている行だけを探す（無ければ何もしない。権限の無い記録の番号が来ても何も出ない）。
    // 描き終えるのを待って数回探し、使い終えたら URL から外す。
    var returnFocusDone = '';
    function focusReturnedRecord() {
        var params;
        try { params = new URLSearchParams(window.location.search); } catch { return; }
        var id = params.get('focus');
        if (!id || !/^[0-9]+$/.test(id) || returnFocusDone === id) { return; }
        returnFocusDone = id;
        var tries = 0;
        function finish() {
            try {
                var url = new URL(window.location.href);
                url.searchParams.delete('focus');
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
            } catch { /* URL を替えられなくても、一覧の動きには影響しない */ }
        }
        function attempt() {
            var candidates = [document.getElementById('ledger-row-' + id), document.getElementById('ledger-card-' + id)];
            var el = candidates.filter(function (c) { return c && c.offsetParent !== null; })[0];
            if (el) {
                el.scrollIntoView({ behavior: 'auto', block: 'center' });
                el.focus({ preventScroll: true });
                el.classList.add('ll-return-mark');
                window.setTimeout(function () { el.classList.remove('ll-return-mark'); }, 2400);
                finish();
                return;
            }
            if (++tries < 20) { window.setTimeout(attempt, 150); return; }
            finish();
        }
        window.requestAnimationFrame(attempt);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', focusReturnedRecord);
    } else {
        focusReturnedRecord();
    }
    document.addEventListener('livewire:navigated', function () { returnFocusDone = ''; focusReturnedRecord(); });

    // 段階読み込みで「このあとの台帳」へ進んだとき、読み込みの描画が済んでから、その台帳の見出しまで送る（#514）。
    window.addEventListener('ll-scroll-to-define', function (event) {
        var id = event.detail && event.detail.id;
        window.setTimeout(function () {
            var section = document.querySelector('[data-ledger-define-section="' + id + '"]');
            var main = document.querySelector('.ll-m-main');
            if (section && main) { main.scrollTo({ top: section.offsetTop, behavior: 'smooth' }); }
        }, 80);
    });

    // 記事の読むドロワー（#readpane）は、#553 S2 で口（ledgerV2.recordBodies、variant=reader）から
    // 本文を取るようにした。開閉・前後の送り・絞り込みはドロワーの Alpine が持ち、
    // 記事セルの「全文」ボタンは合図（ll-open-reader）を送るだけである。ここでの複製は要らない。

    // 記録の行の開閉（#514、モック v15 の .detail-row）は表の行の @click（toggleRow）と
    // 表の Alpine 状態（openIds）に移した。ここでの hidden の直接操作は、Livewire の morph が
    // サーバ描画の hidden を戻して勝手に閉じるため行わない（2026-10-05 §6 落とし穴）。
})();

/**
 * 行の展開の本文の遅延取得（#553 S1、計画 §2.2）。
 *
 * 一覧の初回描画では本文を描かず、サーバが描いた空の入れ物（table-row.blade.php の .ll-detail-body、
 * wire:ignore）だけを置く。行を初めて開いたときに GET ledgerV2.recordBodies で本文を取りに行き、
 * 取った HTML を記録 ID と版と検索語で覚える。同じ版と検索語なら開き直しても取りに行かない。
 * 一覧が再描画されて記録 ID か版が替わったら、読み込み済みの本文を取り直す（§7）。
 * 検索語（data-ll-record-body-highlight）は口へ渡し、本文の当たった語に印を付けさせる。
 *
 * 記録 ID と版は、入れ物ではなく入れ物を包む行（<tr data-ll-record-id>）に置く。入れ物には
 * wire:ignore が付いており、Livewire の morph は中身だけでなく属性も書き換えないためである（§7 の追試）。
 */
(function () {
    var BODY_CACHE = {}; // "id:version:highlight" -> html
    var FETCHING = {}; // "id:version:highlight" -> true（多重取得を防ぐ）

    function esc(s) {
        return String(s).replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }

    function tableOf(container) {
        return container.closest('.ll-table');
    }

    // いまの検索語（サーバが絞り込みに使った語。表の data-ll-record-body-highlight）。
    // 本文の当たった語に印を付けるため、取得のときに口へ渡す（§2.2 の highlight）。検索が替われば本文も取り直す。
    function highlightOf(table) {
        return (table && table.dataset.llRecordBodyHighlight) || '';
    }

    function bodyKey(id, version, highlight) {
        return id + ':' + version + ':' + highlight;
    }

    function highlightQuery(highlight) {
        return highlight === '' ? '' : '&highlight=' + encodeURIComponent(highlight);
    }

    // 本文の骨組み。見出しの帯・要約・節カードの形をなぞり、「読み込み中」の文字は読み上げにだけ残す。
    function skeleton(container, table) {
        var text = (table && table.dataset.llRecordBodyLoading) || '…';
        var bar = '<div class="ll-skel-bar">' +
            '<span class="ll-skeleton" style="width:1.75rem;height:1.75rem"></span>' +
            '<span class="ll-skeleton" style="width:5rem"></span>' +
            '<span class="ll-skeleton" style="width:6rem;margin-left:auto"></span>' +
            '</div>';
        var sum = '<div class="ll-skel-sum">' +
            '<span class="ll-skeleton" style="width:6rem"></span>' +
            '<span class="ll-skeleton" style="width:5rem"></span>' +
            '<span class="ll-skeleton" style="width:7rem"></span>' +
            '<span class="ll-skeleton" style="width:4rem"></span>' +
            '</div>';
        var card = '<div class="ll-skel-card">' +
            '<span class="ll-skeleton" style="width:40%"></span>' +
            '<span class="ll-skeleton" style="width:92%"></span>' +
            '<span class="ll-skeleton" style="width:76%"></span>' +
            '<span class="ll-skeleton" style="width:86%"></span>' +
            '</div>';
        container.innerHTML =
            '<div class="ll-body-skeleton" aria-busy="true">' +
            '<span class="sr-only">' + esc(text) + '</span>' +
            bar + sum +
            '<div class="ll-skel-cards">' + card + card + card + '</div>' +
            '</div>';
    }

    function errorBlock(container, table) {
        var failed = (table && table.dataset.llRecordBodyFailed) || '';
        var retry = (table && table.dataset.llRecordBodyRetry) || '';
        container.innerHTML =
            '<div class="ll-body-error text-sm"><span class="text-base-content/70">' + esc(failed) + '</span> ' +
            '<button type="button" class="link link-primary" data-ll-body-retry>' + esc(retry) + '</button></div>';
    }

    // 記録の行（<tr data-ll-record-id>。morph され、wire:key で記録ごとに同一性が保たれる）と、
    // その中の入れ物（wire:ignore の .ll-detail-body）を引く。
    function rowOf(id) {
        return document.querySelector('tr[data-ll-record-id="' + id + '"]');
    }

    function bodyOf(row) {
        return row ? row.querySelector('.ll-detail-body') : null;
    }

    // いまの行が表している本文の鍵（記録 ID:版:検索語）。
    function rowKey(row) {
        return bodyKey(row.dataset.llRecordId, row.dataset.llRecordVersion, highlightOf(tableOf(row)));
    }

    function insertBody(row, body, highlight) {
        var container = bodyOf(row);
        if (!container) { return; }
        var fetchedVersion = String(body.version);
        var key = bodyKey(row.dataset.llRecordId, fetchedVersion, highlight);
        BODY_CACHE[key] = body.html;
        // 行の版と取ってきた版が食い違うのは、取得の途中で一覧が再描画されたとき。
        // そのまま捨てると骨組みが残るので、まだ何も差し込んでいない入れ物には入れる（次の再描画で取り直す）。
        if (row.dataset.llRecordVersion === fetchedVersion || !container.__llBodyKey) {
            container.innerHTML = body.html;
            container.__llBodyKey = key;
            setStickyTop(row);
        }
    }

    // 貼り付く見出しの上端を、その表の列見出しと台帳ヘッダの実際の高さから決める（追加指示）。
    // --ll-sec-head-h は先頭の台帳ヘッダの高さなので、折りたたんだ台帳や背の低い行では位置がずれる。
    function setStickyTop(row) {
        var root = row.querySelector('[data-ll-record-body]');
        if (!root) { return; }
        var table = row.closest('.ll-table');
        // 関連レコードの本文は貼り付かない（見出しを静的にする）ので、画面全体の変数を書き換えない。
        if (table && table.hasAttribute('data-ll-related')) { return; }
        var thead = table ? table.querySelector('thead') : null;
        var section = table ? table.closest('.ll-define-section') : null;
        var head = section ? section.querySelector('.ll-define-head') : null;
        var bandEl = document.querySelector('.ll-folderband');
        var mobile = window.matchMedia && window.matchMedia('(max-width: 1023px)').matches;
        // モバイルで張り付くのは縮小した 2 行目。台帳ヘッダの全体ではない。
        var stuckHead = mobile ? section && section.querySelector('.ll-define-mini-in') : head;
        var top = (thead ? thead.offsetHeight : 0) + (stuckHead ? stuckHead.offsetHeight : 0) + (bandEl ? bandEl.offsetHeight : 0);
        root.style.setProperty('--ll-rb-sticky-top', top + 'px');
        // 本文が画面の高さより短いときは、見出しを貼り付けない（貼り付くと次の記録の上に浮く）。
        var scroller = root.closest('.ll-m-main') || document.scrollingElement;
        var available = scroller ? scroller.clientHeight - top : 0;
        if (available > 0 && root.scrollHeight < available) {
            root.setAttribute('data-ll-short-body', '');
        } else {
            root.removeAttribute('data-ll-short-body');
        }
    }

    function fetchBody(row) {
        var id = row.dataset.llRecordId;
        var container = bodyOf(row);
        if (!id || !container) { return; }
        var table = tableOf(row);
        var highlight = highlightOf(table);
        var key = rowKey(row);

        // 行が別の記録に取り替わったのに本文が残っているときは、いったん消してから取り直す。
        if (container.__llBodyKey && container.__llBodyKey !== key) {
            container.innerHTML = '';
            container.__llBodyKey = null;
        }
        // 既にこの版とこの検索語の本文を読み込み済みなら何もしない。
        if (container.__llBodyKey === key) { return; }
        // 同じ本文を持っていれば、ネットワークを介さず入れ直す（再描画で消えた場合に備える）。
        if (BODY_CACHE[key]) {
            container.innerHTML = BODY_CACHE[key];
            container.__llBodyKey = key;
            setStickyTop(row);
            return;
        }
        if (FETCHING[key]) { return; }
        FETCHING[key] = true;

        var url = table && table.dataset.llRecordBodiesUrl;
        if (!url) { delete FETCHING[key]; return; }

        skeleton(container, table);

        fetch(url + '?ids[]=' + encodeURIComponent(id) + '&variant=row' + highlightQuery(highlight), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
        }).then(function (json) {
            var body = json && json.bodies && json.bodies[id];
            if (!body) {
                // 閲覧できない・見つからない記録は bodies から外れる。空のまま閉じた扱いにする。
                container.innerHTML = '';
                container.__llBodyKey = key;
                return;
            }
            insertBody(row, body, highlight);
        }).catch(function () {
            errorBlock(container, table);
        }).finally(function () {
            delete FETCHING[key];
        });
    }

    function fetchBatch(ids) {
        var pending = [];
        var keys = {}; // id -> 取得中の鍵（後始末に使う）
        ids.forEach(function (id) {
            var row = rowOf(id);
            var container = bodyOf(row);
            if (!row || !container) { return; }
            var key = rowKey(row);
            if (container.__llBodyKey && container.__llBodyKey !== key) {
                container.innerHTML = '';
                container.__llBodyKey = null;
            }
            if (container.__llBodyKey === key || BODY_CACHE[key] || FETCHING[key]) { return; }
            pending.push(id);
            keys[id] = key;
            FETCHING[key] = true;
        });
        if (!pending.length) { return; }

        var table = tableOf(rowOf(pending[0]));
        var url = table && table.dataset.llRecordBodiesUrl;
        var highlight = highlightOf(table);
        if (!url) {
            pending.forEach(function (id) { delete FETCHING[keys[id]]; });
            return;
        }

        var q = '?' + pending.map(function (id) { return 'ids[]=' + encodeURIComponent(id); }).join('&') + '&variant=row' + highlightQuery(highlight);
        // まとめ取りは 1 往復ぶん待つので、押した直後に行ごとの骨組みを出す（1 件ずつ開くときと同じ合図）。
        pending.forEach(function (id) {
            var container = bodyOf(rowOf(id));
            if (container) { skeleton(container, table); }
        });
        fetch(url + q, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
        }).then(function (json) {
            var bodies = (json && json.bodies) || {};
            pending.forEach(function (id) {
                var row = rowOf(id);
                var container = bodyOf(row);
                if (!row || !container) { return; }
                var body = bodies[id];
                if (!body) {
                    container.innerHTML = '';
                    container.__llBodyKey = keys[id];
                    return;
                }
                insertBody(row, body, highlightOf(tableOf(row)));
            });
        }).catch(function () {
            pending.forEach(function (id) {
                var container = bodyOf(rowOf(id));
                if (container) { errorBlock(container, table); }
            });
        }).finally(function () {
            pending.forEach(function (id) { delete FETCHING[keys[id]]; });
        });
    }

    window.llFetchRecordBody = function (id) {
        var row = rowOf(id);
        if (row) { fetchBody(row); }
    };

    window.llFetchRecordBodies = function (ids) {
        ids = ids || [];
        // 未取得の ID をまとめて 1 回で取る（50 件ずつ）。
        for (var i = 0; i < ids.length; i += 50) {
            fetchBatch(ids.slice(i, i + 50));
        }
    };

    // 一覧の再描画で行の記録 ID か版が替わったら、読み込み済みの本文を取り直す（§7）。
    document.addEventListener('DOMContentLoaded', function () {
        var shell = document.querySelector('.ll-shell');
        if (!shell || !window.MutationObserver) { return; }
        new MutationObserver(function (mutations) {
            mutations.forEach(function (m) {
                if (m.type !== 'attributes') { return; }
                if (m.attributeName !== 'data-ll-record-version' && m.attributeName !== 'data-ll-record-id') { return; }
                var row = m.target;
                if (!row.dataset || !row.dataset.llRecordId) { return; }
                var container = bodyOf(row);
                if (!container || !container.__llBodyKey) { return; } // まだ読み込んでいない
                fetchBody(row);
            });
        }).observe(shell, { subtree: true, attributes: true, attributeFilter: ['data-ll-record-version', 'data-ll-record-id'] });
    });

    // 読み込み失敗の再試行（イベント委譲。差し込んだ本文の中のボタン）。
    document.addEventListener('click', function (event) {
        var retry = event.target.closest && event.target.closest('[data-ll-body-retry]');
        if (!retry) { return; }
        var row = retry.closest('tr[data-ll-record-id]');
        if (row) { fetchBody(row); }
    });
})();


/**
 * ツールチップ（#514 §5-19）。新一覧（.ll-shell）の .tooltip[data-tip] を、画面に固定した 1 つの要素で出す。
 * CSS の擬似要素は祖先の overflow:hidden（添付セルの高さ制限など）に切られるため、body 直下に置いて切られないようにする。
 * 位置は、tooltip-top / left / right の指定に従い、はみ出すときは反対側へ寄せる。表示は pointer と focus で出し入れする。
 */
(function () {
    var tip = null;
    var current = null;
    var watcher = null;
    var lastPointer = 'mouse';

    function ensure() {
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'll-tip';
            tip.setAttribute('role', 'tooltip');
            tip.hidden = true;
            document.body.appendChild(tip);
        }
        return tip;
    }

    function hide() {
        current = null;
        if (watcher) { clearInterval(watcher); watcher = null; }
        if (tip) { tip.hidden = true; }
    }

    function show(target) {
        var text = target.getAttribute('data-tip');
        if (!text) { hide(); return; }
        current = target;
        // 再描画で出し元の要素が消えたら隠す（消えた要素の mouseout は来ない）。
        if (!watcher) { watcher = setInterval(function () { if (current && !current.isConnected) { hide(); } }, 400); }
        var el = ensure();
        el.textContent = text;
        el.hidden = false;
        var r = target.getBoundingClientRect();
        var w = el.offsetWidth;
        var h = el.offsetHeight;
        var gap = 6;
        var vw = document.documentElement.clientWidth;
        var vh = document.documentElement.clientHeight;
        var cls = target.classList;
        var side = cls.contains('tooltip-top') ? 'top' : cls.contains('tooltip-left') ? 'left' : cls.contains('tooltip-right') ? 'right' : 'bottom';
        var x;
        var y;
        if (side === 'left' || side === 'right') {
            y = r.top + r.height / 2 - h / 2;
            x = side === 'left' ? r.left - w - gap : r.right + gap;
            if (x < 4) { x = r.right + gap; } else if (x + w > vw - 4) { x = r.left - w - gap; }
        } else {
            x = r.left + r.width / 2 - w / 2;
            y = side === 'top' ? r.top - h - gap : r.bottom + gap;
            if (y + h > vh - 4) { y = r.top - h - gap; } else if (y < 4) { y = r.bottom + gap; }
        }
        el.style.left = Math.max(4, Math.min(x, vw - w - 4)) + 'px';
        el.style.top = Math.max(4, Math.min(y, vh - h - 4)) + 'px';
    }

    function targetOf(node) {
        var t = node && node.closest ? node.closest('.ll-shell .tooltip[data-tip]') : null;
        return t;
    }

    // タッチのあとに来る合成の mouseover では出さない（指を離してもボタンの上に残るため）。
    document.addEventListener('pointerdown', function (e) { lastPointer = e.pointerType || 'mouse'; }, true);
    document.addEventListener('mouseover', function (e) {
        if (lastPointer === 'touch') { return; }
        var t = targetOf(e.target);
        if (t && t !== current) { show(t); } else if (!t && current) { hide(); }
    });
    document.addEventListener('focusin', function (e) {
        var t = targetOf(e.target);
        if (t) { show(t); }
    });
    document.addEventListener('focusout', hide);
    document.addEventListener('pointerdown', hide, true);
    window.addEventListener('scroll', hide, true);
    window.addEventListener('resize', hide);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });
})();

/**
 * 記録の本文の節の開閉、目次、開き方、変更箇所の強調（#553 S3、計画 §2.6・§2.7）と、
 * 項目・節・レコードのコピー（S4、計画 §2.5）。
 *
 * 行の展開と読むドロワーが同じ部品（x-ledger-v2.record-body）を使う。状態は本文ごとに閉じる。
 * 節の開き方の「ここだけ」は、スクロールして見えている節（なければ目次の現在地）だけを開く。
 * 開き方を変えるときは、見えている節の見出しの位置を保つ（すべて畳むときだけ先頭へ戻る）。
 * Alpine の `open` は Safari で window.open と衝突するため使わない。`secOpen` を使う。
 */
(function () {
    function copyEsc(text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // 項目のコピー文字列（FormSaveSummary::format()。添付は元のファイル名を改行でつないだもの）。
    function copyValueOf(field) {
        var el = field.querySelector('[data-ll-copy]');

        return el ? (el.getAttribute('data-ll-copy') || '') : '';
    }

    // 項目名。「変更」の札は名前ではないので外す。
    function fieldNameOf(field) {
        var dt = field.querySelector('.ll-rb-field-name');
        if (! dt) { return ''; }
        var name = dt.cloneNode(true);
        var badge = name.querySelector('.ll-rb-chg-badge');
        if (badge) { badge.remove(); }

        return name.textContent.trim();
    }

    function sectionNameOf(section) {
        var el = section.querySelector('.ll-rb-sec-name');

        return el ? el.textContent.trim() : '';
    }

    // 節 1 つぶんの行と表の行。空の項目は本文に出ないので、コピーにも入れない（計画 §2.5）。
    // 読むドロワーの絞り込みで隠れている項目も、見えていないものは写さない。
    function sectionLines(section) {
        var lines = [];
        var rows = [];
        var fields = Array.prototype.slice.call(section.querySelectorAll('[data-ll-field-id]'));

        fields.forEach(function (field) {
            if (field.hidden) { return; }
            // 空の項目は値の欄に「（空）」が入る（FormSaveSummary::format()）。画面の語は写さない。
            if (field.dataset.llFieldEmpty === '1') { return; }
            var value = copyValueOf(field);
            if (value === '') { return; }
            var name = fieldNameOf(field);
            lines.push(value.indexOf('\n') >= 0 ? name + ':\n' + value : name + ': ' + value);
            rows.push('<tr><th style="text-align:left;vertical-align:top">' + copyEsc(name)
                + '</th><td>' + copyEsc(value).replace(/\n/g, '<br>') + '</td></tr>');
        });

        return { name: sectionNameOf(section), lines: lines, rows: rows };
    }

    // プレーンテキスト（節の頭に ■ 節名）と、2 列の HTML の表を 1 回で写す（計画 §2.5）。
    function sectionCopy(section) {
        var parts = sectionLines(section);
        if (! parts.rows.length) { return null; }

        return {
            text: ('■ ' + parts.name + '\n' + parts.lines.join('\n')).trim(),
            html: '<table border="1"><tr><th colspan="2" style="text-align:left">' + copyEsc(parts.name)
                + '</th></tr>' + parts.rows.join('') + '</table>',
        };
    }

    function recordBody(config) {
        return {
            secOpen: (config && config.secOpen ? config.secOpen.slice() : []),
            openMode: 'all',
            // 表示レベル（1 概要、2 詳細、3 全項目）。この値より大きい表示レベルの項目を隠す（#636 S1）。
            level: (config && config.level) || 3,
            hiddenCount: 0,
            // 閉じた区切りの記憶（全画面だけ）。鍵はテナントと台帳の定義ごと（サーバが決める）。
            rememberKey: (config && config.rememberKey) || null,
            sectionNames: (config && config.sectionNames) || [],
            page: !! (config && config.page),
            restoredCount: 0,
            restoredText: '',
            sectionVisible: [],
            sectionCounts: [],
            activeSection: 0,
            tocOpen: false,
            markOn: true,
            wasOpen: {},
            longOpen: {},
            rootEl: null,
            scroller: null,
            onScroll: null,
            onResize: null,
            rafId: 0,
            masonryToken: 0,
            destroyed: false,

            init: function () {
                var self = this;
                self.rootEl = self.$el;
                self.destroyed = false;
                self.scroller = self.rootEl.closest('.ll-m-main')
                    || self.rootEl.closest('[data-ll-readpane-body]')
                    || document.scrollingElement
                    || document.documentElement;
                self.restoreClosed();
                self.$nextTick(function () {
                    self.applyLevel();
                    self.measure();
                    self.trackCurrent();
                    self.setupMasonry();
                    self.emitState();
                });
                if (self.page) {
                    // 帯（llDetailTools）は、本文の状態の変わりを window のイベントで受ける。
                    ['secOpen', 'openMode', 'activeSection', 'level', 'hiddenCount'].forEach(function (key) {
                        self.$watch(key, function () { self.emitState(); });
                    });
                }
                // スクロールごとに節を数え直すと重いので、1 フレームに 1 回へまとめる。
                self.onScroll = function () {
                    if (self.rafId) { return; }
                    self.rafId = window.requestAnimationFrame(function () {
                        self.rafId = 0;
                        self.trackCurrent();
                    });
                };
                self.onResize = function () { self.measure(); self.trackCurrent(); };
                self.scroller.addEventListener('scroll', self.onScroll, { passive: true });
                window.addEventListener('resize', self.onResize);
            },
            destroy: function () {
                this.destroyed = true;
                this.masonryToken += 1;
                var grid = this.rootEl && this.rootEl.__llMasonryGrid;
                if (grid) {
                    grid.destroy();
                    delete this.rootEl.__llMasonryGrid;
                }
                if (this.scroller && this.onScroll) { this.scroller.removeEventListener('scroll', this.onScroll); }
                if (this.onResize) { window.removeEventListener('resize', this.onResize); }
                if (this.rafId) { window.cancelAnimationFrame(this.rafId); this.rafId = 0; }
            },
            // 節のカードを masonry に並べる（#553 S3 への追加指示。@egjs/grid を採用）。
            // 列の上限を 560px にし、1,200px の本文で 3 列（約 381px）。添付の節は data-grid-column="99" で全列を使う。
            // 一覧を開かない利用者へ配らないよう動的 import にし、読むドロワーは 1 列のままにする。
            setupMasonry: function () {
                var self = this;
                // 全画面（page）は CSS の段組みで定義の順に並べる（#636 S1。短い列へ詰める並べ替えは使わない）。
                if (self.rootEl.classList.contains('ll-rb--reader') || self.rootEl.classList.contains('ll-rb--page')) { return; }
                var container = self.rootEl.querySelector('.ll-rb-secs');
                if (! container) { return; }
                // グループ未設定（「その他」1 節）は、幅いっぱいの 1 枚として並べる。masonry は使わない。
                if (container.classList.contains('ll-rb-secs--plain')) { return; }
                var token = ++self.masonryToken;
                import('@egjs/grid').then(function (mod) {
                    if (self.destroyed || token !== self.masonryToken) { return; }
                    var grid = new mod.MasonryGrid(container, {
                        gap: 10,
                        align: 'stretch',
                        maxStretchColumnSize: 560,
                        useTransform: true,
                        useResizeObserver: true,
                        observeChildren: true,
                        resizeDebounce: 80,
                    });
                    // Alpine の反応的 Proxy を通さないよう、要素の独自プロパティに持つ。
                    self.rootEl.__llMasonryGrid = grid;
                    // 行を閉じて開き直すと、入れ物が 0 幅から戻り、egjs が配置し直す。そのたびに Safari は項目の高さを
                    // 数え直し損ねるので、再配置が済むたびに（1 フレームに 1 回）数え直させる。
                    // 表示から外して戻すのは同じフレームの中で終わり、寸法は変わらないので、再配置の連鎖にはならない。
                    var relayoutRaf = 0;
                    grid.on('renderComplete', function () {
                        if (relayoutRaf || self.destroyed) { return; }
                        relayoutRaf = window.requestAnimationFrame(function () {
                            relayoutRaf = 0;
                            if (! self.destroyed) { self.forceRelayout(container); }
                        });
                    });
                    container.classList.add('is-masonry');
                    grid.renderItems();
                    // 最初の配置は動かさない。2 回目以降（節の開閉、添付の展開）だけ transform を animate する。
                    window.requestAnimationFrame(function () {
                        if (! self.destroyed && self.rootEl.__llMasonryGrid === grid) {
                            // Safari 27 は、幅が決まる前の狭い状態で数えた項目の高さを、幅が決まっても数え直さない。
                            // 値は overflow-wrap: anywhere で 1 文字ずつ折れ、項目が 150px 超に伸びたまま、しばらく戻らない。
                            // 配置のあとに 1 回、再レイアウトを強いて数え直させる（実機の診断で、これで 35〜58px に戻る）。
                            self.forceRelayout(container);
                            container.classList.add('is-masonry-ready');
                        }
                    });
                }).catch(function () {
                    // 読み込めなければ CSS のグリッド（1 / 2 / 3 列）のままにする。
                });
            },
            // 節の入れ物を一瞬だけ表示から外して戻し、配下の寸法を数え直させる。読み取りだけで値は変えない。
            forceRelayout: function (container) {
                // 再配置の連鎖を断つ保険。1 秒に 6 回を超えたら数え直さない（通常は開閉ごとに 1〜2 回）。
                var now = window.performance.now();
                if (now - (this.relayoutWindowAt || 0) > 1000) {
                    this.relayoutWindowAt = now;
                    this.relayoutCount = 0;
                }
                if (++this.relayoutCount > 6) { return; }
                // 表示から外すと文書が縮み、ブラウザがスクロール位置を切り詰める。戻したあとで元の位置へ返す。
                var scroller = this.scroller;
                var top = scroller ? scroller.scrollTop : 0;
                var before = container.style.display;
                container.style.display = 'none';
                void container.offsetHeight;
                container.style.display = before;
                void container.offsetHeight;
                if (scroller && scroller.scrollTop !== top) { scroller.scrollTop = top; }
            },
            // 貼り付く記録の見出しの高さを、節の送り先の余白に使う。
            measure: function () {
                var bar = this.rootEl.querySelector('[data-ll-record-bar]');
                if (bar && bar.offsetHeight) {
                    this.rootEl.style.setProperty('--ll-rb-bar-h', bar.offsetHeight + 'px');
                }
            },
            sections: function () {
                return Array.prototype.slice.call(this.rootEl.querySelectorAll('[data-ll-record-section]'));
            },
            // 列見出しの下端。ここより上は、貼り付いた見出しに隠れている。
            stickyTop: function () {
                var table = this.rootEl.closest('.ll-table');
                var thead = table ? table.querySelector('thead') : null;
                return thead ? thead.getBoundingClientRect().bottom : this.scroller.getBoundingClientRect().top;
            },
            visibleTop: function () {
                var bar = this.rootEl.querySelector('[data-ll-record-bar]');
                return Math.max(this.stickyTop(), bar ? bar.getBoundingClientRect().bottom : this.rootEl.getBoundingClientRect().top) + 1;
            },
            trackCurrent: function () {
                var secs = this.sections();
                if (! secs.length) { return; }
                var top = this.visibleTop();
                var current = secs.length - 1;
                for (var i = 0; i < secs.length; i++) {
                    if (secs[i].getBoundingClientRect().bottom > top) {
                        current = i;
                        break;
                    }
                }
                // 変わったときだけ書く（目次の 9 個の束縛を毎フレーム描き直さない）。
                if (this.activeSection !== current) { this.activeSection = current; }
            },
            toggleSection: function (index) {
                this.secOpen[index] = ! this.secOpen[index];
                // 手で開閉したら、開き方のどれでもない状態にする。
                this.openMode = '';
                this.saveClosed();
            },
            // ---- 表示レベル（#636 S1）----
            // 項目の表示レベルが level より大きければ隠す。節の項目数と、隠した数を数え直す。
            setLevel: function (n) {
                n = Number(n);
                if (n !== 1 && n !== 2 && n !== 3) { return; }
                this.level = n;
                this.applyLevel();
                // 履歴と関連レコードのタブへ伝える（Livewire 側。帯が呼ぶ。行の展開では要らない）。
                window.dispatchEvent(new CustomEvent('ll-rb-level', { detail: { level: n } }));
            },
            applyLevel: function () {
                var level = this.level;
                var hidden = 0;
                var counts = [];
                var visible = [];
                this.sections().forEach(function (section, i) {
                    var shown = 0;
                    section.querySelectorAll('[data-ll-field-id]').forEach(function (field) {
                        var fl = Number(field.dataset.llFieldLevel || 3);
                        // 値の無い項目は全項目（3）のときだけ出す。概要と詳細では「隠した」数にも入れない（メモ §3.2、§12.1）。
                        var empty = field.dataset.llFieldEmpty === '1';
                        if (empty && level < 3) { field.hidden = true; return; }
                        var off = fl > level;
                        field.hidden = off;
                        if (off) { hidden += 1; } else { shown += 1; }
                    });
                    var count = section.querySelector('[data-ll-section-count]');
                    if (count) { count.textContent = String(shown); }
                    // 項目が 1 つも残らない節は、見出しごと出さない（目次からも外す）。
                    section.hidden = shown === 0;
                    counts[i] = shown;
                    visible[i] = shown > 0;
                });
                this.hiddenCount = hidden;
                this.sectionCounts = counts;
                this.sectionVisible = visible;
                var grid = this.rootEl && this.rootEl.__llMasonryGrid;
                if (grid && typeof grid.renderItems === 'function') { grid.renderItems(); }
                this.emitState();
            },
            hiddenText: function () {
                var note = this.rootEl && this.rootEl.querySelector('[data-ll-hidden-note]');
                var template = note ? (note.dataset.text || '') : '';
                var count = this.hiddenCount;
                return template.replace(':count', function () { return String(count); });
            },
            // ---- 閉じた区切りの記憶（#636 S1）。区切りの名前で覚え、同じ定義の記録はどれも同じ閉じ方で開く ----
            readClosed: function () {
                if (! this.rememberKey) { return null; }
                try {
                    var raw = window.localStorage.getItem(this.rememberKey);
                    if (! raw) { return null; }
                    var list = JSON.parse(raw);
                    return Array.isArray(list) ? list : null;
                } catch { return null; }
            },
            restoreClosed: function () {
                var closed = this.readClosed();
                if (! closed || ! closed.length) { return; }
                var names = this.sectionNames;
                var count = 0;
                for (var i = 0; i < names.length; i++) {
                    if (closed.indexOf(names[i]) !== -1) { this.secOpen[i] = false; count += 1; }
                }
                if (count) {
                    this.openMode = '';
                    this.restoredCount = count;
                    var note = this.rootEl && this.rootEl.dataset.llRestored;
                    this.restoredText = (note || '').replace(':count', String(count));
                }
            },
            saveClosed: function () {
                if (! this.rememberKey) { return; }
                var closed = [];
                for (var i = 0; i < this.sectionNames.length; i++) {
                    if (! this.secOpen[i]) { closed.push(this.sectionNames[i]); }
                }
                try {
                    if (closed.length) { window.localStorage.setItem(this.rememberKey, JSON.stringify(closed)); }
                    else { window.localStorage.removeItem(this.rememberKey); }
                } catch { /* 覚えられなくても動く */ }
                if (this.restoredCount && ! closed.length) { this.restoredCount = 0; }
            },
            // ---- 帯（llDetailTools）との連絡 ----
            onCommand: function (cmd) {
                if (! cmd) { return; }
                if (cmd.cmd === 'hello') { this.emitState(); }
                else if (cmd.cmd === 'level') { this.level = Number(cmd.value) || this.level; this.applyLevel(); }
                else if (cmd.cmd === 'mode') { this.setMode(cmd.value); }
                else if (cmd.cmd === 'go') { this.goSection(Number(cmd.value)); }
                else if (cmd.cmd === 'copy') { this.copyRecord({ currentTarget: cmd.button || null }); }
            },
            emitState: function () {
                if (! this.page || ! this.rootEl) { return; }
                var self = this;
                var secs = this.sections().map(function (section, i) {
                    return {
                        i: i,
                        name: section.dataset.llSectionName || '',
                        changed: !! section.querySelector('[data-ll-changed]'),
                        count: self.sectionCounts[i] === undefined ? section.querySelectorAll('[data-ll-field-id]').length : self.sectionCounts[i],
                        visible: self.sectionVisible[i] !== false,
                        open: !! self.secOpen[i],
                    };
                });
                window.dispatchEvent(new CustomEvent('ll-rb-state', {
                    detail: { secs: secs, openMode: this.openMode, active: this.activeSection, level: this.level, hidden: this.hiddenCount },
                }));
            },
            setMode: function (mode) {
                var secs = this.sections();
                if (! secs.length) { return; }
                this.trackCurrent();
                var top = this.visibleTop();
                var bottom = this.scroller.getBoundingClientRect().bottom;
                var anchor = null;
                for (var i = 0; i < secs.length; i++) {
                    var rect = secs[i].getBoundingClientRect();
                    if (this.secOpen[i] && rect.bottom > top && rect.top < bottom) { anchor = secs[i]; break; }
                }
                if (! anchor) { anchor = secs[this.activeSection] || null; }
                // 開き方は「すべて開く」と「すべて折りたたむ」の 2 つ（追加指示。「ここだけ」は外した）。
                this.secOpen = secs.map(function () { return mode === 'all'; });
                this.openMode = mode;
                this.saveClosed();
                if (mode === 'all') { this.restoredCount = 0; }
                this.keepAnchor(anchor);
            },
            // x-collapse の 200ms のあいだ、見えている節の見出しの位置を保つ。
            keepAnchor: function (anchor) {
                if (! anchor) { return; }
                var self = this;
                var before = anchor.getBoundingClientRect().top;
                var keep = function () {
                    var delta = anchor.getBoundingClientRect().top - before;
                    if (delta) { self.scroller.scrollTop += delta; }
                };
                var started = performance.now();
                var loop = function () {
                    keep();
                    if (performance.now() - started < 260) { window.requestAnimationFrame(loop); }
                };
                window.requestAnimationFrame(loop);
                window.setTimeout(keep, 260);
            },
            goSection: function (index) {
                // 上の節が畳まれると、送り先の位置が動く。畳み終わるまで待ってから送る（revealField と同じ）。
                var folded = false;
                for (var i = 0; i < this.secOpen.length; i++) {
                    if (i !== index && this.secOpen[i]) { folded = true; break; }
                }
                this.secOpen[index] = true;
                var target = this.sections()[index];
                if (! target) { return; }
                // 畳む側は x-collapse が 200ms 動く（prefers-reduced-motion でも止まらない）。
                // 好みに関わらず、畳むときは待ってから送る。
                var delay = folded ? 220 : 0;
                var self = this;
                window.setTimeout(function () {
                    // 読むドロワーは目次の帯が上端に貼り付くので、その高さの分だけ手前で止める。
                    var bar = self.rootEl.querySelector('[data-ll-readtoc]');
                    if (bar && self.scroller && self.scroller !== document.scrollingElement) {
                        var margin = bar.getBoundingClientRect().height + 8;
                        self.scroller.scrollTop += Math.round(target.getBoundingClientRect().top - self.scroller.getBoundingClientRect().top - margin);
                        return;
                    }
                    target.scrollIntoView({ block: 'start' });
                }, delay);
            },
            // 複数行の開閉（追加指示）。省略した高さから全文の高さへ max-height を動かして広げる。
            // 状態（longOpen）は aria-expanded と is-open の見た目が使う。
            toggleLong: function (event) {
                var btn = event.currentTarget;
                var field = btn && btn.closest ? btn.closest('[data-ll-field-id]') : null;
                var box = field ? field.querySelector('.ll-rb-long') : null;
                if (! box) { return; }
                var id = Number(field.dataset.llFieldId);
                var opening = ! this.longOpen[id];
                var start = box.getBoundingClientRect().height;
                if (opening) { box.__llClampedH = start; }
                var lineHeight = parseFloat(window.getComputedStyle(box).lineHeight) || 20;
                // 閉じたときの高さは、開く前に測った値を使う（6 行の省略は見出しの余白を含むため、
                // 行数から計算した値とは数 px ずれる）。
                var clamped = box.__llClampedH || Math.round(lineHeight * 6);
                this.longOpen[id] = opening;
                this.$nextTick(function () {
                    var target = opening ? box.scrollHeight : clamped;
                    // 閉じるときは、省略（line-clamp）を戻す前に高さを縮める。先に戻すと
                    // 一瞬で 6 行の高さになり、縮む動きが見えない。
                    if (! opening) { box.classList.add('is-closing'); }
                    box.style.transition = 'none';
                    box.style.maxHeight = start + 'px';
                    void box.offsetHeight;
                    box.style.transition = '';
                    box.style.maxHeight = target + 'px';
                    window.setTimeout(function () {
                        box.classList.remove('is-closing');
                        box.style.maxHeight = '';
                    }, 300);
                });
            },
            // ---- コピー（#553 S4、計画 §2.5）----
            // 項目は値だけ、節とレコードは「項目名: 値」を並べ、2 列の表も一緒に写す。
            // 写せたら押したボタンを 2 秒だけチェックに替え、読み上げ用の 1 行を差し替える。
            copyField: function (event) {
                var btn = event.currentTarget;
                var field = btn && btn.closest ? btn.closest('[data-ll-field-id]') : null;
                if (! field || field.dataset.llFieldEmpty === '1') { return; }
                var value = copyValueOf(field);
                if (value === '') { return; }
                this.writeCopy(btn, value, null, this.copyMessage(fieldNameOf(field)));
            },
            copySection: function (event) {
                var btn = event.currentTarget;
                var section = btn && btn.closest ? btn.closest('[data-ll-record-section]') : null;
                if (! section) { return; }
                var copy = sectionCopy(section);
                if (! copy) { return; }
                this.writeCopy(btn, copy.text, copy.html, this.copyMessage(sectionNameOf(section)));
            },
            copyRecord: function (event) {
                var copy = this.recordCopy();
                if (! copy) { return; }
                this.writeCopy(event.currentTarget, copy.text, copy.html, this.copyData('llCopyRecordDone'));
            },
            // レコード全体は、節ごとの見出し行と項目の行を 1 つの表にまとめる（計画 §2.5）。
            recordCopy: function () {
                var texts = [];
                var rows = [];
                this.sections().forEach(function (section) {
                    var parts = sectionLines(section);
                    if (! parts.rows.length) { return; }
                    texts.push('■ ' + parts.name + '\n' + parts.lines.join('\n'));
                    rows.push('<tr><th colspan="2" style="text-align:left">' + copyEsc(parts.name) + '</th></tr>' + parts.rows.join(''));
                });
                if (! texts.length) { return null; }

                return { text: texts.join('\n\n').trim(), html: '<table border="1">' + rows.join('') + '</table>' };
            },
            copyMessage: function (name) {
                var template = (this.rootEl && this.rootEl.dataset.llCopyNamed) || '';

                // 置換の文字列ではなく関数で返す（名前の $& などを置換の記号として扱わせない）。
                return template.replace(':name', function () { return name; });
            },
            copyData: function (key) {
                return (this.rootEl && this.rootEl.dataset[key]) || '';
            },
            writeCopy: function (btn, text, html, message) {
                var self = this;
                var done = function (ok) {
                    self.announceCopy(ok ? message : self.copyData('llCopyFailed'));
                    self.flashCopy(btn, ok);
                };
                if (html) {
                    copyRich(text, html).then(done, function () { done(false); });
                } else {
                    copyText(text).then(done, function () { done(false); });
                }
            },
            flashCopy: function (btn, ok) {
                if (! btn || ! btn.classList) { return; }
                // 2 秒の間に押し直すと前のタイマーが新しい合図を消すので、ボタンごとに 1 本だけ持つ。
                if (btn.__llCopyTimer) { window.clearTimeout(btn.__llCopyTimer); }
                btn.classList.remove('is-done', 'is-failed');
                btn.classList.add(ok ? 'is-done' : 'is-failed');
                btn.__llCopyTimer = window.setTimeout(function () {
                    btn.__llCopyTimer = 0;
                    btn.classList.remove('is-done', 'is-failed');
                }, 2000);
            },
            announceCopy: function (text) {
                if (! text || ! this.rootEl) { return; }
                var live = this.rootEl.querySelector('[data-ll-copy-live]');
                if (! live) { return; }
                // 同じ文言を続けて出すと読み上げられないことがあるので、いったん空にしてから入れ直す。
                live.textContent = '';
                window.setTimeout(function () { live.textContent = text; }, 0);
            },
            // 直近の変更の帯と、読むドロワーの「押した列」から呼ぶ。畳まれていれば開いてから送る。
            revealField: function (fieldId, sectionIndex) {
                var field = this.rootEl.querySelector('[data-ll-field-id="' + fieldId + '"]');
                var section = field ? field.closest('[data-ll-record-section]') : null;
                var index = (sectionIndex === undefined || sectionIndex === null)
                    ? (section ? Number(section.dataset.llSectionIndex) : null)
                    : Number(sectionIndex);
                var opened = false;
                if (index !== null && ! this.secOpen[index]) {
                    this.secOpen[index] = true;
                    this.openMode = '';
                    opened = true;
                }
                if (! field) { return; }
                // 節を開くときは x-collapse の 200ms を待つ（prefers-reduced-motion でも止まらない）。
                var delay = opened ? 220 : 0;
                window.setTimeout(function () {
                    field.scrollIntoView({ block: 'start' });
                    field.classList.remove('ll-rb-flash');
                    void field.offsetWidth;
                    field.classList.add('ll-rb-flash');
                }, delay);
            },
        };
    }

    // 記録の詳細の道具の帯（#636 S1）。本文（llRecordBody の page）と window のイベントでやり取りする。
    // 道具が効くタブは、ここの表で決める（メモ §11.1）。効かないタブでは押せなくし、理由を 1 行で言う。
    var TOOL_TABS = {
        level: ['details', 'history', 'related'],
        toc: ['details'],
        open: ['details'],
        copy: ['details'],
    };

    function detailTools(config) {
        return {
            level: (config && config.level) || 3,
            openMode: 'all',
            active: 0,
            secs: (config && config.secs) || [],
            hidden: 0,
            tab: 'details',
            tocOpen: false,
            whyOpen: false,
            copied: false,
            copyTimer: 0,
            why: (config && config.why) || {},

            init: function () {
                var self = this;
                // 本文が先に描かれて状態を出し終えていても、聞き直す。
                self.$nextTick(function () { self.send({ cmd: 'hello' }); });
            },
            send: function (detail) {
                window.dispatchEvent(new CustomEvent('ll-rb-cmd', { detail: detail }));
            },
            onState: function (d) {
                if (! d) { return; }
                this.secs = d.secs || this.secs;
                this.openMode = d.openMode;
                this.active = d.active;
                this.level = d.level;
                this.hidden = d.hidden;
            },
            ok: function (tool) {
                return (TOOL_TABS[tool] || []).indexOf(this.tab) !== -1;
            },
            // 帯の道具が 1 つでも効かないタブでだけ、理由を出す（基本情報では空）。
            caption: function () {
                if (this.ok('toc')) { return ''; }
                return this.ok('level') ? (this.why.partial || '') : (this.why.all || '');
            },
            visibleSecs: function () {
                return this.secs.filter(function (s) { return s.visible; });
            },
            short: function (name) {
                var cut = String(name).split('（')[0].trim();
                return cut === '' ? name : cut;
            },
            setLevel: function (n) {
                if (! this.ok('level')) { return; }
                this.level = n;
                this.send({ cmd: 'level', value: n });
                // 履歴と関連レコードのタブは Livewire 側が絞る。Show が各部品へ伝える。
                if (this.$wire && typeof this.$wire.setDisplayLevel === 'function') {
                    this.$wire.setDisplayLevel(n);
                }
            },
            setMode: function (mode) {
                if (! this.ok('open')) { return; }
                this.send({ cmd: 'mode', value: mode });
            },
            go: function (i) {
                this.tocOpen = false;
                this.send({ cmd: 'go', value: i });
            },
            copy: function (event) {
                if (! this.ok('copy')) { return; }
                var self = this;
                this.send({ cmd: 'copy', button: event.currentTarget });
                this.copied = true;
                window.clearTimeout(this.copyTimer);
                this.copyTimer = window.setTimeout(function () { self.copied = false; }, 2000);
            },
        };
    }

    function registerRecordBody() {
        if (! window.Alpine || typeof window.Alpine.data !== 'function') { return; }
        window.Alpine.data('llRecordBody', recordBody);
        window.Alpine.data('llDetailTools', detailTools);
    }

    // カード（狭い幅・タッチ端末の一覧）の項目コピー（追加指示）。本文と同じ書式の値を写し、
    // 押したボタンを 2 秒だけチェックに替える。
    function registerCardCopy() {
        if (! window.Alpine || typeof window.Alpine.data !== 'function') { return; }
        window.Alpine.data('llCardCopy', function () {
            return {
                copyField: function (event) {
                    var btn = event.currentTarget;
                    var field = btn && btn.closest ? btn.closest('[data-ll-card-copy]') : null;
                    var value = field ? (field.getAttribute('data-ll-card-copy') || '') : '';
                    if (! value) { return; }
                    var root = this.$el;
                    var name = field.getAttribute('data-ll-card-name') || '';
                    var done = function (ok) {
                        var live = root.querySelector('[data-ll-copy-live]');
                        var template = root.getAttribute('data-ll-copy-named') || '';
                        var message = ok
                            ? template.replace(':name', function () { return name; })
                            : (root.getAttribute('data-ll-copy-failed') || '');
                        if (live) {
                            live.textContent = '';
                            window.setTimeout(function () { live.textContent = message; }, 0);
                        }
                        if (btn.__llCopyTimer) { window.clearTimeout(btn.__llCopyTimer); }
                        btn.classList.remove('is-done', 'is-failed');
                        btn.classList.add(ok ? 'is-done' : 'is-failed');
                        btn.__llCopyTimer = window.setTimeout(function () {
                            btn.__llCopyTimer = 0;
                            btn.classList.remove('is-done', 'is-failed');
                        }, 2000);
                    };
                    copyText(value).then(done, function () { done(false); });
                },
            };
        });
    }

    if (window.Alpine) {
        registerRecordBody();
        registerCardCopy();
    } else {
        document.addEventListener('alpine:init', function () {
            registerRecordBody();
            registerCardCopy();
        });
    }
})();
