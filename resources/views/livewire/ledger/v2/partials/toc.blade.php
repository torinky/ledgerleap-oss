{{-- 区切りの目次。右の補助ペインのカード（$variant = card）と、幅の狭い入れ物の下から出るシート（sheet）で、同じ中身を使う（モック v1.3、比較表 #9）。
     見出しに記号と現在位置、開き方の切替（記号つきの 3 つ）、区切りの一覧（番号、名前、状態のバッジ）。
     今の区切りは左の太い線と太字で示す。状態のバッジは記号つき（エラーは三角、そろったはチェック、変更は鉛筆）。
     件数は Alpine で数える（$wire.content と validationErrors から）。 --}}
@php
    $sheet = ($variant ?? 'card') === 'sheet';
    $tap = $sheet ? 'll-tap-secondary' : '';
@endphp
<div data-ll-toc="{{ $variant ?? 'card' }}">
    <div class="mb-2 flex items-center gap-2 px-1">
        <x-mary-icon name="o-list-bullet" class="h-5 w-5 shrink-0" />
        <h2 class="font-bold">{{ __('ledger.form_v2.toc') }}</h2>
        <span class="font-mono text-xs opacity-90" x-text="`${current + 1}/{{ $sections->count() }}`"></span>
    </div>
    @if ($sheet)
        {{-- 狭い幅の下部バーでは進みを数字だけにした。棒はここで見る。 --}}
        <div class="mb-2 flex items-center gap-2 rounded-box bg-base-200 px-3 py-2" data-ll-toc-progress>
            <span class="shrink-0 whitespace-nowrap text-sm font-bold">{{ __('ledger.form_v2.required_progress_label') }}</span>
            <progress class="progress min-w-0 flex-1" :class="allDone() ? 'progress-success' : 'progress-warning'" :value="reqDone()" :max="Math.max(reqTotal(), 1)"></progress>
            <span class="shrink-0 whitespace-nowrap text-sm tabular-nums"><span x-text="reqDone()"></span>/<span x-text="reqTotal()"></span></span>
        </div>
    @endif
    @if ($sections->count() > 2)
        {{-- 切替のボタンの組（ll-seg。buttons-and-icons.md「切替のボタンの組」）。 --}}
        <div class="ll-seg mb-2 flex w-full" role="group" aria-label="{{ __('ledger.form_v2.open_mode') }}" data-ll-toc-modes>
            @foreach (['all' => ['mode_all', 'o-chevron-double-down'], 'here' => ['mode_here', 'o-viewfinder-circle'], 'none' => ['mode_none', 'o-chevron-double-up']] as $mode_key => [$mode_label, $mode_icon])
                <button type="button" class="ll-seg-btn flex-auto justify-center gap-1 px-1.5 {{ $sheet ? 'll-tap-secondary' : '' }}"
                        :class="openMode === '{{ $mode_key }}' && 'is-active'"
                        :aria-pressed="openMode === '{{ $mode_key }}'" @click="setOpenMode('{{ $mode_key }}')">
                    <x-mary-icon name="{{ $mode_icon }}" class="h-4 w-4 shrink-0" />{{ __('ledger.form_v2.'.$mode_label) }}
                </button>
            @endforeach
        </div>
    @endif
    <ol class="space-y-0.5">
        @foreach ($sections as $i => $section)
            <li>
                <button type="button" class="flex w-full items-start gap-2 border-l-4 px-2 py-1 text-left {{ $tap }}"
                        :class="current === {{ $i }} ? 'border-primary bg-primary/10 font-bold' : 'border-transparent hover:bg-base-200'"
                        :aria-current="current === {{ $i }}" @click="goSection({{ $i }})">
                    <span class="mt-0.5 font-mono text-xs opacity-90">{{ $i + 1 }}</span>
                    <span class="min-w-0 break-words text-sm" title="{{ $section['name'] }}">{{ $section['name'] }}</span>
                    <span class="flex shrink-0 flex-wrap items-center justify-end gap-1 text-xs">
                        <span class="badge badge-error badge-xs gap-0.5 tabular-nums" x-show="submitted && secErrors({{ $i }}) > 0" x-cloak>
                            <x-mary-icon name="o-exclamation-triangle" class="h-3 w-3" /><span x-text="secErrors({{ $i }})"></span></span>
                        @if ($section['req'] !== [])
                            <span class="badge border-base-300 bg-base-300 text-base-content badge-xs tabular-nums" x-show="secLeft({{ $i }}) > 0" x-cloak>
                                {{ __('ledger.form_v2.required_left_prefix') }}<span x-text="secLeft({{ $i }})"></span></span>
                            <x-mary-icon name="o-check-circle" class="h-4 w-4" style="color: var(--ll-req-done-text)" x-show="secLeft({{ $i }}) === 0" x-cloak
                                         aria-label="{{ __('ledger.form_v2.required_done') }}" />
                        @endif
                        <span class="badge badge-info badge-outline badge-xs gap-0.5 tabular-nums" x-show="secChanged({{ $i }}) > 0" x-cloak>
                            <x-mary-icon name="o-pencil" class="h-3 w-3" /><span x-text="secChanged({{ $i }})"></span></span>
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
</div>
