{{-- ポータル（v2）の欄ごとの後からの描画で出る骨組み。節の高さを確保して、後から届いた中身で下がずれないようにする。 --}}
<section @isset($id) id="{{ $id }}" @endisset class="rounded-box border border-base-300 bg-base-100 p-4 {{ isset($id) ? 'll-jump-target' : '' }}" aria-busy="true">
    <div class="mb-3 flex items-center gap-2">
        <span class="skeleton h-5 w-32"></span>
        <span class="loading loading-spinner loading-xs text-base-content/40" aria-hidden="true"></span>
    </div>
    <div class="space-y-2">
        @for ($i = 0; $i < ($lines ?? 3); $i++)
            <div class="skeleton h-8 w-full"></div>
        @endfor
    </div>
    <span class="sr-only">{{ $title ?? '' }}</span>
</section>
