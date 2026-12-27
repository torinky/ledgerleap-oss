{{-- records/cards: 記録のカード（決定 8）。タッチ端末はカード。TODO(#510-S2): 添付・AutoLink・WF 表現の本実装は S5 --}}
@foreach ($rows as $row)
    @php($st = $statusMeta[$row['status']])
    <button type="button" class="ll-card" @if ($showRel) style="border-left: 6px solid color-mix(in srgb, var(--color-primary-content) {{ $row['rel_pct'] }}%, transparent)" title="関連度 {{ $row['rel'] }}" @endif>
        <div class="flex items-center justify-between gap-2">
            <span class="badge {{ $st['cls'] }} badge-sm gap-1"><i class="{{ $st['ring'] }}" aria-hidden="true"></i> {{ $st['label'] }}</span>
            <span class="font-mono text-xs text-base-content/50">{{ $row['order_no'] }}</span>
        </div>
        <div class="mt-1 truncate font-semibold">{{ $row['customer'] }}</div>
        <div class="truncate text-sm text-base-content/70">{{ $row['subject'] }}</div>
        <div class="mt-1 font-mono text-sm">¥{{ number_format($row['amount']) }}</div>
    </button>
@endforeach
