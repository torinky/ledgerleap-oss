{{-- 発行と、発行の直後のダイアログ（#672）。値は Alpine の変数だけが持ち、閉じると消える。 --}}
@php
    $viewerOnly = count($abilities) === 1;
    $option = 'flex min-h-[var(--ll-hit)] items-start gap-3 rounded-box border px-3 py-2';
@endphp
<x-v2.confirm id="api-key-issue" role="dialog" open="issuing" close="issuing = false" :title="__('api_key.form.title')" data-m="API キー: 発行のダイアログ">
    <form id="api-key-issue-form" class="space-y-3" @submit.prevent="submit()" novalidate>
        <div class="fieldset" data-m="API キー: 名前">
            <label for="pf-key-name" class="fieldset-legend text-xs">{{ __('api_key.form.name') }}</label>
            <input id="pf-key-name" type="text" x-ref="name" x-model="form.name" class="input w-full" :class="errors.name && 'input-error'" :aria-invalid="Boolean(errors.name)" aria-describedby="pf-key-name-hint pf-key-name-error" maxlength="255" autocomplete="off" required autofocus placeholder="{{ __('api_key.form.name_placeholder') }}">
            <span id="pf-key-name-hint" class="text-xs text-base-content/70">{{ __('api_key.form.name_hint') }}</span>
            <span id="pf-key-name-error" role="alert"><span class="flex items-center gap-1 text-xs text-error" x-show="errors.name" x-cloak><x-mary-icon name="o-exclamation-triangle" class="h-3.5 w-3.5 shrink-0" /><span x-text="errors.name"></span></span></span>
        </div>
        <fieldset class="fieldset" data-m="API キー: 能力">
            <legend class="fieldset-legend text-xs">{{ __('api_key.form.ability') }}</legend>
            <div class="space-y-2">
                @foreach (\App\Enums\TokenAbility::cases() as $case)
                    @if (in_array($case, $abilities, true))
                        <label class="{{ $option }} cursor-pointer" :class="form.ability === @js($case->value) ? 'border-primary bg-primary/10' : 'border-base-300'" data-m="API キー: 能力の選択肢">
                            <input type="radio" name="pf-key-ability" class="radio radio-sm mt-0.5" value="{{ $case->value }}" x-model="form.ability">
                            <span class="min-w-0"><span class="block text-sm font-semibold">{{ $case->label() }}</span><span class="block text-xs text-base-content/70">{{ $case->description() }}</span></span>
                        </label>
                    @else
                        <div class="{{ $option }} border-base-300 text-base-content/60" data-m="API キー: 選べない能力">
                            <x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" />
                            <span class="min-w-0"><span class="block text-sm font-semibold">{{ $case->label() }}</span><span class="block text-xs">{{ $case->description() }}</span></span>
                        </div>
                    @endif
                @endforeach
            </div>
            @if ($viewerOnly)
                <p class="mt-1 text-xs text-base-content/80" data-m="API キー: 閲覧のみの理由">{{ __('api_key.form.viewer_only') }}</p>
            @endif
        </fieldset>
        <div class="fieldset" data-m="API キー: 期限">
            <label for="pf-key-days" class="fieldset-legend text-xs">{{ __('api_key.form.days') }}</label>
            <select id="pf-key-days" class="select w-full" x-model="form.days" aria-describedby="pf-key-days-hint">
                @foreach (\App\Services\ApiKeyService::DAYS as $days)
                    <option value="{{ $days }}">{{ __('api_key.form.days_option', ['days' => $days, 'date' => now()->addDays($days)->format('Y-m-d')]) }}</option>
                @endforeach
            </select>
            <span id="pf-key-days-hint" class="text-xs text-base-content/70">{{ __('api_key.form.days_hint', ['near' => \App\Models\ApiKey::NEAR_DAYS]) }}</span>
        </div>
        <p class="text-xs text-base-content/70" data-m="API キー: 範囲の注">{{ __('api_key.form.scope') }}</p>
        <div role="alert"><p class="flex items-start gap-2 text-sm text-error" x-show="errors.form || errors.ability || errors.days" x-cloak><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-4 w-4 shrink-0" /><span x-text="errors.form || errors.ability || errors.days"></span></p></div>
    </form>
    <x-slot:actions>
        <button type="button" class="btn btn-soft ll-tap-primary" @click="issuing = false" data-m="API キー: キャンセル"><x-mary-icon name="o-x-mark" class="h-5 w-5 shrink-0" />{{ __('api_key.form.cancel') }}</button>
        <button type="submit" form="api-key-issue-form" class="btn btn-primary ll-tap-primary" :disabled="busy" data-m="API キー: 発行を実行"><x-mary-icon name="o-key" class="h-5 w-5 shrink-0" />{{ __('api_key.form.submit') }}</button>
    </x-slot:actions>
</x-v2.confirm>

<x-v2.confirm id="api-key-issued" role="dialog" open="issuedOpen" close="reopenOrForget($el)" :title="__('api_key.issued.title')" @cancel.prevent="closeIssued()" data-m="API キー: 発行直後のダイアログ">
    <div class="space-y-3">
        <p class="flex items-start gap-2 rounded-box bg-warning/10 px-3 py-2 text-sm" data-m="API キー: 1 回だけの注意"><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('api_key.issued.once') }}</p>
        <div>
            <div class="mb-1 break-words text-xs text-base-content/70">{{ __('api_key.issued.name') }}: <span x-text="issuedName"></span></div>
            <div class="flex items-start gap-2 rounded-box border border-base-300 bg-base-200 p-2" data-m="API キー: 値">
                <code class="min-w-0 grow break-all py-1 font-mono text-sm" x-text="value" data-ll-copy-source></code>
                <button type="button" class="btn btn-soft ll-tap-secondary shrink-0" :class="copied && 'btn-success'" autofocus @click="copyValue()" aria-label="{{ __('api_key.issued.copy_key') }}" data-m="API キー: コピー">
                    <x-mary-icon name="o-clipboard-document" class="h-4 w-4 shrink-0" x-show="! copied" /><x-mary-icon name="o-check" class="h-4 w-4 shrink-0" x-show="copied" x-cloak />
                    <span x-text="copied ? @js(__('api_key.issued.copied')) : @js(__('api_key.issued.copy'))"></span>
                </button>
            </div>
            <div role="status" class="text-xs"><span class="sr-only" x-text="copied ? @js(__('api_key.issued.copied')) : ''"></span><span class="text-error" x-show="copyFailed" x-cloak>{{ __('api_key.issued.copy_failed') }}</span></div>
        </div>
        <div data-m="API キー: 置き場所">
            <h4 class="mb-1 text-sm font-semibold">{{ __('api_key.issued.place') }}</h4>
            <div class="join mb-2" role="group" aria-label="{{ __('api_key.issued.place') }}">
                @foreach (['http', 'stdio'] as $kind)
                    <button type="button" class="btn btn-sm join-item ll-tap-secondary" :class="place === '{{ $kind }}' && 'btn-active'" :aria-pressed="place === '{{ $kind }}'" @click="place = '{{ $kind }}'">{{ __('api_key.issued.'.$kind) }}</button>
                @endforeach
            </div>
            <pre class="overflow-x-auto rounded-box bg-base-200 p-3 font-mono text-xs leading-relaxed" x-show="place === 'http'">Authorization: Bearer <span class="text-base-content/60">{{ __('api_key.issued.this_key') }}</span></pre>
            <div x-show="place === 'stdio'" x-cloak class="space-y-2">
                <pre class="overflow-x-auto rounded-box bg-base-200 p-3 font-mono text-xs leading-relaxed">MCP_AUTH_TOKEN=<span class="text-base-content/60">{{ __('api_key.issued.this_key') }}</span>
