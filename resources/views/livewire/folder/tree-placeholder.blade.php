{{--
    NAV-05: Folder\Tree の lazy プレースホルダ。
    グローバルドロワー（app.blade.php）の初回オープン時、実ツリーがロードされるまでの
    スケルトン表示。ルート要素はコンポーネント本体（livewire/folder/tree.blade.php）と
    同じ <div class="w-full min-w-0"> にする（Livewire の Lazy 制約）。
--}}
<div class="w-full min-w-0 p-2 space-y-3">
    @foreach (range(1, 5) as $i)
        <div class="flex items-center gap-2">
            <div class="h-4 w-4 bg-base-content/10 rounded shimmer"></div>
            <div class="h-4 bg-base-content/10 rounded w-{{ [1, 2, 3][random_int(0, 2)] }}/4 shimmer"></div>
        </div>
    @endforeach
</div>
