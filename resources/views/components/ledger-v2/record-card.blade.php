@props([
    'ledgerRecord',
    'columns',
    'canUpdate' => false,
    'canView' => false,
    'currentTenantId' => null,
    'search' => '',
    'pendingAttachmentsByLedger' => null,
    'selectedFileId' => null,
    // ファイルインスペクタで選んだ添付の記録。表の行と同じ見た目で強調する（#514）。
    'selectedLedgerId' => null,
    'activeImportRunId' => null,
    // スコアの帯（#514 S5 item3）。null か ['mode' => 'semantic'|'composite', 'percent' => int, 'tooltip' => string, ...]。
    'band' => null,
    // 詳細画面と同じ「この記録から複製」のリンク（記録を新規作成できる人だけ、#514）。
    'canDuplicate' => false,
    // 台帳名。部分ロードの define には title が無いため、全量の台帳定義から呼び出し側が渡す（呼び名の最終段）。
    'defineTitle',
    // 添付の見せ方（利用者ごと、全体で 1 つ、#514）。
    'fileMode' => 'compact',
    // 関連レコード（#668 案 R5）。null か ['hits' => 当たった手がかり]。渡すと、名前の下につながりの根拠を出す。
    'related' => null,
])
{{-- 新一覧の記録のカード（タッチ端末の既定の形）。先頭に呼び名（識別番号、無ければ最初の文字の項目）とスコアと
     状態のバッジ、続けて表示レベルで絞った列を「列名: 値」で並べる。セルの中身は表と共有の x-ledger.cell で、
     権限、添付、AutoLink、記事の省略を落とさない。呼び名は本文と同じ可視性に従い、閲覧できない記録では出さない。
     候補は表示中の列だけにする（利用者が隠した列の値が呼び名として復活しない）。
     呼び名は AutoLink にしない（本文側で検索する）。編集と詳細へのリンクは表の行と同じ条件で出す。S5 で添付の見せ方を足す。 --}}
@php
    // 識別番号の出し分け（#514、モック v15 モバイル）。識別番号、無ければ最初の文字の項目、無ければ # の絵とレコード ID だけ
    // （台帳リストは 1 つの台帳の一覧で、台帳名は同じ画面に出ている。#636 S3）。
    // 閲覧権限が無い記録では本文のセルが「権限なし」になるため、呼び名も出さない。
    $displayName = $canView
        ? app(\App\Services\Ledger\RecordDisplayName::class)->describe($ledgerRecord, $columns, $defineTitle)
        : null;
    // カードでも項目をコピーできるようにする（追加指示）。本文と同じ書式（FormSaveSummary）を使う。
    $copySummary = new \App\Services\Ledger\FormSaveSummary($columns);
    $emptyCopyLabel = __('ledger.form_v2.confirm_empty');
