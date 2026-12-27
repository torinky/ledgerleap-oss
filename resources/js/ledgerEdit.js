console.log('[ledgerEdit] script loaded, timestamp:', Date.now());

// const $ = require("jquery");
// require('select2');


// import * as FilePond from 'filepond';
import FilePondPluginImagePreview from 'filepond-plugin-image-preview'
import FilePondPluginFilePoster from 'filepond-plugin-file-poster';
import FilePondPluginFileValidateSize from 'filepond-plugin-file-validate-size'
import FilePondPluginFileValidateType from 'filepond-plugin-file-validate-type'
import ja_ja from 'filepond/locale/ja-ja.js'
// 台帳フォーム v2 の添付（FilePond の外に一覧を描く。#526 F5）
import './ledgerFormFiles.js'
// 台帳フォーム v2 のモバイル: キーボードの有無の判定（#526）
import './ledgerFormKeyboard.js'
// 台帳フォーム v2: 日付カレンダーの月数の判定（#531 F9 S2）
import './ledgerFormDate.js'
// 台帳フォーム v2: 閉じる操作の判定（#530 F8 S1）
import './ledgerFormLeave.js'
// 台帳フォーム v2: 「⋯」のシートを戻る操作で閉じる（#532 F10）
import './ledgerFormMoreBack.js'
// 台帳フォーム v2: マークダウンの編集欄で Tab が欄に閉じ込めない（#532 F10）
import './ledgerFormMarkdownTab.js'
// 台帳フォーム v2: 別タブで保存したことを一覧へ知らせる（#530 F8 S3）
import './ledgerStoredChannel.js'
// 台帳フォーム v2 のローカル下書き（#527 の段階 5）
import './ledgerFormLocalDraft.js'
// 台帳フォーム v2 の参考画像ビューア（#529 F7 の S3）
import './ledgerFormReference.js'
import { markHtml, matchesAll, splitWords } from './choiceMark.js'


import * as FilePond from 'filepond'
import flatpickr from "flatpickr"
import "flatpickr/dist/l10n/ja.js";

import EasyMDE from 'easymde';

window.FilePondPluginImagePreview = FilePondPluginImagePreview

window.FilePondPluginFilePoster = FilePondPluginFilePoster

window.FilePondPluginFileValidateSize = FilePondPluginFileValidateSize

window.FilePondPluginFileValidateType = FilePondPluginFileValidateType

FilePond.registerPlugin(FilePondPluginImagePreview)
FilePond.registerPlugin(FilePondPluginFilePoster)
FilePond.registerPlugin(FilePondPluginFileValidateSize)
FilePond.registerPlugin(FilePondPluginFileValidateType)
FilePond.setOptions(ja_ja)
window.FilePond = FilePond

window.flatpickr = flatpickr
window.flatpickr.localize(flatpickr.l10ns.ja);



window.EasyMDE = EasyMDE;
console.log('[ledgerEdit] EasyMDE assigned to window');

// エラーバッジ用のAlpineデータ登録 (Issue #17)
window.groupErrorBadge = function () {
    return {
        errorCount: 0,

        init() {
            // Livewireプロパティの errorsByGroup が存在する場合のみ有効化
            if (typeof this.$wire === 'undefined' || this.$wire.errorsByGroup === undefined) {
                return;
            }

            const groupName = this.$root.dataset.groupName;
            if (!groupName) return;

            // 初期値の同期
            this.errorCount = this.$wire.errorsByGroup[groupName] || 0;

            // Livewireプロパティの変更を監視してエラー数をリアルタイム更新
            this.$watch('$wire.errorsByGroup', (value) => {
                if (value) {
                    this.errorCount = value[groupName] || 0;
                }
            });
        }
    };
};

function registerGroupErrorBadge() {
    if (window.Alpine && !window.Alpine.data('groupErrorBadge')) {
        window.Alpine.data('groupErrorBadge', window.groupErrorBadge);
        console.log('[ledgerEdit] groupErrorBadge registered via Alpine.data()');
    }
}

if (window.Alpine) {
    registerGroupErrorBadge();
} else {
    console.log('[ledgerEdit] Alpine not ready, waiting for alpine:init');
    document.addEventListener('alpine:init', registerGroupErrorBadge);
}

/*
$(document).ready(function () {
    $('.js-attachSelect2Tag').select2({
        tags: true
    });
});
*/

