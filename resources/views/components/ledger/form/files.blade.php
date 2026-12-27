@props([
    'class' => '',
    'hintClass' => 'label-text-alt text-gray-400 ps-1 ',
    'columnDefine' => [],
    'ledgerDefineId',
    'initialFiles' => [],
    'pendingAttachments' => [],
])

@once
    @push('styles')
        <style>
            /* 既存ファイル：青色の枠線とポインターカーソル */
            .filepond--item[data-is-existing="true"] {
                border: 2px solid color-mix(in oklab, var(--color-primary, #3b82f6) 70%, transparent) !important;
                background-color: color-mix(in oklab, var(--color-primary, #3b82f6) 10%, var(--color-base-200, #e5e7eb)) !important;
            }

            /* アイテム全体と主要な構成要素にポインターカーソルを強制 */
            .filepond--item[data-is-existing="true"],
            .filepond--item[data-is-existing="true"] .filepond--file,
            .filepond--item[data-is-existing="true"] .filepond--panel-root,
            .filepond--item[data-is-existing="true"] .filepond--content {
                cursor: pointer !important;
            }

            /* 新規ファイル：オレンジ色の枠線 */
            .filepond--item:not([data-is-existing]) {
                border: 2px solid color-mix(in oklab, var(--color-warning, #f59e0b) 72%, transparent) !important;
                background-color: color-mix(in oklab, var(--color-warning, #f59e0b) 10%, var(--color-base-200, #e5e7eb)) !important;
            }
        </style>
    @endpush
@endonce

<div class="form-control" wire:key="filepond-{{ $columnDefine->id }}">
    @error('content.' . $columnDefine->id)
        <span class="label-text-alt text-red-500 text-xs space-x-2">
            <i class="fas fa-times-circle"></i>
            <span class="error">{{ $message }}</span>
        </span>
    @enderror

    <label for="content_{{ $this->id() }}_{{ $columnDefine->id }}">
        <div class="pt-0 label label-text font-semibold">
            <span>
                {{ $columnDefine->name }}
                @if ($columnDefine->required)
                    <span class="text-error">*</span>
                @endif
            </span>
        </div>

        <div class="rounded-lg opacity-70 hover:opacity-100 @if ($columnDefine->required) bg-warning/70 @else bg-neutral/50 @endif"
            wire:ignore x-data="{ pond: null }" data-initial-files="{{ json_encode($initialFiles) }}"
            data-column-id="{{ $columnDefine->id }}" data-component-id="{{ $this->id() }}" x-init="() => {
                const container = $el;
                const initialFiles = JSON.parse(container.dataset.initialFiles || '[]');
                const columnId = parseInt(container.dataset.columnId);
                const componentId = container.dataset.componentId;
            
                /**
                 * MIMEタイプからポスター画像のURLを生成します。
                 * @param {string} mimeType ファイルのMIMEタイプ
                 * @returns {string|null} アイコンのURL or null (画像の場合)
                 */
                const createPosterUrlFromMime = (mimeType) => {
                    if (!mimeType || mimeType.startsWith('image/')) {
                        return null;
                    }

                    return `{{ route('api.fontawesome.icon.by_mime') }}?type=${encodeURIComponent(mimeType)}`;
                };

                pond = FilePond.create($refs[`content_${columnId}`]);

                // メタデータとDOM属性の同期ヘルパー
                const syncIconAttributes = () => {
                    const items = Array.from(container.querySelectorAll('.filepond--item'));
                    const files = pond.getFiles();

                    files.forEach((file, index) => {
                        const targetItem = items[index];
                        if (!targetItem) {
                            return;
                        }

                        const metadata = file.getMetadata();
                        const posterUrl = metadata.poster || createPosterUrlFromMime(file.fileType);
                        const isIconPoster = Boolean(posterUrl && posterUrl.includes('/icons/'));
                        const isIcon = Boolean(metadata.is_icon || isIconPoster);

                        if (isIconPoster) {
                            targetItem.style.setProperty('--filepond-icon-url', 'url(' + posterUrl + ')');
                            targetItem.setAttribute('data-has-icon-poster', 'true');
                        } else {
                            targetItem.style.removeProperty('--filepond-icon-url');
                            targetItem.removeAttribute('data-has-icon-poster');
                        }

                        if (isIcon) {
                            targetItem.setAttribute('data-is-icon', 'true');
                        } else {
                            targetItem.removeAttribute('data-is-icon');
                        }

                        if (metadata.isExisting) {
                            targetItem.setAttribute('data-is-existing', 'true');
                            targetItem.style.cursor = 'pointer';

                            const fileEl = targetItem.querySelector('.filepond--file');
                            if (fileEl) fileEl.style.cursor = 'pointer';
                        } else {
                            targetItem.removeAttribute('data-is-existing');
                        }
                    });
                };
            
                pond.setOptions({
                    allowPaste: true,
                    allowMultiple: {{ $attributes->has('multiple') ? 'true' : 'false' }},
                    allowImagePreview: true,
                    imagePreviewMaxHeight: {{ $attributes->get('imagePreviewMaxHeight', '256') }},
                    allowFileTypeValidation: {{ $attributes->has('allowFileTypeValidation') ? 'true' : 'false' }},
                    acceptedFileTypes: {{ Illuminate\Support\Js::from($attributes->get('acceptedFileTypes')) }},
                    allowFileSizeValidation: {{ $attributes->has('allowFileSizeValidation') ? 'true' : 'false' }},
                    maxFileSize: {{ Illuminate\Support\Js::from($attributes->get('maxFileSize')) }},
                    credits: false,
                    // filePosterMaxHeightをimagePreviewMaxHeightと統一
                    filePosterMaxHeight: {{ $attributes->get('imagePreviewMaxHeight', '256') }},
                    itemInsertInterval: initialFiles.length > 10 ? 0 : 10,

                    server: {
                        process: (fieldName, file, metadata, load, error, progress, abort, transfer, options) => {
                            window.Livewire.find(componentId).upload(`content.${columnId}`, file,
                                (uploadedFilename) => load(uploadedFilename),
                                (uploadError) => error(uploadError),
                                (event) => progress(event.detail.progress, event.detail.progress, 100)
                            );
                        },
                        revert: (filename, load) => {
                            window.Livewire.find(componentId).removeUpload(`content.${columnId}`, filename, () => {
                                load();
                                window.Livewire.find(componentId).call('handleNewFileRemoval', columnId);
                            });
                        }
                    },

                    onaddfile: (error, file) => {
                        if (error) return;

                        const metadata = file.getMetadata();
                        const isIcon = !file.fileType || !file.fileType.startsWith('image/');

                        if (metadata.is_icon === undefined) {
                            file.setMetadata('is_icon', isIcon, true);
                        }

                        if (!metadata.poster && (metadata.is_icon || isIcon)) {
                            const posterUrl = createPosterUrlFromMime(file.fileType);
                            if (posterUrl) {
                                file.setMetadata('poster', posterUrl, true);
                            }
                        }

                        // DOM属性を同期（少し遅延させてFilePondのDOM構築を待つ）
                        setTimeout(() => syncIconAttributes(), 300);
                    },

                    onprocessfile: (error, file) => {
                        if (error) return;

                        const metadata = file.getMetadata();
                        if (metadata.is_icon) {
                            const posterUrl = createPosterUrlFromMime(file.fileType);
                            if (posterUrl) {
                                file.setMetadata('poster', posterUrl, true);
                            }
                        }

                        // 再度DOM属性を同期
                        setTimeout(() => syncIconAttributes(), 200);
                    },
            
                    onremovefile: (error, file) => {
                        if (error) return;
                        const hashedBasename = file.getMetadata('hashedBasename');
                        if (hashedBasename) {
                            window.Livewire.find(componentId).call('handleFileRemoval', columnId, hashedBasename);
                        }
                    },
            
                    onactivatefile: (file) => {
                        console.log('[FilePond] onactivatefile triggered', file);
                        // 既存ファイルかどうかを確認
                        const isExisting = file.getMetadata('isExisting');
                        console.log('[FilePond] isExisting:', isExisting);
                        console.log('[FilePond] All metadata:', file.getMetadata());
                        if (isExisting) {
                            const attachmentId = file.getMetadata('attachmentId');
                            console.log('[FilePond] attachmentId:', attachmentId);
                            if (attachmentId) {
                                // ファイルインスペクターを開く
                                console.log('[FilePond] Opening file inspector for:', attachmentId);
                                window.Livewire.dispatch('open-file-inspector', { id: attachmentId });
                            } else {
                                console.warn('[FilePond] No attachmentId found in metadata');
                            }
                        } else {
                            console.log('[FilePond] File is not existing, skipping inspector');
                        }
                    },
            
                    onerror: (error, file) => {
                        console.error('FilePond Error:', error);
                        window.dispatchEvent(new CustomEvent('filepond-error', {
                            detail: { error, file, columnId }
                        }));
                    }
                });
            
                pond.on('setmetadata', (file) => {
                    syncIconAttributes();
                });
            
                // ファイルリストが更新された際に全ファイルの属性を同期
                pond.on('updatefiles', (files) => {
                    files.forEach(file => {
                        syncIconAttribute(file);
                    });
                });
            
                // 初期ファイルの追加
                initialFiles.forEach(file => {
                    pond.addFile(file.source, file.options);
                });
            
                // 初期ファイル追加後、遅延させて属性を同期（DOM構築を待つ）
                setTimeout(() => {
                    syncIconAttributes();
                }, 500);
            
                // クリーンアップ
                $el._pond = pond;
            }"
            x-on:remove-files.window="pond && pond.removeFiles()">

            <input id="content_{{ $this->id() }}_{{ $columnDefine->id }}" type="file"
                name="content[{{ $columnDefine->id }}]" wire:model.defer="content.{{ $columnDefine->id }}"
                x-ref="content_{{ $columnDefine->id }}">
        </div>

        @if ($columnDefine->hint)
            <div class="{{ $hintClass ?? 'label-text-alt text-gray-400 ps-1 mt-2' }}">
                {{ $columnDefine->hint }}
            </div>
        @endif
    </label>

    {{-- 添付待ち（#498 スプリント 4b）。FilePond は wire:ignore の中で差し込めないため、欄のすぐ下に別枠で出す。 --}}
    @if (! empty($pendingAttachments))
        <div class="rounded-lg border border-base-300 p-3 space-y-2 mt-2" wire:key="pending-attachments-{{ $columnDefine->id }}">
            <div class="flex items-center gap-2 text-sm font-semibold">
                <i class="fa-solid fa-clock text-base-content/70"></i>
                {{ __('ledger.pending_attachment.section_title', ['count' => count($pendingAttachments)]) }}
            </div>
            @php
                $firstImportId = $pendingAttachments[0]['ledger_import_id'] ?? null;
            @endphp
            <p class="text-xs text-base-content/80">
                {{ __('ledger.pending_attachment.section_description', ['import_id' => $firstImportId]) }}
            </p>
            {{-- 1 件を「名前、状態、取り下げ」の塊（チップ）にして折り返す。行いっぱいに広げると、
                 広い画面で名前と状態のあいだが空き、どの状態がどのファイルのものか追いにくくなる。
                 一覧のコンパクト表示（attachment-list）と同じ破線の枠にそろえる。 --}}
            <ul class="flex flex-wrap gap-2">
                @foreach ($pendingAttachments as $pending)
                    @php
                        $pendingIsWarning = in_array($pending['status'] ?? 'pending', ['missing', 'duplicate'], true);
                        $pendingStatusLabel = match ($pending['status'] ?? 'pending') {
                            'missing' => __('ledger.pending_attachment.status_missing'),
                            'duplicate' => __('ledger.pending_attachment.status_duplicate'),
                            default => __('ledger.pending_attachment.status_pending'),
                        };
                        $pendingCancelLabel = __('ledger.pending_attachment.cancel_named', ['filename' => $pending['filename']]);
                    @endphp
                    <li class="flex items-center gap-2 max-w-full rounded-md border border-dashed {{ $pendingIsWarning ? 'border-warning' : 'border-base-content/50' }} pl-2 pr-1 py-1"
                        wire:key="pending-attachment-{{ $pending['id'] }}">
                        <i class="fa-solid fa-file text-base-content/80 shrink-0" aria-hidden="true"></i>
                        {{-- 名前と状態は 1 つの枠で折り返す。幅が足りないときは状態が名前の下へ回る。 --}}
                        <span class="flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0">
                            <span class="text-sm text-base-content/80 min-w-0 max-w-[16rem] break-all line-clamp-2" title="{{ $pending['filename'] }}">{{ $pending['filename'] }}</span>
                            <span class="badge {{ $pendingIsWarning ? 'badge-outline border-warning text-base-content' : 'badge-outline' }} badge-sm gap-1 shrink-0 whitespace-nowrap">
                                <i class="fa-solid {{ $pendingIsWarning ? 'fa-triangle-exclamation text-warning' : 'fa-clock' }} text-[10px]" aria-hidden="true"></i>{{ $pendingStatusLabel }}
                            </span>
                        </span>
                        <button type="button" class="btn btn-ghost btn-xs btn-circle shrink-0"
                            title="{{ $pendingCancelLabel }}" aria-label="{{ $pendingCancelLabel }}"
                            x-data
                            x-on:click="if (confirm(@js(__('ledger.pending_attachment.cancel_confirm_title', ['filename' => $pending['filename']])."\n\n".__('ledger.pending_attachment.cancel_confirm_body')))) { $wire.cancelPendingAttachment({{ (int) $pending['id'] }}) }">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
