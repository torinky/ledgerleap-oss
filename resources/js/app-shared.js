import './bootstrap';
import { clearUserDrafts } from './ledgerFormLocalDraft.js';
import { registerLayerStack } from './layerStack.js';
import { registerSheetForm } from './sheetForm.js';

import '@fortawesome/fontawesome-free/css/all.min.css';
import { Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
import flatpickr from 'flatpickr';
import 'flatpickr/dist/l10n/ja.js';
import 'flatpickr/dist/flatpickr.min.css';

globalThis.flatpickr ??= flatpickr;
flatpickr.localize(flatpickr.l10ns.ja);

// Vite dev では CSS が localhost:5173 (ページオリジンと別) から配信され、
// flatpickr の getDocumentStyleSheet() が `sheet.cssRules` アクセス時に
// SecurityError を投げて datepicker の初期化を中断する (Safari は init 時に必ず
// positionCalendar() を呼ぶため常に失敗する)。cross-origin シートの cssRules を
// null に丸めて例外を飲み込むことで、same-origin シートの発見を可能にする。
try {
    const desc = Object.getOwnPropertyDescriptor(CSSStyleSheet.prototype, 'cssRules');
    if (desc?.configurable && desc.get) {
        const getter = desc.get;
        Object.defineProperty(CSSStyleSheet.prototype, 'cssRules', {
            get() {
                try {
                    return getter.call(this);
                } catch {
                    return null;
                }
            },
            configurable: true,
        });
    }
} catch {
    // パッチが適用できない環境では従来動作にフォールバックする
}

// MaryUI datepicker の表示月数を画面幅で切り替える。:config に
// responsiveMonths: {mobile, desktop} を指定したインスタンスのみ対象。
// flatpickr の set('showMonths', n) は buildMonths / setCalendarWidth /
// buildWeekdays を再実行するため、カレンダーを再構築して動的に切り替わる。
const applyResponsiveDatepickerMonths = () => {
    const mq = window.matchMedia('(max-width: 767px)');

    const monthsFor = (fp) => {
        const setting = fp.config.responsiveMonths;
        if (!setting) {
            return null;
        }
        return mq.matches ? (setting.mobile ?? 1) : (setting.desktop ?? setting.mobile ?? 1);
    };

    const patch = (fp) => {
        const months = monthsFor(fp);
        if (months !== null && fp.config.showMonths !== months) {
            fp.calendarContainer?.classList.toggle('multiMonth', months > 1);
            fp.set('showMonths', months);
            if (months === 1) {
                // setCalendarWidth() は showMonths === 1 のとき早期 return するため、
                // 3ヶ月表示時に設定された inline width が残る。CSS 既定幅へ戻す。
                fp.calendarContainer?.style.removeProperty('width');
                if (fp.daysContainer) {
                    fp.daysContainer.style.removeProperty('width');
                }
            }
        }
    };

    const scan = () => {
        document.querySelectorAll('input').forEach((input) => {
            const fp = input._flatpickr;
            if (fp?.config?.responsiveMonths && !fp.__responsiveMonths) {
                fp.__responsiveMonths = true;
                patch(fp);
            }
        });
    };

    if (mq.addEventListener) {
        mq.addEventListener('change', () => {
            document.querySelectorAll('input').forEach((input) => {
                const fp = input._flatpickr;
                if (fp?.__responsiveMonths) {
                    patch(fp);
                }
            });
        });
    }

    // 初回スキャン + 後から生成されるインスタンスを補足する。
    // flatpickr は setup() 時に .flatpickr-calendar を DOM へ追加するため、
    // その追加を MutationObserver で捕捉してスキャンする。
    scan();
    new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            for (const node of mutation.addedNodes) {
                if (
                    node.nodeType === 1 &&
                    (node.classList?.contains('flatpickr-calendar') || node.querySelector?.('.flatpickr-calendar'))
                ) {
                    scan();
                    return;
                }
            }
        }
    }).observe(document.documentElement, { childList: true, subtree: true });
};

applyResponsiveDatepickerMonths();

import expandableContent from './components/expandable-content.js';
import ledgerInitOverlay from './components/ledger-init-overlay.js';
import confidentialityScrollTracker from './components/confidentiality-scroll-tracker.js';
import ledgerSearchSuggest from './components/ledger-search-suggest.js';
import fileInspectorPreview from './components/file-inspector-preview.js';
import fileInspectorContentTab from './components/file-inspector-content-tab.js';
import folderTreeFilter from './components/folder-tree-filter.js';
import ledgerV2FolderTree from './components/ledger-v2-folder-tree.js';
import './nav-group-state.js';
// サイドシートの入れ物の純関数（背面の inert、リンクの判定。#530 F8 S4）。Alpine が x-init を評価する前に定義しておく。
import './ledgerFormSheet.js';