// エラー箇所への自動スクロール機能 (Issue #20, #23)
window.validationErrorNavigator = function () {
    return {
        errorFields: [],
        currentIndex: -1,

        init() {
            // window に付けるリスナーは、フォームを閉じても残る。ドロワーで開き直すたびに古い部品が前後の移動を奪い合うので、
            // 付ける前に前の部品のリスナーを外す（#526 F5）。
            window.__llErrorNavHandlers?.off();
            const onScroll = (event) => this.scrollToField(event.detail.field);
            const onNavigate = (event) => this.navigate(event.detail.direction);
            window.addEventListener('scroll-to-error', onScroll);
            window.addEventListener('navigate-error', onNavigate);
            this._llErrorNav = window.__llErrorNavHandlers = {
                off() {
                    window.removeEventListener('scroll-to-error', onScroll);
                    window.removeEventListener('navigate-error', onNavigate);
                    if (window.__llErrorNavHandlers === this) { window.__llErrorNavHandlers = null; }
                },
            };
        },

        destroy() {
            // 後から開いた部品のリスナーを外さない。
            if (this._llErrorNav && window.__llErrorNavHandlers === this._llErrorNav) { this._llErrorNav.off(); }
        },

        updateErrorList() {
            // 画面上のエラーハイライトがある要素を取得してソート（上から順）
            const elements = Array.from(document.querySelectorAll('.validation-error-highlight'))
                .map(el => {
                    const fieldWrapper = el.closest('[id^="field-content-"]');
                    if (!fieldWrapper) return null;
                    return {
                        id: fieldWrapper.id,
                        top: fieldWrapper.getBoundingClientRect().top + window.scrollY
                    };
                })
                .filter(e => e !== null)
                .sort((a, b) => a.top - b.top);

            this.errorFields = elements.map(e => e.id);
        },

        async scrollToField(fieldName) {
            if (!fieldName) return;
            let elementId = fieldName.replace('.', '-');
            let targetId = `field-${elementId}`;
            let element = document.getElementById(targetId);

            // 複数値の項目の誤り（content.5.0 のように、末尾に添字が付くキー）は、項目全体（content.5）へ移る。
            if (!element && /\.\d+$/.test(fieldName)) {
                elementId = fieldName.replace(/\.\d+$/, '').replace('.', '-');
                targetId = `field-${elementId}`;
                element = document.getElementById(targetId);
            }

            if (element) {
                // 親グループ（collapse）が閉じている場合は展開する (Issue #20)
                const groupElement = element.closest('.collapse');
                if (groupElement && this.$wire) {
                    const groupName = groupElement.dataset.groupName;
                    if (groupName && this.$wire.collapsedStates[groupName] === true) {
                        // Livewireメソッドを呼び出して展開（false = 非折りたたみ = 展開）
                        await this.$wire.toggleGroup(groupName, false);
                        // DOMの更新を待機
                        await this.$nextTick();
                        // 再度要素を取得（Livewire re-render対策）
                        element = document.getElementById(targetId);
                    }
                }

                // 新しいフォーム（#526 F5）は区切りを x-show で開閉する。ホストが openSecOf を持っていれば、閉じた区切りを開いてから移る。
                const llField = element.getAttribute('data-ll-field');
                if (llField !== null && typeof this.openSecOf === 'function') {
                    this.openSecOf(llField);
                }

                if (element) {
                    // レイアウトが安定するのを少し待ってからスクロール
                    setTimeout(() => {
                        element.scrollIntoView({
                            behavior: 'smooth',
                            block: 'center'
                        });

                        element.classList.add('field-arrival-highlight');
                        setTimeout(() => {
                            element.classList.remove('field-arrival-highlight');
                        }, 1500);
                    }, 50);
                }

                // 現在のインデックスを更新
                this.updateErrorList();
                this.currentIndex = this.errorFields.indexOf(targetId);
            }
        },

        async navigate(direction) {
            this.updateErrorList();
            if (this.errorFields.length === 0) return;

            if (direction === 'next') {
                this.currentIndex = (this.currentIndex + 1) % this.errorFields.length;
            } else if (direction === 'prev') {
                this.currentIndex = (this.currentIndex - 1 + this.errorFields.length) % this.errorFields.length;
            }

            const targetId = this.errorFields[this.currentIndex];
            let element = document.getElementById(targetId);
            if (element) {
                // 親グループ（collapse）が閉じている場合は展開する (Issue #23)
                const groupElement = element.closest('.collapse');
                if (groupElement && this.$wire) {
                    const groupName = groupElement.dataset.groupName;
                    if (groupName && this.$wire.collapsedStates[groupName] === true) {
                        await this.$wire.toggleGroup(groupName, false);
                        await this.$nextTick();
                        // 再度要素を取得
                        element = document.getElementById(targetId);
                    }
                }

                if (element) {
                    // 新しいフォーム（#526 F5）は区切りを x-show で開閉する。ホストが openSecOf を持っていれば、閉じた区切りを開いてから移る。
                    const llField = element.getAttribute('data-ll-field');
                    if (llField !== null && typeof this.openSecOf === 'function') {
                        this.openSecOf(llField);
                    }

                    setTimeout(() => {
                        element.scrollIntoView({
                            behavior: 'smooth',
                            block: 'center'
                        });

                        element.classList.add('field-arrival-highlight');
                        setTimeout(() => {
                            element.classList.remove('field-arrival-highlight');
                        }, 1500);
                    }, 50);
                }
            }
        }
    };
};

