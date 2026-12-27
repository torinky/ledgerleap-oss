@props([
    'defaultSortColumns' => [],
    'orderBy' => 'default',
    'orderByLabel' => '',
    'filterStatus' => '',
    'useSemanticSearch' => false,
])
{{-- 新一覧の検索オプション（#514 §5-17）。ここの操作は、条件が効いている間、帯に「適用中の印」（data-ll-mark）を出す。
     操作を足す、替える、消すときは、印も同じ変更で足す、替える、消す。条件でなく表示だけの操作は、行に data-ll-band-exempt="<理由>" を付けて免除する（今は該当なし）。
     決まりと検査: 開発規約、内部の検査。
旧一覧の x-ledger.search.options とは共有せず、新一覧だけで持つ。
     検索のたびに触るものだけを置く。1 行目にあるもの（期間、表示 Lv、保存）と、利用者の好み（列フィルタなど）は置かない。
     3 つの節に分け、各行は「名前、説明、操作」。説明は常に見せ、ツールチップに隠さない。状態は IndexManager の同名プロパティ。 --}}
@php
    $sortOptions = ['composite_score', 'created_at', 'updated_at'];
    $hasDefaultSortOption = ! empty($defaultSortColumns) && $orderBy !== 'default';
    $showCurrentSortOption = $orderByLabel !== '' && ! in_array($orderBy, ['default', 'composite_score', 'created_at', 'updated_at', 'semantic_score'], true);
