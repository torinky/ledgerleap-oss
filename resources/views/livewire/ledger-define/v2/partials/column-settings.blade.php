{{-- 定義の編集 v2 の右の列の「列の種類ごとの設定」（#542 X9、モック v13 の入力の補助・選択肢・数値・日付・採番・入力者名・電話・添付の制約・参考画像）。
     定義の編集の部品（define-edit）の中で、列ごとに 1 回ずつ描く。種類は画面（Alpine）が $wire.columns を読んで出し分ける。
     入れ物は、種類に固有の設定が options、例示文と選択肢が列の直下（設計 内部の設計メモ §3）。 --}}
@props(['columnId', 'column'])

@php
    $t = "\$wire.columns[{$columnId}]?.type";
    $err = fn (string $key) => $errors->first("columns.{$columnId}.{$key}");
    $accept = $column['options']['accept'] ?? '';
    $file = $column['file'] ?? [];
    $pending = $columnUploadedFile[$columnId] ?? null;
    $hasRef = ! empty($file['path']) || ! empty($file['pending']);
    $isPdf = strtolower(pathinfo((string) ($file['pending'] ?? $file['path'] ?? ''), PATHINFO_EXTENSION)) === 'pdf';
@endphp

<section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="assist" x-show="['text', 'textarea', 'number', 'phone'].includes({{ $t }})" x-cloak>
    <h4 class="font-bold">{{ __('ledger.define_v2.settings.assist_title') }}</h4>
    <label class="block pl-5 font-medium" data-define="field-placeholder">{{ __('ledger.define_v2.settings.placeholder') }}
        <input class="input mt-1 w-full font-normal" maxlength="255" placeholder="{{ __('ledger.define_v2.settings.placeholder_example') }}" wire:model.live.blur="columns.{{ $columnId }}.placeholder">
        <span class="mt-1 block text-xs font-normal text-base-content/60">{{ __('ledger.define_v2.settings.placeholder_hint') }}</span>
        @if ($err('placeholder'))<span class="mt-1 block text-xs font-normal text-error">{{ $err('placeholder') }}</span>@endif
    </label>
</section>