@endphp
<article class="ll-card-v2 ll-card {{ $selectedLedgerId !== null && (int) $selectedLedgerId === (int) $ledgerRecord->id ? 'ring-2 ring-primary/40 bg-primary/5' : '' }} {{ $band ? 'll-band ll-band--'.$band['mode'] : '' }}"
         wire:key="ll-card-{{ $ledgerRecord->id }}" id="ledger-card-{{ $ledgerRecord->id }}" tabindex="-1"
         x-data="llCardCopy"
         data-ll-copy-named="{{ __('ledger.v2_record.copied_named', ['name' => ':name']) }}"
         data-ll-copy-failed="{{ __('ledger.v2_record.copy_failed') }}"
         @if ($band) style="--ll-band-strength: {{ $band['percent'] }}%" title="{{ $band['tooltip'] }}" @endif>
    {{-- 先頭の行。左は呼び名とバッジ（幅が足りなければ呼び名を切る）、右は操作ボタン（折り返さない）。
         flex-wrap にすると、ボタンが先に折り返して呼び名の幅を食うため、2 つのグループに分ける（#514 §5-19）。 --}}
    <div class="flex items-center gap-2">
        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
            {{-- 呼び名（識別番号、無ければ最初の文字の項目）。閲覧できる記録だけ、カードの先頭に出す。 --}}
            @if ($displayName !== null)
                <span class="min-w-0 max-w-full truncate text-sm font-bold" title="{{ $displayName->text() }}" data-ll-record-name><a href="{{ route('ledger.show', array_filter(['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id, 'highlight' => $search ?: null])) }}" class="ll-name-link" data-ll-record-link><x-ledger-v2.record-name :name="$displayName" mode="id" /></a></span>
            @endif
            <x-ledger.record-badges :ledgerRecord="$ledgerRecord" :show-score="! $related" />
        </div>
        <div class="flex shrink-0 items-center gap-1">
        @if ($canUpdate && ! $ledgerRecord->isLocked())
            <x-ledger.edit-link :href="route('ledger.edit', ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id, 'from' => 'list'])" :run-id="$activeImportRunId" :tooltip="false" color="btn-ghost"
                class="btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-left" data-tip="{{ __('common.edit') }}" aria-label="{{ __('common.edit') }}">
                <i class="fas fa-pencil"></i>
            </x-ledger.edit-link>
        @else
            {{-- 無効なボタンは、押せないとマウスの動きも受けないので、説明は外側の要素に付ける。 --}}
            <span class="tooltip tooltip-left" data-tip="{{ $ledgerRecord->isLocked() ? __('ledger.workflow.record_locked') : __('ledger.no_edit_permission') }}">
                <button class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" disabled
                        aria-label="{{ $ledgerRecord->isLocked() ? __('ledger.workflow.record_locked') : __('ledger.no_edit_permission') }}">
                    <i class="fas fa-pencil"></i>
                </button>
            </span>
        @endif
        {{-- 詳細ページを新しいタブで開く矢印。名前のリンクは同じタブのまま。読み上げにも新しいタブと伝える（WCAG G201）。 --}}
        <a href="{{ route('ledger.show', array_filter(['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id, 'highlight' => $search ?: null, 'opened' => 'tab'])) }}" target="_blank" rel="noopener"
           class="btn btn-outline btn-info btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-left" data-tip="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}" aria-label="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}"
           data-ll-open-detail>
            <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
        </a>
        @if ($canDuplicate)
            <a href="{{ route('ledger.duplicate', ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id]) }}"
               class="btn btn-outline btn-sm btn-square ll-tap-secondary ll-icon-btn tooltip tooltip-left" data-tip="{{ __('ledger.duplicate_from_this') }}"
               aria-label="{{ __('ledger.duplicate_from_this') }}" target="_blank" data-ll-duplicate>
                <i class="fa-solid fa-copy"></i>
            </a>
        @endif
        </div>
    </div>
    @if ($related)
        <div class="mt-2 text-sm" data-m="関連: つながり"><x-ledger-v2.related-evidence :ledger="$ledgerRecord" :hits="$related['hits'] ?? []" /></div>
    @endif
    <dl class="mt-2 space-y-2">
        @foreach ($columns as $columnDefine)
            @php
                // 値のコピー（追加指示）。添付は本文と同じ扱いが要るので、ここでは出さない。
                // 閲覧権限が無い記録は、本文のセルが「権限なし」になる。コピー用の値も同じゲートを通し、HTML の属性にも値を出さない。
                $copyValue = (! $canView || in_array($columnDefine->type, ['file', 'files'], true))
                    ? ''
                    : $copySummary->format($columnDefine, $ledgerRecord->content[$columnDefine->id] ?? null);
                $copyable = $copyValue !== '' && $copyValue !== $emptyCopyLabel;
            @endphp
            <div class="min-w-0" @if ($copyable) data-ll-card-copy="{{ $copyValue }}" data-ll-card-name="{{ $columnDefine->name }}" @endif>
                <dt class="flex items-center gap-1 text-xs font-bold text-base-content/50">
                    <span class="min-w-0 truncate">{{ $columnDefine->name }}</span>
                    @if ($copyable)
                        <button type="button" class="ll-rb-copy ll-card-copy" @click="copyField($event)"
                                aria-label="{{ __('ledger.v2_record.copy_named', ['name' => $columnDefine->name]) }}"
                                title="{{ __('ledger.v2_record.copy') }}">
                            <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-3.5 w-3.5" />
                            <x-mary-icon name="o-check" class="ll-copy-on h-3.5 w-3.5" />
                        </button>
                    @endif
                </dt>
                <dd class="min-w-0 break-words">
                    <x-ledger.cell :ledgerRecord="$ledgerRecord" :columnDefine="$columnDefine" :canView="$canView"
                        :pendingAttachmentsByLedger="$pendingAttachmentsByLedger" :highlightKeyword="$search"
                        :currentTenantId="$currentTenantId" :selectedFileId="$selectedFileId" :variant="'v2'" :file-mode="$fileMode" />
                </dd>
            </div>
        @endforeach
    </dl>
    <span class="sr-only" data-ll-copy-live aria-live="polite"></span>
    <div class="mt-2 text-xs text-base-content/50">
        {{ __('common.updated_at') }} {{ $ledgerRecord->updated_at->format('Y-m-d H:i') }} <span data-ll-wareki>{{ JpDatetime::date('(bk)', $ledgerRecord->updated_at->timestamp) }}</span>
    </div>
</article>
