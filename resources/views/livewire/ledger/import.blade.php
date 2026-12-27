@php
    use App\Imports\LedgerImport;

    $folderLabel = $this->folderLabel();
    $modalTitle = __('ledger.import_modal.title', ['name' => $ledgerDefine->title]);
@endphp
<div>
    {{-- A. 入口: 台帳一覧の見出し。エクスポートの隣に置く（#498 §3 スプリント 3b 設計 1）。
         ヘッダーは作成の権限があるときだけこのコンポーネントを描く。作成があれば新規のみの
         モードは必ず許可されるため、ここでは常にボタンを出す（無効時の表示はヘッダーが持つ）。 --}}
    <x-mary-button
        wire:click="openModal"
        icon="o-arrow-down-tray"
        label="{{ __('ledger.import_entry.button') }}"
        class="btn-outline btn-secondary bg-base-200/30"
        spinner="openModal"
    />

    @if ($importing && ! $importFinished)
        <span wire:poll.3s="updateImportProgress" class="badge badge-info badge-soft gap-1 ml-2 cursor-pointer" wire:click="openModal">
            <span class="loading loading-spinner loading-xs"></span>
            {{ $runProgressPercent !== null
                ? __('ledger.import_entry.badge_percent', ['percent' => $runProgressPercent])
                : __('ledger.import_progress.queued') }}
        </span>
    @endif

    <x-mary-modal wire:model="showModal" title="{{ $modalTitle }}" subtitle="{{ $folderLabel }}" separator box-class="max-w-3xl w-full">
        {{-- タブ: 取り込む / 履歴（#498 §3 スプリント 3b 設計 6） --}}
        <div role="tablist" class="tabs tabs-border mb-4">
            <a role="tab" wire:click.prevent="switchTab('import')" class="tab @if($activeTab === 'import') tab-active @endif">{{ __('ledger.import_modal.tab_import') }}</a>
            <a role="tab" wire:click.prevent="switchTab('history')" class="tab @if($activeTab === 'history') tab-active @endif">{{ __('ledger.import_modal.tab_history') }}</a>
        </div>

        @if ($activeTab === 'history')
            {{-- F. 履歴タブ --}}
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>{{ __('ledger.import_history.column_started_at') }}</th>
                            <th>{{ __('ledger.import_history.column_user') }}</th>
                            <th>{{ __('ledger.import_history.column_mode') }}</th>
                            <th>{{ __('ledger.import_history.column_result') }}</th>
                            <th>{{ __('ledger.import_history.column_status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($historyRuns as $run)
                            <tr wire:key="import-history-{{ $run->id }}">
                                <td>{{ ($run->started_at ?? $run->created_at)?->format('Y-m-d H:i') }}</td>
                                <td>{{ $run->user?->name ?? '?' }}</td>
                                <td>{{ __('ledger.import_history.mode.'.$run->mode?->value) }}</td>
                                <td class="text-xs">
                                    @if ($run->status?->value === 'completed' && is_array($run->result))
                                        {{ __('ledger.import_history.result_summary', [
                                            'updated' => $run->result['updated'] ?? 0,
                                            'created' => $run->result['created'] ?? 0,
                                        ]) }}
                                        @if (($run->result['attachment_pending'] ?? 0) > 0)
                                            @php $remaining = $remainingAttachments[$run->id] ?? 0; @endphp
                                            <div class="opacity-70">
                                                @if ($remaining > 0)
                                                    {{ __('ledger.import_attach.remaining', ['count' => $remaining]) }}（{{ __('ledger.import_attach.import_number', ['id' => $run->id]) }}）
                                                @else
                                                    {{ __('ledger.import_attach.all_attached') }}
                                                @endif
                                            </div>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if ($run->status?->value === 'completed')
                                        <span class="badge badge-success badge-soft">{{ __('ledger.import_history.status.completed') }}</span>
                                    @elseif ($run->status?->value === 'failed')
                                        <span class="badge badge-error badge-soft">{{ __('ledger.import_history.status.failed') }}</span>
                                        @if ($run->error)
                                            <div class="text-xs opacity-70">{{ \Illuminate\Support\Str::limit($run->error, 60) }}</div>
                                        @endif
                                    @else
                                        <span class="badge badge-info badge-soft">{{ __('ledger.import_history.status.'.$run->status?->value) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center opacity-60">{{ __('ledger.import_history.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            {{-- 取り込むタブ: 3 段の x-mary-steps 相当（daisyUI の steps をそのまま使う。#498 §3 スプリント 3b 画面案） --}}
            {{-- 実行の前に読める位置に出す（#501）。取り込みの実行中は、この台帳の編集が全員止まる。 --}}
            <div role="alert" class="alert alert-warning alert-soft mb-4 text-sm" data-testid="import-edit-stop-notice">
                <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 shrink-0" />
                <span>{{ __('ledger.import_edit.import_page_notice') }}</span>
            </div>

            <ul class="steps w-full mb-5 text-xs">
                <li class="step step-primary">{{ __('ledger.import_modal.step1') }}</li>
                <li class="step @if($step >= 2) step-primary @endif">{{ __('ledger.import_modal.step2') }}</li>
                <li class="step @if($step >= 3) step-primary @endif">{{ __('ledger.import_modal.step3') }}</li>
            </ul>

            @if ($step === 1)
                {{-- B. 1 段目: 取り込み方とファイル --}}
                <fieldset class="space-y-2" wire:loading.attr="disabled" wire:target="importFile,importMode">
                    <legend class="font-semibold text-sm mb-2">{{ __('ledger.import_modal.mode_heading') }}</legend>

                    @foreach ([
                        LedgerImport::MODE_UPDATE => [
                            'icon' => 'o-arrow-path',
                            'label' => __('ledger.import_modal.mode.update.label'),
                            'description' => __('ledger.import_modal.mode.update.description'),
                        ],
                        LedgerImport::MODE_DESTOROY => [
                            'icon' => 'o-arrows-right-left',
                            'label' => __('ledger.import_modal.mode.replace.label'),
                            'description' => __('ledger.import_modal.mode.replace.description'),
                        ],
                        LedgerImport::MODE_INSERT => [
                            'icon' => 'o-document-plus',
                            'label' => __('ledger.import_modal.mode.insert.label'),
                            'description' => __('ledger.import_modal.mode.insert.description'),
                        ],
                    ] as $modeValue => $meta)
                        @php
                            $modeAllowed = $allowedModes[$modeValue] ?? false;
                            $modeActive = $modeAllowed && (int) $importMode === $modeValue;
                        @endphp
                        <label
                            @class([
                                'flex items-start gap-3 p-3 rounded-box border cursor-pointer',
                                'border-2 border-primary bg-primary/5' => $modeActive,
                                'border-base-300' => ! $modeActive && $modeAllowed,
                                'border-base-300 opacity-50 cursor-not-allowed' => ! $modeAllowed,
                            ])
                            title="{{ $modeAllowed ? '' : __('ledger.not_allow_create') }}"
                        >
                            <input type="radio" wire:model.live="importMode" value="{{ $modeValue }}" class="radio radio-primary mt-1" @disabled(! $modeAllowed) />
                            <x-mary-icon name="{{ $meta['icon'] }}" class="w-7 h-7 shrink-0 {{ $modeAllowed ? 'text-primary' : 'opacity-60' }}" />
                            <span>
                                <span class="font-semibold">{{ $meta['label'] }}</span>
                                <span class="block text-sm opacity-70">{{ $meta['description'] }}</span>
                                @unless($modeAllowed)
                                    <span class="block text-xs text-warning mt-1">{{ __('ledger.import_modal.mode_not_allowed') }}</span>
                                @endunless
                            </span>
                        </label>
                    @endforeach
                </fieldset>

                <div class="mt-5"
                     x-data="{ dragging: false }"
                     x-on:drop.prevent="
                        dragging = false;
                        $refs.importFileInput.files = $event.dataTransfer.files;
                        $refs.importFileInput.dispatchEvent(new Event('change'));
                     "
                     x-on:dragover.prevent="dragging = true"
                     x-on:dragleave.prevent="dragging = false"
                >
                    <div class="border-2 border-dashed rounded-box p-6 text-center transition-colors"
                         :class="dragging ? 'border-primary bg-primary/5' : 'border-base-300'">
                        <x-mary-icon name="o-table-cells" class="w-7 h-7 mx-auto opacity-60" />
                        <p class="mt-2">{{ __('ledger.import_modal.dropzone_title') }}</p>
                        <p class="text-sm opacity-60">
                            {{ __('ledger.import_modal.dropzone_or') }}
                            <label class="link link-primary cursor-pointer">
                                {{ __('ledger.import_modal.dropzone_pick') }}
                                <input type="file" x-ref="importFileInput" wire:model.live="importFile" class="hidden" accept=".csv,text/csv" />
                            </label>
                            {{ __('ledger.import_modal.dropzone_hint') }}
                        </p>
                        @if ($importFile)
                            <p class="text-sm mt-2 font-mono">{{ $importFile->getClientOriginalName() }}</p>
                        @endif
                        <div wire:loading wire:target="importFile" class="text-xs mt-2">
                            <span class="loading loading-spinner loading-xs"></span> {{ __('ledger.import_preflight.checking') }}
                        </div>
                    </div>
                    <p class="text-xs mt-2 flex items-center gap-1 opacity-70">
                        <x-mary-icon name="o-arrow-down-tray" class="w-4 h-4" />
                        <a class="link" wire:click.prevent="downloadSampleCsv" href="#">{{ __('ledger.import_modal.sample_csv_link') }}</a>
                        {{ __('ledger.import_modal.reuse_export_hint') }}
                    </p>
                </div>

                @error('importFile')
                    <div class="text-error text-sm mt-2">{{ $message }}</div>
                @enderror

                <x-slot:actions>
                    <x-mary-button label="{{ __('ledger.close') }}" wire:click="closeModal" />
                    <x-mary-button label="{{ __('ledger.next') }}" class="btn-primary" wire:click="goToPreflightStep"
                        :disabled="! $importFile || $preflight === []" spinner="goToPreflightStep" />
                </x-slot:actions>
            @elseif ($step === 2)
                {{-- C. 2 段目: 点検の結果と確認 --}}
                @php
                    $counts = $preflight['counts'] ?? [];
                    $currentModeLabel = match ((int) $importMode) {
                        LedgerImport::MODE_UPDATE => __('ledger.import_modal.mode.update.label'),
                        LedgerImport::MODE_DESTOROY => __('ledger.import_modal.mode.replace.label'),
                        LedgerImport::MODE_INSERT => __('ledger.import_modal.mode.insert.label'),
                        default => __('ledger.import_modal.mode.update.label'),
                    };
                @endphp
                <div class="flex items-center gap-2 text-sm mb-3">
                    <x-mary-icon name="o-table-cells" class="w-4 h-4" />
                    <span class="font-mono">{{ $importFile?->getClientOriginalName() }}</span>
                    <span class="opacity-60">{{ $currentModeLabel }}</span>
                    <a class="link link-primary ml-auto text-xs" wire:click.prevent="resetFile" href="#">{{ __('ledger.import_modal.reselect_file') }}</a>
                </div>

                @if (($counts['duplicate_id'] ?? 0) > 0)
                    <div role="alert" class="alert alert-error alert-soft items-start mb-3">
                        <x-mary-icon name="o-x-circle" class="w-5 h-5 shrink-0 mt-0.5" />
                        <div>
                            <dl><x-ledger.tally icon="o-no-symbol" :term="__('ledger.import_tally.duplicate_id')" tone="error" :value="$counts['duplicate_id']" :label="__('ledger.import_preflight.duplicate_id', ['count' => $counts['duplicate_id']])" /></dl>
                            <div class="text-sm">{{ __('ledger.import_preflight.duplicate_blocks_import') }}</div>
                        </div>
                    </div>
                @endif

                @php
                    $preflightTotal = (int) ($counts['updated'] ?? 0) + (int) ($counts['created'] ?? 0) + (int) ($counts['revived'] ?? 0) + (int) ($counts['unchanged'] ?? 0) + (int) ($counts['rejected'] ?? 0);
                    $preflightTone = ($counts['duplicate_id'] ?? 0) > 0 ? 'error' : ((($counts['changed_approved'] ?? 0) + ($counts['owner_changed'] ?? 0) + ($counts['rejected'] ?? 0)) > 0 ? 'warning' : 'success');
                @endphp
                {{-- 全体の状況と合計（状態の語だけ。件数は別のバッジ。ui-writing-ja）。深刻なものを上に並べる。 --}}
                <div class="mb-3 flex items-center gap-2" data-ll-preflight-status>
                    <span @class(['badge', 'badge-'.$preflightTone])>{{ __('ledger.import_tally.status_'.$preflightTone) }}</span>
                    <x-v2.count icon="o-document-text" :value="$preflightTotal" show-zero :label="__('ledger.import_tally.total', ['count' => number_format($preflightTotal)])" />
                </div>
                <div class="stats stats-vertical sm:stats-horizontal w-full border border-base-300">
                    <div class="stat">
                        <div class="stat-title">{{ __('ledger.import_modal.stat_updated') }}</div>
                        <div class="stat-value text-2xl">{{ $counts['updated'] ?? 0 }}</div>
                        @if (($counts['returns_to_draft'] ?? 0) > 0)
                            <div class="stat-desc">{{ __('ledger.import_modal.stat_updated_desc', ['count' => $counts['returns_to_draft']]) }}</div>
                        @endif
                    </div>
                    <div class="stat">
                        <div class="stat-title">{{ __('ledger.import_modal.stat_created') }}</div>
                        <div class="stat-value text-2xl">{{ ($counts['created'] ?? 0) + ($counts['revived'] ?? 0) }}</div>
                    </div>
                    <div class="stat">
                        <div class="stat-title">{{ __('ledger.import_modal.stat_unchanged') }}</div>
                        <div class="stat-value text-2xl opacity-60">{{ $counts['unchanged'] ?? 0 }}</div>
                        <div class="stat-desc">{{ __('ledger.import_modal.stat_unchanged_desc') }}</div>
                    </div>
                    <div class="stat">
                        <div class="stat-title">{{ __('ledger.import_modal.stat_rejected') }}</div>
                        <div class="stat-value text-2xl text-warning">{{ $counts['rejected'] ?? 0 }}</div>
                    </div>
                </div>

                <div class="space-y-3 mt-4">
                    @if (($counts['changed_approved'] ?? 0) > 0)
                        <div role="alert" class="alert alert-warning alert-soft items-start">
                            <x-mary-icon name="o-shield-exclamation" class="w-5 h-5 shrink-0 mt-0.5" />
                            <div class="w-full">
                                <dl>
                                    <x-ledger.tally icon="o-shield-exclamation" :term="__('ledger.import_tally.changed_approved')" tone="warning" :value="$counts['changed_approved']" :label="__('ledger.import_preflight.changed_approved', ['count' => $counts['changed_approved']])" />
                                    <x-ledger.tally icon="o-shield-exclamation" :term="__('ledger.import_tally.filled_approved')" tone="warning" :value="$counts['filled_approved'] ?? 0" :label="__('ledger.import_preflight.filled_approved', ['count' => $counts['filled_approved'] ?? 0])" />
                                </dl>
                                <label class="label mt-2 text-base-content">
                                    <input type="checkbox" wire:model.live="approvedValueChangeAcknowledged" class="checkbox checkbox-warning checkbox-sm" />
                                    {{ __('ledger.import_preflight.approved_change_acknowledge') }}
                                </label>
                                @error('approvedValueChangeAcknowledged')
                                    <div class="text-error text-xs">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    @endif

                    @if (($counts['owner_changed'] ?? 0) > 0)
                        <div role="alert" class="alert alert-warning alert-soft items-start">
                            <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 shrink-0 mt-0.5" />
                            <div class="w-full">
                                <div class="font-semibold">{{ __('ledger.import_preflight.owner_changed', ['count' => $counts['owner_changed']]) }}</div>
                                <div x-data="{ showDetails: false }">
                                    <button type="button" class="link text-xs opacity-80" @click="showDetails = !showDetails" :aria-expanded="showDetails">{{ __('ledger.import_preflight.show_details') }}</button>
                                    <div x-show="showDetails" x-cloak>
                                        <table class="table table-xs mt-2">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('ledger.import_owner_change.column_ledger') }}</th>
                                                    <th>{{ __('ledger.import_owner_change.column_field') }}</th>
                                                    <th>{{ __('ledger.import_owner_change.column_from') }}</th>
                                                    <th>{{ __('ledger.import_owner_change.column_to') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($preflight['owner_change_samples'] as $change)
                                                    <tr wire:key="owner-change-{{ $change['ledger_id'] }}-{{ $change['field'] }}">
                                                        <td>{{ $change['ledger_id'] }}</td>
                                                        <td>{{ __('ledger.import_owner_change.field_'.$change['field']) }}</td>
                                                        <td>{{ $change['from'] }}</td>
                                                        <td @class(['text-warning font-bold' => $change['to_outside']])>{{ $change['to'] }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                                <label class="label mt-2 text-base-content">
                                    <input type="checkbox" wire:model.live="ownerChangeAcknowledged" class="checkbox checkbox-warning checkbox-sm" />
                                    {{ __('ledger.import_preflight.acknowledge') }}
                                </label>
                                @error('ownerChangeAcknowledged')
                                    <div class="text-error text-xs">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    @endif

                    @if (($counts['attachment_reused'] ?? 0) > 0)
                        <div role="alert" class="alert alert-info alert-soft items-start">
                            <x-mary-icon name="o-document-duplicate" class="w-5 h-5 shrink-0 mt-0.5" />
                            <dl><x-ledger.tally icon="o-document-duplicate" :term="__('ledger.import_tally.attachment_reused')" :value="$counts['attachment_reused']" :label="__('ledger.import_preflight.attachment_reused', ['count' => $counts['attachment_reused']])" /></dl>
                        </div>
                    @endif

                    @if (($counts['attachment_pending'] ?? 0) > 0)
                        <div role="alert" class="alert alert-info alert-soft items-start">
                            <x-mary-icon name="o-paper-clip" class="w-5 h-5 shrink-0 mt-0.5" />
                            <div>
                                <dl><x-ledger.tally icon="o-paper-clip" :term="__('ledger.import_tally.attachment_pending')" tone="warning" :value="$counts['attachment_pending']" :label="__('ledger.import_preflight.attachment_pending', ['count' => $counts['attachment_pending']])" /></dl>
                                <div class="text-sm">{{ __('ledger.import_preflight.attachment_guidance') }}</div>
                            </div>
                        </div>
                    @endif

                    <details class="collapse collapse-arrow border border-base-300">
                        <summary class="collapse-title text-sm">{{ __('ledger.import_modal.other_results') }}</summary>
                        <div class="collapse-content text-sm opacity-80">
                            <dl>
                                <x-ledger.tally icon="o-calendar-days" :term="__('ledger.import_tally.numeric_date_kept')" tone="warning" :value="$counts['numeric_date_kept'] ?? 0" :label="__('ledger.import_preflight.numeric_date_kept', ['count' => $counts['numeric_date_kept'] ?? 0])" />
                                <x-ledger.tally icon="o-clock" :term="__('ledger.import_tally.timestamp_fallback')" tone="warning" :value="$counts['timestamp_fallback'] ?? 0" :label="__('ledger.import_preflight.timestamp_fallback', ['count' => $counts['timestamp_fallback'] ?? 0])" />
                                <x-ledger.tally icon="o-archive-box" :term="__('ledger.import_tally.archived')" tone="warning" :value="$counts['archived'] ?? 0" :label="__('ledger.import_preflight.archived', ['count' => $counts['archived'] ?? 0])" />
                                @if (! empty($counts['by_status']) && array_sum($counts['by_status']) > 0)
                                    <div class="mt-2 text-xs opacity-70">{{ __('ledger.import_preflight.status_breakdown_heading') }}</div>
                                    @foreach ($counts['by_status'] as $statusValue => $statusCount)
                                        <x-ledger.tally icon="o-tag" :term="\App\Enums\WorkflowStatus::from($statusValue)->label()" :value="$statusCount" wire:key="import-status-{{ $statusValue }}" />
                                    @endforeach
                                @endif
                            </dl>
                        </div>
                    </details>
                </div>

                <x-slot:actions>
                    <x-mary-button label="{{ __('ledger.back') }}" wire:click="backToFileStep" />
                    <fieldset class="contents" wire:loading.attr="disabled" wire:target="importExcelCSV">
                        <x-mary-button
                            label="{{ __('ledger.import_modal.submit', ['count' => ($counts['updated'] ?? 0) + ($counts['created'] ?? 0) + ($counts['revived'] ?? 0) + ($counts['filled_approved'] ?? 0) + ($counts['changed_approved'] ?? 0)]) }}"
                            icon="o-arrow-up-tray"
                            class="btn-primary"
                            wire:click="importExcelCSV"
                            spinner="importExcelCSV"
                            :disabled="($counts['duplicate_id'] ?? 0) > 0
                                || (($counts['owner_changed'] ?? 0) > 0 && ! $ownerChangeAcknowledged)
                                || (($counts['changed_approved'] ?? 0) > 0 && ! $approvedValueChangeAcknowledged)"
                        />
                    </fieldset>
                </x-slot:actions>
            @else
                {{-- D/E. 3 段目: 進行と結果 --}}
                <div wire:poll.3s="updateImportProgress">
                    @if ($importing && ! $importFinished)
                        <div class="flex items-center gap-2 font-semibold">
                            <span class="loading loading-spinner loading-sm"></span>
                            {{ $runStatus === 'queued' ? __('ledger.import_progress.queued') : __('ledger.import_progress.running') }}
                        </div>
                        @if ($runTotalRows > 0)
                            <div class="w-full h-2 rounded-full bg-base-300 overflow-hidden mt-3" role="progressbar" aria-valuenow="{{ $runProgressPercent ?? 0 }}" aria-valuemin="0" aria-valuemax="100">
                                <div class="h-full rounded-full bg-primary transition-[width] duration-1000 ease-out" style="width: {{ $runProgressPercent ?? 0 }}%"></div>
                            </div>
                            <div class="flex justify-between text-sm mt-1" aria-live="polite">
                                <span>{{ __('ledger.import_modal.rows_progress', ['processed' => number_format($runProcessedRows), 'total' => number_format($runTotalRows), 'percent' => $runProgressPercent]) }}</span>
                                @if ($runRemainingLabel)
                                    <span class="opacity-60 inline-flex items-center gap-1">
                                        <x-mary-icon name="o-clock" class="w-4 h-4" />
                                        {{ $runRemainingLabel }}
                                    </span>
                                @endif
                            </div>
                        @endif
                        <div role="alert" class="alert alert-soft mt-4 items-start">
                            <x-mary-icon name="o-information-circle" class="w-5 h-5 shrink-0 mt-0.5" />
                            <div>
                                <div>{{ __('ledger.import_modal.continues_in_background') }}</div>
                                <div class="text-sm opacity-80 mt-1">{{ __('ledger.import_modal.single_import_notice') }}</div>
                            </div>
                        </div>
                    @elseif ($importFinished && $runStatus === 'failed')
                        <div role="alert" class="alert alert-error alert-soft">
                            <x-mary-icon name="o-x-circle" class="w-5 h-5" />
                            <div>
                                <div class="font-semibold">{{ __('ledger.import_progress.failed') }}</div>
                                @if ($runError)
                                    <div class="text-sm opacity-80">{{ __('ledger.import_progress.error_heading') }}: {{ $runError }}</div>
                                @endif
                            </div>
                        </div>
                    @elseif ($importFinished && $runStatus === 'completed' && $runResult)
                        <div role="alert" class="alert alert-success alert-soft">
                            <x-mary-icon name="o-check-circle" class="w-5 h-5" />
                            <div>
                                <div class="font-semibold">{{ __('ledger.import_progress.completed') }}</div>
                                <div class="text-sm">
                                    {{ $runStartedAt }}
                                    @if ($runUserName) &middot; {{ $runUserName }} @endif
                                    @if ($runFilename) &middot; {{ $runFilename }} @endif
                                </div>
                            </div>
                        </div>
                        <div class="stats w-full border border-base-300 mt-3 flex-wrap">
                            <div class="stat"><div class="stat-title">{{ __('ledger.import_modal.stat_updated') }}</div><div class="stat-value text-2xl">{{ $runResult['updated'] ?? 0 }}</div></div>
                            <div class="stat"><div class="stat-title">{{ __('ledger.import_modal.stat_created') }}</div><div class="stat-value text-2xl">{{ ($runResult['created'] ?? 0) + ($runResult['revived'] ?? 0) }}</div></div>
                            <div class="stat"><div class="stat-title">{{ __('ledger.import_modal.stat_unchanged') }}</div><div class="stat-value text-2xl opacity-60">{{ $runResult['unchanged'] ?? 0 }}</div></div>
                            @if ($rejectedRows > 0)
                                <div class="stat"><div class="stat-title">{{ __('ledger.import_modal.stat_rejected') }}</div><div class="stat-value text-2xl text-warning">{{ $rejectedRows }}</div></div>
                            @endif
                        </div>
                        @if ($ragState === 'running')
                            <div role="alert" class="alert alert-info alert-soft items-start mt-3">
                                <x-mary-icon name="o-magnifying-glass" class="w-5 h-5 shrink-0 mt-0.5" />
                                <span>{{ __('ledger.import_modal.rag_indexing') }}</span>
                            </div>
                        @elseif ($ragState === 'completed')
                            <div role="alert" class="alert alert-success alert-soft items-start mt-3">
                                <x-mary-icon name="o-check-circle" class="w-5 h-5 shrink-0 mt-0.5" />
                                <span>{{ __('ledger.import_modal.rag_indexed') }}</span>
                            </div>
                        @elseif ($ragState === 'failed')
                            <div role="alert" class="alert alert-warning alert-soft items-start mt-3">
                                <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 shrink-0 mt-0.5" />
                                <span>{{ __('ledger.import_modal.rag_failed') }}</span>
                            </div>
                        @endif
                        @if (($runResult['attachment_reused'] ?? 0) > 0)
                            <div role="alert" class="alert alert-info alert-soft items-start mt-3">
                                <x-mary-icon name="o-document-duplicate" class="w-5 h-5 shrink-0 mt-0.5" />
                                <dl><x-ledger.tally icon="o-document-duplicate" :term="__('ledger.import_tally.attachment_reused')" :value="$runResult['attachment_reused']" :label="__('ledger.import_preflight.attachment_reused', ['count' => $runResult['attachment_reused']])" /></dl>
                            </div>
                        @endif
                        @if (($runResult['attachment_pending'] ?? 0) > 0)
                            @php $remaining = $remainingAttachments[$currentRunId] ?? 0; @endphp
                            @if ($remaining > 0)
                                <div role="alert" class="alert alert-info alert-soft items-start mt-3">
                                    <x-mary-icon name="o-paper-clip" class="w-5 h-5 shrink-0 mt-0.5" />
                                    <span>{{ __('ledger.import_attach.remaining', ['count' => $remaining]) }} {{ __('ledger.import_preflight.attachment_guidance') }}@if ($currentRunId)（{{ __('ledger.import_attach.import_number', ['id' => $currentRunId]) }}）@endif</span>
                                </div>
                            @else
                                <div role="alert" class="alert alert-success alert-soft items-start mt-3">
                                    <x-mary-icon name="o-check-circle" class="w-5 h-5 shrink-0 mt-0.5" />
                                    <span>{{ __('ledger.import_attach.all_attached') }}</span>
                                </div>
                            @endif
                        @endif
                        @if (($runResult['orphan_rows'] ?? 0) > 0)
                            <div class="mt-2 text-sm">
                                <dl>
                                    <x-ledger.tally icon="o-exclamation-triangle" :term="__('ledger.import_tally.orphan_rows')" tone="warning" :value="$runResult['orphan_rows']" :label="__('ledger.import_progress.result_orphan_rows', ['count' => $runResult['orphan_rows']])" />
                                </dl>
                                <div class="opacity-80">{{ __('ledger.import_progress.orphan_rows_guidance') }}</div>
                            </div>
                        @endif
                    @endif
                </div>

                <x-slot:actions>
                    @if ($importFinished)
                        <x-mary-button label="{{ __('ledger.import_modal.start_another') }}" wire:click="startAnother" />
                    @endif
                    <x-mary-button label="{{ __('ledger.close') }}" class="btn-primary" wire:click="closeModal" />
                </x-slot:actions>
            @endif
        @endif
    </x-mary-modal>
</div>
