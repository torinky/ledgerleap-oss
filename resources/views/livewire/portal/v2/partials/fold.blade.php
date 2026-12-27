{{-- 開閉する残り。題のすぐ右に件数を置く。 --}}
<details class="group mt-2">
    <summary class="flex w-fit cursor-pointer list-none items-center gap-2 rounded py-1 text-sm focus-visible:outline-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden"><x-mary-icon name="o-chevron-right" class="h-4 w-4 flex-none transition-transform group-open:rotate-90" /><span class="underline decoration-base-content/30 underline-offset-4">{{ $title }}</span><x-v2.count show-zero :value="$count" /></summary>
    <div class="mt-2">{{ $body }}</div>
</details>
