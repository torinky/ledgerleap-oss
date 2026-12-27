{{-- Content Tab --}}
{{-- ======================================================= --}}
{{-- [SW-DIAG] ソース切替診断ログ                              --}}
{{-- FILE_INSPECTOR_DIAG_LOGS=true で有効化                   --}}
{{-- ======================================================= --}}
@php $swDiag = config('ledgerleap.debug.file_inspector_diag_logs', false); @endphp
@php
    $tenantId = $this->resolveTenantId($file?->tenant_id);

    // 全ソースのテキストを一括取得（Alpine x-show で切替するため事前描画）
    $file = $this->file;
    $availableSources = ['vlm', 'tika', 'structured'];
    $texts       = [];
    foreach ($availableSources as $src) {
        if ($this->getSourceStatus($src) === 'completed') {
            $texts[$src]     = $this->getTextForSource($src); // isExpanded=true で全文取得
        } else {
            $texts[$src]     = null;
        }
    }
    $previewText  = $texts[$activeSource] ?? null; // アラート系の後方互換
    $hasPreviewText = !empty($previewText);

    // 信頼度バッジ情報
    $badge = $file?->getConfidenceBadgeInfo();

    $activeStatus = $this->getSourceStatus($activeSource);
    $isProcessing = $activeStatus === 'processing';
    $isError =
        $activeStatus === 'error' ||
        ($file &&
            empty($mockData) &&
            !$file->finalized_source &&
            $activeStatus === 'missing' &&
            $activeSource === 'vlm');

    $isAllFailed     = $this->isAllProcessingFailed();
    $isTimedOut      = $this->isProcessingTimedOut();
    $isTikaOnlyFailed = $this->isTikaOnlyFailed();
    $isUnknownMime   = $this->isUnknownMimeType();
    $isAutoRecoveryInProgress = $this->isAutoRecoveryInProgress();
    $isAutoRecoveryExhausted = $this->isAutoRecoveryExhausted();

    // Issue #433: 進捗チップと処理中判定。
    // アラートは「選択中ソース」ではなく「適用ソース全体」の進行状況を基準にすると、
    // 開き直すタイミングで表示が変わらなくなる（W3）。
    $chipStates = $this->extractionChipStates();
    $isAnySourceProcessing = $this->isAnySourceProcessing();
    $processingMessage = $this->processingAlertMessage();

    // 少なくとも 1 つのソースが完成していれば、エラー系でも完成済み本文は閲覧できる（W6）
    $hasAnyCompletedSource = collect(['vlm', 'tika', 'structured'])
        ->contains(fn ($src) => !empty($texts[$src]));

    // メインコンテンツエリアの ID（fileId で安定、morph 後も不変）
    $contentAreaId = 'file-inspector-content-' . ($this->fileId ?? '0');

    $badgeIconClass = null;
    if ($badge) {
        $badgeIconClass = match ($badge['color']) {
            'success' => 'fa-check-circle text-success',
            'warning' => 'fa-shield-halved text-warning',
            default   => 'fa-exclamation-circle text-error',
        };
    }

    $filename = $file?->original_filename ?? 'extracted';
