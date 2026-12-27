@props([
    'displayLevel' => 1,
    'filter' => [],
    'filterStatus' => '',
    'search' => '',
    'useSemanticSearch' => false,
])
{{-- 検索オプションの中身（類義語、専門用語、意味検索、検索範囲の部分一致、表示レベル、並び方向、ステータス、検索の保存）。
     旧一覧の検索カード（x-ledger.search）と新一覧の検索バンド（V2）が共有する。状態は Livewire の IndexManager 系（$wire）にある。 --}}
<div class="border-t border-base-300 px-3 pb-1.5 pt-1 sm:px-4">
    @php
        $displayLevelOptions = [
            ['id' => 1, 'name' => __('ledger.form.display_level_options.1')],
            ['id' => 2, 'name' => __('ledger.form.display_level_options.2')],
            ['id' => 3, 'name' => __('ledger.form.display_level_options.3')],
        ];
    @endphp
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <label class="flex  gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 sm:flex-row sm:items-center sm:justify-between">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                <x-mary-icon name="o-book-open" class="text-base-content/70" />
                <span>{{ __('ledger.search_technical_term') }}</span>
            </span>
            <div class="tooltip w-full sm:w-auto"
                 data-tip="{{ __('ledger.search_technical_term_hint') }}">
                <x-mary-toggle wire:model.live="useTechnicalTerm" class="toggle-primary toggle-sm"
                               right/>
            </div>
        </label>

        <label class="flex  gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between col-start-1 md:col-start-2 ">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                <x-mary-icon name="o-chat-bubble-left-right" class="text-base-content/70" />
                <span>{{ __('ledger.search_synonym') }}</span>
            </span>
            <div class="tooltip w-full sm:w-auto"
                 data-tip="{{ $useSemanticSearch ? __('ledger.synonym_disabled_in_semantic_search') : __('ledger.search_synonym_hint') }}"
                 x-data x-init="$watch('$wire.useSemanticSearch', v => $refs.toggle.querySelector('input').disabled = v)">
                <span x-ref="toggle">
                    <x-mary-toggle wire:model.live="useSynonym" class="toggle-primary toggle-sm"
                                   :disabled="$useSemanticSearch" right/>
                </span>
            </div>
        </label>

        <label class="flex  gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between col-start-1 md:col-start-1 lg:col-start-3">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                <x-mary-icon name="o-sparkles" class="text-base-content/70" />
                <span>{{ __('ledger.semantic_search') }}</span>
            </span>
            <div class="tooltip w-full sm:w-auto"
                 data-tip="{{ __('ledger.semantic_search_requires_query') }}">
                <x-mary-toggle wire:model.live="useSemanticSearch" class="toggle-secondary toggle-sm"
                               right/>
            </div>
        </label>

        <label class="flex gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                <x-mary-icon name="o-hashtag" class="text-base-content/70" />
                <span>{{ __('ledger.search_scope_partial_match') }}</span>
            </span>
            <div class="tooltip w-full sm:w-auto"
                 data-tip="{{ __('ledger.search_scope_partial_match_hint') }}">
                <x-mary-toggle wire:model.live="useScopePartialMatch" class="toggle-primary toggle-sm"
                               right/>
            </div>
        </label>

        <div class="flex gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between col-span-2">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content">
                <x-mary-icon name="o-view-columns" class="text-base-content/70" />
                <span>{{ __('ledger.form.display_level') }}</span>
            </span>
            <div x-data="{ level: {{ (int) $displayLevel }} }" x-init="$watch('level', value => $wire.updateDisplayLevel(value))">
                <x-mary-group x-model="level" :options="$displayLevelOptions"
                    class="[&_label]:btn-ghost [&_label]:btn-xs [&_input:checked+label]:!btn-primary"
                    option-value="id" option-label="name" />
            </div>
        </div>

        <label class="flex gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between">
            <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                <x-mary-icon name="o-bars-arrow-up" class="text-base-content/70" />
                <span>{{ __('ledger.sort_direction') }}</span>
            </span>
            <div class="tooltip w-full sm:w-auto">
                <x-mary-toggle wire:model.live="orderAsc" class="toggle-primary toggle-sm" right/>
            </div>
        </label>

        {{-- @if (!empty($hasWorkflowEnabled)) --}}
            <label class="flex gap-1 rounded-xl border border-base-300/70 bg-base-100/80 px-3 py-1 flex-row items-center justify-between col-start-1 md:col-start-2 lg:col-start-1 xl:col-start-4">
                <span class="inline-flex items-center gap-2 text-sm font-medium text-base-content whitespace-nowrap">
                    <x-mary-icon name="o-funnel" class="text-base-content/70" />
                    <span>{{ __('ledger.workflow.status.label') }}</span>
                </span>
                <select wire:model.live="filterStatus"
                        class="select select-primary select-xs w-full sm:w-44">
                    <option value="">{{ __('ledger.all') }}</option>
                    @foreach (\App\Enums\WorkflowStatus::cases() as $status)
                        <option value="{{ $status->value }}">{{ $status->label() }}</option>
                    @endforeach
                </select>
            </label>
        {{-- @endif --}}
    </div>

    <div class="mt-1.5 flex justify-end">
        <button type="button"
                class="btn btn-outline btn-primary btn-sm"
                @click="$wire.openSaveSearchModal(document.querySelector('input[type=search]')?.value || '')"
                @disabled(! ($search !== '' || $filterStatus !== '' || ! empty($filter)))>
            <x-mary-icon name="o-bookmark" class="h-4 w-4" />
            {{ __('ledger.saved_search.save_button') }}
        </button>
    </div>
</div>
