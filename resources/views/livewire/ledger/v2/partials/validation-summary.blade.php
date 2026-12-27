{{-- 検証のエラーの一覧（F5、計画 §5.3、モック ①#err-summary。GOV.UK の error summary の型）。
     旧の x-validation-error-summary が優れる点は残す。必須の不足と形式の誤りの分け方、件数、押すとその項目へ移る、前後へたどる、Ctrl+E での開閉。
     見た目は v2 に寄せる。一覧は保存を試みたときだけ出る（入れ物の x-show="submitted"）。出たときはキーボードのフォーカスをここへ移す（GOV.UK と NHS のガイダンス）。
     隠すと保存バーの「エラーを確認」から戻せる。検証失敗のトーストと「全部直った」の演出は採らない（2026-10-12 の決定）。
     エラーのある項目の数え方は form.blade.php の updateErrorList() が $wire.validationErrors から行う（旧の .validation-error-highlight は v2 に無い）。
     閉じた区切りを開けてから移るのは ledgerEdit.js の scrollToField が行う。親スコープの openSecOf は呼ばない（this の束び先が子スコープになり得る）。
     固定した一覧の高さは --ll-sticky-top に反映し、区切りの見出しを一覧の下に付ける（x-init の中にコメントを書くと構文エラーになる）。
     受け取る変数: $errors、$ledgerDefineRecord。 --}}
@php
    $summary = \App\Services\Ledger\ValidationErrorSummary::structure($errors, $ledgerDefineRecord);
    $requiredList = $summary['required'];
    $formatList = $summary['format'];
    $separator = __('ledger.uploadedFile.status.detailed.separator');
@endphp

