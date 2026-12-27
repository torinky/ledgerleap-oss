@php
    use Illuminate\Support\Number;

    $fileSize = $file?->size;
    $formattedFileSize = null;

    if (is_numeric($fileSize) && (int) $fileSize > 0) {
        $fileSizeValue = (int) $fileSize;
        $formattedFileSize = class_exists(Number::class) && method_exists(Number::class, 'fileSize')
            ? Number::fileSize($fileSizeValue, 2)
            : number_format($fileSizeValue / 1024, 1) . ' KB';
    }
@endphp

{{-- Preview Area --}}
@if ($previewState['showPreview'])
    <div class="bg-base-200/50 border-b border-base-300 flex-none relative z-0">

        @if ($previewState['isImage'])
            <div class="grid w-full bg-base-300 min-h-[180px] max-h-[30vh]" style="grid-template-areas: 'stack';"
                x-data="fileInspectorPreview({ previewUrl: '{{ $previewState['previewUrl'] ?? '' }}' })"
                wire:key="img-preview-container">
                {{-- Loading Spinner --}}
                <div x-show="showSpinner" style="grid-area: stack;" class="flex items-center justify-center bg-base-300/50 z-10">
                    <span class="loading loading-spinner loading-lg text-primary/40"></span>
                </div>

                @if ($previewState['previewUrl'])
                    <img src="{{ $previewState['previewUrl'] }}" alt="{{ $file?->original_filename ?? 'Preview' }}"
                        class="w-full h-full object-contain mx-auto transition-opacity duration-500"
                        style="grid-area: stack;"
                        :class="imgLoaded ? 'opacity-100' : 'opacity-0'"
                        x-on:load="markLoaded()"
                        x-on:error="markLoaded()"
                        loading="lazy">
                @endif

                <div style="grid-area: stack;" class="flex items-start justify-end pointer-events-none p-2">
                    @if ($previewState['shouldUseThumbnail'] && $previewState['thumbnailUrl'])
                        <div class="badge badge-neutral bg-base-100/80 border-none shadow-sm gap-1 pl-1 tooltip tooltip-left pointer-events-auto"
                            data-tip="{{ __('ledger.file_inspector.preview.thumbnail_hint') ?? '表示を高速化するためにサムネイルを表示しています。拡大ボタンでオリジナルを確認できます。' }}">
                            <i class="fa-solid fa-bolt text-warning"></i>
                            <span class="text-xs uppercase font-bold tracking-tighter">THUMBNAIL</span>
                        </div>
                    @endif
                    <button
                        class="btn btn-xs btn-circle btn-ghost bg-base-100/90 hover:bg-base-100 shadow-lg tooltip tooltip-left pointer-events-auto"
                        data-tip="{{ __('ledger.file_inspector.actions.zoom') }}"
                        @click="window.open('{{ $previewState['originalUrl'] }}', '_blank')">
                        <i class="fa-solid fa-magnifying-glass-plus"></i>
                    </button>
                </div>
            </div>
        @elseif ($previewState['isPdf'])
            <div class="relative w-full h-[35vh] min-h-[180px] bg-base-300 flex items-center justify-center">
                @if ($file && ! $file->exists)
                    <div class="text-center p-6">
                        <div class="inline-flex items-center justify-center w-20 h-20 rounded-full bg-error/10 mb-4">
                            <i class="fa-solid fa-file-pdf text-4xl text-error"></i>
                        </div>
                        <p class="text-sm font-medium text-base-content mb-1">
                            {{ __('ledger.file_inspector.preview.pdf_preview') }}</p>
                        <p class="text-sm text-base-content/60 mb-4">
                            {{ $formattedFileSize ?? '-' }}</p>
                        <button class="btn btn-sm btn-outline gap-2"
                            @click="window.open('{{ $previewState['originalUrl'] }}', '_blank')">
                            <i class="fa-solid fa-external-link-alt"></i>
                            {{ __('ledger.file_inspector.preview.open_new_tab') }}
                        </button>
                    </div>
                @else
                    <iframe src="{{ $previewState['previewUrl'] }}" class="w-full h-full border-0" title="PDF Preview"></iframe>
                @endif
            </div>
        @endif
    </div>
@endif


@if($activeSource === 'original')
    {{-- Original Source UI --}}
@else
    {{-- Alternative Source UI --}}
@endif

