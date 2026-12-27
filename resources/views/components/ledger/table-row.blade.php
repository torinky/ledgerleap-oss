{{-- 関連案件タブ用: 識別理由インジケーター（null=通常リスト） --}}
@props([
    'ledgerRecord' => null,
    'highlightKeyword' => null,
    'canUpdate' => false,
    'canView' => false,
    'allAttachments' => [],
    'pendingAttachmentsByLedger' => null,
    'filteredColumnDefines' => [],
    'currentTenantId' => null,
    'relatedBadge' => null,
    'selectedFileId' => null,
    'selectedLedgerId' => null,
    'selectedColumnId' => null,
    'expandableObserveResize' => true,
    'activeImportRunId' => null,
    // 関連度の帯の濃さ（%）。新一覧が、意味検索オンで検索語の確定後だけ渡す。null は帯なし（旧一覧）。
    'relevancePercent' => null,
])
@php
    use App\Helpers\SearchHelper;
    $searchKeywords = SearchHelper::extractKeywords($highlightKeyword);
    $hitHashes = [];
    if (!empty($searchKeywords) && !empty($ledgerRecord->content_attached)) {
        foreach ($ledgerRecord->content_attached as $colId => $colFiles) {
            if (!is_array($colFiles)) {
                continue;
            }
            foreach ($colFiles as $hash => $fileData) {
                // RecordsTable.php で既に計算されている hit フラグがあればそれを採用
                if (!empty($fileData['hit'])) {
                    $hitHashes[$hash] = true;
                    continue;
                }
                // なければ新しく判定（より広範なキーをチェック）
                if (SearchHelper::isFileDataHit($fileData, $searchKeywords)) {
                    $hitHashes[$hash] = true;
                }
            }
        }
    }
@endphp
@php
    $isSelectedLedger = $selectedLedgerId !== null && (int) $selectedLedgerId === (int) $ledgerRecord->id;
@endphp
<tr id="ledger-row-{{ $ledgerRecord->id }}" tabindex="-1"
    class="hover group hover:bg-accent/20 focus:outline-none {{ $isSelectedLedger ? 'ring-2 ring-primary/40 bg-primary/5' : '' }}"
    wire:key="ledger-row-{{ $ledgerRecord->id }}">
    <th scope="row" class=" border flex-col bg-accent/20"
        @if ($relevancePercent !== null) style="border-left: 4px solid color-mix(in srgb, var(--color-primary-content) {{ (int) $relevancePercent }}%, transparent)" @endif>
        <div class="tooltip tooltip-right"
            data-tip="{{ $activeImportRunId ? __('ledger.import_edit.running_tip', ['id' => $activeImportRunId]) : __('common.edit') }}">
            @if ($canUpdate && !$ledgerRecord->isLocked())
                <x-ledger.edit-link
                    :href="route('ledger.edit', ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id])"
                    :target="'ledgerEdit_' . $ledgerRecord->define->id . '}}'"
                    :run-id="$activeImportRunId" :tooltip="false"
                    class="opacity-70 hover:opacity-100 btn-sm my-1 btn-square">
                    <i class="fas fa-pencil"></i>
                </x-ledger.edit-link>
            @else
                <div class="tooltip tooltip-right"
                    data-tip="{{ $ledgerRecord->isLocked() ? __('ledger.workflow.record_locked') : __('ledger.no_edit_permission') }}">
                    <button class="btn btn-neutral opacity-70 btn-sm my-1 btn-square" disabled>
                        <i class="fas fa-pencil"></i>
                    </button>
                </div>
            @endif
        </div>


        <div class="tooltip tooltip-right" data-tip="{{ __('ledger.show_details') }}">
            @php
                $ledgerShowParams = ['tenant' => $currentTenantId, 'ledgerId' => $ledgerRecord->id];

                if (! empty($highlightKeyword)) {
                    $ledgerShowParams['highlight'] = $highlightKeyword;
                }
            @endphp
            <a href="{{ route('ledger.show', $ledgerShowParams) }}"
                class="btn btn-outline btn-info btn-sm my-1 btn-square opacity-70 hover:opacity-100"
                target="ledgerShow_{{ $ledgerRecord->define->id }}}}">
                <i class="fas fa-table-list"></i>
            </a>
        </div>

    </th>

    @foreach ($filteredColumnDefines as $cKey => $columnDefine)
        @php
            $isSelectedColumn = $selectedColumnId !== null && (int) $selectedColumnId === (int) ($columnDefine->id ?? -1);
        @endphp
        <td id="ledger-cell-{{ $ledgerRecord->id }}-{{ $columnDefine->id ?? 'na' }}"
            class="hover:bg-accent/20 border px-4 py-2 transition-colors {{ $isSelectedColumn ? 'ring-2 ring-primary/40 bg-primary/5' : '' }}">
            <x-ledger.cell :ledgerRecord="$ledgerRecord" :columnDefine="$columnDefine" :canView="$canView"
                :allAttachments="$allAttachments" :pendingAttachmentsByLedger="$pendingAttachmentsByLedger"
                :highlightKeyword="$highlightKeyword" :currentTenantId="$currentTenantId"
                :selectedFileId="$selectedFileId" :expandableObserveResize="$expandableObserveResize" />
        </td>
    @endforeach
        {{--                        <td class="border px-4 py-2 wrap-break-word whitespace-pre-wrap">{{$ledgerRecord->updated_at->format('Y-m-d H:i:s')}} --}}


    <td class="border px-4 py-2 relative">
        {{ $ledgerRecord->updated_at->format('Y-m-d H:i:s') }}
        <span class="text-gray-500">{{ JpDatetime::date('(bk)', $ledgerRecord->updated_at->timestamp) }}</span>
        <br />( {{ $ledgerRecord->updated_at->diffForHumans() }} )

        <!-- スコア・ステータスのオーバーレイ表示 -->
        <div
            class="absolute top-1 right-2 z-10 flex items-center gap-2 transition-opacity duration-300 opacity-30 group-hover:opacity-100 backdrop-blur-sm p-1 rounded-lg">

            {{-- 関連案件タブ用: 識別理由インジケーター（通常リストでは非表示） --}}
            @if ($relatedBadge !== null)
                {{ $relatedBadge }}
            @endif
            <x-ledger.record-badges :ledgerRecord="$ledgerRecord" />
        </div>
    </td>
    {{--                <td class="border px-4 py-2">{{ $ledgerRecords->created_at }}</td> --}}
</tr>