@endphp
<div class="grid gap-2 lg:grid-cols-3" data-ll-search-options="1">

    {{-- 検索の方法 --}}
    <section class="rounded-box border border-base-300 bg-base-100" aria-labelledby="ll-opt-method">
        <div class="flex items-center gap-2 px-3 pt-2">
            <h3 id="ll-opt-method" class="flex items-center gap-1.5 text-xs font-bold text-base-content/60"><x-mary-icon :name="\App\Support\SectionIcon::of('search-method')" class="h-4 w-4 flex-none" />{{ __('ledger.v2_search.options.method') }}</h3>
            <button type="button" class="btn btn-ghost btn-xs" wire:click="resetSearchOptions" data-ll-options-reset
                    title="{{ __('ledger.v2_search.options.reset_title') }}">{{ __('ledger.v2_search.options.reset') }}</button>
        </div>
        <ul class="list">
            @foreach ([
                ['useTechnicalTerm', 'o-book-open', __('ledger.search_technical_term'), __('ledger.search_technical_term_hint'), false],
                ['useSynonym', 'o-chat-bubble-left-right', __('ledger.search_synonym'), $useSemanticSearch ? __('ledger.synonym_disabled_in_semantic_search') : __('ledger.search_synonym_hint'), $useSemanticSearch],
                ['useSemanticSearch', 'o-sparkles', __('ledger.semantic_search'), __('ledger.semantic_search_requires_query'), ! config('rag.enabled', false)],
                ['useScopePartialMatch', 'o-hashtag', __('ledger.search_scope_partial_match'), __('ledger.search_scope_partial_match_hint'), false],
            ] as [$prop, $icon, $label, $hint, $disabled])
                <li class="list-row items-center py-1.5">
                    <x-mary-icon :name="$icon" class="h-4 w-4 text-base-content/60" />
                    <label for="ll-opt-{{ $prop }}" class="cursor-pointer">
                        <span class="block text-sm font-medium">{{ $label }}</span>
                        <span class="list-col-wrap block text-xs text-base-content/60">{{ $hint }}</span>
                    </label>
                    <input id="ll-opt-{{ $prop }}" type="checkbox" class="toggle toggle-sm {{ $prop === 'useSemanticSearch' ? 'toggle-secondary' : 'toggle-primary' }}"
                           wire:model.live="{{ $prop }}" @disabled($disabled)>
                </li>
            @endforeach
        </ul>
    </section>

    {{-- 絞り込み --}}
    <section class="rounded-box border border-base-300 bg-base-100" aria-labelledby="ll-opt-filter">
        <h3 id="ll-opt-filter" class="flex items-center gap-1.5 px-3 pt-2 text-xs font-bold text-base-content/60"><x-mary-icon :name="\App\Support\SectionIcon::of('search-filter')" class="h-4 w-4 flex-none" />{{ __('ledger.v2_search.options.filter') }}</h3>
        <ul class="list">
            <li class="list-row items-center py-1.5">
                <x-mary-icon name="o-funnel" class="h-4 w-4 text-base-content/60" />
                <label for="ll-opt-status" class="cursor-pointer">
                    <span class="block text-sm font-medium">{{ __('ledger.workflow.status.label') }}</span>
                    <span class="list-col-wrap block text-xs text-base-content/60">{{ __('ledger.v2_search.options.status_hint') }}</span>
                </label>
                <select id="ll-opt-status" wire:model.live="filterStatus" class="select select-sm w-36 {{ $filterStatus !== '' ? 'select-primary font-bold' : '' }}">
                    <option value="">{{ __('ledger.all') }}</option>
                    @foreach (\App\Enums\WorkflowStatus::cases() as $status)
                        <option value="{{ $status->value }}">{{ $status->label() }}</option>
                    @endforeach
                    <option value="{{ \App\Models\Ledger::STATUS_RETURNED }}">{{ __('ledger.status_chip.returned') }}</option>
                </select>
            </li>
            <li class="list-row items-center py-1.5">
                <x-mary-icon name="o-user" class="h-4 w-4 text-base-content/60" />
                <label for="ll-opt-mine" class="cursor-pointer">
                    <span class="block text-sm font-medium">{{ __('ledger.v2_search.mine.label') }}</span>
                    <span class="list-col-wrap block text-xs text-base-content/60">{{ __('ledger.v2_search.mine.hint') }}</span>
                </label>
                <input id="ll-opt-mine" type="checkbox" class="toggle toggle-sm toggle-primary" wire:model.live="mine" data-ll-opt-mine>
            </li>
        </ul>
    </section>

    {{-- 並び替え --}}
    <section class="rounded-box border border-base-300 bg-base-100" aria-labelledby="ll-opt-sort">
        <h3 id="ll-opt-sort" class="flex items-center gap-1.5 px-3 pt-2 text-xs font-bold text-base-content/60"><x-mary-icon :name="\App\Support\SectionIcon::of('search-sort')" class="h-4 w-4 flex-none" />{{ __('ledger.v2_search.options.sort') }}</h3>
        <ul class="list">
            <li class="list-row items-center py-1.5">
                <x-mary-icon name="o-arrows-up-down" class="h-4 w-4 text-base-content/60" />
                <label for="ll-opt-orderby" class="cursor-pointer">
                    <span class="block text-sm font-medium">{{ __('ledger.sort_by') }}</span>
                </label>
                <select id="ll-opt-orderby" wire:model.live="orderBy" class="select select-sm w-36">
                    @if ($showCurrentSortOption)
                        <option value="{{ $orderBy }}">{{ $orderByLabel }}</option>
                    @endif
                    @if ($hasDefaultSortOption || $orderBy === 'default')
                        <option value="default">{{ __('common.default_sort_order') }}</option>
                    @endif
                    <option value="composite_score">{{ __('ledger.scoring.score') }}</option>
                    <option value="created_at">{{ __('common.created_at') }}</option>
                    <option value="updated_at">{{ __('common.updated_at') }}</option>
                    @if ($useSemanticSearch)
                        <option value="semantic_score">{{ __('ledger.semantic_score_sort') }}</option>
                    @endif
                </select>
            </li>
            <li class="list-row items-center py-1.5">
                <x-mary-icon name="o-bars-arrow-up" class="h-4 w-4 text-base-content/60" />
                <label for="ll-opt-orderasc" class="cursor-pointer">
                    <span class="block text-sm font-medium">{{ __('ledger.sort_direction') }}</span>
                    <span class="list-col-wrap block text-xs text-base-content/60">{{ __('ledger.v2_search.options.asc_hint') }}</span>
                </label>
                <input id="ll-opt-orderasc" type="checkbox" class="toggle toggle-sm toggle-primary" wire:model.live="orderAsc">
            </li>
        </ul>
    </section>
</div>