MCP_TENANT=<span class="text-base-content/60">{{ __('api_key.issued.space_id_below') }}</span></pre>
                @if ($spaces !== [])
                    <div class="flex flex-wrap items-end gap-2 rounded-box border border-base-300 bg-base-200 p-2" data-m="API キー: スペースの ID">
                        <div class="min-w-0 grow">
                            <div class="text-xs text-base-content/70">{{ __('api_key.issued.space_id') }}（{{ __('api_key.issued.space_note') }}）</div>
                            @if (count($spaces) > 1)
                                <select class="select select-sm my-1 w-full" x-model="space" @change="spaceCopied = false" aria-label="{{ __('api_key.issued.space') }}">
                                    @foreach ($spaces as $item)
                                        <option value="{{ $item['id'] }}" @selected($item['id'] === $spaceId)>{{ $item['name'] }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <code class="break-all font-mono text-sm" x-text="space" data-ll-copy-source></code>
                        </div>
                        <button type="button" class="btn btn-soft ll-tap-secondary shrink-0" :class="spaceCopied && 'btn-success'" @click="copySpace()" aria-label="{{ __('api_key.issued.copy_space') }}" data-m="API キー: スペースの ID をコピー">
                            <x-mary-icon name="o-clipboard-document" class="h-4 w-4 shrink-0" /><span x-text="spaceCopied ? @js(__('api_key.issued.copied')) : @js(__('api_key.issued.copy'))"></span>
                        </button>
                    </div>
                @endif
            </div>
            {{-- 値を失わないよう、別のタブで開く。 --}}
            <a href="{{ route('profile.api-key-guide') }}" target="_blank" rel="noopener" class="btn btn-soft btn-sm ll-tap-secondary mt-2" data-m="API キー: 手順への道"><x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4 shrink-0" />{{ __('api_key.issued.guide') }}</a>
        </div>
        <p class="text-xs text-base-content/70" data-m="API キー: 共有しない注意">{{ __('api_key.issued.share') }}</p>
        <div role="alert"><p class="flex items-start gap-2 rounded-box bg-warning/10 px-3 py-2 text-sm" x-show="confirming" x-cloak data-m="API キー: 閉じる前の確認"><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('api_key.issued.confirm') }}</p></div>
    </div>
    <x-slot:actions>
        <button type="button" class="btn btn-soft ll-tap-primary" x-show="confirming" x-cloak @click="confirming = false" data-m="API キー: 戻る"><x-mary-icon name="o-arrow-left" class="h-5 w-5 shrink-0" />{{ __('api_key.issued.back') }}</button>
        <button type="button" class="btn ll-tap-primary" :class="copied || confirming ? 'btn-primary' : 'btn-soft'" @click="closeIssued()" data-m="API キー: 閉じる"><x-mary-icon name="o-x-mark" class="h-5 w-5 shrink-0" />{{ __('api_key.issued.close') }}</button>
    </x-slot:actions>
</x-v2.confirm>
