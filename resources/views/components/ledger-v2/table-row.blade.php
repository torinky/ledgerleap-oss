@props([
    'ledgerRecord',
    'columns',
    'highlightKeyword' => '',
    'canUpdate' => false,
    'canView' => false,
    'canDuplicate' => false,
    'pendingAttachmentsByLedger' => null,
    'currentTenantId' => null,
    'selectedFileId' => null,
    'selectedLedgerId' => null,
    'selectedColumnId' => null,
    'activeImportRunId' => null,
    // スコアの帯（#514 S5 item3）。null か ['mode' => 'semantic'|'composite', 'percent' => int, 'tooltip' => string, 'label' => string, 'value' => string]。
    'band' => null,
    // 添付の見せ方（利用者ごと、全体で 1 つ、#514）。icon / compact / full。
    'fileMode' => 'compact',
    // 関連レコード（#668 案 R5）。null か ['hits' => 当たった手がかり]。渡すと、最初のデータの列のすぐ右に「つながり」の列を足す。
    'related' => null,
])
{{-- 新一覧の記録の行（モック v15 の tbody tr、#514 決定 16）。
     先頭固定の「状態」、データのセル、更新日時、右端固定の「操作」（編集か鍵、詳細、複製）の順に並べる。
     セルの中身は旧一覧と共有の x-ledger.cell で、権限、AutoLink、添付、記事の省略を落とさない。
     列見出しは x-ledger-v2.table-header が同じ並びを出す。旧一覧の x-ledger.table-row は変えない。 --}}