function registerValidationErrorNavigator() {
    if (window.Alpine && !window.Alpine.data('validationErrorNavigator')) {
        window.Alpine.data('validationErrorNavigator', window.validationErrorNavigator);
        console.log('[ledgerEdit] validationErrorNavigator registered via Alpine.data()');
    }
}

if (window.Alpine) {
    registerValidationErrorNavigator();
} else {
    console.log('[ledgerEdit] Alpine not ready for validationErrorNavigator, waiting for alpine:init');
    document.addEventListener('alpine:init', registerValidationErrorNavigator);
}

/**
 * 検索つきの選択（台帳フォームの新しい画面、livewire/ledger/v2/partials/choice.blade.php）。
 * 候補は定義の配列で数が少ないので、画面の中だけで絞る（サーバへ往復しない）。値は $wire.content[id] に持つ。
 * 空白で区切った語をすべて含む候補だけを出す。全角、半角、大文字小文字は区別しない。
 */
window.llChoice = function (cfg) {
    return {
        opts: cfg.options,
        // 選択肢の説明と、廃止した選択肢の表示名（#566）。無ければ何も出さない
        desc: cfg.desc ?? {},
        retired: cfg.retired ?? [],
        multi: cfg.multi,
        required: cfg.required,
        id: cfg.id,
        q: '',
        open: false,
        hl: 0,
        get cur() {
            const v = this.$wire.content[this.id];
            return this.multi ? (Array.isArray(v) ? v : []) : (v ? [v] : []);
        },
        get words() { return splitWords(this.q); },
        get shown() { return this.opts.filter((o) => matchesAll(o, this.words)); },
        has(o) { return this.cur.includes(o); },
        pick(o) {
            if (this.multi) {
                const c = [...this.cur];
                const i = c.indexOf(o);
                if (i >= 0) { c.splice(i, 1); } else { c.push(o); }
                this.$wire.set(`content.${this.id}`, c);
            } else {
                this.$wire.set(`content.${this.id}`, this.has(o) && !this.required ? '' : o);
                this.open = false;
                this.q = '';
            }
        },
        clearAll() { this.$wire.set(`content.${this.id}`, this.multi ? [] : ''); },
        // 一致した語を強調する。位置は元の文字列で求め、区間ごとにエスケープする（choiceMark.js）。
        mark(o) { return markHtml(o, this.words); },
        move(d) {
            const n = this.shown.length;
            if (n) { this.hl = (this.hl + d + n) % n; this.open = true; }
        },
    };
};

/**
 * マークダウンの編集欄（EasyMDE）のツールバーの説明（title）を日本語にする。
 * EasyMDE は、組み込みの道具の説明を英語で持ち、設定では差し替えられないため、描かれたあとに置き換える。
 * 道具のクラス名（heading-smaller、bold など）から引く。ツールバーは、台帳フォームの新しい画面だけに出る。
 */
(function () {
    const titles = {
        'heading': '見出し', 'heading-smaller': '見出し', 'heading-bigger': '大きい見出し',
        'bold': '太字', 'italic': '斜体', 'strikethrough': '取り消し線', 'code': 'コード', 'quote': '引用',
        'unordered-list': '箇条書き', 'ordered-list': '番号つきの箇条書き', 'horizontal-rule': '区切り線',
        'link': 'リンク', 'upload-image': '画像を添付', 'image': '画像', 'preview': 'プレビュー',
        'side-by-side': '2 画面で表示', 'fullscreen': '全画面', 'guide': '書き方の案内', 'undo': '元に戻す', 'redo': 'やり直す',
        'fa-table': '表',
    };
    const apply = (root) => {
        root.querySelectorAll('.editor-toolbar button').forEach((b) => {
            const cls = [...b.classList].find((c) => titles[c]);
            if (cls) { b.title = titles[cls]; b.setAttribute('aria-label', titles[cls]); }
            else if (b.querySelector('.fa-table') || b.className.includes('fa-table')) { b.title = titles['fa-table']; b.setAttribute('aria-label', titles['fa-table']); }
        });
    };
    const start = () => {
        apply(document);
        new MutationObserver((muts) => {
            muts.forEach((m) => m.addedNodes.forEach((n) => { if (n.nodeType === 1) { apply(n.matches?.('.editor-toolbar') ? n.parentElement : n); } }));
        }).observe(document.body, { childList: true, subtree: true });
    };
    if (document.body) { start(); } else { document.addEventListener('DOMContentLoaded', start); }
})();
