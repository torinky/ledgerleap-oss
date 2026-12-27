@props([
    // ツリーの 1 行（FolderTree::buildRows の要素）。key、id、isFolder、name、tri を読む。
    'row',
])
@php
    // 読み上げとツールチップの文は、三状態の見た目に合わせる（既存の target_include / target_exclude）。
    $targetLabel = $row['tri'] === 'false'
        ? __('ledger.v2_tree.target_include', ['name' => $row['name']])
        : __('ledger.v2_tree.target_exclude', ['name' => $row['name']]);
@endphp
{{-- 対象（記録を引く範囲）のチェック（#514、#551）。本表とお気に入りの節が同じ部品を使う。
     行キーが同じなので、片方を押したときの楽観表示（checkTri）も同じ値を見る。
     読み上げの状態（aria-checked）も見た目と同じ値に合わせる。サーバーの値だけにすると、応答が返るまでの
     数秒間、目の前の印と読み上げが食い違う。 --}}
<button type="button" class="ll-v2-tchk" role="checkbox" aria-checked="{{ $row['tri'] }}"
        x-bind:aria-checked="checkTri('{{ $row['key'] }}')"
        x-on:click="toggleCheck('{{ $row['key'] }}', {{ $row['isFolder'] ? 'true' : 'false' }}, {{ $row['id'] }})"
        title="{{ $targetLabel }}" aria-label="{{ $targetLabel }}">
    <i class="fas fa-check" x-show="checkTri('{{ $row['key'] }}') === 'true'"></i>
    <i class="fas fa-minus" x-show="checkTri('{{ $row['key'] }}') === 'mixed'"></i>
</button>
