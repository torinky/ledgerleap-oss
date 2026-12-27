{{-- 台帳定義の作成 v2（#542 X10）。モック v13 の「作成のダイアログ」と「既存の台帳をもとに作成のダイアログ」。
     上部バーと .ll-shell は部品の外（ledgerDefine/v2/create.blade.php）が持つ。 --}}
@php
    $isCopy = $mode === 'copy';
    $listUrl = \App\Support\LedgerListUrl::byFolder($parentFolderId ?: 1);
@endphp
<div>
<form wire:submit="store" x-data="llSheetForm" @if ($modal) @input="dirty = true" @change="dirty = true" @keydown.escape.window="onEscape($event)" @endif @if ($modal) data-density="{{ app(\App\Services\Ledger\LedgerListPreferences::class)->forUser(auth()->user())['density'] }}" @endif class="{{ $modal ? 'll-form ' : '' }}mx-auto flex w-full flex-col rounded-box bg-base-100 {{ $modal ? 'border border-base-300' : 'shadow-xl' }} {{ $isCopy ? 'max-w-4xl' : 'max-w-lg' }}" role="group" aria-labelledby="dc-title" data-define="create" data-mode="{{ $mode }}">
    <div class="border-b border-base-300 p-3 {{ $modal ? 'sticky top-0 z-10 rounded-t-box bg-base-100' : '' }}">
        <div class="flex items-center gap-2">
            <x-mary-icon :name="$isCopy ? 'o-document-duplicate' : 'o-document-plus'" class="h-5 w-5 flex-none text-primary"/>
            <h3 id="dc-title" class="font-bold">{{ __('ledger.define_v2.create.title') }}</h3>
            @if ($modal)
                <button type="button" class="btn btn-ghost btn-sm btn-square ml-auto" data-gap-ok="閉じるは見出しの右端" @click="tryClose()" aria-label="{{ __('ledger.define_v2.edit.close') }}" title="{{ __('ledger.define_v2.edit.close') }}"><x-mary-icon name="o-x-mark" class="h-5 w-5"/></button>
            @else
                <a href="{{ $listUrl }}" class="btn btn-ghost btn-sm btn-square ml-auto" data-gap-ok="閉じるは見出しの右端" aria-label="{{ __('ledger.define_v2.edit.close') }}" title="{{ __('ledger.define_v2.edit.close') }}"><x-mary-icon name="o-x-mark" class="h-5 w-5"/></a>
            @endif
        </div>
        @if ($isCopy)
            <p class="pl-7 text-xs text-base-content/60" data-define="create-sub">{{ $sourceFixed && $source ? __('ledger.define_v2.create.sub_copy_fixed', ['title' => $source['title']]) : __('ledger.define_v2.create.sub_copy') }}</p>
        @endif
    </div>

    <div class="grid gap-[var(--ll-form-gap)] p-[var(--ll-sec-pad)] text-sm {{ $isCopy ? 'lg:grid-cols-2' : '' }}" data-ll-sec>
        <div class="flex min-w-0 flex-col gap-[var(--ll-form-gap)]">
            @if ($isCopy)
                <div class="relative pl-5" data-define="create-source">
                    <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('sourceDefineId') ? 'error' : ($source ? 'done' : 'todo') }}"></span>
                    <div class="flex items-center gap-2"><label class="font-medium" for="dc-source-q">{{ __('ledger.define_v2.create.source_label') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                    @if ($sourceFixed && $source)
                        @include('livewire.ledger-define.v2.partials.create-source-card', ['c' => $source, 'fixed' => true])
                    @else
                        <label class="input mt-1 w-full"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60"/><input id="dc-source-q" data-autofocus type="search" class="grow" wire:model.live.debounce.300ms="sourceSearch" placeholder="{{ __('ledger.define_v2.create.source_search') }}" autocomplete="off"></label>
                        <ul class="mt-2 max-h-72 divide-y divide-base-300 overflow-y-auto rounded-box border border-base-300" role="listbox" aria-label="{{ __('ledger.define_v2.create.source_list') }}" wire:loading.class="opacity-50" wire:target="sourceSearch">
                            @forelse ($candidates as $c)
                                <li role="option" aria-selected="{{ $source && $source['key'] === $c['key'] ? 'true' : 'false' }}" wire:key="src-{{ $c['key'] }}"
                                    class="flex min-h-[var(--ll-hit)] cursor-pointer items-start gap-2 p-2 {{ $source && $source['key'] === $c['key'] ? 'bg-primary/10' : 'hover:bg-base-200' }}"
                                    wire:click="selectSource('{{ $c['key'] }}')">
                                    <input type="radio" class="radio radio-primary radio-sm mt-0.5" name="dc-source" tabindex="-1" @checked($source && $source['key'] === $c['key']) aria-label="{{ $c['title'] }}">
                                    <div class="min-w-0 flex-1">@include('livewire.ledger-define.v2.partials.create-source-card', ['c' => $c, 'fixed' => false])</div>
                                </li>
                            @empty
                                <li class="p-3 text-base-content/60">{{ __('ledger.define_v2.create.source_none') }}</li>
                            @endforelse
                        </ul>
                        <p class="mt-1 text-xs text-base-content/60">{{ __('ledger.define_v2.create.source_note') }}</p>
                    @endif
                    @error('sourceDefineId')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
                </div>
            @endif

            <div class="relative pl-5" data-define="field-title">
                <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('title') ? 'error' : 'done' }}" :data-state="($wire.title || '').trim() === '' ? 'todo' : 'done'"></span>
                <div class="flex items-center gap-2"><label class="font-medium" for="dc-t">{{ __('ledger.define_v2.edit.field_title') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                <input id="dc-t" data-autofocus class="input mt-1 w-full" wire:model="title" autocomplete="off" placeholder="{{ __('ledger.define_v2.create.title_placeholder') }}">
                @error('title')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="relative pl-5" data-define="field-folder">
                <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('parentFolderId') ? 'error' : ($parentFolderId ? 'done' : 'todo') }}"></span>
                <div class="flex items-center gap-2"><label class="font-medium" for="dc-folder">{{ __('ledger.folder.containing') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.define_v2.edit.required') }}</span></div>
                <select id="dc-folder" class="select mt-1 w-full" wire:model.live="parentFolderId">
                    <option value="">{{ __('ledger.define_v2.create.folder_pick') }}</option>
                    @foreach ($folderIdNameMap as $folderId => $option)
                        <option value="{{ $folderId }}" @disabled($option['disabled'] ?? false)>{{ $option['name'] }}</option>
                    @endforeach
                </select>
                <span class="mt-1 flex flex-wrap items-center gap-x-2 text-xs text-base-content/60">{{ __('ledger.define_v2.create.folder_note') }}
                    @if ($canCreateFolder)
                        <button type="button" class="btn btn-ghost btn-xs" wire:click="openFolderSheet" title="{{ __('ledger.folder_v2.create_from_define_title') }}" data-define="folder-create"><x-mary-icon name="o-folder-plus" class="h-3 w-3"/>{{ __('ledger.folder_v2.create_from_define') }}</button>
                    @endif</span>
                <div class="mt-1 flex items-start gap-1 text-xs {{ $isCopy && $source && ! $source['same_space'] ? 'text-warning' : 'text-base-content/60' }}" data-define="create-space">
                    <x-mary-icon name="o-building-office-2" class="mt-0.5 h-3.5 w-3.5 flex-none"/>
                    <span>{{ $isCopy && $source && ! $source['same_space'] ? __('ledger.define_v2.create.space_other', ['source' => $source['space'], 'space' => $hereSpace]) : __('ledger.define_v2.create.space_here', ['space' => $hereSpace]) }}</span>
                </div>
                @error('parentFolderId')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="grid gap-3 pl-5 sm:grid-cols-2">
                <label class="block font-medium" data-define="field-level">{{ __('ledger.confidentiality.level.label') }}
                    <select class="select mt-1 w-full font-normal" wire:model.live="confidentialityLevel">
                        @foreach ($confidentialityLevelOptions as $option)
                            <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    @if ($confidentialityLevel === '' && is_string($inheritedLevelLabel))
                        <span class="mt-1 block text-xs font-normal text-base-content/60">{{ __('ledger.confidentiality.inherit.current', ['level' => $inheritedLevelLabel]) }}</span>
                    @endif
                </label>
                <div class="font-medium" x-data="llChoicesLayer('addScopeText')" @keydown.escape="onEscape($event)" @keydown.space="onSpace($event)" @keydown.enter="onEnter($event)" data-define="field-scopes" role="group" aria-labelledby="dc-scope-label">
                    <span id="dc-scope-label">{{ __('ledger.confidentiality.scope.label') }}</span>
                    {{-- 選択欄は候補の並びを初期化のときに Alpine へ焼き込む。足した名前（P7）で候補が変わると、morph が内側を描き直して Alpine のデータが外れる。
                         描き直しから外す。選んだ値は @entangle で同期し、足した候補は llChoicesLayer が並びに加える --}}
                    <div wire:ignore>
                        <x-mary-choices-offline class="mt-1" wire:model="confidentialityScopes" :options="$confidentialityScopeOptions" multiple searchable
                                                placeholder="{{ __('ledger.confidentiality.scope.placeholder_free') }}" no-result-text="{{ __('ledger.confidentiality.scope.no_result_free') }}"/>
                    </div>
                    <span class="mt-1 block text-xs font-normal text-base-content/60" data-scope-free-hint>{{ __('ledger.confidentiality.scope.free_hint') }}</span>
                </div>
            </div>

            @if (! $isCopy)
                <div class="flex items-start gap-2 rounded-box bg-base-200/60 p-2 pl-5 text-xs" data-define="to-copy">
                    <x-mary-icon name="o-information-circle" class="h-4 w-4 flex-none"/>
                    <span>{{ __('ledger.define_v2.create.to_copy_lead') }}<button type="button" class="btn btn-ghost btn-xs" wire:click="setMode('copy')"><x-mary-icon name="o-document-duplicate" class="h-3 w-3"/>{{ __('ledger.define_v2.create.to_copy') }}</button></span>
                </div>
            @elseif (! $sourceFixed)
                <div class="flex items-start gap-2 rounded-box bg-base-200/60 p-2 pl-5 text-xs" data-define="to-new">
                    <x-mary-icon name="o-information-circle" class="h-4 w-4 flex-none"/>
                    <span>{{ __('ledger.define_v2.create.to_new_lead') }}<button type="button" class="btn btn-ghost btn-xs" wire:click="setMode('new')"><x-mary-icon name="o-document-plus" class="h-3 w-3"/>{{ __('ledger.define_v2.create.to_new') }}</button></span>
                </div>
            @endif
        </div>

        @if ($isCopy)
            <div class="flex min-w-0 flex-col gap-[var(--ll-form-gap)]" data-define="create-copy-panel">
                <section class="rounded-box border border-base-300 p-3"><h4 class="flex items-center gap-2 font-bold"><x-mary-icon name="o-check-circle" class="h-4 w-4 text-success"/>{{ __('ledger.define_v2.create.copied_title') }}</h4>
                    <ul class="mt-1 list-disc space-y-0.5 pl-6 text-base-content/80">@foreach (range(1, 4) as $i)<li>{{ __('ledger.define_v2.create.copied_'.$i) }}</li>@endforeach</ul></section>
                <section class="rounded-box border border-base-300 p-3"><h4 class="flex items-center gap-2 font-bold"><x-mary-icon name="o-no-symbol" class="h-4 w-4 text-base-content/60"/>{{ __('ledger.define_v2.create.not_copied_title') }}</h4>
                    <ul class="mt-1 list-disc space-y-0.5 pl-6 text-base-content/70">@foreach (range(1, 4) as $i)<li>{{ __('ledger.define_v2.create.not_copied_'.$i) }}</li>@endforeach</ul></section>
                @if ($source && count($unmarkedNames) > 0)
                    <p class="flex items-start gap-1.5 text-xs text-warning" data-define="create-unmarked"><x-mary-icon name="o-tag" class="mt-0.5 h-4 w-4 shrink-0"/><span>{{ __('ledger.define_v2.create.unmarked_note', ['count' => count($unmarkedNames), 'names' => implode('、', array_slice($unmarkedNames, 0, 3)).(count($unmarkedNames) > 3 ? 'ほか' : '')]) }}</span></p>
                @endif
                <section class="rounded-box border border-base-300" data-define="create-structure">
                    <div class="flex items-center gap-2 border-b border-base-300 p-2"><x-mary-icon name="o-queue-list" class="h-4 w-4"/><span class="font-medium">{{ __('ledger.define_v2.create.structure') }}</span>
                        @if ($source)<span class="badge border-base-300 bg-base-300 text-base-content badge-sm">{{ __('ledger.define_v2.create.columns_count', ['count' => $sourceColumns->count()]) }}</span>@endif</div>
                    @if ($source)
                        <div class="overflow-x-auto">
                            <table class="table table-xs"><thead><tr><th>{{ __('ledger.define_v2.create.th_group') }}</th><th>{{ __('ledger.define_v2.create.th_name') }}</th><th>{{ __('ledger.define_v2.create.th_type') }}</th></tr></thead>
                                <tbody>
                                @foreach ($sourceColumns->sortBy('order')->take(8) as $col)
                                    <tr wire:key="col-{{ $col['id'] }}"><td class="text-base-content/60">{{ $col['group'] ?? '' }}</td><td>{{ $col['name'] }}</td><td class="text-base-content/70">{{ $typeLabels[$col['type']] ?? $col['type'] }}</td></tr>
                                @endforeach
                                @if ($sourceColumns->count() > 8)
                                    <tr><td colspan="3" class="text-base-content/60">{{ __('ledger.define_v2.create.more_columns', ['count' => $sourceColumns->count() - 8]) }}</td></tr>
                                @endif
                                </tbody></table>
                        </div>
                    @else
                        <p class="p-3 text-base-content/60">{{ __('ledger.define_v2.create.no_source_yet') }}</p>
                    @endif
                </section>
            </div>
        @endif
    </div>

    {{-- ダイアログの足元は、狭い幅でも横に並べる。縦に積むと、キーボードが出たときに足元だけで高さを使い切る --}}
    <div class="flex gap-2 border-t border-base-300 p-3 {{ $modal ? 'sticky bottom-0 z-10 flex-row justify-end rounded-b-box bg-base-100 [&>*]:w-auto' : 'flex-col-reverse sm:flex-row sm:justify-end [&>*]:w-full sm:[&>*]:w-auto' }} sm:flex-nowrap [&>*]:whitespace-nowrap">
        @if ($modal)
            <button type="button" class="btn btn-ghost" @if ($modal) @click="tryClose()" @else wire:click="close" @endif><x-mary-icon name="o-x-mark" class="h-4 w-4"/>{{ __('ledger.define_v2.create.cancel') }}</button>
        @else
            <a href="{{ $listUrl }}" class="btn btn-ghost"><x-mary-icon name="o-x-mark" class="h-4 w-4"/>{{ __('ledger.define_v2.create.cancel') }}</a>
        @endif
        <button type="submit" class="btn btn-primary" data-define="create-submit" wire:loading.attr="disabled" wire:target="store">
            <span class="loading loading-spinner loading-xs" wire:loading wire:target="store"></span>
            <x-mary-icon name="o-plus" class="h-4 w-4" wire:loading.remove wire:target="store"/>{{ $isCopy ? __('ledger.define_v2.create.submit_copy') : __('ledger.define_v2.create.submit_new') }}
        </button>
    </div>
    @include('livewire.partials.confidentiality-lowering-modal')
    @if ($modal)
        @include('livewire.partials.sheet-discard-dialog')
    @endif
</form>
{{-- 「フォルダーを作成」で重ねるシート。ダイアログの入力を残したまま、上に開く。フォームの外に置く（入れ子の form を避ける） --}}
@if ($canCreateFolder || $showFolderSheet)
    @include('livewire.partials.folder-sheet-dialog', ['dialogId' => 'folder-sheet-define'])
@endif
</div>
