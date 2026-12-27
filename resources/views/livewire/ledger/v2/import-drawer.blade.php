@php
    use App\Imports\LedgerImport;

    $folderLabel = $this->folderLabel();
    $isRunning = $importing && ! $importFinished;
    $isDone = $importFinished && $runStatus === 'completed' && $runResult;
    $isFailed = $importFinished && $runStatus === 'failed';
    $counts = $preflight['counts'] ?? [];
    $modeMeta = [
        LedgerImport::MODE_UPDATE => ['icon' => 'o-arrow-path', 'key' => 'update'],
        LedgerImport::MODE_DESTOROY => ['icon' => 'o-arrows-right-left', 'key' => 'replace'],
        LedgerImport::MODE_INSERT => ['icon' => 'o-document-plus', 'key' => 'insert'],
    ];
    $currentMode = $modeMeta[(int) $importMode] ?? $modeMeta[LedgerImport::MODE_UPDATE];
    $isHistory = $activeTab === 'history';
    $importCount = (int) ($counts['updated'] ?? 0) + (int) ($counts['created'] ?? 0) + (int) ($counts['revived'] ?? 0) + (int) ($counts['filled_approved'] ?? 0) + (int) ($counts['changed_approved'] ?? 0);
    $importBlocked = ($counts['duplicate_id'] ?? 0) > 0
        || (($counts['owner_changed'] ?? 0) > 0 && ! $ownerChangeAcknowledged)
        || (($counts['changed_approved'] ?? 0) > 0 && ! $approvedValueChangeAcknowledged);
    $checkFailedNow = $checkFailed || $errors->has('importFile');
    $checking = $this->isChecking();
