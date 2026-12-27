@props([
    'defaultSortColumns' => [],
    'orderBy' => 'default',
    'orderByLabel' => '',
    'useSemanticSearch' => false,
])
{{-- 並び順と 1 ページの件数。旧一覧の検索カードと新一覧の検索バンドが共有する。 --}}
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-2 ">
        <label class="form-control rounded-xl border border-base-300/70 bg-base-200/50 px-3 py-2">
            @php $hasDefaultSortOption = !empty($defaultSortColumns) && $orderBy !== 'default'; @endphp
            <div class="label px-0 pb-1">
                <span class="label-text inline-flex items-center gap-2 text-sm font-medium text-base-content">
                    <x-mary-icon name="o-arrows-up-down" class="text-base-content/70" />
                    <span>{{ __('ledger.sort_by') }}</span>
                </span>
            </div>
            <select wire:model.live="orderBy" class="select select-primary select-sm w-full">
                <?php
                    $sortOptions = ['default', 'composite_score', 'created_at', 'updated_at', 'semantic_score'];
                $showCurrentSortOption = $orderByLabel !== '' && ! in_array($orderBy, $sortOptions, true);
                ?>
                <?php if ($showCurrentSortOption) { ?>
                <option value="{{ $orderBy }}">{{ $orderByLabel }}</option>
                <?php } ?>
                <?php if ($hasDefaultSortOption) { ?>
                <option value="default">{{ __('common.default_sort_order') }}</option>
                <?php } ?>
                <option value="composite_score">{{ __('ledger.scoring.score') }}</option>
                <option value="created_at">{{ __('common.created_at') }}</option>
                <option value="updated_at">{{ __('common.updated_at') }}</option>
                <?php if ($useSemanticSearch ?? false) { ?>
                <option value="semantic_score">{{ __('ledger.semantic_score_sort') }}</option>
                <?php } ?>
            </select>
        </label>

        <label class="form-control rounded-xl border border-base-300/70 bg-base-200/50 px-3 py-2">
            <div class="label px-0 pb-1">
                <span class="label-text inline-flex items-center gap-2 text-sm font-medium text-base-content">
                    <x-mary-icon name="o-queue-list" class="text-base-content/70" />
                    <span>{{ __('ledger.per_page') }}</span>
                </span>
            </div>
            <select wire:model.live="perPage" class="select select-primary select-sm w-full">
                <option>10</option>
                <option>25</option>
                <option>50</option>
                <option>100</option>
            </select>
        </label>
    </div>