<section x-data="{ open: true, expanded: true, get errorCount() { return Object.keys(this.$wire.validationErrors || {}).length; } }"
         x-show="open && errorCount > 0" x-cloak
         role="alert" tabindex="-1" data-ll-form-error-summary
         class="sticky top-0 z-30 rounded-box border-2 border-error bg-base-100 p-2 shadow-md @[600px]:p-3"
         x-init="
            const ro = new ResizeObserver(() => document.documentElement.style.setProperty('--ll-sticky-top', $el.offsetHeight ? ($el.offsetHeight + 8) + 'px' : '0px'));
            ro.observe($el);
            if (errorCount > 0) { $nextTick(() => $el.focus()); }
            $watch('open', (value) => $dispatch('validation-summary-status', { open: value, errorCount: errorCount }));
            $watch('errorCount', (value, previous) => {
                $dispatch('validation-summary-status', { open: open, errorCount: value });
                // 出たとき（0 から増えたとき）だけフォーカスを移す。1 件ずつ直すたびに移すと、入力中の項目から引きはがす。
                if (value > 0 && previous === 0) { $nextTick(() => $el.focus()); }
            });
         "
         @toggle-validation-summary.window="open = !open"
         @keydown.window.ctrl.e="if (! ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) { $event.preventDefault(); open = !open; }">
    <div class="flex items-center gap-x-2">
        {{-- タイトルを押すと、一覧を開閉する。 --}}
        <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left" x-on:click="expanded = ! expanded"
                x-bind:aria-expanded="expanded" data-ll-summary-title>
            <x-mary-icon name="o-chevron-right" class="h-4 w-4 shrink-0 text-error transition-transform" x-bind:class="expanded && 'rotate-90'" />
            {{-- 幅の狭い入れ物では短い題にする。3 文字ずつ折り返して縦に積まれるのを避ける。 --}}
            <x-mary-icon name="o-exclamation-triangle" class="h-5 w-5 shrink-0 text-error" />
            <h2 class="min-w-0 whitespace-nowrap text-sm font-bold text-error @[600px]:text-base">
                <span class="@[600px]:hidden" x-text="'{{ __('ledger.form_v2.summary_title_short') }}'.replace(':count', errorCount)"></span>
                <span class="hidden @[600px]:inline" x-text="'{{ __('ledger.form_v2.summary_title') }}'.replace(':count', errorCount)"></span>
            </h2>
        </button>
        <div class="flex shrink-0 items-center gap-1">
            <button type="button" class="btn btn-ghost btn-xs btn-square ll-tap-secondary"
                    x-on:click="$dispatch('navigate-error', { direction: 'prev' })"
                    title="{{ __('ledger.validation.nav_prev') }}" aria-label="{{ __('ledger.validation.nav_prev') }}">
                <x-mary-icon name="o-chevron-up" class="h-4 w-4" />
            </button>
            <button type="button" class="btn btn-ghost btn-xs btn-square ll-tap-secondary"
                    x-on:click="$dispatch('navigate-error', { direction: 'next' })"
                    title="{{ __('ledger.validation.nav_next') }}" aria-label="{{ __('ledger.validation.nav_next') }}">
                <x-mary-icon name="o-chevron-down" class="h-4 w-4" />
            </button>
            <button type="button" class="btn btn-ghost btn-xs gap-1 ll-tap-secondary" x-on:click="open = false"
                    title="{{ __('ledger.form_v2.summary_hide') }}" aria-label="{{ __('ledger.form_v2.summary_hide') }}">
                <x-mary-icon name="o-eye-slash" class="h-4 w-4" /><span class="hidden @[600px]:inline">{{ __('ledger.form_v2.summary_hide') }}</span>
            </button>
        </div>
    </div>

    {{-- 展開しても高さに上限を置く。固定した一覧が入力の面を覆わないようにする（モバイルは画面の 3 割まで）。 --}}
    <div x-show="expanded" class="mt-2 grid max-h-[30dvh] gap-x-6 gap-y-3 overflow-y-auto overscroll-contain @[600px]:max-h-[40dvh] @[900px]:grid-cols-2">
        {{-- 必須の入力漏れ。項目の下の文と同じ文言を出す（計画 §5.3）。 --}}
        @if ($requiredList !== [])
            <div data-ll-summary-required>
                <div class="mb-1 flex items-center gap-1 text-xs font-bold text-error">
                    <span>{{ __('ledger.validation.required_errors') }}</span>
                    <span class="badge badge-error badge-sm tabular-nums">{{ count($requiredList) }}</span>
                </div>
                <ul class="space-y-1 text-sm">
                    @foreach ($requiredList as $item)
                        <li>
                            {{-- 押すとその項目へ移る。閉じた区切りを開けるのは validationErrorNavigator の scrollToField（ledgerEdit.js）が行う。
                                 親スコープの openSecOf を bare で呼ぶと、this の束び先が子スコープになり得るので呼ばない。 --}}
                            <button type="button" class="link link-error text-left"
                                    x-on:click="$dispatch('scroll-to-error', { field: '{{ $item['field'] }}' }); expanded = false">
                                @if ($item['group'])
                                    <span class="mr-1 text-xs text-base-content/60">{{ $item['group'] }}</span>
                                @endif
                                <span>{{ implode($separator, $item['messages']) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- 形式の誤り。必須と形式を分けるのは、対処が違うため（旧の分け方を残す）。 --}}
        @if ($formatList !== [])
            <div data-ll-summary-format>
                <div class="mb-1 flex items-center gap-1 text-xs font-bold text-warning">
                    <span>{{ __('ledger.validation.format_errors') }}</span>
                    <span class="badge badge-warning badge-sm tabular-nums">{{ count($formatList) }}</span>
                </div>
                <ul class="space-y-1 text-sm">
                    @foreach ($formatList as $item)
                        <li>
                            <button type="button" class="link link-error text-left"
                                    x-on:click="$dispatch('scroll-to-error', { field: '{{ $item['field'] }}' }); expanded = false">
                                @if ($item['group'])
                                    <span class="mr-1 text-xs text-base-content/60">{{ $item['group'] }}</span>
                                @endif
                                <span>{{ implode($separator, $item['messages']) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>

    <p x-show="expanded" class="mt-2 hidden text-xs text-base-content/60 @[600px]:block">{{ __('ledger.form_v2.summary_hint') }}</p>
</section>
