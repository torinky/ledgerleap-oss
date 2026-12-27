{{-- records/grid: 記録の表（決定 8）。単一スクロールコンテナで縦横ともスクロール。sticky は #ll-scroll 基準。
     TODO(#510-S2): 実データ（scopedQuery()）と列リサイズ・複数列固定（S4）へ --}}
<table class="ll-table ll-nowrap table table-sm" style="table-layout: fixed; min-width: 1689px; width: 1689px;">
    <colgroup>
        <col style="width: 124px">
        <col style="width: 165px">
        <col style="width: 90px">
        <col style="width: 190px">
        <col style="width: 220px">
        <col style="width: 110px">
        <col style="width: 120px">
        <col style="width: 90px">
        <col style="width: 90px">
        <col style="width: 80px">
        <col style="width: 180px">
        <col style="width: 70px">
        <col style="width: 160px">
    </colgroup>
    <thead>
        <tr>
            <th class="ll-pin-l text-center">状態</th>
            @foreach ($columns as $col)
                <th>{{ $col['label'] }}</th>
            @endforeach
            <th class="ll-pin-r">操作</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            @php($st = $statusMeta[$row['status']])
            <tr class="hover">
                {{-- 先頭固定: 状態（進み具合の円 + 短い語。差戻しは赤） --}}
                <td class="ll-pin-l text-center" @if ($showRel) style="border-left: 4px solid color-mix(in srgb, var(--color-primary-content) {{ $row['rel_pct'] }}%, transparent)" title="関連度 {{ $row['rel'] }}" @endif>
                    <span class="badge {{ $st['cls'] }} badge-sm gap-1">
                        <i class="{{ $st['ring'] }}" aria-hidden="true"></i> {{ $st['label'] }}
                    </span>
                </td>
                {{-- AutoLink（番号） --}}
                <td>
                    <a href="#" class="link text-primary-content font-mono text-xs" title="この番号を所属するスペースすべてで検索">{{ $row['order_no'] }} <i class="fa-solid fa-link text-[10px]"></i></a>
                </td>
                <td class="font-mono text-xs">{{ $row['ordered_at'] }}</td>
                <td class="truncate" title="{{ $row['customer'] }}">{{ $row['customer'] }}</td>
                <td class="truncate" title="{{ $row['subject'] }}">{{ $row['subject'] }}</td>
                <td class="font-mono text-xs text-right">¥{{ number_format($row['amount']) }}</td>
                <td class="font-mono text-xs">{{ $row['due'] }}</td>
                <td>
                    <div class="flex items-center gap-1 whitespace-nowrap">
                        <div class="avatar avatar-placeholder"><div class="w-5 rounded-full bg-neutral text-neutral-content"><span class="text-[10px]">{{ mb_substr($row['owner'], 0, 1) }}</span></div></div>
                        <span>{{ $row['owner'] }}</span>
                    </div>
                </td>
                <td>
                    <span class="badge badge-ghost badge-sm">{{ $row['situation'] }}</span>
                </td>
                <td class="text-center">
                    @if ($row['checked'])
                        <i class="fa-solid fa-check text-success"></i>
                    @else
                        <i class="fa-solid fa-xmark text-base-content/30"></i>
                    @endif
                </td>
                <td>
                    @if ($row['article'] !== '')
                        <div class="ll-article text-xs leading-snug text-base-content/70">{{ $row['article'] }}</div>
                        <button class="btn btn-ghost btn-xs mt-1"><i class="fa-solid fa-file-lines"></i> 全文</button>
                    @else
                        <span class="text-base-content/30">—</span>
                    @endif
                </td>
                <td>
                    @if ($row['files'] > 0)
                        <span class="badge badge-outline badge-sm gap-1"><i class="fa-solid fa-paperclip"></i> {{ $row['files'] }}</span>
                    @else
                        <span class="text-base-content/30">—</span>
                    @endif
                </td>
                {{-- 右端固定: 操作（関連案件 / 編集 / 詳細） --}}
                <td class="ll-pin-r">
                    <div class="flex items-center gap-1">
                        <button class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn" title="関連案件・類似案件を開く"><i class="fa-solid fa-bookmark"></i></button>
                        @if ($row['status'] === 'approved')
                            <button class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn" disabled title="承認済みは編集できません"><i class="fa-solid fa-lock"></i></button>
                        @else
                            <button class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn" title="編集"><i class="fa-solid fa-pencil"></i></button>
                        @endif
                        <button class="btn btn-ghost btn-xs btn-square ll-tap-secondary ll-icon-btn" title="詳細を開く"><i class="fa-solid fa-arrow-up-right-from-square"></i></button>
                    </div>
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
