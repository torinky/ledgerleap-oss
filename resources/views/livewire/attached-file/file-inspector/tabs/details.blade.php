{{-- Details Tab --}}
<div class="px-6 py-4 space-y-8 pb-10 min-w-0 max-w-full overflow-x-hidden">
    @php
        $tenantId = $this->resolveTenantId($file?->tenant_id);
    @endphp

    {{-- 0. 未最終化ファイル警告 --}}
    @if ($file && !$file->processing_finalized_at)
        <x-mary-alert icon="o-clock" class="alert-warning">
            <span class="font-semibold">{{ __('ledger.file_inspector.status.not_finalized') }}</span>
            <p class="text-sm mt-1">
                {{ __('ledger.file_inspector.status.not_finalized_desc') }}
            </p>
        </x-mary-alert>
    @endif

    {{-- 1. ファイル基本情報 --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-circle-info text-primary"></i>
            {{ __('ledger.file_inspector.info.file_properties') }}
        </div>
        <div class="overflow-x-auto">
            <table class="table table-sm table-fixed w-full text-base-content">
                <tbody class="whitespace-normal wrap-break-word">
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0 w-32">
                            {{ __('ledger.file_inspector.info.filename') }}</th>
                        <td class="font-medium text-right break-all border-0 pr-0">
                            {{ $file->filename }}</td>
                    </tr>
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                            {{ __('ledger.file_inspector.info.size') }}</th>
                        <td class="font-mono text-right border-0 pr-0">
                            {{ \Illuminate\Support\Number::fileSize($file->size ?? 0, precision: 2) }}
                        </td>
                    </tr>
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                            {{ __('ledger.file_inspector.info.format') }}</th>
                        <td class="text-right border-0 pr-0">
                            <span class="font-mono uppercase break-all whitespace-normal">

                                {{ $file->original_mime_type ? \Illuminate\Support\Str::after($file->original_mime_type, '/') : ($file->mime ? \Illuminate\Support\Str::after($file->mime, '/') : '-') }}
                            </span>
                        </td>
                    </tr>
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                            {{ __('ledger.file_inspector.info.uploaded_at') }}
                        </th>
                        <td class="text-right border-0 pr-0 text-xs">
                            {{ $file->created_at?->format('Y-m-d H:i') ?: '-' }}
                        </td>
                    </tr>
                    @if ($file->metadata_date)
                        <tr>
                            <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                                {{ __('ledger.file_inspector.info.file_creation_date') }}
                            </th>
                            <td class="text-right border-0 pr-0 text-primary font-medium text-xs">
                                {{ $file->metadata_date->format('Y-m-d H:i') }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                            {{ __('ledger.file_inspector.info.file_last_updated_at') }}
                        </th>
                        <td class="text-right border-0 pr-0 text-xs">
                            {{ $file->updated_at?->format('Y-m-d H:i') ?: '-' }}
                        </td>
                    </tr>
                    {{-- Uploader / Modifier --}}
                    <tr>
                        <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0 pt-3">
                            {{ __('ledger.file_inspector.info.creator') }}</th>
                        <td class="text-right border-0 pr-0 pt-3">
                            <div class="flex items-center justify-end gap-1.5 font-medium text-xs">
                                @if ($mockCreatorName)
                                    <x-mary-avatar :title="$mockCreatorName" class="w-4! h-4!" />
                                    <span>{{ $mockCreatorName }}</span>
                                @else
                                    <x-mary-avatar :title="$file->creator?->name ?: 'System'" class="w-4! h-4!" />
                                    <span>{{ $file->creator?->name ?: 'System' }}</span>
                                @endif
                            </div>
                        </td>
                    </tr>
                    @if (($mockCreatorName && !$file->modifier) || ($file->modifier && $file->modifier_id !== $file->creator_id))
                        <tr>
                            <th class="opacity-60 whitespace-nowrap font-normal border-0 pl-0">
                                {{ __('ledger.file_inspector.info.modifier') }}
                            </th>
                            <td class="text-right border-0 pr-0">
                                <div class="flex items-center justify-end gap-1.5 font-medium text-xs">
                                    @if ($mockCreatorName)
                                        <x-mary-avatar :title="$mockCreatorName" class="w-4! h-4!" />
                                        <span>{{ $mockCreatorName }}</span>
                                    @else
                                        <x-mary-avatar :title="$file->modifier->name" class="w-4! h-4!" />
                                        <span>{{ $file->modifier->name }}</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </section>

    {{-- 2. OCR処理済みPDF (ある場合のみ) --}}
    @php
        $isImageFile = str_starts_with($file?->original_mime_type ?? '', 'image/');
        $isPdfFile = ($file?->original_mime_type ?? ($file?->mime ?? '')) === 'application/pdf';
        $hasOcrProcessed = $file && ($file->ocr_processed_at ?? false);
    @endphp

    @if ($hasOcrProcessed && ($isImageFile || $isPdfFile))
        <section>
            <div class="divider text-base text-base-content/70 divider-start gap-2">
                <i class="fa-solid fa-file-pdf text-error"></i>
                @if ($isImageFile)
                    {{ __('ledger.file_inspector.ocr.converted_pdf') }}
                @else
                    {{ __('ledger.file_inspector.ocr.optimized_pdf') }}
                @endif
            </div>
            <div class="card bg-base-200 border border-base-300">
                <div class="card-body p-4" x-data="{
                    downloading: false,
                    handleDownload() {
                        this.downloading = true;
                        setTimeout(() => { this.downloading = false; }, 3000);
                    }
                }">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-start gap-3 min-w-0">
                            <div class="w-10 h-10 bg-error/10 rounded-lg flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-file-pdf text-xl text-error"></i>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold truncate">
                                    @if ($isImageFile)
                                        {{ pathinfo($file?->original_filename ?? '', PATHINFO_FILENAME) }}
                                        .pdf
                                    @else
                                        {{ $file?->original_filename ?? 'document.pdf' }}
                                    @endif
                                </p>
                                <div class="flex flex-wrap items-center gap-2 mt-1">
                                    <span class="badge badge-xs badge-info">{{ __('ledger.file_inspector.ocr.completed') }}</span>
                                    <span class="text-xs text-base-content/60">{{ $file?->ocr_processed_at?->diffForHumans() ?? '' }}</span>
                                </div>
                            </div>
                        </div>
                        <div class="shrink-0">
                            <a href="{{ route('file.download-ocr-pdf', ['tenant' => $tenantId, 'attachedFile' => $file->id]) }}"
                                class="btn btn-xs btn-primary gap-1" @click="handleDownload()" :disabled="downloading">
                                <span x-show="downloading" class="loading loading-spinner loading-xs"></span>
                                <i class="fa-solid fa-download" x-show="!downloading"></i>
                                {{ __('ledger.file_inspector.actions.download') }}
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    @endif

    {{-- 3. 処理速度ベンチマーク --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-bolt text-info"></i>
            {{ __('ledger.file_inspector.info.benchmarks') }}
        </div>
        @php
            $tikaTime = $file?->calculateProcessingDuration('tika');
            $ocrTime = $file?->calculateProcessingDuration('ocr');
            $vlmTime = $file?->calculateProcessingDuration('vlm');
        @endphp

        <div class="stats shadow w-full stats-vertical lg:stats-horizontal">
            <div class="stat py-3">
                <div class="stat-title flex items-center gap-1 text-xs">
                    <i class="fa-solid fa-file-import w-4"></i>
                    {{ __('ledger.file_inspector.source.tika') }}
                </div>
                <div class="stat-value text-xl font-mono">{{ \App\Helpers\DurationFormatter::humanReadable($tikaTime) }}</div>
            </div>
            <div class="stat py-3">
                <div class="stat-title flex items-center gap-1 text-xs">
                    <i class="fa-solid fa-font w-4"></i>
                    {{ __('ledger.file_inspector.source.ocr') }}
                </div>
                <div class="stat-value text-xl font-mono">{{ \App\Helpers\DurationFormatter::humanReadable($ocrTime) }}</div>
            </div>
            <div class="stat py-3">
                <div class="stat-title flex items-center gap-1 text-xs">
                    <i class="fa-solid fa-robot w-4"></i>
                    {{ __('ledger.file_inspector.source.vlm') }}
                </div>
                <div class="stat-value text-xl font-mono">{{ \App\Helpers\DurationFormatter::humanReadable($vlmTime) }}</div>
            </div>
        </div>
    </section>

    {{-- 4. 台帳情報 --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-database text-warning"></i>
            {{ __('ledger.file_inspector.info.source_ledger') }}
        </div>
        <div class="card bg-base-200/50 border border-base-300 shadow-sm">
            <div class="card-body p-3">
                <div class="flex items-start gap-3">
                    <div class="w-10 h-10 bg-base-300 rounded flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-table-list text-lg opacity-50"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-semibold truncate">
                            {{ $mockLedgerTitle ?? ($file->ledger?->define?->title ?? 'N/A') }}
                        </p>
                        <div class="flex items-center gap-1 mt-0.5">
                            <i class="fa-solid fa-folder text-warning text-xs"></i>
                            <p class="text-xs opacity-60 truncate">
                                {{ $mockFolderPath ?? ($file->ledger?->folder?->full_path ?? '-') }}
                            </p>
                        </div>
                    </div>
                    <div class="flex-none shrink-0">
                        @if (!$mockData && $file->ledger_id)
                            <x-mary-button icon="o-arrow-top-right-on-square"
                                link="{{ \App\Support\LedgerListUrl::byDefine((int) $file->ledger?->define?->id, (string) $tenantId) }}"
                                class="btn-xs btn-ghost" target="_blank">
                                {{ __('ledger.file_inspector.actions.open_new_tab') }}
                            </x-mary-button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
