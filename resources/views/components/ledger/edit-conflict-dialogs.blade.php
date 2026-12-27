@props([
    'conflict' => [],
    'activeImportId' => null,
    'requestDropped' => false,
])

{{-- #501 編集画面の保存が別の経路の変更を黙って上書きしないようにする。
     衝突のダイアログと、取り込みの実行中の保存の確認。状態と操作は HandlesEditConflict が持つ。 --}}

{{-- 版の衝突のダイアログ --}}
<x-mary-modal wire:model="showEditConflict" title="{{ __('ledger.edit_conflict.title') }}" persistent
    icon="o-exclamation-triangle" box-class="max-w-2xl">
    @if (!empty($conflict))
        <div class="space-y-4" data-testid="edit-conflict-dialog">
            <p>
                {{ __('ledger.edit_conflict.summary', [
                    'name' => $conflict['modifier_name'],
                    'at' => $conflict['modified_at'],
                    'source' => $conflict['change_source_label'],
                ]) }}
            </p>

            <div>
                <div class="mb-1 text-sm font-bold">{{ __('ledger.edit_conflict.columns_heading') }}</div>
                @if (empty($conflict['columns']))
                    <p class="text-sm text-base-content/70">{{ __('ledger.edit_conflict.no_columns') }}</p>
                @else
                    <ul class="divide-y divide-base-300 rounded-box border border-base-300">
                        @foreach ($conflict['columns'] as $column)
                            @php
                                [$badgeClass, $kindLabel] = match ($column['kind']) {
                                    'theirs' => ['badge-info', __('ledger.edit_conflict.kind_theirs')],
                                    'mine' => ['badge-success', __('ledger.edit_conflict.kind_mine')],
                                    default => ['badge-warning', __('ledger.edit_conflict.kind_both')],
                                };
                            @endphp
                            <li class="flex items-center justify-between gap-3 px-3 py-2" wire:key="conflict-col-{{ $column['id'] }}">
                                <span class="truncate">{{ $column['name'] }}</span>
                                <span class="badge {{ $badgeClass }} badge-sm shrink-0">{{ $kindLabel }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <p class="text-sm text-warning">{{ __('ledger.edit_conflict.overwrite_warning') }}</p>

            @if ($requestDropped)
                <p class="text-sm" data-testid="edit-conflict-request-not-done">{{ __('ledger.form_v2.request_not_done_after_conflict') }}</p>
            @endif

            @if (!empty($conflict['compare_url']))
                <a href="{{ $conflict['compare_url'] }}" target="_blank" rel="noopener" class="link text-base-content underline text-sm font-medium">
                    {{ __('ledger.edit_conflict.compare') }}
                </a>
            @endif
        </div>
    @endif

    <x-slot:actions>
        <x-mary-button label="{{ __('ledger.edit_conflict.close') }}" icon="o-x-mark" wire:click="closeConflict" />
        <x-mary-button label="{{ __('ledger.edit_conflict.reload') }}" icon="o-arrow-path" class="btn-primary"
            wire:click="reloadAfterConflict" spinner="reloadAfterConflict" />
        <x-mary-button label="{{ __('ledger.edit_conflict.override') }}" icon="o-arrow-down-tray" class="btn-warning"
            wire:click="overrideConflict" spinner="overrideConflict" />
    </x-slot:actions>
</x-mary-modal>

{{-- 取り込みの実行中の保存の確認。アイコンはモック（#import-edit-confirm）と保存前の確認の知らせ（save-confirm）と同じ
     o-arrow-down-on-square-stack。同じ意味には同じアイコンを当てる（ui-writing-ja の辞書）。 --}}
<x-mary-modal wire:model="showImportConfirm" title="{{ __('ledger.import_edit.confirm_title') }}" persistent
    icon="o-arrow-down-on-square-stack">
    <p data-testid="import-edit-confirm">{{ __('ledger.import_edit.confirm_text', ['id' => $activeImportId]) }}</p>

    <x-slot:actions>
        <x-mary-button label="{{ __('ledger.edit_conflict.close') }}" icon="o-x-mark" wire:click="cancelImportConfirm" />
        <x-mary-button label="{{ __('ledger.import_edit.confirm_save') }}" icon="o-arrow-down-tray" class="btn-warning"
            wire:click="confirmImportSave" spinner="confirmImportSave" />
    </x-slot:actions>
</x-mary-modal>
