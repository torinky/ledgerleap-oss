{{-- 入力画面のプレビューの骨組み。最初の応答でフォームを描かないあいだ（FormPreview::$deferRender）、文字のないフォーム v2 の形だけを出す。 --}}
<div class="min-h-screen bg-base-200 p-3" role="status" data-ll-preview-shell>
    <div class="mx-auto max-w-[80rem] space-y-3" aria-hidden="true">
        <div class="skeleton h-10 w-full"></div>
        <div class="skeleton h-6 w-1/2"></div>
        <div class="skeleton h-4 w-3/4"></div>
        @foreach ([0, 1, 2, 3] as $i)
            <div class="space-y-2 rounded-box border border-base-300 bg-base-100 p-3">
                <div class="skeleton h-4 w-1/3"></div>
                <div class="skeleton h-10 w-full"></div>
            </div>
        @endforeach
    </div>
</div>
