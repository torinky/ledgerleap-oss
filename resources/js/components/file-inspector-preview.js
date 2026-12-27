// Blade は `{ previewUrl }` を渡すが、画像 URL は Blade 側の src が持つため本体では読まない。
const fileInspectorPreview = (_config) => {
    return {
        imgLoaded: true,
        showSpinner: false,
        spinnerTimer: null,
        _observer: null,

        init() {
            const img = this.$el.querySelector('img');
            if (img && !img.complete) {
                this.imgLoaded = false;
                this._startSpinnerTimer();
            }

            // src が変化したとき（ファイル切替時）に再ローディング制御
            if (img) {
                this._observer = new MutationObserver(() => {
                    if (!img.complete) {
                        this.imgLoaded = false;
                        this._startSpinnerTimer();
                    }
                });
                this._observer.observe(img, { attributes: true, attributeFilter: ['src'] });
            }
        },

        _startSpinnerTimer() {
            if (this.spinnerTimer) clearTimeout(this.spinnerTimer);
            this.spinnerTimer = setTimeout(() => {
                if (!this.imgLoaded) {
                    this.showSpinner = true;
                }
            }, 200);
        },

        markLoaded() {
            if (this.spinnerTimer) clearTimeout(this.spinnerTimer);
            this.imgLoaded = true;
            this.showSpinner = false;
        },

        destroy() {
            if (this.spinnerTimer) clearTimeout(this.spinnerTimer);
            if (this._observer) this._observer.disconnect();
        },
    };
};

export default fileInspectorPreview;
