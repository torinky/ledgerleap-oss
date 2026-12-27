{{-- フォルダの作成と編集 v2（#575 X11）。モック v13 の「フォルダーの設定のシート」。
     シート（modal）でも全画面（URL を直接開いたとき）でも同じ部品を使う。上部バーと .ll-shell は部品の外が持つ。
     シートは右から重ねる（幅 512px。器は partials/folder-sheet-dialog）。閉じるのは見出しの × と Esc。足元は左に「その他」の ⋯ と「変更 N」、右に保存だけ（R-E09）。 --}}
@php
    $dataName = $isCreating ? '' : $folder->title;
    $formTitle = $isCreating ? __('ledger.folder_v2.title_create') : __('ledger.folder_v2.title_edit');
@endphp
<div x-data="llFolderSheetForm" data-baseline="{{ json_encode($baseline) }}" @if ($modal) class="h-full min-h-0" @endif @if ($modal) @input="dirty = true" @change="dirty = true" @keydown.escape.window="onEscape($event)" @endif>
<form wire:submit="save" @if ($modal) data-density="{{ $density }}" @endif class="{{ $modal ? 'll-form h-full ' : 'mx-auto max-w-3xl rounded-box shadow-xl ' }}flex w-full flex-col bg-base-100" role="group" aria-labelledby="ff-title" data-folder="sheet" data-mode="{{ $isCreating ? 'create' : 'edit' }}">
    <div class="flex-none border-b border-base-300 p-3">
        <div class="flex min-w-0 items-center gap-x-2 text-xs text-base-content/60" data-folder="path">
            <span class="inline-flex flex-none items-center gap-1"><x-mary-icon name="o-building-office-2" class="h-3 w-3 flex-none"/>{{ $spaceName }}</span>
            <span class="min-w-0 truncate">{{ $pathLabel }}</span>
        </div>
        <div class="flex items-center gap-2">
            <x-mary-icon :name="$isCreating ? 'o-folder-plus' : 'o-folder-open'" class="h-5 w-5 flex-none text-primary"/>
            <h3 id="ff-title" class="truncate font-bold">{{ $formTitle }}</h3>
            @if ($modal)
                @if ($fullUrl)
                    <a href="{{ $fullUrl }}" @click="if (! ($event.ctrlKey || $event.metaKey || $event.shiftKey || $event.button)) { $event.preventDefault(); $wire.openFullScreen(changed() > 0) }" class="btn btn-ghost btn-sm ml-auto min-w-[var(--ll-hit)]" title="{{ __('ledger.folder_v2.full_screen_title') }}" aria-label="{{ __('ledger.folder_v2.full_screen_title') }}" data-folder="fullscreen" data-gap-ok="全画面と閉じるは見出しの右端"><x-mary-icon name="o-arrows-pointing-out" class="h-4 w-4"/><span class="max-sm:hidden">{{ __('ledger.folder_v2.full_screen') }}</span></a>
                @endif
                <button type="button" class="btn btn-ghost btn-sm btn-square {{ $fullUrl ? '' : 'ml-auto' }}" @click="tryClose()" aria-label="{{ __('ledger.folder_v2.close') }}" title="{{ __('ledger.folder_v2.close') }}" data-folder="close" data-gap-ok="閉じるは見出しの右端"><x-mary-icon name="o-x-mark" class="h-5 w-5"/></button>
            @else
                <a href="{{ $listUrl }}" @click="leave($event)" class="btn btn-ghost btn-sm btn-square ml-auto" aria-label="{{ __('ledger.folder_v2.close') }}" title="{{ __('ledger.folder_v2.close') }}" data-folder="close" data-gap-ok="閉じるは見出しの右端"><x-mary-icon name="o-x-mark" class="h-5 w-5"/></a>
            @endif
        </div>
        @unless ($isCreating)
            <p class="pl-7 text-xs text-base-content/60">{{ __('ledger.folder_v2.sub_edit', ['name' => $dataName]) }}</p>
        @endunless
    </div>

    @if ($formDisabled)
        <div class="grid gap-3 p-[var(--ll-sec-pad)] text-sm" data-folder="deleted">
            <p>{{ __('ledger.folder.form.message.deleted_successfully') }}</p>
            <a href="{{ $listUrl }}" class="btn btn-primary w-fit">{{ __('ledger.folder_v2.next_close') }}</a>
        </div>
    @else
        @if ($justSaved)
            {{-- 保存のあとの続き（DF-F06）。作成のあとは「もう 1 つ作成」「このフォルダーを編集」、更新のあとは「続けて編集」 --}}
            <div class="m-[var(--ll-sec-pad)] mb-0 flex flex-wrap items-center gap-2 rounded-box border border-success/40 bg-success/10 p-3 text-sm" role="status" x-init="$nextTick(() => $el.querySelector('button')?.focus())" data-folder="saved" data-kind="{{ $justCreated ? 'created' : 'updated' }}">
                <x-mary-icon name="o-check-circle" class="h-5 w-5 flex-none text-success"/>
                <span class="min-w-0 flex-1 font-medium">{{ $justCreated ? __('ledger.folder_v2.saved_create', ['name' => $folder->title]) : __('ledger.folder_v2.saved_update', ['name' => $folder->title]) }}</span>
                <div class="flex flex-wrap gap-2">
                    @if ($justCreated)
                        <button type="button" class="btn btn-sm btn-outline" wire:click="resetFormForNew" data-folder="next-create">{{ __('ledger.folder_v2.next_create_another') }}</button>
                        <button type="button" class="btn btn-sm btn-primary" wire:click="$set('justSaved', false)" data-folder="next-edit">{{ __('ledger.folder_v2.next_edit') }}</button>
                    @else
                        <button type="button" class="btn btn-sm btn-primary" wire:click="$set('justSaved', false)" data-folder="next-continue">{{ __('ledger.folder_v2.next_continue') }}</button>
                    @endif
                </div>
            </div>
        @endif

        <div class="grid gap-[var(--ll-form-gap)] p-[var(--ll-sec-pad)] text-sm {{ $modal ? 'min-h-0 flex-1 overflow-y-auto' : '' }}" data-ll-sec>
            <div class="relative pl-5" data-folder="field-title">
                <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('title') ? 'error' : 'done' }}" :data-state="($wire.title || '').trim() === '' ? 'todo' : 'done'"></span>
                <div class="flex items-center gap-2"><label class="font-medium" for="ff-t">{{ __('ledger.folder.form.label.title') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.folder_v2.required') }}</span></div>
                <input id="ff-t" data-autofocus class="input mt-1 w-full" wire:model="title" autocomplete="off" placeholder="{{ __('ledger.folder_v2.title_placeholder') }}">
                @error('title')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="relative pl-5" data-folder="field-parent">
                @if ($isCreating && \App\Models\Folder::count() === 0)
                    <p class="text-xs text-base-content/60">{{ __('ledger.folder_v2.first_root') }}</p>
                @else
                    <span class="ll-req-bar" aria-hidden="true" data-state="{{ $errors->has('parentId') ? 'error' : ($parentId ? 'done' : 'todo') }}"></span>
                    <div class="flex items-center gap-2"><label class="font-medium" for="ff-parent">{{ __('ledger.folder.form.label.parent_id') }}</label><span class="badge badge-error badge-outline badge-sm">{{ __('ledger.folder_v2.required') }}</span></div>
                    <select id="ff-parent" class="select mt-1 w-full" wire:model.live="parentId">
                        {{-- 「親なし」は、ルート自身を編集するときだけ選べる（旧の部品が候補に入れる）。ほかでは選ばせない --}}
                        @if ($isCreating)
                            <option value="">{{ __('ledger.folder_v2.parent_pick') }}</option>
                        @elseif ($availableParentFolders->contains(fn ($o) => $o['id'] === null))
                            <option value="">{{ __('ledger.folder_v2.parent_root') }}</option>
                        @endif
                        @foreach ($availableParentFolders as $option)
                            @continue($option['id'] === null)
                            <option value="{{ $option['id'] }}" @disabled($option['disabled'] ?? false)>{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    <span class="mt-1 block text-xs text-base-content/60">{{ __('ledger.folder_v2.parent_note') }}</span>
                @endif
                @error('parentId')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="grid gap-3 pl-5 sm:grid-cols-2">
                <label class="block font-medium" data-folder="field-level">{{ __('ledger.confidentiality.level.label') }}
                    <select class="select mt-1 w-full font-normal" wire:model.live="confidentialityLevel">
                        @foreach ($confidentialityLevelOptions as $option)
                            <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    @if ($confidentialityLevel === '' && is_string($inheritedLevelLabel))
                        <span class="mt-1 block text-xs font-normal text-base-content/60">{{ __('ledger.confidentiality.inherit.current', ['level' => $inheritedLevelLabel]) }}</span>
                    @endif
                </label>
                <div class="font-medium" x-data="llChoicesLayer('addScopeText')" @keydown.escape="onEscape($event)" @keydown.space="onSpace($event)" @keydown.enter="onEnter($event)" data-folder="field-scopes" role="group" aria-labelledby="ff-scope-label">
                    <span id="ff-scope-label">{{ __('ledger.confidentiality.scope.label') }}</span>
                    {{-- 選択欄は候補の並びを初期化のときに Alpine へ焼き込む。足した名前（P7）で候補が変わると、morph が内側を描き直して Alpine のデータが外れる。
                         描き直しから外す。選んだ値は @entangle で同期し、足した候補は llChoicesLayer が並びに加える --}}
                    <div wire:ignore>
                        <x-mary-choices-offline class="mt-1" wire:model="confidentialityScopes" :options="$confidentialityScopeOptions" multiple searchable
                                                placeholder="{{ __('ledger.confidentiality.scope.placeholder_free') }}" no-result-text="{{ __('ledger.confidentiality.scope.no_result_free') }}"/>
                    </div>
                    <span class="mt-1 block text-xs font-normal text-base-content/60" data-scope-free-hint>{{ __('ledger.confidentiality.scope.free_hint') }}</span>
                </div>
            </div>

            <section class="rounded-box border border-base-300 p-3 pl-5" data-folder="roles">
                <h4 class="font-bold">{{ __('ledger.folder_v2.roles_title') }}</h4>
                <p class="mt-0.5 text-xs text-base-content/60">{{ __('ledger.folder_v2.roles_note') }}</p>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div class="font-medium" x-data="llChoicesLayer" @keydown.escape="onEscape($event)" @keydown.space="onSpace($event)"><span id="ff-insp-label">{{ __('ledger.folder_v2.inspector') }}</span>
                        <x-mary-choices-offline class="mt-1" wire:model="selectedInspectorRoleIds" :options="$availableRoles" multiple searchable
                                                placeholder="{{ __('ledger.folder.form.placeholder.select_roles') }}" no-result-text="{{ __('messages.info.no_results_found') }}"/>
                        @error('selectedInspectorRoleIds')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror</div>
                    <div class="font-medium" x-data="llChoicesLayer" @keydown.escape="onEscape($event)" @keydown.space="onSpace($event)"><span id="ff-appr-label">{{ __('ledger.folder_v2.approver') }}</span>
                        <x-mary-choices-offline class="mt-1" wire:model="selectedApproverRoleIds" :options="$availableRoles" multiple searchable
                                                placeholder="{{ __('ledger.folder.form.placeholder.select_roles') }}" no-result-text="{{ __('messages.info.no_results_found') }}"/>
                        @error('selectedApproverRoleIds')<p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>@enderror</div>
                </div>
            </section>

            {{-- アクセスの概要は上位 6 件の要約。全件は一覧のチップのメニューと同じ「アクセスと権限」を重ねて見る（決定 2026-11-03、案 A）。変える操作は Filament の管理画面に任せ、道だけを出す（DF-G06、Q1） --}}
            <section class="rounded-box border border-base-300" data-folder="access">
                <div class="flex flex-wrap items-center gap-2 border-b border-base-300 p-2 pl-3">
                    <x-mary-icon name="o-shield-check" class="h-4 w-4"/><h4 class="font-bold">{{ __('ledger.folder_v2.access_title') }}</h4>
                    @unless ($isCreating)
                        <button type="button" class="btn btn-ghost btn-xs" wire:click="$set('showAccessModal', true)" data-folder="access-all">{{ __('ledger.folder_v2.access_all', ['count' => $access['total']]) }}</button>
                    @endunless
                    @if ($adminUrl)
                        <a href="{{ $adminUrl }}" class="btn btn-ghost btn-xs" data-folder="access-admin"><x-mary-icon name="o-arrow-top-right-on-square" class="h-3 w-3"/>{{ __('ledger.folder_v2.access_change') }}</a>
                    @endif
                </div>
                @if ($isCreating)
                    <p class="p-3 text-xs text-base-content/60">{{ __('ledger.folder_v2.access_after_create') }}</p>
                @else
                    <p class="px-3 pt-2 text-xs text-base-content/60">{{ __('ledger.folder_v2.access_note') }}</p>
                    @if ($access['rows']->isEmpty())
                        <p class="p-3 text-base-content/60">{{ __('ledger.folder_v2.access_empty') }}</p>
                    @else
                        <ul class="divide-y divide-base-300 p-1">
                            @foreach ($access['rows'] as $row)
                                <li class="flex flex-wrap items-center gap-2 px-2 py-1.5" wire:key="acc-{{ $loop->index }}">
                                    <span class="font-medium">{{ $row['name'] }}</span>
                                    <span class="text-base-content/70">{{ $row['labels'] }}</span>
                                    @if ($row['inherited'])<span class="badge badge-ghost badge-sm">{{ __('ledger.folder_v2.access_inherited') }}</span>@endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($access['more'] > 0)<p class="px-3 pb-2 text-xs text-base-content/60">{{ __('ledger.folder_v2.access_more', ['count' => $access['more']]) }}</p>@endif
                    @endif
                @endif
            </section>
        </div>
    @endif

    {{-- 保存バー（モック v13、R-E09）。左に「その他」の ⋯（フォルダーを削除。削除できないときは押せず、理由を中に出す）と「変更 N」、右は保存だけ。
         キャンセルは無い（閉じるのは見出しの × と Esc。変更があれば破棄の確認を通る）。狭い幅でも横に並べる。 --}}
    @unless ($formDisabled)
        <div class="flex flex-none flex-row flex-nowrap items-center gap-2 border-t border-base-300 p-3 [&>*]:whitespace-nowrap" data-folder="savebar">
            @if ($canDelete)
                <div class="relative" x-data="llMenuButton" @click.outside="hide(false)" @click="onItemClick($event)" data-folder="more">
                    <button type="button" x-ref="btn" class="btn btn-ghost btn-sm min-w-[var(--ll-hit)]" @click="toggle()" @keydown="onButtonKey($event)" :aria-expanded="open" aria-haspopup="menu"
                            aria-label="{{ __('ledger.folder_v2.more') }}" title="{{ __('ledger.folder_v2.more') }}" data-folder="more-btn"><x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5"/><span class="max-sm:hidden">{{ __('ledger.folder_v2.more_label') }}</span></button>
                    <ul class="menu absolute bottom-full left-0 z-50 mb-1 w-72 max-w-[80vw] rounded-box border border-base-300 bg-base-100 p-1 shadow" role="menu" x-ref="list" @keydown="onListKey($event)" x-show="open" x-cloak style="display: none">
                        <li role="none" @class(['menu-disabled' => $deleteBlock])>
                            <button type="button" role="menuitem" class="text-error" @disabled($deleteBlock) @if ($deleteBlock) aria-disabled="true" @else wire:click="confirmFolderDeletion" @endif data-folder="delete"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.folder_v2.delete_menu') }}</button>
                        </li>
                        @if ($deleteBlock)
                            <li class="whitespace-normal px-3 pb-1 text-xs text-base-content/60" role="none" data-folder="delete-blocked">{{ __($deleteBlock) }}</li>
                        @endif
                    </ul>
                </div>
            @endif
            <span class="ll-ind ll-ind-info" x-show="changed() > 0" x-cloak data-folder="changed"><x-mary-icon name="o-pencil" class="h-4 w-4"/>{{ __('ledger.folder_v2.changed_count') }} <span x-text="changed()"></span></span>
            <button type="submit" class="btn btn-primary ml-auto" data-gap-ok="主の操作は帯の右端" data-folder="submit" wire:loading.attr="disabled" wire:target="save">
                <span class="loading loading-spinner loading-xs" wire:loading wire:target="save"></span>
                <x-mary-icon name="{{ $isCreating ? 'o-plus' : 'o-pencil' }}" class="h-4 w-4" wire:loading.remove wire:target="save"/>{{ $isCreating ? __('ledger.folder_v2.submit_create') : __('ledger.folder_v2.submit_update') }}
            </button>
        </div>
    @endunless

    <x-v2.confirm id="ff-delete" open="$wire.confirmingFolderDeletion" close="$wire.confirmingFolderDeletion = false" title="{{ __('ledger.folder_v2.delete_confirm_title') }}" ignore-self class="backdrop-blur" data-folder="delete-dialog">
        <p>{{ __('ledger.folder_v2.delete_confirm_body', ['name' => $folder->title ?? '']) }}</p>
        <x-slot:actions>
            <button type="button" class="btn btn-ghost" @click="$wire.confirmingFolderDeletion = false" autofocus><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.folder_v2.delete_back') }}</button>
            <button type="button" class="btn btn-error" wire:click="deleteFolder" wire:loading.attr="disabled" wire:target="deleteFolder">
                <span class="loading loading-spinner loading-xs" wire:loading wire:target="deleteFolder"></span>
                <x-mary-icon name="o-trash" class="h-4 w-4" wire:loading.remove wire:target="deleteFolder"/>{{ __('ledger.folder_v2.delete_confirm') }}
            </button>
        </x-slot:actions>
    </x-v2.confirm>
    @include('livewire.partials.confidentiality-lowering-modal')
    @if ($modal)
        @include('livewire.partials.sheet-discard-dialog')
    @else
        {{-- 全画面では、変更があるまま一覧へ離れるとき（見出しの ×）に確認を出す。引き継いだ入力も変更に数える --}}
        @include('livewire.partials.sheet-discard-dialog', ['leaveUrl' => $listUrl])
    @endif
</form>

@unless ($isCreating)
    {{-- 全件。一覧のチップのメニューから開くのと同じ部品（common.permission-display）を、同じ見た目で重ねる。フォームの外に置く（入れ子の form を避ける）。
         native の <dialog>（showModal）なので、シートの枠に閉じ込められず中央に出て、Esc はこの面だけを閉じる。 --}}
    <x-mary-modal id="ff-access" without-trap-focus wire:ignore.self class="backdrop-blur" boxClass="w-full max-w-5xl p-4 sm:w-11/12 sm:p-6 max-sm:h-full max-sm:max-h-full max-sm:rounded-none sm:my-4" data-folder="access-dialog" data-m="アクセス: ダイアログ"
                  x-effect="$wire.showAccessModal ? ($el.open || $el.showModal()) : ($el.open && $el.close())" @close="$wire.showAccessModal = false">
        <div class="mb-4 flex items-center gap-2 border-b border-base-300 pb-3 pr-8" data-m="アクセス: ダイアログの見出し">
            <x-mary-icon name="o-shield-check" class="w-5 h-5 shrink-0" />
            <h2 class="min-w-0 grow truncate text-lg font-semibold" data-gap-ok="閉じるは見出しの右端">{{ ($folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title).' '.__('ledger.access_and_permissions.title') }}</h2>
        </div>
        {{-- 開いてから中身が届くまでの待ち表示。$set の往復と、中身の描画の間だけ出る。 --}}
        <div wire:loading.flex wire:target="showAccessModal" class="items-center gap-2 py-6 text-sm text-base-content/60" role="status" data-folder="access-loading">
            <span class="loading loading-spinner loading-sm" aria-hidden="true"></span>{{ __('ledger.folder_v2.access_loading') }}
        </div>
        {{-- この面は幅が狭い（1024px で約 900px）ので、統計のカードを 2 列で折り返し、横スクロールで切れないようにする。一覧のチップから開く側は変えない。 --}}
        <div class="[&_.stats]:!grid [&_.stats]:!grid-flow-row [&_.stats]:!grid-cols-2 [&_.stats]:overflow-visible xl:[&_.stats]:!grid-cols-4">
        @if ($showAccessModal)
            @livewire('common.v2.permission-display', ['resourceId' => $folder->id, 'resourceType' => 'Folder', 'surface' => 'sheet'], key('folder-access-'.$folder->id))
        @endif
        </div>
    </x-mary-modal>
@endunless
</div>