@endphp
<div class="space-y-4 relative min-w-0 max-w-full overflow-x-hidden"
    x-data="fileInspectorContentTab({
        contentAreaId: '{{ $contentAreaId }}',
        swDiag: @json($swDiag),
        filename: '{{ addslashes($filename) }}'
    })"
    @preview-text-ready.window="handlePreviewTextReady($event)">

    {{-- Tier 2: Loading overlay for search --}}
    <x-element.loading-overlay tier="2" target="searchKeyword" />

    {{-- HEADER: Search & Source Selector (Tabs) --}}
    <div class="sticky top-0 z-20 bg-base-100/95 backdrop-blur-xs py-2 border-b border-base-200 min-w-0 max-w-full overflow-x-hidden">
        <div class="flex flex-col gap-3">
            {{-- Search Box --}}
            <div class="flex items-center gap-2">
                <div class="flex-1 relative">
                    <x-mary-input wire:model.live.debounce.300ms="searchKeyword" icon="o-magnifying-glass"
                        placeholder="{{ __('ledger.file_inspector.search.placeholder') }}"
                        class="input-md w-full font-normal" clearable />
                </div>

                {{-- Search Hit Badge --}}
                @if (!empty($searchKeyword))
                    <div class="shrink-0 animate-fade-in-right">
                        @if ($this->hasKeywordHit)
                            <span class="badge badge-success badge-sm gap-1 text-white shadow-sm">
                                <i class="fa-solid fa-check"></i>
                                {{ __('ledger.file_inspector.search.hit') }}
                            </span>
                        @else
                            <span class="badge badge-warning badge-sm gap-1 shadow-sm">
                                <i class="fa-solid fa-circle-exclamation"></i>
                                {{ __('ledger.file_inspector.search.no_hit') }}
                            </span>
                        @endif
                    </div>
                @endif
            </div>

            {{-- Source Selector (Explicit Tabs) --}}
            <div class="flex flex-wrap items-center justify-between gap-y-2 tooltip min-w-0 max-w-full"
                data-tip="{{ __('ledger.file_inspector.source.tooltip') }}">
                <div class="join bg-base-200 rounded-lg overflow-x-auto overflow-y-hidden max-w-full min-w-0">
                    {{-- 1. AI Analysis (VLM Rendered) --}}
                    @php
                        $vlmStatus = $this->getSourceStatus('vlm');
                        $isVlmProcessing = $vlmStatus === 'processing';
                        $hasVlmContent = $vlmStatus === 'completed';
                    @endphp
                    <button @click="switchTab('vlm', 'rendered')" class="join-item btn btn-sm border-none shrink-0"
                        :class="isActive('vlm', 'rendered') ?
                        'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'"
                        {{ !$hasVlmContent && !$isVlmProcessing ? 'disabled' : '' }}>
                        @if ($isVlmProcessing)
                            <span class="loading loading-spinner loading-xs"></span>
                        @endif
                        {{ __('ledger.file_inspector.source.vlm') }}
                    </button>

                    {{-- 2. Markdown (VLM Raw) --}}
                    <button @click="switchTab('vlm', 'raw')" class="join-item btn btn-sm border-none shrink-0"
                        :class="isActive('vlm', 'raw') ?
                        'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'"
                        {{ !$hasVlmContent && !$isVlmProcessing ? 'disabled' : '' }}>
                        {{ __('ledger.file_inspector.source.markdown') }}
                    </button>

                    {{-- 3. OCR --}}
                    {{--
                    @php
                        $ocrStatus = $this->getSourceStatus('ocr');
                        $isOcrActive = $activeSource === 'ocr';
                        $isOcrProcessing = $ocrStatus === 'processing';
                        $hasOcrContent = $ocrStatus === 'completed';
                    @endphp
                    <button wire:click="switchSource('ocr')"
                        class="join-item btn btn-sm border-none shrink-0 {{ $isOcrActive ? 'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100' }}"
                        {{ !$hasOcrContent && !$isOcrProcessing ? 'disabled' : '' }}>
                        @if ($isOcrProcessing)
                            <span class="loading loading-spinner loading-xs"></span>
                        @endif
                        {{ __('ledger.file_inspector.source.ocr') }}
                    </button>
--}}

                    {{-- 4. Tika --}}
                    @php
                        $tikaStatus = $this->getSourceStatus('tika');
                        $isTikaProcessing = $tikaStatus === 'processing';
                        $hasTikaContent = $tikaStatus === 'completed';
                    @endphp
                    <button @click="switchTab('tika', 'rendered')"
                        class="join-item btn btn-sm border-none shrink-0"
                        :class="isActive('tika') ? 'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'"
                        {{ !$hasTikaContent && !$isTikaProcessing ? 'disabled' : '' }}>
                        @if ($isTikaProcessing)
                            <span class="loading loading-spinner loading-xs"></span>
                        @endif
                        {{ __('ledger.file_inspector.source.tika') }}
                    </button>

                    {{-- 5. JSON --}}
                    @php
                        $jsonStatus = $this->getSourceStatus('structured');
                        $hasJsonContent = $jsonStatus === 'completed';
                    @endphp
                    <button @click="switchTab('structured', 'rendered')"
                        class="join-item btn btn-sm border-none shrink-0"
                        :class="isActive('structured') ? 'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'"
                        {{ !$hasJsonContent ? 'disabled' : '' }}>
                        JSON
                    </button>
                </div>

                {{-- Confidence Badge --}}
                @if ($badge && $activeSource === 'vlm')
                    <div class="flex items-center gap-1.5 text-xs bg-base-100 border border-base-200 px-2 py-1 rounded-full shadow-xs tooltip tooltip-left cursor-help ml-auto"
                        data-tip="{{ $badge['tooltip'] }}">
                        <i
                            class="fa-solid {{ $badgeIconClass }}"></i>
                        <span class="font-medium opacity-80">{{ $badge['label'] }}</span>
                        @if ($badge['score'])
                            <span class="opacity-60 font-mono text-xs ml-0.5">{{ $badge['score'] }}</span>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- ALERTS --}}
    {{-- Issue #433 W2/M-2: 処理中のみ poll し、完了時に自動更新する。
         エラー系アラート表示中も他ソースの処理が進む可能性があるため、コンテナへ上げて全分岐をカバーする --}}
    <div class="space-y-2"
        wire:key="file-inspector-alerts"
        @if ($isAnySourceProcessing) wire:poll.10s="followBestAvailableSource" @endif>
        @if ($isUnknownMime)
            <x-mary-alert icon="o-question-mark-circle" class="alert-warning shadow-sm">
                <div>
                    <h3 class="font-bold text-sm">{{ __('ledger.file_inspector.status.unsupported_format') }}</h3>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.unsupported_format_message') }}</p>
                    <a href="{{ route('file.download', ['tenant' => $tenantId, 'attachedFile' => $file->id]) }}"
                        class="btn btn-xs btn-primary mt-2" download>
                        {{ __('ledger.file_inspector.actions.download') }}
                    </a>
                </div>
            </x-mary-alert>
        @elseif ($isAutoRecoveryExhausted)
            <x-mary-alert icon="o-exclamation-triangle" class="alert-error shadow-sm">
                <div>
                    <h3 class="font-bold text-sm">{{ __('ledger.file_inspector.status.auto_recovery_exhausted') }}</h3>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.auto_recovery_exhausted_message') }}</p>
                    @if ($this->canPerformAction('retry'))
                        <button class="btn btn-xs btn-outline mt-2" wire:click="retryProcessing">
                            {{ __('ledger.file_inspector.actions.retry_all') }}
                        </button>
                    @endif
                </div>
            </x-mary-alert>
        @elseif ($isAutoRecoveryInProgress)
            <x-mary-alert icon="o-clock" class="alert-info shadow-sm">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="loading loading-spinner loading-xs"></span>
                        <span class="font-bold text-sm">{{ __('ledger.file_inspector.status.auto_recovery_in_progress') }}</span>
                    </div>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.auto_recovery_in_progress_message') }}</p>
                </div>
            </x-mary-alert>
        @elseif ($isAllFailed)
            <x-mary-alert icon="o-exclamation-triangle" class="alert-error shadow-sm">
                <div>
                    <h3 class="font-bold text-sm">{{ __('ledger.file_inspector.status.all_failed_title') }}</h3>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.all_failed_message') }}</p>
                    @if ($this->canPerformAction('retry'))
                        <div class="flex gap-2 mt-2">
                            <button class="btn btn-xs btn-outline" wire:click="retryProcessing">
                                {{ __('ledger.file_inspector.actions.retry_all') }}
                            </button>
                            <button class="btn btn-xs btn-ghost text-base-content/70">
                                {{ __('ledger.file_inspector.actions.contact_support') }}
                            </button>
                        </div>
                    @else
                        <button class="btn btn-xs btn-ghost text-base-content/70 mt-2">
                            {{ __('ledger.file_inspector.actions.contact_support') }}
                        </button>
                    @endif
                </div>
            </x-mary-alert>
        @elseif ($isTimedOut)
            {{-- C-1: タイムアウト時も retryProcessing が有効。isAllFailed と同じ権限ガードでリトライ追加 --}}
            <x-mary-alert icon="o-clock" class="alert-warning shadow-sm">
                <div>
                    <h3 class="font-bold text-sm">{{ __('ledger.file_inspector.status.processing_timeout') }}</h3>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.timeout_message') }}</p>
                    @if ($this->canPerformAction('retry'))
                        <button class="btn btn-xs btn-outline mt-2" wire:click="retryProcessing">
                            {{ __('ledger.file_inspector.actions.retry_all') }}
                        </button>
                    @endif
                </div>
            </x-mary-alert>
        @elseif ($isTikaOnlyFailed)
            {{-- Issue #433: Tika は権威ソースではなく本文も代替表示されるため、error/warning ではなく
                 情報（info）として扱う。赤い強調は「全文が失われた」と誤読させる。 --}}
            <x-mary-alert icon="o-information-circle" class="alert-info shadow-sm">
                <div>
                    <span class="font-bold text-sm">{{ __('ledger.file_inspector.status.tika_failed') }}</span>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.tika_failed_detail') }}</p>
                </div>
            </x-mary-alert>
        @elseif ($isError)
            {{-- Issue #433 W6: エラー系でもアラートを出す。無音で本文だけ消える状態を作らない --}}
            <x-mary-alert icon="o-exclamation-triangle" class="alert-error shadow-sm">
                <div>
                    <h3 class="font-bold text-sm">{{ __('ledger.file_inspector.status.extraction_error') }}</h3>
                    <p class="text-sm mt-1">{{ __('ledger.file_inspector.status.extraction_error_message') }}</p>
                    @if ($this->canPerformAction('retry'))
                        <button class="btn btn-xs btn-outline mt-2" wire:click="retryProcessing">
                            {{ __('ledger.file_inspector.actions.retry_all') }}
                        </button>
                    @endif
                </div>
            </x-mary-alert>
        @elseif ($isAnySourceProcessing)
            {{-- C-3: animate-pulse をアラート全体から除去しスピナーのみを動かす（テキストが揺れると視認性低下） --}}
            {{-- Issue #433 W1/W2/W4: 正常系の進行中は info。文言は適用ソースから動的に組み立てる --}}
            <x-mary-alert class="alert-info shadow-sm">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="loading loading-spinner loading-xs"></span>
                        <span class="font-bold text-sm">{{ __('ledger.file_inspector.status.processing') }}</span>
                    </div>
                    <p class="text-sm mt-1">{{ $processingMessage }}</p>
                    {{-- 適用ソースのみのステータスチップ。色以外にアイコンと sr-only の状態語でも判別可能 --}}
                    @if (count($chipStates) > 0)
                        <div class="flex flex-wrap gap-1.5 mt-2" aria-live="polite">
                            @foreach ($chipStates as $chip)
                                <span class="badge badge-sm gap-1 border-base-300 {{ match($chip['state']) {
                                    'completed' => 'badge-success badge-outline',
                                    'failed' => 'badge-error badge-outline',
                                    'processing' => 'bg-base-100',
                                    default => 'opacity-50 bg-base-100',
                                } }}"
                                    @if ($chip['source'] === 'ocr' && $chip['state'] === 'not_applicable')
                                        title="{{ __('ledger.file_inspector.status.source_state.ocr_not_applicable_tooltip') }}"
                                        data-tip="{{ __('ledger.file_inspector.status.source_state.ocr_not_applicable_tooltip') }}"
                                    @endif>
                                    @if ($chip['state'] === 'completed')
                                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                        <span class="sr-only">{{ __('ledger.file_inspector.status.source_state.completed') }}</span>
                                    @elseif ($chip['state'] === 'failed')
                                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                        <span class="sr-only">{{ __('ledger.file_inspector.status.source_state.failed') }}</span>
                                    @elseif ($chip['state'] === 'processing')
                                        <span class="loading loading-spinner loading-xs" aria-hidden="true"></span>
                                    @else
                                        <i class="fa-solid fa-minus" aria-hidden="true"></i>
                                        <span class="sr-only">{{ __('ledger.file_inspector.status.source_state.not_applicable') }}</span>
                                    @endif
                                    {{ __('ledger.file_inspector.source.'.$chip['source']) }}
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </x-mary-alert>
        @elseif ($hasPreviewText && $file && ($file->ocr_processed_at ?? false))
            @php
                $isImageFile = str_starts_with($file?->original_mime_type ?? '', 'image/');
                $isPdfFile = ($file?->original_mime_type ?? ($file?->mime ?? '')) === 'application/pdf';
            @endphp
            @if ($isPdfFile)
                <x-mary-alert icon="o-information-circle" class="alert-info alert-soft shadow-sm">
                    <div class="flex flex-col gap-1">
                        <span
                            class="text-sm font-medium">{{ __('ledger.file_inspector.status.ocr_pdf_notice') }}</span>
                        {{-- OCR Optimized Download (Only if exists) --}}
                        @if ($file->ocr_pdf_path ?? false)
                            <a href="{{ route('file.download-ocr-pdf', ['tenant' => $tenantId, 'attachedFile' => $file->id]) }}"
                                class="btn btn-xs btn-ghost gap-1 self-start" download>
                                <i class="fa-solid fa-file-pdf text-error"></i>
                                {{ __('ledger.file_inspector.actions.download_optimized_pdf') }}
                            </a>
                        @endif
                    </div>
                </x-mary-alert>
            @endif
        @endif
    </div>

    {{-- MAIN CONTENT: 全ソース事前描画、Alpine x-show で切替（サーバーアクセスなし） --}}
    @if (!$isProcessing && (!$isError || $hasAnyCompletedSource))
        <div class="relative group border border-base-300 rounded-xl bg-base-200/30 overflow-hidden shadow-inner flex flex-col">

            {{-- Content Body --}}
            <div class="p-4 text-sm leading-relaxed relative"
                 :class="(isExpanded[currentSource] ?? false) ? 'overflow-y-auto' : 'overflow-y-hidden max-h-[40vh]'"
                 style="scrollbar-width: thin;" id="{{ $contentAreaId }}">

                {{-- VLM Rendered --}}
                <div x-show="isActive('vlm', 'rendered')" x-cloak>
                    @if (!empty($texts['vlm']))
                        @php
                            // 整形表示に渡す Markdown だけ、画像参照を解決する（#423）。
                            // 保存済みの画像が無い参照は ![](...) ごと取り除く。
                            $vlmRenderMarkdown = app(\App\Services\AttachedFile\VlmImageResolver::class)
                                ->resolve($texts['vlm'], $this->file, $tenantId);
                        @endphp
                        <div class="prose prose-sm max-w-none dark:prose-invert prose-headings:font-bold prose-headings:text-base prose-p:my-2 prose-pre:bg-base-300 prose-pre:text-base-content"
                             x-data="{ vlmHtml: @js(Str::markdown($vlmRenderMarkdown)) }">
                            <div x-html="vlmHtml"></div>
                        </div>
                    @else
                        <div class="text-base-content/50 italic text-center py-10">{{ __('ledger.file_inspector.status.no_text') }}</div>
                    @endif
                </div>

                {{-- VLM Raw Markdown --}}
                <div x-show="isActive('vlm', 'raw')" x-cloak class="relative">
                    <div class="flex justify-end mb-2">
                        <div class="join bg-base-200 rounded-lg"
                             role="group"
                             aria-label="{{ __('ledger.file_inspector.table_format.label') }}">
                            <button type="button"
                                    @click="setTableFormat('pipe')"
                                    class="join-item btn btn-xs border-none"
                                    :class="isTableFormat('pipe') ? 'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'">
                                {{ __('ledger.file_inspector.table_format.pipe') }}
                            </button>
                            <button type="button"
                                    @click="setTableFormat('html')"
                                    class="join-item btn btn-xs border-none"
                                    :class="isTableFormat('html') ? 'btn-white shadow-sm text-primary font-bold' : 'btn-ghost opacity-70 hover:opacity-100'">
                                {{ __('ledger.file_inspector.table_format.html') }}
                            </button>
                        </div>
                    </div>
                    <div x-show="rawPreviewLoading && rawPreviewText === null" class="py-10 flex justify-center">
                        <span class="loading loading-spinner loading-md"></span>
                    </div>
                    <pre x-show="!rawPreviewLoading || rawPreviewText !== null"
                         x-text="rawPreviewText"
                         class="font-mono whitespace-pre-wrap break-words text-base-content/80 text-sm bg-base-100 p-4 rounded border border-base-300"></pre>
                </div>

                {{-- Tika --}}
                <div x-show="isActive('tika')" x-cloak>
                    @if (!empty($texts['tika']))
                        <pre class="font-mono whitespace-pre-wrap break-words text-base-content/80 text-sm">{!! $texts['tika'] !!}</pre>
                    @else
                        <div class="text-base-content/50 italic text-center py-10">{{ __('ledger.file_inspector.status.no_text') }}</div>
                    @endif
                </div>

                {{-- Structured JSON --}}
                <div x-show="isActive('structured')" x-cloak>
                    @if (!empty($texts['structured']))
                        <pre class="bg-base-100 p-4 rounded-lg border border-base-200 overflow-x-auto"><code class="language-json text-sm font-mono">{{ $texts['structured'] }}</code></pre>
                    @else
                        <div class="text-base-content/50 italic text-center py-10">{{ __('ledger.file_inspector.status.no_text') }}</div>
                    @endif
                </div>

                {{-- Expand button (Alpine-driven, per-source, overflow-aware) --}}
                <div x-show="overflowDetected && !(isExpanded[currentSource] ?? false)"
                     class="absolute bottom-0 left-0 right-0 h-32 bg-gradient-to-t from-base-100 via-base-100/90 to-transparent flex items-end justify-center pb-6 z-10">
                    <button @click="isExpanded[currentSource] = true" class="btn btn-primary shadow-lg gap-2 animate-bounce">
                        <i class="fa-solid fa-arrows-down-to-line"></i>
                        {{ __('ledger.file_inspector.actions.show_all') }}
                    </button>
                </div>
            </div>

            {{-- Actions Footer --}}
            <div class="bg-base-100/50 p-2 border-t border-base-200 flex justify-between items-center backdrop-blur-sm"
                 wire:key="actions-footer-{{ $this->fileId }}">
                <div class="flex gap-2">
                    <button x-show="isExpanded[currentSource] ?? false"
                            @click="collapse()"
                            class="btn btn-xs btn-ghost gap-1">
                        <i class="fa-solid fa-chevron-up"></i>
                        {{ __('ledger.file_inspector.actions.show_less') }}
                    </button>
                </div>

                <div class="flex gap-2">
                    {{-- Copy --}}
                    <button @click="copyText()"
                        class="btn btn-sm btn-ghost hover:btn-primary gap-2 min-w-[100px]"
                        :disabled="actionState.copy.loading || actionState.download.loading">
                        <span x-show="actionState.copy.loading" class="loading loading-spinner loading-xs"></span>
                        <i x-show="actionState.copy.success" class="fa-solid fa-check text-success"></i>
                        <i x-show="!actionState.copy.loading && !actionState.copy.success" class="fa-solid fa-copy"></i>
                        <span class="hidden sm:inline">{{ __('ledger.file_inspector.actions.copy') }}</span>
                    </button>

                    <div class="w-px bg-base-300 h-6"></div>

                    {{-- Download --}}
                    <button @click="downloadFile()"
                        class="btn btn-sm btn-ghost hover:btn-primary gap-2 min-w-[100px]"
                        :disabled="actionState.download.loading || actionState.copy.loading">
                        <span x-show="actionState.download.loading" class="loading loading-spinner loading-xs"></span>
                        <i x-show="actionState.download.success" class="fa-solid fa-check text-success"></i>
                        <i x-show="!actionState.download.loading && !actionState.download.success" class="fa-solid fa-download"></i>
                        <span class="hidden sm:inline">{{ __('ledger.file_inspector.actions.download') }}</span>
                    </button>
                </div>
            </div>
        </div>
    @else
        {{-- 全ソース未取得 --}}
        <div class="text-center py-10 opacity-50">
            <i class="fa-solid fa-file-circle-xmark text-4xl mb-2"></i>
            <p>{{ __('ledger.file_inspector.status.no_text') }}</p>
        </div>
    @endif
</div>
