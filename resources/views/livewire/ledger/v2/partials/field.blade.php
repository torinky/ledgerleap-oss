{{-- 新しいフォームの 1 項目（F5、計画 §5.3）。ラベル行（印、名前、必須、状態の語）と入力部品と、ヒントかエラー文。
     項目は常に不透明にする。状態は色だけでなく、記号と語でも示す。
     入力済みと変更ありは $wire.content から Alpine で数える。往復を省いた更新でも語が追いつくため（F3 §8.1）。
     Alpine の式には列の ID（行ごとに不変）だけを埋め、状態は埋めない（blade-alpine の「サーバー側の値を式へ焼き込まない」）。
     受け取る変数: $column, $cid, $err, $mode, $prefilled。 --}}
@php
    $type = $column->type;
    $required = (bool) $column->required;
    $hasOwnLabel = false;
    // 承認済みは編集できない（negative-boundaries P1 UC1、P2 UC1）。入力部品の入れ物を inert にして、
    // 入力、フォーカス、添付を外す操作を止める。モックの `x-effect="$el.inert=locked"` と同じ（#527 の B2）。
    $locked = (bool) ($ledgerRecord?->isLocked() ?? false);
    // 参考画像を持つ列だけ、項目名の横にサムネイルを出す（F7）。画像の無い項目には何も出さない。
    $ref = collect($referenceItems ?? [])->firstWhere('columnId', (int) $cid);
    // 例示文は、定義で決めた列だけに出す（#565）。無い列は何も出さない（列名は項目名と重なるので出さない）。
    $placeholder = $column->placeholderText();