{{-- 選択肢（DF-D13）。一覧はサーバが描く（追加、並べ替えは往復）。表示名を直しても記録の値は保存時に書き換わる（#566）。 --}}
<section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="choices" x-show="['select', 'chk'].includes({{ $t }})" x-cloak>
    <h4 class="flex flex-wrap items-baseline gap-x-2 font-bold">{{ __('ledger.define_v2.settings.choices_title') }}<span class="text-xs font-normal text-base-content/60">{{ __('ledger.define_v2.settings.choices_reorder') }}</span></h4>
    @php($choices = array_values($column['choices'] ?? []))
    <div class="grid grid-cols-[minmax(0,8rem)_minmax(0,1fr)_3.5rem_auto] items-center gap-1 px-1 text-xs text-base-content/60 max-sm:hidden">
        <span>{{ __('ledger.define_v2.settings.choice_label') }}</span><span>{{ __('ledger.define_v2.settings.choice_description') }}</span><span>{{ __('ledger.define_v2.settings.choice_retired') }}</span><span class="w-[calc(3*var(--ll-hit))]"></span>
    </div>
    @forelse ($choices as $i => $choice)
        <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_auto] items-center gap-1 border-b border-base-200 py-1 sm:grid-cols-[minmax(0,8rem)_minmax(0,1fr)_3.5rem_auto] {{ ! empty($choice['retired']) ? 'opacity-60' : '' }}"
             wire:key="choice-{{ $columnId }}-{{ $choice['id'] !== '' ? $choice['id'] : 'new'.$i }}" data-define="choice-row">
            {{-- 並びは画面の見た目の順（表示名、説明、廃止、操作）と同じ。Tab の順を合わせるため order で入れ替えない。 --}}
            <input class="input input-sm w-full max-sm:col-start-1 max-sm:row-start-1" maxlength="255" aria-label="{{ __('ledger.define_v2.settings.choice_label') }}" wire:model.live.blur="columns.{{ $columnId }}.choices.{{ $i }}.label" data-define="choice-label">
            <input class="input input-sm w-full max-sm:col-span-3 max-sm:row-start-2" maxlength="255" placeholder="{{ __('ledger.define_v2.settings.choice_description_placeholder') }}" aria-label="{{ __('ledger.define_v2.settings.choice_description') }}" wire:model.live.blur="columns.{{ $columnId }}.choices.{{ $i }}.description" data-define="choice-description">
            <label class="grid min-h-[var(--ll-hit)] cursor-pointer place-items-center max-sm:col-start-2 max-sm:row-start-1">
                <input type="checkbox" class="toggle toggle-xs" aria-label="{{ __('ledger.define_v2.settings.choice_retired_aria', ['name' => $choice['label']]) }}" wire:model.live="columns.{{ $columnId }}.choices.{{ $i }}.retired" data-define="choice-retired">
            </label>
            <span class="inline-flex justify-end sm:w-[calc(3*var(--ll-hit))] max-sm:col-start-3 max-sm:row-start-1">
                <button type="button" class="btn btn-ghost btn-xs btn-square min-h-[var(--ll-hit)] min-w-[var(--ll-hit)]" aria-label="{{ __('ledger.define_v2.settings.choice_up') }}" @disabled($i === 0) wire:click="moveChoice({{ $columnId }}, {{ $i }}, -1)"><x-mary-icon name="o-chevron-up" class="h-4 w-4"/></button>
                <button type="button" class="btn btn-ghost btn-xs btn-square min-h-[var(--ll-hit)] min-w-[var(--ll-hit)]" aria-label="{{ __('ledger.define_v2.settings.choice_down') }}" @disabled($i === count($choices) - 1) wire:click="moveChoice({{ $columnId }}, {{ $i }}, 1)"><x-mary-icon name="o-chevron-down" class="h-4 w-4"/></button>
                @if (($choice['id'] ?? '') === '')
                    <button type="button" class="btn btn-ghost btn-xs btn-square min-h-[var(--ll-hit)] min-w-[var(--ll-hit)]" aria-label="{{ __('ledger.define_v2.settings.choice_remove') }}" wire:click="removeChoice({{ $columnId }}, {{ $i }})"><x-mary-icon name="o-x-mark" class="h-4 w-4"/></button>
                @endif
            </span>
            @if ($err("choices.{$i}.label"))<p class="col-span-full text-xs text-error">{{ $err("choices.{$i}.label") }}</p>@endif
        </div>
    @empty
        <p class="py-2 text-sm text-base-content/60">{{ __('ledger.define_v2.settings.choices_empty') }}</p>
    @endforelse
    <p class="mt-1 text-xs text-base-content/60">{{ __('ledger.define_v2.settings.choices_note') }}</p>
    <div class="mt-2 flex flex-wrap gap-1">
        <button type="button" class="btn btn-ghost btn-sm min-h-[var(--ll-hit)]" wire:click="addChoice({{ $columnId }})" data-define="choice-add"><x-mary-icon name="o-plus" class="h-4 w-4"/>{{ __('ledger.define_v2.settings.choice_add') }}</button>
        <button type="button" class="btn btn-ghost btn-sm min-h-[var(--ll-hit)]" @click="const t = window.prompt(@js(__('ledger.define_v2.settings.choice_paste_prompt'))); if (t) $wire.pasteChoices({{ $columnId }}, t)"><x-mary-icon name="o-clipboard-document-list" class="h-4 w-4"/>{{ __('ledger.define_v2.settings.choice_paste') }}</button>
    </div>
</section>

{{-- 数値（DF-D12）。最小値、最大値、刻み幅は必須で、検査は継承元（ModifyColumn::rules）。 --}}
<template x-if="{{ $t }} === 'number'">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="number-settings">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.number_title') }}</h4>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ([['min', 'ledger.column.number.min', 'ledger.column.number.min_placeholder', true], ['max', 'ledger.column.number.max', 'ledger.column.number.max_placeholder', true], ['step', 'ledger.column.number.step', 'ledger.column.number.step_placeholder', true], ['unit', 'ledger.column.number.unit', 'ledger.column.number.unit_placeholder', false]] as [$key, $label, $ph, $req])
                <label class="block {{ $req ? 'relative pl-5' : 'pl-5' }} font-medium">{{ __($label) }}
                    <input @if ($key !== 'unit') type="number" step="any" @endif class="input mt-1 w-full font-normal {{ $err("options.{$key}") ? 'input-error' : '' }}" placeholder="{{ __($ph) }}" wire:model.live.blur="columns.{{ $columnId }}.options.{{ $key }}" data-define="number-{{ $key }}">
                    @if ($err("options.{$key}"))<span class="mt-1 block text-xs font-normal text-error">{{ $err("options.{$key}") }}</span>@endif
                </label>
            @endforeach
        </div>
    </section>
</template>

{{-- 日付と日時（DF-D12） --}}
<template x-if="['YMD', 'YMDHM'].includes({{ $t }})">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="date-settings">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.date_title') }}</h4>
        <label class="block pl-5 font-medium">{{ __('ledger.column.date.default_offset') }}
            <input class="input mt-1 w-full font-normal {{ $err('options.default_offset') ? 'input-error' : '' }}" placeholder="{{ __('ledger.column.date.default_offset_hint') }}" wire:model.live.blur="columns.{{ $columnId }}.options.default_offset" data-define="date-offset">
            @if ($err('options.default_offset'))<span class="mt-1 block text-xs font-normal text-error">{{ $err('options.default_offset') }}</span>@endif
        </label>
        <div class="mt-1 flex flex-wrap gap-1 pl-5">
            @foreach (__('ledger.define_v2.settings.date_chips') as $offset => $chip)
                <button type="button" class="btn btn-xs min-h-[var(--ll-hit)] sm:min-h-0" @click="$wire.set('columns.{{ $columnId }}.options.default_offset', '{{ $offset }}', false)">{{ $offset }} {{ $chip }}</button>
            @endforeach
            <button type="button" class="btn btn-ghost btn-xs min-h-[var(--ll-hit)] sm:min-h-0" @click="$wire.set('columns.{{ $columnId }}.options.default_offset', '', false)"><x-mary-icon name="o-backspace" class="h-3 w-3"/>{{ __('ledger.define_v2.settings.date_chip_clear') }}</button>
        </div>
        <p class="mt-1 pl-5 text-xs text-warning"><x-mary-icon name="o-information-circle" class="mr-1 inline h-3 w-3"/>{{ __('ledger.column.date.default_offset_combined_hint') }}</p>
        <label class="mt-2 flex min-h-[var(--ll-hit)] items-center gap-2 pl-5"><input type="checkbox" class="checkbox checkbox-sm" wire:model.live="columns.{{ $columnId }}.options.overwrite_existing">{{ __('ledger.column.date.overwrite_existing') }}<span class="text-xs text-base-content/60">（{{ __('ledger.column.date.overwrite_existing_hint') }}）</span></label>
    </section>
</template>

{{-- 自動採番（DF-D12） --}}
<template x-if="{{ $t }} === 'auto_number'">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="auto-number-settings"
             x-data="{ get o() { return $wire.columns[{{ $columnId }}]?.options ?? {}; }, get example() { const d = Math.max(1, parseInt(this.o.digits) || 1); return (this.o.prefix ?? '') + '1'.padStart(d, '0') + (this.o.revision ?? ''); } }">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.auto_number_title') }}</h4>
        <div class="grid gap-3 sm:grid-cols-3">
            <label class="block pl-5 font-medium">{{ __('ledger.column.auto_number.prefix') }}
                <input class="input mt-1 w-full font-normal" wire:model.live.blur="columns.{{ $columnId }}.options.prefix" data-define="auto-number-prefix">
                <span class="text-xs font-normal text-base-content/60">{{ __('ledger.column.auto_number.prefix_hint') }}</span>
            </label>
            <label class="block pl-5 font-medium">{{ __('ledger.column.auto_number.digits') }}
                <input type="number" min="1" class="input mt-1 w-full font-normal {{ $err('options.digits') ? 'input-error' : '' }}" wire:model.live.blur="columns.{{ $columnId }}.options.digits" data-define="auto-number-digits">
                <span class="text-xs font-normal text-base-content/60">{{ __('ledger.column.auto_number.digits_hint') }}</span>
                @if ($err('options.digits'))<span class="block text-xs font-normal text-error">{{ $err('options.digits') }}</span>@endif
            </label>
            <label class="block pl-5 font-medium">{{ __('ledger.column.auto_number.revision') }}
                <input class="input mt-1 w-full font-normal" wire:model.live.blur="columns.{{ $columnId }}.options.revision" data-define="auto-number-revision">
                <span class="text-xs font-normal text-base-content/60">{{ __('ledger.column.auto_number.revision_hint') }}</span>
            </label>
        </div>
        <p class="mt-1 pl-5 text-xs text-base-content/60">{{ __('ledger.define_v2.settings.auto_number_example') }}: <span class="font-mono" x-text="example"></span></p>
    </section>
</template>

{{-- 入力者名（DF-D12） --}}
<template x-if="{{ $t }} === 'user_name'">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="user-name-settings">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.user_name_title') }}</h4>
        <div class="grid gap-3 pl-5 sm:grid-cols-3">
            @foreach ([
                ['format', 'ledger.column.user_name.format', ['full_name' => 'ledger.column.user_name.format_full_name', 'family_name_only' => 'ledger.column.user_name.format_family_name_only']],
                ['organization_prefix', 'ledger.column.user_name.organization_prefix', ['none' => 'ledger.column.user_name.organization_prefix_none', 'bottom_only' => 'ledger.column.user_name.organization_prefix_bottom_only', 'bottom_3_levels' => 'ledger.column.user_name.organization_prefix_bottom_3_levels']],
                ['edit_mode', 'ledger.column.user_name.edit_mode', ['overwrite' => 'ledger.column.user_name.edit_mode_overwrite', 'append' => 'ledger.column.user_name.edit_mode_append']],
            ] as [$key, $label, $choicesMap])
                <label class="font-medium">{{ __($label) }}
                    <select class="select mt-1 w-full font-normal" wire:model.live="columns.{{ $columnId }}.options.{{ $key }}">
                        @foreach ($choicesMap as $value => $text)<option value="{{ $value }}">{{ __($text) }}</option>@endforeach
                    </select>
                </label>
            @endforeach
        </div>
    </section>
</template>

{{-- 電話番号（DF-D12） --}}
<template x-if="{{ $t }} === 'phone'">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="phone-settings">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.phone_title') }}</h4>
        <div class="space-y-1 pl-5">
            @foreach ([
                'allow_extension' => [__('ledger.column.phone.allow_extension'), __('ledger.column.phone.allow_extension_hint')],
                'normalize' => [__('ledger.column.phone.normalize'), __('ledger.column.phone.normalize_hint')],
            ] as $key => [$phoneLabel, $phoneHint])
                <label class="flex min-h-[var(--ll-hit)] flex-wrap items-center gap-x-2"><input type="checkbox" class="checkbox checkbox-sm" wire:model.live="columns.{{ $columnId }}.options.{{ $key }}">{{ $phoneLabel }}<span class="text-xs text-base-content/60">{{ $phoneHint }}</span></label>
            @endforeach
        </div>
    </section>
</template>

{{-- 添付の制約（DF-D16）。入力画面には、ここで決めた形式と大きさと件数が文で出る（FilesType::constraintText）。 --}}
<template x-if="{{ $t }} === 'files'">
    <section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="files-settings"
             x-data="{ get o() { return $wire.columns[{{ $columnId }}]?.options ?? {}; }, get text() {
                const parts = []; const lim = [];
                if (this.o.accept === 'image') parts.push(@js(__('ledger.form_v2.files.limit_accept_image'))); else if (this.o.accept === 'pdf') parts.push(@js(__('ledger.form_v2.files.limit_accept_pdf')));
                if (parseInt(this.o.max_size_mb) >= 1) lim.push(@js(__('ledger.form_v2.files.limit_size')).replace(':size', parseInt(this.o.max_size_mb)));
                if (parseInt(this.o.max_files) >= 1) lim.push(@js(__('ledger.form_v2.files.limit_count')).replace(':count', parseInt(this.o.max_files)));
                if (lim.length) parts.push(lim.join('、'));
                return parts.join('。'); } }">
        <h4 class="font-bold">{{ __('ledger.define_v2.settings.files_title') }}</h4>
        <div class="grid gap-3 pl-5 sm:grid-cols-3">
            <label class="font-medium">{{ __('ledger.define_v2.settings.files_accept') }}
                <select class="select mt-1 w-full font-normal" wire:model.live="columns.{{ $columnId }}.options.accept" data-define="files-accept">
                    <option value="">{{ __('ledger.define_v2.settings.files_accept_any') }}</option>
                    <option value="image">{{ __('ledger.form_v2.files.limit_accept_image') }}</option>
                    <option value="pdf">{{ __('ledger.form_v2.files.limit_accept_pdf') }}</option>
                </select>
            </label>
            <label class="font-medium">{{ __('ledger.define_v2.settings.files_max_size') }}
                <input type="number" min="1" class="input mt-1 w-full font-normal {{ $err('options.max_size_mb') ? 'input-error' : '' }}" placeholder="{{ __('ledger.define_v2.settings.files_max_size_placeholder') }}" wire:model.live.blur="columns.{{ $columnId }}.options.max_size_mb" data-define="files-max-size">
                @if ($err('options.max_size_mb'))<span class="mt-1 block text-xs font-normal text-error">{{ $err('options.max_size_mb') }}</span>@endif
            </label>
            <label class="font-medium">{{ __('ledger.define_v2.settings.files_max_files') }}
                <input type="number" min="1" class="input mt-1 w-full font-normal {{ $err('options.max_files') ? 'input-error' : '' }}" placeholder="{{ __('ledger.define_v2.settings.files_max_files_placeholder') }}" wire:model.live.blur="columns.{{ $columnId }}.options.max_files" data-define="files-max-files">
                @if ($err('options.max_files'))<span class="mt-1 block text-xs font-normal text-error">{{ $err('options.max_files') }}</span>@endif
            </label>
        </div>
        <p class="mt-1 pl-5 text-xs text-base-content/60"><span x-text="text || @js(__('ledger.define_v2.settings.files_preview_none'))" data-define="files-preview"></span></p>
    </section>
