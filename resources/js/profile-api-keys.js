/**
 * プロフィール v2 の API キーの節（#672）。
 *
 * 発行した値は、サーバーの戻り値からこの部品の変数だけに入れ、ダイアログを閉じたら消す。
 * Livewire の公開プロパティ（snapshot）、sessionStorage、URL には入れない。
 */
import { copyText } from './lib/clipboard.js';

function apiKeys(config) {
    return {
        issuing: false,
        busy: false,
        form: { name: '', ability: config.ability, days: config.days },
        errors: {},
        issuedOpen: false,
        issuedName: '',
        value: '',
        copied: false,
        copyFailed: false,
        confirming: false,
        place: 'http',
        spaces: config.spaces,
        space: config.space,
        spaceCopied: false,
        stopping: null,

        openIssue() {
            this.form = { name: '', ability: config.ability, days: config.days };
            this.errors = {};
            this.issuing = true;
        },

        async submit() {
            if (this.busy) { return; }
            this.busy = true;
            this.errors = {};
            try {
                const result = await this.$wire.issue(this.form.name, this.form.ability, Number(this.form.days));
                if (! result || ! result.value) {
                    this.errors = (result && result.errors) || { form: config.failed };
                    if (this.errors.name) { this.$refs.name.focus(); }

                    return;
                }
                this.issuedName = result.name;
                this.value = result.value;
                this.copied = this.copyFailed = this.confirming = this.spaceCopied = false;
                this.place = 'http';
                this.issuing = false;
                this.issuedOpen = true;
                // issue() は描き直さない。応答の値を画面の属性（wire:effects）に残さないため、一覧は別の問い合わせで更新する。
                this.$wire.$refresh();
            } catch (_e) {
                this.errors = { form: config.failed };
            } finally {
                this.busy = false;
            }
        },

        async copyValue() {
            this.copied = await this.copyInDialog(this.value);
            this.copyFailed = ! this.copied;
            if (this.copied) { this.confirming = false; }
        },

        async copySpace() {
            this.spaceCopied = await this.copyInDialog(this.space);
        },

        // 安全でない接続の控え（execCommand）は body の textarea を選ぶが、開いた <dialog> の外は選べない。
        // そのときは、画面に出ている値そのものを選んで写す。
        async copyInDialog(text) {
            if (await copyText(text) && window.isSecureContext) { return true; }
            const source = [...this.$root.querySelectorAll('[data-ll-copy-source]')].find((el) => el.textContent === text);
            if (! source) { return false; }
            const range = document.createRange();
            range.selectNodeContents(source);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            try { return document.execCommand('copy'); } catch (_e) { return false; }
        },

        closeIssued() {
            if (! this.copied && ! this.confirming) {
                this.confirming = true;

                return;
            }
            this.forget();
        },

        // Esc を続けて押すと、ブラウザは確認を通さずに閉じる。値を失わないよう、開き直して確認を出す。
        reopenOrForget(dialog) {
            if (this.issuedOpen && ! this.copied && ! this.confirming) {
                this.confirming = true;
                dialog.showModal();

                return;
            }
            this.forget();
        },

        forget() {
            this.issuedOpen = false;
            this.confirming = false;
            this.value = '';
            this.issuedName = '';
        },

        async confirmStop() {
            if (this.busy || ! this.stopping) { return; }
            this.busy = true;
            try {
                await this.$wire.stop(this.stopping.id);
                this.stopping = null;
            } finally {
                this.busy = false;
            }
        },
    };
}

/** 手順の文書の、URL と ID のコピー。 */
function apiKeyCopy() {
    return {
        done: '',
        async copy(text) { this.done = (await copyText(text)) ? text : ''; },
    };
}

function register() {
    window.Alpine.data('llApiKeys', apiKeys);
    window.Alpine.data('llApiKeyCopy', apiKeyCopy);
}

if (window.Alpine && typeof window.Alpine.data === 'function') {
    register();
} else {
    document.addEventListener('alpine:init', register);
}
