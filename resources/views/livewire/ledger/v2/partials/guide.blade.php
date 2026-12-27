{{-- 作成ガイド（開閉）。単独画面の見出しとシートの上部で共有する（#532 F10）。$define は台帳定義。 --}}
@if ($define->create_description)
    <div class="mt-2" x-data="{ guideOpen: false }">
        <button type="button" class="btn btn-ghost btn-sm -ml-2 gap-1 ll-tap-secondary" @click="guideOpen = ! guideOpen" :aria-expanded="guideOpen" data-ll-form-guide-btn>
            <x-mary-icon name="o-information-circle" class="h-4 w-4" />{{ __('ledger.form_v2.guide') }}
            <x-mary-icon name="o-chevron-down" class="h-4 w-4 transition-transform" x-bind:class="guideOpen && 'rotate-180'" />
        </button>
        <div x-show="guideOpen" x-cloak x-collapse data-ll-form-guide
             class="mt-1 rounded-box border border-base-300 bg-base-100 p-3 text-sm leading-relaxed">
            @php
                $descriptionHtml = app(App\Services\AutoLinkService::class)->convert(
                    app(Spatie\LaravelMarkdown\MarkdownRenderer::class)->toHtml($define->create_description),
                    null,
                    $define,
                );
            @endphp
            <div class="prose prose-sm max-w-none prose-p:my-2 prose-headings:mb-2 prose-headings:mt-4">{!! $descriptionHtml !!}</div>
        </div>
    </div>
@endif
