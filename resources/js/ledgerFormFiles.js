// 台帳フォーム v2 の添付（#526 F5、モック v1.4）。
// FilePond は「落とす、選ぶ、アップロードする」だけを担い、一覧は FilePond の外に Alpine で描く。
// 一覧の元は、サーバから渡す保存済みの行（rows）と、FilePond のイベントで増える今回の追加（added）。
// 状態（待ち、処理中、失敗）は、サーバの処理の状態を一定の間隔で取り直して追う。

const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic'];

/** 先頭に出す順。失敗、アップロード中、処理中や待ち、今回の追加、保存済みの順。 */
const PRIORITY = (item) => {
    if (item.failed || item.group === 'err') return 0;
    if (item.pct !== null) return 1;
    if (item.group === 'busy' || item.group === 'wait') return 2;
    return item.isNew ? 3 : 4;
};

/** 大きさの表記。モックと同じく単位は詰める（4.9MB、365B）。 */
const formatSize = (bytes) => {
    if (!bytes) return '';
    const units = ['B', 'KB', 'MB', 'GB'];
    let n = bytes; let u = 0;
    while (n >= 1024 && u < units.length - 1) { n /= 1024; u++; }
    return `${n >= 10 || u === 0 ? Math.round(n) : n.toFixed(1)}${units[u]}`;
};

/**
 * カメラが使えると確かめられたときだけ true。撮影ボタンを出す前の判定（#531 F9）。
 * mediaDevices が無い（HTTP の非 localhost など）、列挙が失敗、videoinput が無いときは false。
 */
export const hasCamera = async (mediaDevices) => {
    if (!mediaDevices || typeof mediaDevices.enumerateDevices !== 'function') return false;
    try {
        const devices = await mediaDevices.enumerateDevices();
        return Array.isArray(devices) && devices.some((d) => d?.kind === 'videoinput');
    } catch (_e) {
        return false;
    }
};