@endphp
<div data-import="root">
    {{-- A. 入口: 台帳の見出しのボタンと、取り込み中の印（IM-A02）。作成の権限があるときだけ呼ばれる。 --}}
    <x-mary-button
        wire:click="openModal"
        icon="o-arrow-down-tray"
        label="{{ __('ledger.import_entry.button') }}"
        class="btn-outline btn-secondary bg-base-200/30"
        spinner="openModal"
        data-import="open"
    />

    @if ($isRunning)
        <span wire:poll.3s="updateImportProgress" class="badge badge-info badge-soft gap-1 ml-2 cursor-pointer" wire:click="openModal" data-import="badge">
            <span class="loading loading-spinner loading-xs"></span>
            {{ $runProgressPercent !== null
                ? __('ledger.import_entry.badge_percent', ['percent' => $runProgressPercent])
                : __('ledger.import_progress.queued') }}
        </span>
    @endif

    {{-- 右のシート。閉じても取り込みは続く。背景の押下では閉じない（入力があるため）が、Esc と × と「閉じる」で閉じる。 --}}
    <x-v2.sheet :id="$dialogId" open="$wire.showModal" close="$wire.showModal = false" persistent ignore-self
                box-class="overflow-hidden bg-base-100 sm:w-[42rem]" data-import="sheet">
        @if ($showModal)
            <div class="ll-form flex h-full min-h-0 w-full flex-col bg-base-100" data-density="{{ $density }}" role="group" aria-labelledby="im-title">
                <header class="flex-none border-b border-base-300 px-4 pb-2 pt-3">
                    <div class="flex items-start gap-2">
                        <x-mary-icon :name="\App\Support\SectionIcon::of('import')" class="mt-1 h-5 w-5 flex-none" />
                        <div class="min-w-0 grow">
                            {{-- 見出しのアイコンは、題と副題の左に 1 つ置く --}}
                            <h2 id="im-title" data-icon-ok="題と副題の左に 1 つ置く" class="line-clamp-2 text-lg font-bold" data-m="取り込み: 見出し">{{ __('ledger.import_modal.title', ['name' => $ledgerDefine->title]) }}</h2>
                            @if ($folderLabel)
                                <div class="text-xs opacity-70" data-m="取り込み: 副題"><x-mary-icon name="o-folder" class="mr-1 inline h-3.5 w-3.5" />{{ $folderLabel }}</div>
                            @endif
                        </div>
                        <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn shrink-0" wire:click="closeModal" aria-label="{{ __('ledger.close') }}" title="{{ __('ledger.close') }}" data-import="close"><x-mary-icon name="o-x-mark" class="h-4 w-4" /></button>
                    </div>
                    <div role="tablist" class="tabs tabs-border mt-2" data-m="取り込み: タブ">
                        <a role="tab" wire:click.prevent="switchTab('import')" @class(['tab', 'tab-active' => ! $isHistory])>{{ __('ledger.import_modal.tab_import') }}</a>
                        <a role="tab" wire:click.prevent="switchTab('history')" @class(['tab', 'tab-active' => $isHistory])>{{ __('ledger.import_modal.tab_history') }}</a>
                    </div>
                </header>

                <div class="min-h-0 grow overflow-y-auto p-4">
                    @if ($isHistory)
                        {{-- IM-B13: 履歴。1 件ずつのカード。0 件は文だけ。 --}}
                        <div data-m="取り込み: 履歴" data-import="history">
                            @if ($historyRuns->isEmpty())
                                <p class="rounded-box border border-base-300 p-6 text-center text-sm opacity-60">{{ __('ledger.import_history.empty') }}</p>
                            @else
                                <ul class="divide-y divide-base-300 rounded-box border border-base-300">
                                    @foreach ($historyRuns as $run)
                                        @php
                                            $st = $run->status?->value;
                                            $stIcon = ['completed' => 'o-check-circle', 'failed' => 'o-x-circle', 'queued' => 'o-clock', 'running' => 'o-arrow-path'][$st] ?? 'o-clock';
                                            $remaining = $remainingAttachments[$run->id] ?? 0;
                                        @endphp
                                        <li class="p-3" wire:key="import-history-{{ $run->id }}">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono text-xs tabular-nums">{{ ($run->started_at ?? $run->created_at)?->format('Y-m-d H:i') }}</span>
                                                <span @class(['badge badge-sm badge-soft gap-1', 'badge-success' => $st === 'completed', 'badge-error' => $st === 'failed', 'badge-info' => ! in_array($st, ['completed', 'failed'], true)])><x-mary-icon :name="$stIcon" class="h-3 w-3" />{{ __('ledger.import_history.status.'.$st) }}</span>
                                                <span class="text-xs opacity-70">{{ __('ledger.import_history.mode.'.$run->mode?->value) }}</span>
                                            </div>
                                            <div class="mt-1 flex flex-wrap items-center gap-x-4 text-sm">
                                                <span class="opacity-80"><x-mary-icon name="o-user" class="mr-1 inline h-4 w-4" />{{ $run->user?->name ?? '?' }}</span>
                                                @if ($st === 'completed' && is_array($run->result))
                                                    <span class="text-xs">{{ __('ledger.import_history.result_summary', ['updated' => number_format($run->result['updated'] ?? 0), 'created' => number_format($run->result['created'] ?? 0)]) }}</span>
                                                @endif
                                            </div>
                                            @if ($st === 'failed' && $run->error)
                                                <div class="mt-1 break-words text-xs opacity-70">{{ \Illuminate\Support\Str::limit($run->error, 60) }}</div>
                                            @endif
                                            @if ($st === 'completed' && is_array($run->result) && ($run->result['attachment_pending'] ?? 0) > 0)
                                                <div class="mt-1 text-xs opacity-70">
                                                    @if ($remaining > 0)
                                                        {{ __('ledger.import_attach.remaining', ['count' => $remaining]) }}（{{ __('ledger.import_attach.import_number', ['id' => $run->id]) }}）
                                                    @else
                                                        {{ __('ledger.import_attach.all_attached') }}
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @else
                        {{-- 段階の印: 進んだ段階まで塗る。狭い幅は今の段階の語だけ。 --}}
                        <ol class="flex items-center gap-2" aria-label="{{ __('ledger.import_drawer.steps_label') }}" data-m="取り込み: 段階の印">
                            @foreach ([1, 2, 3] as $i)
                                <li @class(['flex min-w-0 items-center gap-2', 'grow' => $i < 3])>
                                    <span @class([
                                        'grid size-7 shrink-0 place-items-center rounded-full text-xs font-bold',
                                        'bg-primary-content text-base-100' => $i < $step,
                                        'bg-primary text-primary-content ring-2 ring-primary-content' => $i === $step,
                                        'bg-base-300' => $i > $step,
                                    ])>@if ($i < $step)<x-mary-icon name="o-check" class="h-4 w-4" />@else{{ $i }}@endif</span>
                                    <span @class(['truncate text-xs', 'font-bold' => $i === $step, 'opacity-60 hidden sm:inline' => $i !== $step])>{{ __('ledger.import_modal.step'.$i) }}</span>
                                    @if ($i < 3)
                                        <span @class(['h-0.5 grow rounded bg-base-300', '!bg-primary-content' => $i < $step])></span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>

                        @if ($step === 1)
                            {{-- ===== 1 段目: 取り込み方とファイル ===== --}}
                            <div class="mt-4 space-y-4">
                                {{-- IM-B08: 編集が止まる旨。1 段目だけの静かな帯。 --}}
                                <div class="flex items-start gap-2 rounded-box bg-base-200 p-3 text-sm" data-testid="import-edit-stop-notice">
                                    <x-mary-icon name="o-information-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                                    <span>{{ __('ledger.import_edit.import_page_notice') }}</span>
                                </div>

                                <fieldset class="space-y-2" wire:loading.attr="disabled" wire:target="importFile,importMode" data-m="取り込み: 取り込み方の選択">
                                    <legend class="mb-2 text-sm font-semibold">{{ __('ledger.import_modal.mode_heading') }}</legend>
                                    @foreach ($modeMeta as $modeValue => $meta)
                                        @php
                                            $modeAllowed = $allowedModes[$modeValue] ?? false;
                                            $modeActive = $modeAllowed && (int) $importMode === $modeValue;
                                        @endphp
                                        <label
                                            wire:key="import-mode-{{ $modeValue }}"
                                            @class([
                                                'flex items-start gap-3 rounded-box border-2 p-3',
                                                'cursor-pointer',
                                                'border-primary-content/60 bg-primary/20' => $modeActive,
                                                'border-base-300 hover:bg-base-200' => ! $modeActive && $modeAllowed,
                                                'border-base-300 opacity-50 cursor-not-allowed' => ! $modeAllowed,
                                            ])
                                            title="{{ $modeAllowed ? '' : __('ledger.not_allow_create') }}"
                                        >
                                            <input type="radio" wire:model.live="importMode" value="{{ $modeValue }}" class="radio radio-sm mt-1 shrink-0" @disabled(! $modeAllowed) />
                                            <span @class(['grid size-8 shrink-0 place-items-center rounded-full', 'bg-primary text-primary-content' => $modeActive, 'bg-base-200' => ! $modeActive])><x-mary-icon :name="$meta['icon']" class="h-4 w-4" /></span>
                                            <span class="min-w-0">
                                                <span class="block font-semibold">{{ __('ledger.import_modal.mode.'.$meta['key'].'.label') }}</span>
                                                <span class="block text-sm opacity-70">{{ __('ledger.import_modal.mode.'.$meta['key'].'.description') }}</span>
                                                @if ($meta['key'] === 'replace')
                                                    <span class="mt-1 inline-flex items-center gap-1 text-xs ll-warn-text"><x-mary-icon name="o-exclamation-triangle" class="h-3.5 w-3.5" />{{ __('ledger.import_drawer.mode_replace_warning') }}</span>
                                                @endif
                                                @unless ($modeAllowed)
                                                    <span class="mt-1 block text-xs ll-warn-text">{{ __('ledger.import_modal.mode_not_allowed') }}</span>
                                                @endunless
                                            </span>
                                        </label>
                                    @endforeach
                                </fieldset>

                                <div x-data="{ dragging: false }"
                                     x-on:livewire-upload-start="setTimeout(() => $el.parentElement.querySelector('[data-import=checking]')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), 150)"
                                     x-on:drop.prevent="dragging = false; $refs.importFileInput.files = $event.dataTransfer.files; $refs.importFileInput.dispatchEvent(new Event('change'));"
                                     x-on:dragover.prevent="dragging = true"
                                     x-on:dragleave.prevent="dragging = false"
                                     :class="dragging ? 'border-primary bg-primary/5' : ''"
                                     @class(['rounded-box border-2 p-6 text-center', 'border-dashed border-base-300' => ! $importFile, 'border-solid border-base-300 bg-base-200/50' => (bool) $importFile])
                                     data-m="取り込み: ファイルの置き場">
                                    @if (! $importFile)
                                        <x-mary-icon name="o-table-cells" class="mx-auto h-8 w-8 opacity-60" />
                                        <div class="mt-2 font-semibold">{{ __('ledger.import_modal.dropzone_title') }}</div>
                                        <div class="mt-2 text-sm opacity-70">{{ __('ledger.import_modal.dropzone_or') }}</div>
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" @click="$refs.importFileInput.click()" data-m="取り込み: ファイルを選ぶ">
                                            <x-mary-icon name="o-folder-open" class="h-4 w-4" />{{ __('ledger.import_modal.dropzone_pick') }}
                                        </button>
                                        <div class="mt-2 text-xs opacity-70">{{ __('ledger.import_drawer.dropzone_limit') }}</div>
                                    @else
                                        <div class="flex flex-wrap items-center justify-center gap-2">
                                            <x-mary-icon name="o-table-cells" class="h-6 w-6" />
                                            <span class="font-mono text-sm">{{ $importFile->getClientOriginalName() }}</span>
                                            @if (($preflight['row_count'] ?? null) !== null)
                                                <span class="text-xs opacity-70">{{ __('ledger.import_drawer.file_rows', ['count' => number_format($preflight['row_count'])]) }}</span>
                                            @endif
                                            <button type="button" class="btn btn-soft btn-xs ll-tap-secondary" wire:click="resetFile"><x-mary-icon name="o-x-mark" class="h-4 w-4" />{{ __('ledger.import_drawer.file_remove') }}</button>
                                        </div>
                                    @endif
                                    {{-- 入力は 1 つだけ。選び直しのたびに作り直し、同じ名前のファイルを選び直しても change が届くようにする。 --}}
                                    <input type="file" x-ref="importFileInput" wire:key="import-file-input-{{ $fileInputNonce }}" wire:model.live="importFile" class="hidden" accept=".csv,text/csv" />
                                </div>

                                {{-- IM-B09: 確認中。確認は裏の処理で動く。アップロードと依頼の間は wire:loading、依頼のあとは結果が届くまで 1 秒ごとに確かめる。 --}}
                                @if ($checking)
                                    <div data-import="checking" wire:poll.1s="pollCheck" role="status" class="flex items-start gap-3 rounded-box bg-base-200 p-3 text-sm" data-m="取り込み: 確認中">
                                        <span class="loading loading-spinner loading-sm mt-0.5"></span>
                                        <div>
                                            <div class="font-semibold">{{ __('ledger.import_preflight.checking') }}</div>
                                            <p class="mt-1 opacity-80">{{ __('ledger.import_drawer.checking_hint') }}</p>
                                        </div>
                                    </div>
                                @else
                                    <div data-import="checking" wire:loading.flex wire:target="importFile,importMode" role="status" class="items-start gap-3 rounded-box bg-base-200 p-3 text-sm" data-m="取り込み: 確認中">
                                        <span class="loading loading-spinner loading-sm mt-0.5"></span>
                                        <div>
                                            <div class="font-semibold">{{ __('ledger.import_preflight.checking') }}</div>
                                            <p class="mt-1 opacity-80">{{ __('ledger.import_drawer.checking_hint') }}</p>
                                        </div>
                                    </div>
                                @endif

                                @if ($checkFailedNow)
                                    <div role="alert" x-init="$nextTick(() => $el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }))" class="alert alert-error alert-soft items-start" data-m="取り込み: 確認できなかった" data-import="check-failed">
                                        <x-mary-icon name="o-x-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                                        <div>
                                            <div class="font-semibold">{{ __('ledger.import_drawer.check_failed_title') }}</div>
                                            <p class="mt-1 text-sm">{{ match (true) { $checkFailedReason === 'too_many_rows' => __('ledger.import_drawer.check_failed_too_many'), $checkFailedReason === 'timeout' => __('ledger.import_drawer.check_failed_timeout'), $checkFailed => __('ledger.import_drawer.check_failed_body'), default => $errors->first('importFile') } }}</p>
                                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" wire:click="resetFile"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" />{{ __('ledger.import_modal.reselect_file') }}</button>
                                        </div>
                                    </div>
                                @endif

                                <div class="flex flex-wrap items-start gap-x-4 gap-y-1 text-xs">
                                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary" wire:click="downloadSampleCsv" data-m="取り込み: 見本の CSV"><x-mary-icon name="o-arrow-down-tray" class="h-4 w-4" />{{ __('ledger.import_drawer.sample_csv_button') }}</button>
                                    <span class="min-w-0 text-xs opacity-70">{{ __('ledger.import_drawer.sample_csv_note') }} {{ __('ledger.import_drawer.sample_csv_attach_note') }}</span>
                                </div>
                            </div>
                        @elseif ($step === 2)
                            {{-- ===== 2 段目: 内容を確認 ===== --}}
                            <div class="mt-4 space-y-3">
                                <div class="flex flex-wrap items-center gap-3 rounded-box bg-base-200 p-3" data-m="取り込み: 選んだファイル">
                                    <span class="grid size-9 shrink-0 place-items-center rounded-full bg-base-100"><x-mary-icon name="o-table-cells" class="h-5 w-5" /></span>
                                    <div class="min-w-0 grow">
                                        <div class="truncate font-mono text-sm font-semibold">{{ $importFile?->getClientOriginalName() }}</div>
                                        <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs">
                                            <span class="badge badge-ghost badge-sm gap-1"><x-mary-icon :name="$currentMode['icon']" class="h-3 w-3" />{{ __('ledger.import_modal.mode.'.$currentMode['key'].'.label') }}</span>
                                            <span class="whitespace-nowrap font-mono tabular-nums opacity-70">{{ __('ledger.import_drawer.file_rows', ['count' => number_format((int) ($preflight['row_count'] ?? 0))]) }}</span>
                                        </div>
                                    </div>
                                    <button type="button" class="btn btn-soft btn-sm ll-tap-secondary shrink-0" wire:click="resetFile"><x-mary-icon name="o-arrow-uturn-left" class="h-4 w-4" />{{ __('ledger.import_modal.reselect_file') }}</button>
                                </div>

                                @error('importFile')
                                    <div role="alert" class="alert alert-error alert-soft items-start" data-import="run-blocked"><x-mary-icon name="o-x-circle" class="mt-0.5 h-5 w-5 shrink-0" /><span class="text-sm">{{ $message }}</span></div>
                                @enderror

                                @if (($counts['duplicate_id'] ?? 0) > 0)
                                    <div role="alert" class="alert alert-error alert-soft items-start" data-m="取り込み: ID の重複">
                                        <x-mary-icon name="o-x-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                                        <div class="w-full">
                                            @php
                                                $duplicateSamples = $preflight['duplicate_samples'] ?? [];
                                                // 控えた ID の余分な行の合計が全体の件数に届かなければ、控えの外にも重複がある。
                                                $shownExtraRows = collect($duplicateSamples)->sum(fn ($sample) => count($sample['lines']) - 1);
                                                $hasMoreDuplicates = $shownExtraRows < (int) $counts['duplicate_id'];
                                            @endphp
                                            <div class="font-semibold">{{ __('ledger.import_drawer.duplicate_title') }}</div>
                                            <p class="mt-1 text-sm">{{ __('ledger.import_drawer.duplicate_body') }}</p>
                                            @if ($duplicateSamples !== [])
                                                <ul class="mt-2 space-y-0.5 text-sm" data-import="duplicate-list">
                                                    @foreach ($duplicateSamples as $sample)
                                                        <li class="tabular-nums" wire:key="import-dup-{{ $sample['id'] }}">{{ __('ledger.import_drawer.duplicate_item', ['id' => $sample['id'], 'lines' => implode('、', array_map('number_format', $sample['lines']))]) }}</li>
                                                    @endforeach
                                                </ul>
                                                @if ($hasMoreDuplicates)
                                                    <p class="text-xs opacity-70">{{ __('ledger.import_drawer.duplicate_more', ['count' => count($duplicateSamples)]) }}</p>
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                @endif

                                @include('livewire.ledger.v2.partials.import-tally', ['rows' => [
                                    ['label' => __('ledger.import_modal.stat_updated'), 'value' => (int) ($counts['updated'] ?? 0), 'desc' => ($counts['returns_to_draft'] ?? 0) > 0 ? __('ledger.import_modal.stat_updated_desc', ['count' => number_format($counts['returns_to_draft'])]) : '', 'icon' => 'o-arrow-path', 'targets' => $targetSamples['updated'] ?? []],
                                    ['label' => __('ledger.import_modal.stat_created'), 'value' => (int) ($counts['created'] ?? 0) + (int) ($counts['revived'] ?? 0), 'icon' => 'o-plus'],
                                    ['label' => __('ledger.import_modal.stat_unchanged'), 'value' => (int) ($counts['unchanged'] ?? 0), 'desc' => __('ledger.import_modal.stat_unchanged_desc'), 'icon' => 'o-equals'],
                                    ['label' => __('ledger.import_modal.stat_rejected'), 'value' => (int) ($counts['rejected'] ?? 0), 'icon' => 'o-no-symbol', 'tone' => 'warning', 'targets' => $targetSamples['rejected'] ?? []],
                                ], 'dm' => '取り込み: 件数の集計'])

                                @if ($checkCsvUrl)
                                    {{-- IM-B06: 画面の例は先頭だけなので、全件はここで受け取る。受け取れなかったときに確認の画面を失わないよう、別のタブで開く。 --}}
                                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1" data-import="check-csv">
                                        <a href="{{ $checkCsvUrl }}" target="_blank" rel="noopener" class="btn btn-soft btn-sm ll-tap-secondary" data-m="取り込み: 確認結果の CSV"><x-mary-icon name="o-arrow-down-tray" class="h-4 w-4" />{{ __('ledger.import_drawer.check_csv_button') }}</a>
                                        <span class="w-full min-w-0 text-xs opacity-70 sm:w-auto">{{ __('ledger.import_drawer.check_csv_note') }}</span>
                                    </div>
                                @endif

                                @php
                                    // 書き換えを先に、空欄の補填を後に並べる。注意が要るのは書き換えのほう。
                                    $approvedTargets = collect(['changed_approved' => 'approved_rewrite', 'filled_approved' => 'approved_fill'])
                                        ->flatMap(fn (string $label, string $kind) => array_map(fn (array $t) => $t + ['tag' => __('ledger.import_drawer.'.$label)], $targetSamples[$kind] ?? []))
                                        ->values()->all();
                                    $approvedTotal = (int) ($counts['changed_approved'] ?? 0) + (int) ($counts['filled_approved'] ?? 0);
                                @endphp
                                @if (($counts['changed_approved'] ?? 0) === 0 && $approvedTotal > 0)
                                    <div role="note" class="flex items-start gap-3 rounded-box bg-base-200 p-3" data-import="approved-fill-only">
                                        <x-mary-icon name="o-shield-check" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" />
                                        <div class="w-full min-w-0">
                                            <div class="flex items-center gap-2"><span class="font-semibold">{{ __('ledger.import_drawer.approved_fill_only') }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($approvedTotal) }}</span></div>
                                            @include('livewire.ledger.v2.partials.import-targets', ['targets' => $approvedTargets, 'total' => $approvedTotal])
                                        </div>
                                    </div>
                                @endif
                                @if (($counts['changed_approved'] ?? 0) > 0)
                                    <div role="alert" class="alert alert-warning alert-soft items-start" data-m="取り込み: 承認済みの書き換え">
                                        <x-mary-icon name="o-shield-exclamation" class="mt-0.5 h-5 w-5 shrink-0" />
                                        <div class="w-full">
                                            <div class="font-semibold">{{ __('ledger.import_drawer.approved_title') }}</div>
                                            <dl class="mt-1 space-y-1 text-sm">
                                                <div class="flex items-center gap-2"><dt>{{ __('ledger.import_drawer.approved_rewrite') }}</dt><dd><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($counts['changed_approved']) }}</span></dd></div>
                                                <div class="flex items-center gap-2"><dt>{{ __('ledger.import_drawer.approved_fill') }}</dt><dd><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($counts['filled_approved'] ?? 0) }}</span></dd></div>
                                            </dl>
                                            <p class="mt-1 text-sm opacity-80">{{ __('ledger.import_drawer.approved_note') }}</p>
                                            @include('livewire.ledger.v2.partials.import-targets', ['targets' => $approvedTargets, 'total' => $approvedTotal])
                                            <label @class(['mt-3 flex cursor-pointer items-center gap-3 rounded-box border-2 bg-base-100 p-3 text-sm text-base-content transition-colors', 'border-warning-content/60' => $approvedValueChangeAcknowledged, 'border-base-300 hover:border-warning-content/40' => ! $approvedValueChangeAcknowledged]) data-m="取り込み: 確認のチェック">
                                                <input type="checkbox" wire:model.live="approvedValueChangeAcknowledged" class="checkbox checkbox-warning" />
                                                <span class="font-semibold">{{ __('ledger.import_drawer.approved_ack') }}</span>
                                                @if ($approvedValueChangeAcknowledged)<x-mary-icon name="o-check-circle" class="ml-auto h-5 w-5 shrink-0 ll-warn-text" data-gap-ok="選んだ印は押せるカードの右端" />@endif
                                            </label>
                                            @error('approvedValueChangeAcknowledged')
                                                <div class="mt-1 text-xs text-error" role="alert">{{ $message }}</div>
                                            @enderror
                                        </div>
                                    </div>
                                @endif

                                @if (($counts['owner_changed'] ?? 0) > 0)
                                    @php
                                        $ownerTotal = (int) $counts['owner_changed'];
                                        $ownerSamples = $preflight['owner_change_samples'] ?? [];
                                    @endphp
                                    <div role="alert" class="alert alert-warning alert-soft items-start" data-m="取り込み: 作成者と更新者の書き換え">
                                        <x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-5 w-5 shrink-0" />
                                        <div class="w-full min-w-0" x-data="{ ownerOpen: false }">
                                            <div class="flex flex-wrap items-center gap-2"><span class="font-semibold">{{ __('ledger.import_drawer.owner_title') }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ __('ledger.import_drawer.owner_count', ['count' => number_format($ownerTotal)]) }}</span></div>
                                            <p class="mt-1 text-sm">{{ __('ledger.import_drawer.owner_creator_note') }}</p>
                                            <p class="text-sm opacity-80">{{ __('ledger.import_drawer.owner_logged_note') }}</p>
                                            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" :aria-expanded="ownerOpen" @click="ownerOpen = ! ownerOpen" data-m="取り込み: 書き換える箇所を見る">
                                                <x-mary-icon name="o-list-bullet" class="h-4 w-4" />
                                                <span x-text="ownerOpen ? @js(__('ledger.import_drawer.owner_hide')) : @js(__('ledger.import_drawer.owner_show'))">{{ __('ledger.import_drawer.owner_show') }}</span>
                                            </button>
                                            <div x-show="ownerOpen" x-cloak class="mt-2 rounded-box border border-base-300 bg-base-100 p-3 text-base-content" data-m="取り込み: 書き換える箇所の表">
                                                <p class="text-xs opacity-70">{{ $ownerTotal > count($ownerSamples) ? __('ledger.import_drawer.owner_shown_partial', ['total' => number_format($ownerTotal), 'shown' => number_format(count($ownerSamples))]) : __('ledger.import_drawer.owner_shown_all', ['total' => number_format($ownerTotal)]) }}</p>
                                                <div class="mt-2 max-h-56 overflow-auto" tabindex="0" aria-label="{{ __('ledger.import_drawer.owner_table_label') }}">
                                                    <table class="table table-xs hidden sm:table">
                                                        <thead><tr>
                                                            <th class="sticky top-0 bg-base-100">{{ __('ledger.import_owner_change.column_ledger') }}</th>
                                                            <th class="sticky top-0 bg-base-100">{{ __('ledger.import_owner_change.column_field') }}</th>
                                                            <th class="sticky top-0 bg-base-100">{{ __('ledger.import_owner_change.column_from') }}</th>
                                                            <th class="sticky top-0 bg-base-100">{{ __('ledger.import_owner_change.column_to') }}</th>
                                                        </tr></thead>
                                                        <tbody>
                                                            @foreach ($ownerSamples as $change)
                                                                <tr wire:key="owner-change-{{ $change['ledger_id'] }}-{{ $change['field'] }}">
                                                                    <td class="font-mono tabular-nums">{{ $change['ledger_id'] }}</td>
                                                                    <td>{{ __('ledger.import_owner_change.field_'.$change['field']) }}</td>
                                                                    <td>{{ $change['from'] }}</td>
                                                                    <td @class(['font-bold ll-warn-text' => $change['to_outside']])>{{ $change['to'] }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                    <div class="sm:hidden">
                                                        <div class="sticky top-0 bg-base-100 pb-1 text-xs font-semibold">{{ __('ledger.import_drawer.owner_narrow_heading') }}</div>
                                                        <ul class="divide-y divide-base-300 text-sm">
                                                            @foreach ($ownerSamples as $change)
                                                                <li class="py-1.5" wire:key="owner-change-n-{{ $change['ledger_id'] }}-{{ $change['field'] }}">
                                                                    <div><span class="font-mono tabular-nums">{{ $change['ledger_id'] }}</span><span class="ml-2 text-xs opacity-70">{{ __('ledger.import_owner_change.field_'.$change['field']) }}</span></div>
                                                                    <div class="break-words">{{ $change['from'] }} → <span @class(['font-bold ll-warn-text' => $change['to_outside']])>{{ $change['to'] }}</span></div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>
                                            <label @class(['mt-3 flex cursor-pointer items-center gap-3 rounded-box border-2 bg-base-100 p-3 text-sm text-base-content transition-colors', 'border-warning-content/60' => $ownerChangeAcknowledged, 'border-base-300 hover:border-warning-content/40' => ! $ownerChangeAcknowledged]) data-m="取り込み: 確認のチェック(作成者)">
                                                <input type="checkbox" wire:model.live="ownerChangeAcknowledged" class="checkbox checkbox-warning" />
                                                <span class="font-semibold">{{ __('ledger.import_drawer.owner_ack') }}</span>
                                                @if ($ownerChangeAcknowledged)<x-mary-icon name="o-check-circle" class="ml-auto h-5 w-5 shrink-0 ll-warn-text" data-gap-ok="選んだ印は押せるカードの右端" />@endif
                                            </label>
                                            @error('ownerChangeAcknowledged')
                                                <div class="mt-1 text-xs text-error" role="alert">{{ $message }}</div>
                                            @enderror
                                        </div>
                                    </div>
                                @endif

                                @if (($counts['attachment_pending'] ?? 0) > 0)
                                    <div role="note" class="flex items-start gap-3 rounded-box bg-base-200 p-3" data-m="取り込み: 添付待ち">
                                        <x-mary-icon name="o-paper-clip" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" />
                                        <div class="w-full">
                                            <div class="flex items-center gap-2"><span class="font-semibold">{{ __('ledger.import_drawer.attach_title') }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($counts['attachment_pending']) }}</span></div>
                                            <p class="mt-1 text-sm">{{ __('ledger.import_drawer.attach_guidance') }}</p>
                                            <p class="text-xs opacity-70">{{ __('ledger.import_drawer.attach_guidance_sub') }}</p>
                                        </div>
                                    </div>
                                @endif

                                @if (($counts['attachment_reused'] ?? 0) > 0)
                                    <div class="flex items-center gap-2 text-sm opacity-80"><x-mary-icon name="o-document-duplicate" class="h-4 w-4 shrink-0" /><span class="grow">{{ __('ledger.import_drawer.extra_reused') }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($counts['attachment_reused']) }}</span></div>
                                @endif

                                @php
                                    $otherResultKeys = [
                                        ['numeric_date_kept', 'o-calendar-days'],
                                        ['timestamp_fallback', 'o-clock'],
                                        ['archived', 'o-archive-box'],
                                    ];
                                    $hasStatusBreakdown = ! empty($counts['by_status']) && array_sum($counts['by_status']) > 0;
                                    $hasOtherResults = $hasStatusBreakdown
                                        || collect($otherResultKeys)->contains(fn ($pair) => ($counts[$pair[0]] ?? 0) > 0);
                                @endphp
                                {{-- 中身が 1 つも無いときは、空のカードを出さない（新規のみの取り込みなど） --}}
                                @if ($hasOtherResults)
                                <details class="collapse collapse-arrow border border-base-300" data-import="other-results">
                                    <summary class="collapse-title text-sm">{{ __('ledger.import_modal.other_results') }}</summary>
                                    <div class="collapse-content space-y-1 text-sm opacity-80">
                                        @foreach ($otherResultKeys as [$key, $icon])
                                            @if (($counts[$key] ?? 0) > 0)
                                                <div class="flex items-center gap-2" title="{{ __('ledger.import_preflight.'.$key, ['count' => $counts[$key]]) }}"><x-mary-icon :name="$icon" class="h-4 w-4 shrink-0" /><span class="grow">{{ __('ledger.import_tally.'.$key) }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($counts[$key]) }}</span></div>
                                            @endif
                                        @endforeach
                                        @if ($hasStatusBreakdown)
                                            <div class="pt-1 text-xs opacity-70">{{ __('ledger.import_preflight.status_breakdown_heading') }}</div>
                                            @foreach ($counts['by_status'] as $statusValue => $statusCount)
                                                @if ($statusCount > 0)
                                                    <div class="flex items-center gap-2" wire:key="import-status-{{ $statusValue }}"><x-mary-icon name="o-tag" class="h-4 w-4 shrink-0" /><span class="grow">{{ \App\Enums\WorkflowStatus::from($statusValue)->label() }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($statusCount) }}</span></div>
                                                @endif
                                            @endforeach
                                        @endif
                                    </div>
                                </details>
                                @endif
                            </div>
                        @else
                            {{-- ===== 3 段目: 取り込み ===== --}}
                            <div class="mt-4 space-y-3">
                                @if ($isRunning)
                                    <div class="rounded-box border border-base-300 p-4" data-m="取り込み: 実行中" data-import="running">
                                        <div class="flex flex-wrap items-center gap-2 font-semibold">
                                            <span class="loading loading-spinner loading-sm"></span>
                                            {{ $runStatus === 'queued' ? __('ledger.import_progress.queued') : __('ledger.import_progress.running') }}
                                            @if ($currentRunId)<span class="text-xs font-normal opacity-70">{{ __('ledger.import_attach.import_number', ['id' => $currentRunId]) }}</span>@endif
                                        </div>
                                        @if ($runTotalRows > 0)
                                            <progress class="progress progress-primary mt-3 w-full" value="{{ $runProcessedRows }}" max="{{ $runTotalRows }}" aria-label="{{ __('ledger.import_progress.running') }}"></progress>
                                            <div class="mt-1 flex flex-wrap items-center gap-x-3 text-xs" aria-live="polite">
                                                <span class="font-mono tabular-nums">{{ __('ledger.import_modal.rows_progress', ['processed' => number_format($runProcessedRows), 'total' => number_format($runTotalRows), 'percent' => $runProgressPercent ?? 0]) }}</span>
                                                @if ($runRemainingLabel)
                                                    <span class="inline-flex items-center gap-1 opacity-70" data-m="取り込み: 残り時間の目安"><x-mary-icon name="o-clock" class="h-4 w-4" />{{ $runRemainingLabel }}</span>
                                                @endif
                                            </div>
                                        @endif
                                        <p class="mt-3 text-sm opacity-80">{{ __('ledger.import_modal.continues_in_background') }}</p>
                                        <p class="mt-1 text-xs opacity-70">{{ __('ledger.import_modal.single_import_notice') }}</p>
                                    </div>
                                @elseif ($isFailed)
                                    <div role="alert" class="alert alert-error alert-soft items-start" data-m="取り込み: 失敗" data-import="failed">
                                        <x-mary-icon name="o-x-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                                        <div class="min-w-0" x-data="{ errOpen: false }">
                                            <div class="font-semibold">{{ __('ledger.import_progress.failed') }}</div>
                                            @if ($runError)
                                                <div class="mt-1 text-sm">
                                                    <b>{{ __('ledger.import_progress.error_heading') }}</b>
                                                    <div class="mt-0.5 break-words" :class="errOpen ? 'max-h-60 overflow-auto font-mono text-xs' : 'line-clamp-3'">{{ $runError }}</div>
                                                    @if (mb_strlen($runError) > 120 || substr_count($runError, "\n") > 2)
                                                        <button type="button" class="btn btn-soft btn-xs ll-tap-secondary mt-1" :aria-expanded="errOpen" @click="errOpen = ! errOpen" data-m="取り込み: 失敗の理由を全部見る">
                                                            <x-mary-icon name="o-list-bullet" class="h-4 w-4" />
                                                            <span x-text="errOpen ? @js(__('ledger.import_drawer.error_show_less')) : @js(__('ledger.import_drawer.error_show_all'))">{{ __('ledger.import_drawer.error_show_all') }}</span>
                                                        </button>
                                                    @endif
                                                </div>
                                            @endif
                                            <div class="mt-1 text-sm">{{ __('ledger.import_drawer.failed_note') }}</div>
                                        </div>
                                    </div>
                                @elseif ($isDone)
                                    @php
                                        $extras = [
                                            ['label' => __('ledger.import_drawer.extra_archived'), 'value' => (int) ($runResult['archived'] ?? 0), 'desc' => __('ledger.import_drawer.extra_archived_desc'), 'icon' => 'o-archive-box'],
                                            ['label' => __('ledger.import_drawer.extra_changed_approved'), 'value' => (int) ($runResult['changed_approved'] ?? 0), 'icon' => 'o-shield-exclamation', 'tone' => 'warning'],
                                            ['label' => __('ledger.import_drawer.extra_filled_approved'), 'value' => (int) ($runResult['filled_approved'] ?? 0), 'icon' => 'o-shield-check'],
                                            ['label' => __('ledger.import_drawer.extra_revived'), 'value' => (int) ($runResult['revived'] ?? 0), 'desc' => __('ledger.import_drawer.extra_revived_desc'), 'icon' => 'o-arrow-uturn-left'],
                                            ['label' => __('ledger.import_drawer.extra_blocked'), 'value' => (int) ($runResult['approved_change_blocked'] ?? 0), 'desc' => __('ledger.import_drawer.extra_blocked_desc'), 'icon' => 'o-no-symbol', 'tone' => 'warning'],
                                            ['label' => __('ledger.import_drawer.extra_reused'), 'value' => (int) ($runResult['attachment_reused'] ?? 0), 'desc' => __('ledger.import_drawer.extra_reused_desc'), 'icon' => 'o-document-duplicate'],
                                            ['label' => __('ledger.import_drawer.extra_orphan'), 'value' => (int) ($runResult['orphan_rows'] ?? 0), 'desc' => __('ledger.import_drawer.extra_orphan_desc'), 'icon' => 'o-exclamation-triangle', 'tone' => 'warning'],
                                        ];
                                        $extras = array_map(fn (array $r) => $r + ['bar' => false], array_values(array_filter($extras, fn (array $r) => $r['value'] > 0)));
                                        $pending = (int) ($runResult['attachment_pending'] ?? 0);
                                        $remaining = $remainingAttachments[$currentRunId] ?? 0;
                                    @endphp
                                    <div class="space-y-3" data-m="取り込み: 結果" data-import="done">
                                        <div role="status" class="alert alert-success alert-soft items-start">
                                            <x-mary-icon name="o-check-circle" class="mt-0.5 h-5 w-5 shrink-0" />
                                            <div>
                                                <div class="font-semibold">{{ __('ledger.import_progress.completed') }}</div>
                                                <div class="text-xs opacity-80">{{ $runStartedAt }}@if ($runUserName) &middot; {{ $runUserName }}@endif @if ($runFilename) &middot; {{ $runFilename }}@endif</div>
                                            </div>
                                        </div>
                                        @include('livewire.ledger.v2.partials.import-tally', ['rows' => [
                                            ['label' => __('ledger.import_modal.stat_updated'), 'value' => (int) ($runResult['updated'] ?? 0), 'icon' => 'o-arrow-path'],
                                            ['label' => __('ledger.import_modal.stat_created'), 'value' => (int) ($runResult['created'] ?? 0) + (int) ($runResult['revived'] ?? 0), 'icon' => 'o-plus'],
                                            ['label' => __('ledger.import_modal.stat_unchanged'), 'value' => (int) ($runResult['unchanged'] ?? 0), 'desc' => __('ledger.import_modal.stat_unchanged_desc'), 'icon' => 'o-equals'],
                                            ['label' => __('ledger.import_modal.stat_rejected'), 'value' => (int) $rejectedRows, 'icon' => 'o-no-symbol', 'tone' => 'warning'],
                                        ], 'dm' => '取り込み: 結果の集計'])
                                        @if ($extras !== [])
                                            @include('livewire.ledger.v2.partials.import-tally', ['rows' => $extras, 'dm' => '取り込み: 結果の内訳（ほか）'])
                                        @endif

                                        {{-- IM-B14: 検索の索引。作成中と済みは灰色の 1 行。失敗だけ黄の帯。 --}}
                                        @if ($ragState === 'running')
                                            <div class="flex items-start gap-2 text-sm opacity-80" data-m="取り込み: 検索の索引（作成中）"><span class="loading loading-spinner loading-xs mt-1"></span>{{ __('ledger.import_modal.rag_indexing') }}</div>
                                        @elseif ($ragState === 'completed')
                                            <div class="flex items-start gap-2 text-sm opacity-80" data-m="取り込み: 検索の索引（済み）"><x-mary-icon name="o-check-circle" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.import_modal.rag_indexed') }}</div>
                                        @elseif ($ragState === 'failed')
                                            <div role="alert" class="alert alert-warning alert-soft items-start" data-m="取り込み: 検索の索引（失敗）"><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-5 w-5 shrink-0" /><span>{{ __('ledger.import_modal.rag_failed') }}</span></div>
                                        @endif

                                        @if ($pending > 0)
                                            <div role="note" class="flex items-start gap-3 rounded-box bg-base-200 p-3">
                                                <x-mary-icon name="o-paper-clip" class="mt-0.5 h-5 w-5 shrink-0 opacity-70" />
                                                <div class="w-full">
                                                    @if ($remaining > 0)
                                                        <div class="flex items-center gap-2"><span class="font-semibold">{{ __('ledger.import_drawer.attach_title') }}</span><span class="badge badge-sm border-base-300 bg-base-100 font-mono tabular-nums">{{ number_format($remaining) }}</span></div>
                                                        <p class="mt-1 text-sm">{{ __('ledger.import_drawer.attach_after') }}</p>
                                                    @else
                                                        <p class="text-sm">{{ __('ledger.import_attach.all_attached') }}</p>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endif
                    @endif
                </div>

                {{-- 操作の帯（IM-B03、IM-B05）。狭い幅は見出しの × があるので「閉じる」を外す。 --}}
                <x-v2.savebar class="!relative flex flex-none" data-m="取り込み: 操作の帯">
                    <button type="button" class="btn btn-soft ll-tap-secondary hidden sm:inline-flex" wire:click="closeModal" data-m="取り込み: 閉じる(帯)"><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.close') }}</button>
                    <div class="ll-sb-sp grow" data-gap-ok="主の操作は帯の右端"></div>
                    @if (! $isHistory)
                        @if ($step === 1)
                            <button type="button" class="btn btn-primary ll-tap-primary" wire:click="goToPreflightStep" wire:loading.class="pointer-events-none opacity-50" wire:target="importFile,importMode" @disabled(! $importFile || $preflight === []) data-m="取り込み: 次へ">{{ __('ledger.next') }}<x-mary-icon name="o-arrow-right" class="h-5 w-5" /></button>
                        @elseif ($step === 2)
                            <button type="button" class="btn btn-soft ll-tap-secondary" wire:click="backToFileStep"><x-mary-icon name="o-arrow-left" class="h-5 w-5" />{{ __('ledger.back') }}</button>
                            <button type="button" class="btn btn-primary ll-tap-primary" wire:click="importExcelCSV" wire:loading.class="pointer-events-none opacity-50" wire:target="importExcelCSV" @disabled($importBlocked) data-m="取り込み: 取り込む" data-import="submit">
                                <span wire:loading wire:target="importExcelCSV" class="loading loading-spinner loading-sm"></span>
                                <span wire:loading.remove wire:target="importExcelCSV"><x-mary-icon name="o-arrow-down-tray" class="h-5 w-5" /></span>
                                {{ __('ledger.import_modal.submit', ['count' => number_format($importCount)]) }}
                            </button>
                        @elseif ($importFinished)
                            <button type="button" class="btn btn-primary ll-tap-primary" wire:click="startAnother" data-import="start-another"><x-mary-icon name="o-plus" class="h-5 w-5" />{{ __('ledger.import_modal.start_another') }}</button>
                        @endif
                    @endif
                </x-v2.savebar>
            </div>
        @endif
    </x-v2.sheet>
</div>
