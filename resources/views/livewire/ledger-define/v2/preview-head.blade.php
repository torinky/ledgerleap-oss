{{-- プレビューの題と作成ガイド。題は編集中の（保存していない）題を映す。 --}}
<div class="mx-auto max-w-[80rem] px-4 pt-4 @[900px]:px-6" data-ll-preview-head>
    <div class="flex flex-wrap items-center gap-2">
        <h2 class="flex items-center gap-1.5 text-xl font-bold"><x-mary-icon :name="\App\Support\SectionIcon::of('define')" class="h-5 w-5 flex-none" />{{ $ledgerDefineRecord->title }}</h2>
        <span class="badge badge-ghost badge-sm">{{ $recordId > 0 ? '#'.$recordId : __('ledger.define_v2.preview.record_new') }}</span>
    </div>
    @include('livewire.ledger.v2.partials.guide', ['define' => $ledgerDefineRecord])
    {{-- 入力のときに出ない列（日付の自動入力。ColumnDefine::isHidden）。出さない理由と、何が入るかを控えめに知らせる（DF-E02）。 --}}
    @php
        $autoColumns = collect($ledgerDefineRecord->column_define ?? [])->filter(fn ($c) => $c->isHidden())->map(fn ($c) => $c->name.'（'.$c->getInputType()->default_offset.'）')->values();
    @endphp
    @if ($autoColumns->isNotEmpty())
        <p class="mt-2 flex items-start gap-1.5 rounded-box border border-base-300 bg-base-100 px-3 py-2 text-xs text-base-content/70" data-ll-preview-auto>
            <x-mary-icon name="o-eye-slash" class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ __('ledger.define_v2.preview.auto_hidden', ['names' => $autoColumns->implode('、')]) }}</span>
        </p>
    @endif
    {{-- 説明の 3 種の見本（DF-E02）。作成の説明は上の作成ガイドが本番と同じ形で出す。一覧と詳細の説明は、それぞれの画面で出る形を Markdown で見せる。 --}}
    @if ($ledgerDefineRecord->list_description || $ledgerDefineRecord->detail_description)
        <details class="mt-2 rounded-box border border-base-300 bg-base-100" data-ll-preview-descriptions>
            <summary class="flex min-h-[var(--ll-hit)] cursor-pointer items-center gap-1.5 px-3 text-sm font-bold"><x-mary-icon name="o-document-text" class="h-4 w-4 shrink-0" />{{ __('ledger.define_v2.preview.other_descriptions') }}</summary>
            <div class="space-y-3 border-t border-base-300 p-3 text-sm">
                @foreach ([['list_description', 'ledger.define.list_description', 'list-description'], ['detail_description', 'ledger.define.detail_description', 'detail-description']] as [$field, $labelKey, $kind])
                    @if ($ledgerDefineRecord->{$field})
                        <section>
                            <h3 class="mb-1 flex items-center gap-1.5 text-xs font-bold text-base-content/60"><x-mary-icon :name="\App\Support\SectionIcon::of($kind)" class="h-4 w-4 flex-none" />{{ __($labelKey) }}</h3>
                            <div class="prose prose-sm max-w-none">{!! app(\App\Services\AutoLinkService::class)->convert(app(\Spatie\LaravelMarkdown\MarkdownRenderer::class)->toHtml($ledgerDefineRecord->{$field}, null, $ledgerDefineRecord)) !!}</div>
                        </section>
                    @endif
                @endforeach
            </div>
        </details>
    @endif
</div>