export const llFormFiles = function (cfg) {
    return {
        columnId: cfg.columnId,
        componentId: cfg.componentId,
        t: cfg.t,
        // 定義の編集のプレビュー。見た目は実物と同じで、選ぶ、落とす、貼り付ける、撮るは働かない（何も送らない）。
        preview: !!cfg.preview,
        saved: cfg.rows.map((row) => ({ ...row, sizeText: formatSize(row.size), removed: false, isNew: false, pct: null, failed: false, key: `s:${row.id}` })),
        added: [],
        view: null,
        more: false,
        pond: null,
        timer: null,
        polling: false,
        camera: false,

        init() {
            this.pond = this.createPond();
            hasCamera(typeof navigator !== 'undefined' ? navigator.mediaDevices : undefined).then((ok) => { this.camera = ok; });
            this.schedulePoll();
            this.$watch('saved', () => this.schedulePoll());
            // 今回の追加の名前を、フォームのローカル下書きへ知らせる（添付の中身は残さず、名前だけ。#527 の段階 5）。
            this.$watch(() => this.added.filter((a) => !a.rejected && !a.failed).map((a) => a.name).join('\n'), (joined) => {
                this.$dispatch('ll-files-names', { component: this.componentId, column: this.columnId, names: joined === '' ? [] : joined.split('\n') });
            });
            this.$watch(() => this.uploadingCount, (count) => this.$dispatch('ll-files-uploading', { component: this.componentId, column: this.columnId, count }));
        },

        /** 保存済みで外す予定でないものと、今回の追加（断られたものを除く）を数え、上限に届いていれば断る。 */
        acceptsMore(item) {
            if (!cfg.maxFiles) return true;
            const count = this.saved.filter((s) => !s.removed).length + this.added.filter((a) => !a.failed && !a.rejected).length;
            if (count < cfg.maxFiles) return true;
            this.added.push({
                key: `n:${item.id}`, fpId: null, name: item.filename, size: item.fileSize, sizeText: formatSize(item.fileSize),
                mime: item.fileType, isNew: true, pct: null, failed: true, rejected: true, reason: this.t.limit_too_many.replace(':count', cfg.maxFiles),
                group: null, thumb: null, by: null, at: null, local: null,
            });
            return false;
        },

        destroy() {
            // 取り壊すとき、この列の送信中を 0 に戻す（シートを閉じても保存が止まったままにならない）。
            window.dispatchEvent(new CustomEvent('ll-files-uploading', { detail: { component: this.componentId, column: this.columnId, count: 0 } }));
            this.added.filter((a) => a.local).forEach((a) => URL.revokeObjectURL(a.local));
            clearInterval(this.timer);
            this.timer = null;
            this.pond?.destroy();
        },

        // ---- FilePond（落とす、選ぶ、アップロード） ----
        createPond() {
            const component = () => window.Livewire.find(this.componentId);
            const input = this.$refs.input;
            const idle = this.$refs.idle?.innerHTML ?? '';

            const pond = window.FilePond.create(input, {
                allowMultiple: true,
                allowPaste: !cfg.preview,
                allowBrowse: !cfg.preview,
                allowDrop: !cfg.preview,
                allowImagePreview: false,
                // 上限を超えるファイルは、送る前に断る（サーバは 422 で断るが、送りきるまで分からない）。理由は一覧の行に出す。
                allowFileSizeValidation: true,
                // FilePond の MB は 10 進（1,000,000 B）。サーバの KB は 2 進なので、切り下げた MB で断る（表示は 12 MB のように丸くなり、サーバの上限を超えない）。
                maxFileSize: `${Math.floor(cfg.maxKb / 1024)}MB`,
                // 列で許す形式（#565）。空なら形式を問わない。断った理由は、一覧の行に列の言い方（「画像（JPG、PNG）」）で出す。
                acceptedFileTypes: cfg.accept ?? [],
                fileValidateTypeLabelExpectedTypes: cfg.acceptLabel ?? '',
                // 件数の上限（#565）。超える分は送らずに、理由つきの行として残す。
                beforeAddFile: (item) => this.acceptsMore(item),
                credits: false,
                labelIdle: idle,
                // 一覧は自前で描く。FilePond の項目は並べない（CSS で隠す。ledger-form-v2.css の .ll-fp）。
                itemInsertInterval: 0,
                server: {
                    process: (fieldName, file, metadata, load, error, progress, abort) => {
                        component().upload(`content.${this.columnId}`, file,
                            (uploadedFilename) => load(uploadedFilename),
                            (uploadError) => error(uploadError),
                            (event) => progress(event.detail.progress, event.detail.progress, 100));

                        // 送っている途中の中止。FilePond の内蔵の一覧が持っていた操作を、自前の一覧の × が受ける。
                        return {
                            abort: () => {
                                component().cancelUpload(`content.${this.columnId}`);
                                abort();
                            },
                        };
                    },
                    revert: (filename, load) => {
                        component().removeUpload(`content.${this.columnId}`, filename, () => {
                            load();
                            component().call('handleNewFileRemoval', this.columnId);
                        });
                    },
                },
            });

            pond.on('addfile', (error, file) => {
                this.added.push({
                    key: `n:${file.id}`, fpId: file.id, name: file.filename, size: file.fileSize, sizeText: formatSize(file.fileSize),
                    mime: file.fileType, isNew: true, pct: error ? null : 0, failed: Boolean(error), rejected: Boolean(error), reason: error ? [error.main, error.sub].filter(Boolean).join(' ') : null, group: null, thumb: null, by: null, at: null,
                    local: !error && file.fileType?.startsWith('image/') ? URL.createObjectURL(file.file) : null,
                });
            });
            pond.on('processfileprogress', (file, progress) => {
                const item = this.added.find((a) => a.fpId === file.id);
                if (item) item.pct = Math.round(progress * 100);
            });
            pond.on('processfile', (error, file) => {
                const item = this.added.find((a) => a.fpId === file.id);
                if (!item) return;
                item.pct = null;
                item.failed = Boolean(error);
                if (error) item.reason = this.t.upload_failed_hint;
            });
            pond.on('removefile', (error, file) => {
                const item = this.added.find((a) => a.fpId === file.id);
                if (item?.local) URL.revokeObjectURL(item.local);
                this.added = this.added.filter((a) => a.fpId !== file.id);
            });

            return pond;
        },

        // ---- 一覧の元と並べ方 ----
        get items() {
            const all = [...this.added, ...this.saved.filter((r) => !r.removed)].map((item, index) => ({ item, index }));
            return all.sort((a, b) => PRIORITY(a.item) - PRIORITY(b.item) || a.index - b.index).map((x) => x.item);
        },
        /** 外す予定にした保存済みの添付。保存で外れる（実ファイルは残し、論理削除にとどめる）。保存するまでは戻せる。 */
        get removedItems() {
            return this.saved.filter((r) => r.removed);
        },
        get shown() {
            return this.more ? this.items : this.items.slice(0, this.limit);
        },
        get limit() {
            return this.currentView === 'grid' ? 8 : 5;
        },
        get counts() {
            const rows = this.items;
            return {
                saved: rows.filter((r) => !r.isNew).length,
                added: rows.filter((r) => r.isNew && !r.failed).length,
                busy: rows.filter((r) => ['busy', 'wait'].includes(r.group) || (r.pct !== null)).length,
                err: rows.filter((r) => r.failed || r.group === 'err').length,
            };
        },
        /** 画像だけの項目は、サムネイルを並べる表示を既定にする。 */
        /** 送っている最中の件数。保存ボタンを止める元になる（フォームが ll-files-uploading で受ける）。 */
        get uploadingCount() {
            return this.added.filter((a) => a.pct !== null).length;
        },
        get currentView() {
            if (this.view) return this.view;
            const rows = this.items;
            return rows.length > 0 && rows.every((r) => this.kind(r) === 'image') ? 'grid' : 'list';
        },

        // ---- 1 行の見た目 ----
        ext(item) {
            return (item.name.split('.').pop() || '').toLowerCase();
        },
        extLabel(item) {
            const e = item.name.includes('.') ? this.ext(item) : '';
            return e.slice(0, 4).toUpperCase();
        },
        kind(item) {
            const e = this.ext(item);
            if (IMAGE_EXT.includes(e) || item.mime?.startsWith('image/')) return 'image';
            if (e === 'pdf') return 'pdf';
            if (['xlsx', 'xls'].includes(e)) return 'xls';
            if (['docx', 'doc'].includes(e)) return 'doc';
            if (e === 'csv') return 'csv';
            if (['zip', '7z'].includes(e)) return 'zip';
            return 'other';
        },
        tileIcon(item) {
            return { xls: 'table-cells', csv: 'table-cells', doc: 'document-text', zip: 'archive-box' }[this.kind(item)] ?? 'document';
        },
        thumbOf(item) {
            return item.local || item.thumb || null;
        },
        isSkeleton(item) {
            return item.status === 'initial_processing' || item.status === 'pending_initial_processing';
        },
        stateIcon(item) {
            if (item.group === 'err' || item.failed) return 'exclamation-triangle';
            return item.group === 'wait' ? 'clock' : null;
        },
        stateLabel(item) {
            if (item.failed) return item.reason ? `${this.t.upload_failed}（${item.reason}）` : this.t.upload_failed;
            if (item.pct !== null) return item.pct >= 100 ? this.t.upload_done : `${this.t.uploading} ${item.pct}%`;
            return item.label;
        },
        icon(name) {
            return this.$refs.icons?.querySelector(`[data-icon="${name}"]`)?.innerHTML ?? '';
        },

        // ---- 操作 ----
        /** 撮影の入力で選ばれた写真を、通常の選択と同じ FilePond の追加経路へ流す（種類、件数、サイズの検証は FilePond が行う）。 */
        takePhoto(event) {
            const input = event.target;
            const files = Array.from(input.files ?? []);
            input.value = '';
            if (files.length) this.pond.addFiles(files);
        },
        open(item) {
            if (item.isNew || !item.id) return;
            window.Livewire.dispatch('open-file-inspector', { id: item.id });
        },
        remove(item) {
            if (item.isNew) {
                // 件数の上限で断った行は FilePond に入っていない。removeFile(null) は先頭のファイルを消すので、一覧から外すだけにする。
                if (item.fpId === null) {
                    this.added = this.added.filter((a) => a !== item);
                    return;
                }
                this.pond.removeFile(item.fpId);
                return;
            }
            // 保存済みの添付は、その場では消さない。「外す予定」へ移し、保存の時に外す。
            // サーバへの往復が失敗したら、画面を元に戻す（画面だけ外す予定で、サーバは外さない食い違いを残さない）。
            item.removed = true;
            window.Livewire.find(this.componentId).call('handleFileRemoval', this.columnId, item.hash).catch(() => { item.removed = false; });
        },
        restore(item) {
            item.removed = false;
            window.Livewire.find(this.componentId).call('cancelFileRemoval', this.columnId, item.hash).catch(() => { item.removed = true; });
        },
        retryUpload(item) {
            item.failed = false;
            item.reason = null;
            item.pct = 0;
            this.pond.processFile(item.fpId).catch(() => {});
        },
        async retry(item) {
            const state = await window.Livewire.find(this.componentId).call('retryAttachment', item.id);
            if (state) this.applyState(item.id, state);
        },

        // ---- 保存のあと ----
        // 保存で、追加した添付は AttachedFile の行（状態、追加者）を持つ。画面に残る保存（下書き）では、
        // 「保存前」の行を保存済みの行へ入れ替える。FilePond の項目は、サーバへ戻さず（revert: false）片づける。
        async onSaved() {
            const rows = await window.Livewire.find(this.componentId).call('formAttachmentRows', this.columnId);
            this.saved = (rows || []).map((row) => ({ ...row, sizeText: formatSize(row.size), removed: false, isNew: false, pct: null, failed: false, key: `s:${row.id}` }));
            this.added.filter((a) => a.local && !a.failed).forEach((a) => URL.revokeObjectURL(a.local));
            this.added = this.added.filter((a) => a.failed);
            this.pond.getFiles().filter((f) => f.status === 5).forEach((f) => this.pond.removeFile(f.id, { revert: false }));
        },

        // ---- 処理の状態を追う ----
        applyState(id, state) {
            const row = this.saved.find((r) => r.id === Number(id));
            if (row) Object.assign(row, state);
        },
        needsPolling() {
            return this.saved.some((r) => r.group === 'wait' || r.group === 'busy');
        },
        schedulePoll() {
            if (this.needsPolling() && !this.timer) {
                this.timer = setInterval(() => this.poll(), 5000);
            } else if (!this.needsPolling() && this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
        async poll() {
            // 前の取り直しが終わっていなければ重ねない。失敗（セッション切れ、通信）は黙って次の回へ回す。
            if (document.hidden || this.polling) return;
            const ids = this.saved.filter((r) => r.group === 'wait' || r.group === 'busy').map((r) => r.id);
            if (!ids.length) return;
            this.polling = true;
            try {
                const states = await window.Livewire.find(this.componentId).call('refreshAttachmentStates', ids);
                Object.entries(states || {}).forEach(([id, state]) => this.applyState(id, state));
            } catch (_e) {
                // 次の間隔で、もう一度取りに行く。
            } finally {
                this.polling = false;
            }
        },
    };
};

// ledgerEdit.js が読み、Blade の x-data から名前で呼ぶ。
if (typeof window !== 'undefined') {
    window.llFormFiles = llFormFiles;
}
