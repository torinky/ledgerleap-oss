{{-- 新しいフォームの見出し（単独画面。F5、計画 §5.4）。経路、題、機密区分、状態、版と最終更新、作成ガイド。
     シートでは見出し行（form.blade.php の data-ll-form-sheet-head）に状態だけを出すので、ここは使わない（機密区分と作成ガイドは、シートの上部に別に出す。#532）。
     機密区分と継承元の編集リンクは旧と同じ判定（定義の更新権限）で出し分ける。作成画面にも出す（入力前に扱いを判断できる）。 --}}
@php
    $define = $ledgerDefineRecord;
    $status = $ledgerRecord?->status;
@endphp
<div class="mx-auto max-w-[80rem] px-4 pb-2 pt-4 @[900px]:px-6" data-ll-form-head>
    <x-ledger.livewire-breadcrumbs :thisLedgerDefine="$define" :breadcrumbs="$breadcrumbs" :isLivewire="false"
        :tail-label="$recordCrumb['label'] ?? null" :tail-url="$recordCrumb['url'] ?? null" />
    {{-- 狭い幅: 1 段目は題とメニュー、2 段目は機密区分と状態。広い幅は 1 段（題、機密区分と状態、メニューの順）。メニューが次の段へ回り込まないよう、題の行に置く。 --}}
    <div class="mt-1 flex flex-wrap items-start gap-x-3 gap-y-1">
        <div class="order-1 flex min-w-0 flex-1 items-center gap-2 @max-[599px]:basis-0">
            {{-- 狭い幅では、閉じるを見出しの左へ置く（下部バーの段を減らす。モバイル案 A）。 --}}
            <button type="button" class="btn btn-ghost btn-square -ml-2 shrink-0 ll-tap-secondary @[600px]:hidden" @click="tryLeave()"
                    aria-label="{{ __('ledger.form_v2.close') }}" data-ll-form-close-top>
                <x-mary-icon name="o-x-mark" class="h-6 w-6" />
            </button>
            <x-mary-icon :name="$mode === 'edit' ? 'o-pencil-square' : 'o-plus-circle'" class="h-7 w-7 shrink-0 text-primary" />
            <h1 class="min-w-0 text-xl font-bold leading-tight">
                <span>{{ $mode === 'edit' ? __('ledger.form_v2.edit') : __('ledger.form_v2.create') }}</span>
                <span class="mx-1 font-normal opacity-60">/</span>
                <span class="break-words">{{ $define->title }}</span>
            </h1>
        </div>
        <div class="order-3 flex flex-wrap items-center gap-1.5 @max-[599px]:basis-full @[600px]:order-2">
            @if ($confidentiality)
                <x-ledger.confidentiality-stamp
                    :level="$confidentiality['level']"
                    :label="$confidentiality['label']"
                    :scopes="$confidentiality['scope_labels']"
                    :tenant-id="tenant('id')"
                    :source-type="$canEditConfidentiality ? ($confidentiality['source']['type'] ?? null) : null"
                    :source-name="$confidentiality['source']['name'] ?? null"
                    :source-id="$canEditConfidentiality ? ($confidentiality['source']['id'] ?? null) : null"
                    :source-path="$confidentiality['source_path'] ?? null"
                    :inherited="$confidentiality['inherited']" />
            @endif
            @if ($status)
                <span class="badge ll-tag badge-soft gap-1 {{ $status->colorClass() }}" data-ll-form-status>{{ $status->label() }}</span>
            @endif
        </div>
        <div class="dropdown dropdown-end order-2 shrink-0 @[600px]:order-3">
            <button type="button" tabindex="0" class="btn btn-ghost btn-sm btn-square ll-tap-secondary" aria-label="{{ __('ledger.form_v2.menu') }}">
                <x-mary-icon name="o-ellipsis-vertical" class="h-5 w-5" />
            </button>
            <ul tabindex="0" class="menu dropdown-content z-[90] w-60 rounded-box border border-base-300 bg-base-100 p-2 shadow">
                <li><a wire:click.prevent="generatePrefillLink" onclick="document.activeElement.blur()">
                    <x-mary-icon name="o-qr-code" class="h-4 w-4" />{{ __('ledger.form_v2.prefill_link') }}</a></li>
                @if ($mode === 'edit' && $ledgerRecord)
                    <li><a href="{{ route('ledger.show', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id]) }}">
                        <x-mary-icon name="o-document-text" class="h-4 w-4" />{{ __('ledger.form_v2.open_show') }}</a></li>
                    <li><a href="{{ route('ledger.duplicate', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id]) }}">
                        <x-mary-icon name="o-document-duplicate" class="h-4 w-4" />{{ __('ledger.form_v2.duplicate') }}</a></li>
                @endif
            </ul>
        </div>
    </div>

    @if ($mode === 'edit' && $ledgerRecord)
        <div class="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm" data-ll-form-meta>
            <span>{{ __('ledger.form_v2.version_short') }} <b class="font-mono">{{ $ledgerRecord->version + 1 }}</b>
                <span class="opacity-60">（{{ __('ledger.form_v2.next_version') }}）</span></span>
            @if ($ledgerRecord->modifier)
                <span class="inline-flex items-center gap-1">
                    <x-mary-icon name="o-user-circle" class="h-4 w-4" />{{ __('ledger.modifier.last') }}
                    <x-ledger.user-card-popover :user="$ledgerRecord->modifier" />
                </span>
            @endif
            <span class="inline-flex items-center gap-1">
                <x-mary-icon name="o-clock" class="h-4 w-4" />{{ $ledgerRecord->updated_at?->format('Y-m-d H:i') }}
            </span>
            <a class="link link-primary inline-flex items-center gap-1" data-ll-form-show
               href="{{ route('ledger.show', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id]) }}">
                <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('ledger.form_v2.show_history') }}
            </a>
        </div>
    @endif

    @include('livewire.ledger.v2.partials.guide', ['define' => $define])
</div>
