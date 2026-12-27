@props(['ledgerRecord', 'columnDefine', 'canView' => false, 'pendingAttachmentsByLedger' => null, 'currentTenantId' => null])
{{-- 関連レコードの表とカードのセル（#668）。長い本文は 2 行に省く（記事の全文は詳細で読む）。それ以外は一覧と同じ x-ledger.cell。 --}}
@if ($canView && ($columnDefine->type ?? null) === 'textarea')
    @php
        $raw = $ledgerRecord->content[$columnDefine->id] ?? '';
        $plain = is_string($raw) ? trim(preg_replace('/\s+/u', ' ', strip_tags(\Illuminate\Support\Str::markdown($raw)))) : '';
    @endphp
    <span class="line-clamp-2" title="{{ \Illuminate\Support\Str::limit($plain, 200) }}">{{ $plain }}</span>
@else
    <x-ledger.cell :ledgerRecord="$ledgerRecord" :columnDefine="$columnDefine" :canView="$canView" :allAttachments="[]" :pendingAttachmentsByLedger="$pendingAttachmentsByLedger" :highlightKeyword="null" :currentTenantId="$currentTenantId" variant="v2" />
@endif