@php
    $isSelectedLedger = $selectedLedgerId !== null && (int) $selectedLedgerId === (int) $ledgerRecord->id;
    // ワークフローがある台帳だけ、先頭に状態の列を出す（#514）。無い台帳は列ごと出さない。
    $hasStatus = (bool) $ledgerRecord->define->workflow_enabled;
    $status = $hasStatus ? $ledgerRecord->status : null;
    $locked = $ledgerRecord->isLocked();
    $showParams = array_filter(['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id, 'highlight' => $highlightKeyword ?: null]);
    // 記録の名前（識別番号、無ければ最初の文字の項目）のセルを、詳細への本物のリンクにする（RecordDisplayName の選び方と同じ）。
    $content = $ledgerRecord->content ?? [];
    $nameColumn = $canView
        ? ($columns->first(fn ($c) => ($c->type ?? null) === 'auto_number' && filled($content[$c->id] ?? null))
            ?? $columns->first(fn ($c) => in_array($c->type ?? null, ['text', 'user_name'], true) && filled($content[$c->id] ?? null)))
        : null;
    $iconButton = 'btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn';
    // 列の型ごとのセルの寄せと字形（モック v15 のセル）。数値は右寄せの等幅、日付と採番は等幅で折り返さない、チェックは中央。
    $cellClassByType = [
        'number' => 'text-right font-mono',
        'YMD' => 'font-mono text-xs whitespace-nowrap',
        'auto_number' => 'font-mono text-xs whitespace-nowrap',
        'chk' => 'text-center',
    ];
    // 行の展開（#514、モック v15 の .detail-row）。列数に状態・更新日時・操作を足した colspan。
    $colspan = ($hasStatus ? 1 : 0) + count($columns) + 2 + ($related ? 1 : 0);
@endphp
{{-- 行の開閉は、マウスでは行を押し、キーボードでは行へ Tab で入って Enter か Space（#518）。
     行そのものにフォーカスがあるときだけ受ける（中のボタンやリンクの Enter を奪わない）。 --}}
<tr id="ledger-row-{{ $ledgerRecord->id }}" tabindex="0" wire:key="ledger-row-{{ $ledgerRecord->id }}"
    @click="if (! $event.target.closest('a, button, input, select, textarea, label')) toggleRow({{ $ledgerRecord->id }})"
    @keydown.enter.self.prevent="toggleRow({{ $ledgerRecord->id }})" @keydown.space.self.prevent="toggleRow({{ $ledgerRecord->id }})"
    :class="{ 'll-data-row--open': openIds.includes({{ $ledgerRecord->id }}) }"
    class="ll-data-row hover group cursor-pointer focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary {{ $isSelectedLedger ? 'ring-2 ring-primary/40 bg-primary/5' : '' }}">
    {{-- 先頭固定: 状態（ワークフローがある台帳だけ）。スコアの帯は左縁（モードで色相が変わる） --}}
    @if ($hasStatus)
        <td class="ll-pin-l text-center {{ $band ? 'll-band ll-band--'.$band['mode'] : '' }}" data-ll-cell="status"
            @if ($band) style="--ll-band-strength: {{ $band['percent'] }}%" title="{{ $band['tooltip'] }}" @endif>
            <div class="flex items-center justify-center gap-1">
                <x-ledger-v2.row-toggle :id="$ledgerRecord->id" />
                @if ($status)
                    <span class="badge ll-tag badge-soft badge-sm gap-1 whitespace-nowrap {{ $status->colorClass() }}">
                        <i class="{{ $status->icon() }}" aria-hidden="true"></i> {{ $status->label() }}
                    </span>
                @else
                    <span class="text-base-content/30" title="{{ __('ledger.v2_grid.no_status') }}">—</span>
                @endif
            </div>
        </td>
    @endif

    @foreach ($columns as $columnDefine)
        @php
            $isSelectedColumn = $selectedColumnId !== null && (int) $selectedColumnId === (int) ($columnDefine->id ?? -1);
        @endphp
        <td id="ledger-cell-{{ $ledgerRecord->id }}-{{ $columnDefine->id ?? 'na' }}"
            class="align-top transition-colors {{ $cellClassByType[$columnDefine->type ?? ''] ?? '' }} {{ $isSelectedColumn ? 'ring-2 ring-primary/40 bg-primary/5' : '' }} {{ ($band && ! $hasStatus && $loop->first) ? 'll-band ll-band--'.$band['mode'] : '' }}"
            data-ll-type="{{ $columnDefine->type ?? '' }}"
            @if ($band && ! $hasStatus && $loop->first) style="--ll-band-strength: {{ $band['percent'] }}%" title="{{ $band['tooltip'] }}" @endif>
            {{-- 状態の列が無い台帳では、列見出しの「すべて展開」と同じ最初のデータ列に行頭の開閉ボタンを置く --}}
            @if ($loop->first && ! $hasStatus)
                <div class="flex items-start gap-1">
                    <x-ledger-v2.row-toggle :id="$ledgerRecord->id" />
                    <div class="min-w-0 flex-1">
            @endif
            <x-ledger.cell :ledgerRecord="$ledgerRecord" :columnDefine="$columnDefine" :canView="$canView"
                :allAttachments="[]" :pendingAttachmentsByLedger="$pendingAttachmentsByLedger"
                :highlightKeyword="$highlightKeyword" :currentTenantId="$currentTenantId"
                :selectedFileId="$selectedFileId" :variant="'v2'" :file-mode="$fileMode"
                :detail-href="$nameColumn && (int) $nameColumn->id === (int) $columnDefine->id ? route('ledger.show', $showParams) : null" />
            @if ($loop->first && ! $hasStatus)
                    </div>
                </div>
            @endif
        </td>
        @if ($related && $loop->first)
            <td class="align-top" data-m="関連: つながり"><x-ledger-v2.related-evidence :ledger="$ledgerRecord" :hits="$related['hits'] ?? []" /></td>
        @endif
    @endforeach

    {{-- 更新日時とスコアのバッジ（状態は先頭の列に出したので、ここではスコアなどの付随情報だけ） --}}
    <td class="align-top font-mono text-xs whitespace-nowrap">
        {{ $ledgerRecord->updated_at->format('Y-m-d H:i') }}
        {{-- 旧一覧と同じ、和暦の括弧書き（R8 など）。列が狭いので、日時の下の行に相対時間と並べる。 --}}
        <div class="text-base-content/60" data-ll-updated-sub><span data-ll-wareki>{{ JpDatetime::date('(bk)', $ledgerRecord->updated_at->timestamp) }}</span> {{ $ledgerRecord->updated_at->diffForHumans() }}</div>
    </td>

    {{-- 右端固定: 操作（編集か鍵、複製）。詳細へは記録の名前のリンク、関連は読むパネルの見出しから（2026-11-21）。 --}}
    <td class="ll-pin-r" data-ll-cell="actions">
        <div class="flex items-center gap-1">
            @if ($canUpdate && ! $locked)
                <x-ledger.edit-link :href="route('ledger.edit', ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id, 'from' => 'list'])" :run-id="$activeImportRunId" :tooltip="false" :color="''"
                    class="{{ $iconButton }} tooltip tooltip-left" data-tip="{{ $activeImportRunId ? __('ledger.import_edit.running_tip', ['id' => $activeImportRunId]) : __('common.edit') }}"
                    aria-label="{{ __('common.edit') }}">
                    <i class="fas fa-pencil"></i>
                </x-ledger.edit-link>
            @elseif ($locked)
                {{-- 無効なボタンは、押せないとマウスの動きも受けない（daisyUI の disabled は pointer-events: none）。説明は外側の要素に付ける。 --}}
                <span class="tooltip tooltip-left" data-tip="{{ __('ledger.workflow.record_locked') }}">
                    <button type="button" class="{{ $iconButton }}" disabled
                            aria-label="{{ __('ledger.workflow.record_locked') }}">
                        <i class="fa-solid fa-lock"></i>
                    </button>
                </span>
            @endif
            {{-- 詳細ページを新しいタブで開く矢印。名前のリンクは同じタブのまま。読み上げにも新しいタブと伝える（WCAG G201）。 --}}
            <a href="{{ route('ledger.show', $showParams + ['opened' => 'tab']) }}" target="_blank" rel="noopener"
               class="{{ $iconButton }} tooltip tooltip-left" data-tip="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}" aria-label="{{ __('ledger.v2_grid.open_detail_page_new_tab') }}"
               data-ll-open-detail>
                <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
            </a>
            @if ($canDuplicate)
                <a href="{{ route('ledger.duplicate', ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id]) }}"
                   class="{{ $iconButton }} tooltip tooltip-left" data-tip="{{ __('ledger.duplicate_from_this') }}" aria-label="{{ __('ledger.duplicate_from_this') }}"
                   target="_blank" data-ll-duplicate>
                    <i class="fa-solid fa-copy"></i>
                </a>
            @endif
        </div>
    </td>
</tr>
{{-- 行の展開（#553 S1）。初回の描画では本文を描かず、サーバが描いた空の入れ物だけを置く。
     行を初めて開いたときに GET ledgerV2.recordBodies で本文を取りに行く（ledger-list-v2.js）。
     入れ物は wire:ignore。JS が差し込んだ本文は一覧の再描画を越えて残る。記録 ID と版は、入れ物ではなく
     包む行（この <tr>）に置く。wire:ignore は中身だけでなく属性も morph の対象から外すため、入れ物に置くと
     一覧の再描画で古い記録のまま固まる（§7 の追試）。行は wire:key で記録ごとに同一性を保ち、
     行が入れ替わったら入れ物ごと入れ替える。
     開閉は Alpine の状態（表の x-data の openIds）で持ち、x-show と x-collapse でアニメーションする（#514 と同じ）。 --}}
<tr id="ll-detail-{{ $ledgerRecord->id }}" class="ll-detail-row" data-ll-detail-row wire:key="ll-detail-{{ $ledgerRecord->id }}"
    data-ll-record-id="{{ $ledgerRecord->id }}" data-ll-record-version="{{ $ledgerRecord->version }}">
    <td colspan="{{ $colspan }}" class="p-0">
        <div class="ll-detail-body"
             wire:ignore
             x-show="openIds.includes(Number($el.closest('tr').dataset.llRecordId))" x-collapse.duration.200ms x-cloak>
        </div>
    </td>
</tr>
