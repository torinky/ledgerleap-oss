{{-- records/skeleton: pointer 判定待ちの骨組み（ちらつき回避。決定 8）。TODO(#510-S2): 行数・列幅に合わせた実スケルトン --}}
@for ($i = 0; $i < 8; $i++)
    <div class="ll-skeleton-row">
        <div class="ll-skeleton" style="width: 4rem"></div>
        <div class="ll-skeleton" style="flex: 1"></div>
        <div class="ll-skeleton" style="width: 6rem"></div>
    </div>
@endfor
