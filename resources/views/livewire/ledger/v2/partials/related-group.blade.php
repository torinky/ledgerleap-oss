{{-- 関連レコードの 1 つの群を、台帳ごとに出す。台帳リストの部品（define-section、table-row、record-card）をそのまま使う（案 R5）。
     列は詳細画面の表示レベルに従う（一覧の「列の表示」の個別設定は使わない）。
     引数: $scope（群の名前）、$groups（台帳定義の ID => 項目）、$totals（台帳定義の ID => 件数。一部だけを出す群では null）。 --}}
@foreach ($groups as $defineId => $items)
    @php
        $define = $defines[$defineId] ?? null;
        $perms = $permissionsPerDefine[$defineId] ?? ['canUpdate' => false, 'canView' => false, 'canCreate' => false];
        $meta = collect($items)->mapWithKeys(fn ($i) => [$i['ledger']->id => ['hits' => $i['hits'] ?? []]])->all();
    @endphp
    @continue(! $define)
    <div class="ll-records-wrap" wire:key="related_group_{{ $scope }}_{{ $defineId }}" data-ll-related-group="{{ $defineId }}" data-m="関連: 台帳のグループ">
        <x-ledger-v2.define-section
            :ledgerDefine="$define"
            :records="collect($items)->pluck('ledger')"
            :columns="$filteredColumnDefinesPerDefine[$defineId] ?? collect()"
            :breadcrumbs="$breadcrumbsPerDefine[$defineId] ?? []"
            :hitCount="$totals === null ? null : ($totals[(int) $defineId] ?? count($items))"
            :related="true"
            :relatedMeta="$meta"
            :scope="$scope"
            shape="both"
            :showRelevance="false"
            :canCreate="$perms['canCreate']"
            :canUpdate="$perms['canUpdate']"
            :canView="$perms['canView']"
            :currentTenantId="$currentTenantId"
            :selectedFileId="$selectedFileId"
            :selectedLedgerId="$selectedLedgerId"
            :selectedColumnId="$selectedColumnId"
            :activeImportRunId="$activeImportRuns->get((int) $defineId)?->id" />
    </div>
@endforeach