@endphp
<div id="field-content-{{ $cid }}" wire:key="ll-field-{{ $cid }}" data-ll-field="{{ $cid }}" data-ll-type="{{ $type }}"
     @if ($required) data-ll-required @endif
     @class(['relative', 'pl-5'])
     @focusin="focusCol = {{ $cid }}; refPick({{ $cid }})" @click="refPick({{ $cid }})">
    {{-- 必須の印の縦棒（#526 F5 の決定。必須の項目だけに出す。任意の項目には出さない）。
         棒は左の余白（pl-5。棒と項目の間に空きを置く）の中に絶対位置で置く。棒の有無と太さ（4px と 6px）で、項目名と入力欄の開始位置はずれない。状態は色だけでなく、形と太さでも分ける。
         必須の未入力は橙の実線、入力済みは青緑の実線、エラーは太い朱の実線。エラーの文は項目の下に出る。
         状態は $wire.validationErrors を読む（サーバの値を式へ焼き込むと、morph のあとに更新されない）。 --}}
    @if ($required)
        <span class="ll-req-bar" data-ll-req-bar data-ll-req-id="{{ $cid }}"
              x-bind:data-state="$wire.validationErrors?.['content.{{ $cid }}'] ? 'error' : (filled({{ $cid }}) ? 'done' : 'todo')" aria-hidden="true"></span>
        <span class="sr-only" x-text="filled({{ $cid }}) ? '{{ __('ledger.form_v2.mark_required_done') }}' : '{{ __('ledger.form_v2.mark_required_todo') }}'"></span>
    @endif
    @unless ($hasOwnLabel)
        <div class="ll-field-label-row flex flex-wrap items-center gap-x-2 gap-y-1" data-ll-field-label>
            <span class="inline-flex min-w-0 items-start gap-1.5">
                <label class="ll-form-field-label min-w-0 break-words font-medium" for="ll-in-{{ $cid }}">{{ $column->name }}</label>
            </span>
            @if ($required)
                <span class="badge badge-error badge-outline badge-sm">{{ __('ledger.form_v2.required') }}</span>
            @endif
            <span class="inline-flex items-center gap-1 text-xs font-medium text-info" x-show="changed({{ $cid }})" x-cloak data-ll-chip="changed">
                <x-mary-icon name="o-pencil" class="h-4 w-4" />{{ __('ledger.form_v2.chip_changed') }}
            </span>
            @if ($prefilled)
                <span class="inline-flex items-center gap-1 text-xs text-secondary" data-ll-chip="prefilled">
                    <x-mary-icon name="o-qr-code" class="h-4 w-4" />{{ __('ledger.form_v2.chip_prefilled') }}
                </span>
            @endif
            @if ($ref)
                @php
                    $refKind = $ref['kind'] === 'image'
                        ? __('ledger.form_v2.reference_kind_image')
                        : __('ledger.form_v2.reference_kind_pdf', ['pages' => count($ref['pageUrls'])]);
                @endphp
                @if ($ref['kind'] === 'pdf-pending')
                    <span class="relative block h-14 w-[6.25rem] flex-none overflow-hidden rounded-lg border border-base-300 bg-base-200" data-ll-ref-thumb="{{ $cid }}" data-ll-ref-kind="pdf-pending">
                        <img src="{{ $ref['thumbUrl'] }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        <span class="absolute inset-0 grid place-items-center bg-base-100/80 px-1 text-center text-[0.65rem] font-bold leading-tight">{{ __('ledger.form_v2.reference_pending') }}</span>
                    </span>
                @else
                    <button type="button" class="ll-tap-secondary relative block h-14 w-[6.25rem] flex-none cursor-zoom-in overflow-hidden rounded-lg border border-base-300 bg-base-200 p-0"
                            :class="refShown === {{ $cid }} && 'border-primary ring-2 ring-primary/30'"
                            @click="refOpen({{ $cid }}, $el)"
                            aria-label="{{ __('ledger.form_v2.reference_open', ['name' => $ref['title']]) }}" data-ll-ref-thumb="{{ $cid }}" data-ll-ref-kind="{{ $ref['kind'] }}">
                        <img src="{{ $ref['thumbUrl'] }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        <span class="absolute bottom-0 left-0 rounded-tr bg-neutral px-1 py-0.5 text-[0.65rem] leading-none text-neutral-content">{{ $refKind }}</span>
                        <span class="absolute bottom-1 right-1 grid h-5 w-5 place-items-center rounded-full bg-neutral/80 text-neutral-content" aria-hidden="true">
                            <x-mary-icon name="o-magnifying-glass-plus" class="h-3.5 w-3.5" />
                        </span>
                    </button>
                @endif
            @endif
        </div>
    @endunless

    <div class="contents min-w-0" @if ($locked) inert aria-disabled="true" @endif data-ll-field-body>
    @switch ($type)
        @case ('files')
            {{-- 添付の一覧は FilePond の外に描く（files.blade.php、モック v1.4）。添付待ち（取り込み）は、その下の別枠。 --}}
            @include('livewire.ledger.v2.partials.files')
            @include('livewire.ledger.v2.partials.files-pending', ['pendingAttachments' => ($pendingAttachmentsByColumn ?? [])[$cid] ?? []])
            @break

        @case ('textarea')
            {{-- エラーの文は下の p が出す。mary-markdown の既定の文と 2 つ出ないよう omit-error。 --}}
            <x-mary-markdown wire:model="content.{{ $cid }}" omit-error :config="[
                'imageTexts' => __('ledger.form_v2.markdown_image_texts'),
                'errorMessages' => __('ledger.form_v2.markdown_error_messages'),
                'placeholder' => $placeholder,
                'minHeight' => '140px',
            ]" />
            {{-- mary-markdown は設定の JSON の末尾の {} を削るので、入れ子の配列（imageTexts）は末尾に置かない。 --}}
            @break

        @case ('YMD')
        @case ('YMDHM')
            @php $withTime = $type === 'YMDHM'; @endphp
            {{-- 日付は PC でも幅の狭い端末でも flatpickr（日本語、PC は 3 か月）。月数は開く直前にフォームの container 幅で決める（600px 以上で 3 か月。#531 F9 S2）。 --}}
            <div class="join w-full" wire:ignore.self
                 x-data="{ fp: null }"
                 x-init="if (window.flatpickr && window.llInitDatePicker) { fp = window.llInitDatePicker(window.flatpickr, $refs.i, { withTime: {{ $withTime ? 'true' : 'false' }}, closeLabel: @js(__('ledger.form_v2.date_close')), closeIcon: @js(svg('heroicon-o-x-mark', 'h-5 w-5')->toHtml()) }) }"
                 x-on:remove="fp && fp.destroy()">
                <input id="ll-in-{{ $cid }}" x-ref="i" type="text" autocomplete="off"
                       class="input join-item w-full ll-tap-secondary {{ $err ? 'input-error' : '' }}"
                       aria-required="{{ $required ? 'true' : 'false' }}" aria-invalid="{{ $err ? 'true' : 'false' }}"
                       {{ $this->wireModelFor('select') }}="content.{{ $cid }}">
                <button type="button" class="btn join-item ll-tap-secondary" @click="fp && fp.open()" aria-label="{{ $column->name }}">
                    <x-mary-icon name="o-calendar-days" class="h-5 w-5" />
                </button>
            </div>
            @break

        @case ('select')
        @case ('chk')
            @include('livewire.ledger.v2.partials.choice', ['multi' => $type === 'chk'])
            @break

        @case ('number')
            @php
                $inputType = $column->getInputType();
                $unit = $inputType->unit ?? '';
            @endphp
            <div class="join w-full">
                <input id="ll-in-{{ $cid }}" type="text" inputmode="decimal"
                       class="input join-item w-full text-right ll-tap-secondary {{ $err ? 'input-error' : '' }}"
                       @if ($placeholder !== '') placeholder="{{ $placeholder }}" @endif
                       aria-required="{{ $required ? 'true' : 'false' }}" aria-invalid="{{ $err ? 'true' : 'false' }}"
                       {{ $this->wireModelFor('input') }}="content.{{ $cid }}">
                @if ($unit !== '')
                    <span class="btn btn-ghost join-item pointer-events-none border-base-300">{{ $unit }}</span>
                @endif
            </div>
            @break

        @default
            {{-- text、phone、user_name、auto_number。消去ボタンは、マウスのある環境だけに出す（手袋の誤タップを増やさない）。 --}}
            <div class="relative">
                <input id="ll-in-{{ $cid }}" class="input w-full ll-tap-secondary {{ $err ? 'input-error' : '' }} {{ $type === 'auto_number' ? '' : 'pr-10' }}"
                       type="{{ $type === 'phone' ? 'tel' : 'text' }}"
                       @if ($type === 'phone') inputmode="tel" @endif
                       @if ($type === 'auto_number') readonly @endif
                       @if ($placeholder !== '' && $type !== 'auto_number') placeholder="{{ $placeholder }}" @endif
                       aria-required="{{ $required ? 'true' : 'false' }}" aria-invalid="{{ $err ? 'true' : 'false' }}"
                       {{ $this->wireModelFor('input') }}="content.{{ $cid }}">
                @if (! in_array($type, ['auto_number'], true))
                    <button type="button" class="ll-form-clear btn btn-ghost btn-xs btn-square absolute right-1 top-1/2 -translate-y-1/2"
                            x-show="filled({{ $cid }})" x-cloak @click="$wire.set('content.{{ $cid }}', '')"
                            aria-label="{{ __('ledger.form_v2.clear') }}">
                        <x-mary-icon name="o-x-mark" class="h-4 w-4" />
                    </button>
                @endif
            </div>
    @endswitch
    </div>

    @if ($err)
        <p class="mt-1 flex items-center gap-1 text-sm text-error" id="err-{{ $cid }}">
            <x-mary-icon name="o-exclamation-triangle" class="h-4 w-4 shrink-0" />{{ collect($err)->first() }}
        </p>
    @elseif ($column->hint)
        <p class="mt-1 text-sm text-base-content/60">{{ $column->hint }}</p>
    @endif
</div>