</template>

{{-- 参考画像（DF-D14、D15）。差し替えと外すのは保存で確定する。配信はテナントの内側（ReferenceImageAccessTest）。
     アップロードは Livewire の一時ファイルへ送り、進み具合は livewire-upload-* で出す。選んだ画像は、送り終わる前から手元の URL で見せる。
     選んだ直後からタイトルとヒントの欄が出る（file.pending の印。DefineEdit::updatedColumnUploadedFile）。 --}}
<section class="ll-sec-body rounded-box border border-base-300 bg-base-100" data-define="reference"
         x-data="{ up: false, pct: 0, drag: false, prev: null,
                   pick(files) { const f = files && files[0]; if (!f) { return; } if (this.prev) { URL.revokeObjectURL(this.prev); } this.prev = f.type.startsWith('image/') ? URL.createObjectURL(f) : null; },
                   drop(ev) { this.drag = false; const input = this.$refs.pick; input.files = ev.dataTransfer.files; this.pick(input.files); input.dispatchEvent(new Event('change', { bubbles: true })); } }"
         x-on:livewire-upload-start="up = true; pct = 0" x-on:livewire-upload-progress="pct = $event.detail.progress" x-on:livewire-upload-finish="up = false" x-on:livewire-upload-error="up = false; prev = null" x-on:livewire-upload-cancel="up = false; prev = null">
    <h4 class="font-bold">{{ __('ledger.define_v2.settings.reference_title') }}</h4>
    <div class="space-y-2 pl-5">
        @if ($hasRef)
            <div class="flex flex-wrap gap-3">
                @if (! empty($file['pending']))
                    <span class="shrink-0" data-define="reference-thumb">
                        <img x-show="prev" :src="prev" alt="{{ $file['pending'] }}" class="max-h-24 max-w-[8rem] rounded" x-cloak>
                        <span x-show="!prev" class="grid h-24 w-32 place-items-center rounded bg-base-200 text-xs text-base-content/60" x-cloak><x-mary-icon name="o-document" class="h-6 w-6"/><span class="max-w-full truncate px-1">{{ $file['pending'] }}</span></span>
                    </span>
                @else
                    <a href="{{ $file['url'] ?? '#' }}" target="_blank" class="shrink-0" data-define="reference-thumb">
                        @if (! empty($file['thumbnail_url']))
                            <img src="{{ $file['thumbnail_url'] }}" alt="{{ $file['name'] ?? '' }}" class="max-h-24 max-w-[8rem] rounded">
                        @else
                            <span class="grid h-24 w-32 place-items-center rounded bg-base-200 text-xs text-base-content/60"><x-mary-icon name="o-document" class="h-6 w-6"/>{{ $file['name'] ?? '' }}</span>
                        @endif
                    </a>
                @endif
                <div class="min-w-0 flex-1 space-y-2">
                    @if (empty($file['pending']) && $isPdf && ($file['pages'] ?? 0) > 0)<span class="badge badge-outline badge-sm">{{ __('ledger.column.reference_file_pages', ['count' => $file['pages']]) }}</span>@endif
                    <label class="block text-xs font-medium">{{ __('ledger.column.reference_file_title') }}
                        <input class="input input-sm mt-0.5 w-full font-normal" maxlength="100" wire:model.live.blur="columns.{{ $columnId }}.file.title" data-define="reference-title">
                    </label>
                    <label class="block text-xs font-medium">{{ __('ledger.column.reference_file_note') }}
                        <input class="input input-sm mt-0.5 w-full font-normal" maxlength="1000" wire:model.live.blur="columns.{{ $columnId }}.file.note" data-define="reference-note">
                    </label>
                </div>
            </div>
        @endif
        @if (! empty($file['pending']))
            <p class="text-xs text-info" role="status" data-define="reference-pending">{{ __('ledger.define_v2.settings.reference_pending', ['name' => $file['pending']]) }}</p>
        @endif

        {{-- 落とす枠。選ぶ、落とす、どちらでも送る。送っているあいだは進み具合を出す。 --}}
        <label class="relative flex min-h-[var(--ll-hit)] cursor-pointer flex-wrap items-center gap-2 rounded-box border border-dashed px-3 py-2 focus-within:outline focus-within:outline-2 focus-within:outline-primary text-sm transition-colors" :class="drag ? 'border-primary bg-primary/10' : 'border-base-300 bg-base-200/40 hover:bg-base-200'"
               @dragover.prevent="drag = true" @dragleave="drag = false" @drop.prevent="drop($event)" data-define="reference-drop">
            <x-mary-icon name="o-cloud-arrow-up" class="h-5 w-5 shrink-0 text-base-content/60"/>
            <span class="min-w-0 flex-1">{{ $hasRef ? __('ledger.define_v2.settings.reference_drop_replace') : __('ledger.define_v2.settings.reference_drop') }}</span>
            <span class="btn btn-outline btn-xs">{{ __('ledger.define_v2.settings.reference_pick') }}</span>
            <input type="file" class="sr-only left-0 top-0" x-ref="pick" accept=".png,.jpg,.jpeg,.pdf" @change="pick($event.target.files)" wire:model="columnUploadedFile.{{ $columnId }}" data-define="reference-input">
        </label>
        <div x-show="up" x-cloak class="flex items-center gap-2 text-xs" role="status" data-define="reference-progress">
            <span class="loading loading-spinner loading-xs"></span>
            <progress class="progress progress-info min-w-0 flex-1" :value="pct" max="100"></progress>
            <span class="tabular-nums" x-text="pct + '%'"></span>
        </div>
        <div wire:loading wire:target="columnUploadedFile.{{ $columnId }}" class="text-xs text-base-content/60" x-show="!up"><span class="loading loading-spinner loading-xs"></span> {{ __('ledger.define_v2.settings.reference_loading') }}</div>
        @if ($hasRef || $pending)
            <button type="button" class="btn btn-ghost btn-xs min-h-[var(--ll-hit)] text-error sm:min-h-0" wire:click="clearReference({{ $columnId }})" @click="prev = null" data-define="reference-remove"><x-mary-icon name="o-trash" class="h-3 w-3"/>{{ __('ledger.define_v2.settings.reference_remove') }}</button>
        @endif
        <p class="text-xs text-base-content/60">{{ __('ledger.define_v2.settings.reference_hint') }}</p>
        @error("columnUploadedFile.{$columnId}")<p class="text-xs text-error" role="alert">{{ $message }}</p>@enderror
        @if ($err('file.title'))<p class="text-xs text-error">{{ $err('file.title') }}</p>@endif
    </div>
</section>