globalThis.expandableContent ??= expandableContent;
globalThis.ledgerInitOverlay ??= ledgerInitOverlay;
globalThis.confidentialityScrollTracker ??= confidentialityScrollTracker;
globalThis.ledgerSearchSuggest ??= ledgerSearchSuggest;
globalThis.fileInspectorPreview ??= fileInspectorPreview;
globalThis.fileInspectorContentTab ??= fileInspectorContentTab;
globalThis.folderTreeFilter ??= folderTreeFilter;
globalThis.ledgerV2FolderTree ??= ledgerV2FolderTree;

const alpineRegistrations = globalThis.__ledgerLeapAlpineRegistrations ??= {
    expandableContent: false,
    ledgerInitOverlay: false,
    confidentialityScrollTracker: false,
    ledgerSearchSuggest: false,
    fileInspectorPreview: false,
    fileInspectorContentTab: false,
    folderTreeFilter: false,
    ledgerV2FolderTree: false,
    layerStack: false,
    sheetForm: false,
};

const registerAlpineData = (alpine) => {
    if (!alpineRegistrations.expandableContent) {
        alpine.data('expandableContent', expandableContent);
        alpineRegistrations.expandableContent = true;
    }

    if (!alpineRegistrations.ledgerInitOverlay) {
        alpine.data('ledgerInitOverlay', ledgerInitOverlay);
        alpineRegistrations.ledgerInitOverlay = true;
    }

    if (!alpineRegistrations.confidentialityScrollTracker) {
        alpine.data('confidentialityScrollTracker', confidentialityScrollTracker);
        alpineRegistrations.confidentialityScrollTracker = true;
    }

    if (!alpineRegistrations.ledgerSearchSuggest) {
        alpine.data('ledgerSearchSuggest', ledgerSearchSuggest);
        alpineRegistrations.ledgerSearchSuggest = true;
    }

    if (!alpineRegistrations.fileInspectorPreview) {
        alpine.data('fileInspectorPreview', fileInspectorPreview);
        alpineRegistrations.fileInspectorPreview = true;
    }

    if (!alpineRegistrations.fileInspectorContentTab) {
        alpine.data('fileInspectorContentTab', fileInspectorContentTab);
        alpineRegistrations.fileInspectorContentTab = true;
    }

    if (!alpineRegistrations.folderTreeFilter) {
        alpine.data('folderTreeFilter', folderTreeFilter);
        alpineRegistrations.folderTreeFilter = true;
    }

    if (!alpineRegistrations.ledgerV2FolderTree) {
        alpine.data('ledgerV2FolderTree', ledgerV2FolderTree);
        alpineRegistrations.ledgerV2FolderTree = true;
    }

    // 重なる層の Esc を最前面だけが受ける（収束点検 K2）。
    if (!alpineRegistrations.layerStack) {
        registerLayerStack(alpine);
        alpineRegistrations.layerStack = true;
    }

    // 作成のダイアログとフォルダーのシートの Esc、メニューボタンの作法（X13 の N2、D3）。
    if (!alpineRegistrations.sheetForm) {
        registerSheetForm(alpine);
        alpineRegistrations.sheetForm = true;
    }
};

const bootAlpineIntegrations = () => {
    // Alpine のプラグインをここで登録する必要はない。
    // Livewire v4 の dist/livewire.esm が自身で `directive("intersect", ...)` を
    // 登録しており（`collapse` `mask` も同様）、`#[Lazy]` が使う `x-intersect` は
    // 追加登録なしで動く。
    // 参考: https://github.com/livewire/livewire/discussions/5986
    // 「All Alpine plugins are now included by default, meaning you can remove all imports」
    registerAlpineData(Alpine);

    if (!globalThis.Alpine) {
        globalThis.Alpine = Alpine;
    }
};

bootAlpineIntegrations();

// ログアウトで、その利用者のフォームの下書きを端末から消す（共有の端末で他人に見せない。#527 の段階 5、計画 §5.8）。
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.llLogout !== undefined) {
        try { clearUserDrafts(window.localStorage, form.dataset.llUserId); } catch { /* 消せなくてもログアウトは止めない */ }
    }
});
