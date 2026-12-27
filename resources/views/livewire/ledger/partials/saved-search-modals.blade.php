{{-- 検索の保存と、保存した検索の削除確認のモーダル。旧一覧と新一覧が共有する。
     必要な変数は、search、filterStatus、filter、saveScopePreviewLabel、deletingSavedSearchName など
     （IndexManager 系の公開プロパティと indexViewData()）。
     backdrop-filter を持つ祖先の外に置くこと（下の説明のとおり、position:fixed の基準がずれる）。 --}}
{{-- Issue #295: 保存検索モーダル。<x-ledger.search> 内から移設した。
     上の「Always visible search section」用 <div class="sticky ... backdrop-blur-sm ...">
     (このファイル内、より前方) は backdrop-filter を持つため、その子孫にある
     position:fixed 要素（daisyUI .modal の中央寄せ）に対して新しい containing
     block を作ってしまい、モーダルがスティッキーヘッダーの範囲内に閉じ込められて
     見切れる（CSS仕様、backdrop-filter は transform/filter/perspective と同じ扱い）。
     ここはそのスティッキーコンテナの外（Livewireコンポーネントのルート直下）なので、
     daisyUI .modal の position:fixed がビューポート全体を基準に中央寄せされる。
     showSaveSearchModal / saveSearchName / saveIncludeScope / search / filterStatus /
     filter / $this->saveScopePreviewLabel はすべて同一の IndexManager コンポーネント
     インスタンスのプロパティ・算出プロパティなので、props経由の受け渡しは不要。 --}}
{{-- 見出しとボタンにアイコンを付ける（ui-writing-ja の既定。判断を迫るボタンは主と副の両方に）。
     保存のアイコンは、一覧のツールバーの保存ボタン（o-bookmark）と同じにする。 --}}
<x-mary-modal wire:model="showSaveSearchModal" :title="__('ledger.saved_search.modal_title')" icon="o-bookmark" separator>
    <p class="text-sm text-base-content/70">{{ __('ledger.saved_search.modal_explanation') }}</p>

    <x-mary-input :label="__('ledger.saved_search.name_label')"
                  :placeholder="__('ledger.saved_search.name_placeholder')"
                  wire:model="saveSearchName"
                  wire:keydown.enter="saveCurrentSearch"
                  maxlength="100" />

    <div class="rounded-xl border border-base-300/70 bg-base-200/50 px-3 py-2">
        <x-mary-checkbox wire:model.live="saveIncludeScope"
                          :label="__('ledger.saved_search.scope_toggle_label')" />
        <p class="mt-1 pl-8 text-xs text-base-content/60">{{ __('ledger.saved_search.scope_toggle_hint') }}</p>
    </div>

    {{-- 保存内容のライブプレビュー: Livewire プロパティ経由でリアクティブ（Alpine 不使用）。
         saveIncludeScope をトグルするたびにサーバ往復し、範囲の有無が反映される。 --}}
    <div class="rounded-xl border border-base-300/70 bg-base-100 px-3 py-2 text-sm">
        <div class="mb-1 text-xs font-semibold text-base-content/60">{{ __('ledger.saved_search.preview_title') }}</div>
        <dl class="space-y-1">
            @if (! empty($search))
                <div class="flex gap-2">
                    <dt class="shrink-0 text-base-content/50">{{ __('ledger.saved_search.preview_query') }}:</dt>
                    <dd class="min-w-0 truncate font-medium">{{ $search }}</dd>
                </div>
            @endif
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.sort_by') }}:</dt>
                <dd class="min-w-0 truncate font-medium">
                    {{ $orderByLabel }}（{{ $orderAsc ? __('ledger.ascending') : __('ledger.descending') }}）
                </dd>
            </div>
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.form.display_level') }}:</dt>
                <dd class="min-w-0 truncate font-medium">{{ __('ledger.form.display_level_options.' . $displayLevel) }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.per_page') }}:</dt>
                <dd class="min-w-0 truncate font-medium">{{ $perPage }}</dd>
            </div>
            @if (! empty($filterStatus))
                <div class="flex gap-2">
                    <dt class="shrink-0 text-base-content/50">{{ __('ledger.saved_search.preview_status') }}:</dt>
                    <dd class="min-w-0 truncate font-medium">
                        {{ \App\Enums\WorkflowStatus::tryFrom($filterStatus)?->label() ?? $filterStatus }}
                    </dd>
                </div>
            @endif
            @if (! empty($filter))
                <div class="flex gap-2">
                    <dt class="shrink-0 text-base-content/50">{{ __('ledger.saved_search.preview_filter_count') }}:</dt>
                    <dd class="min-w-0 truncate font-medium">
                        {{ __('ledger.saved_search.preview_filter_count_value', ['count' => count($filter)]) }}
                    </dd>
                </div>
            @endif
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.semantic_search') }}:</dt>
                <dd class="min-w-0 truncate font-medium">{{ $useSemanticSearch ? 'ON' : 'OFF' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.search_synonym') }}:</dt>
                <dd class="min-w-0 truncate font-medium">{{ $this->useSynonym ? 'ON' : 'OFF' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.search_technical_term') }}:</dt>
                <dd class="min-w-0 truncate font-medium">{{ $this->useTechnicalTerm ? 'ON' : 'OFF' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="shrink-0 text-base-content/50">{{ __('ledger.saved_search.preview_scope') }}:</dt>
                <dd class="min-w-0 truncate font-medium">
                    {{ $saveScopePreviewLabel ?? __('ledger.saved_search.preview_scope_none') }}
                </dd>
            </div>
        </dl>
    </div>

    <x-slot:actions>
        <x-mary-button :label="__('ledger.cancel')" icon="o-x-mark" @click="$wire.showSaveSearchModal = false" />
        <x-mary-button :label="__('ledger.saved_search.save_button')" icon="o-bookmark" class="btn-primary" wire:click="saveCurrentSearch" spinner />
    </x-slot:actions>
</x-mary-modal>

{{-- 保存検索削除確認モーダル --}}
<x-mary-modal wire:model="deletingSavedSearchId" :title="__('ledger.saved_search.delete_confirm_title')" icon="o-trash" separator>
    <p class="text-sm text-base-content/70">
        {{ __('ledger.saved_search.delete_confirm_message', ['name' => $deletingSavedSearchName]) }}
    </p>

    <x-slot:actions>
        <x-mary-button :label="__('ledger.cancel')" icon="o-x-mark" wire:click="cancelDeleteSavedSearch" />
        <x-mary-button :label="__('common.delete')" icon="o-trash" class="btn-error" wire:click="deleteSavedSearch(0)" spinner />
    </x-slot:actions>
</x-mary-modal>
