{{-- 事前入力リンクのダイアログ（新しいフォーム、F5）。
     旧（x-ledger.prefill-link-modal）の機能をすべて残す: QR を出せないときの案内、自動コピーが失敗したときの手動コピーの案内、URL の全選択、長い URL の警告、開いたときの URL の選択。
     見た目はモックに寄せる: 幅は max-w-lg、押す対象は表示 5 段に従う（ll-tap-primary）、QR は 200px、幅の狭い端末では 1 列で全幅。
     自動生成の列（採番）と添付は含まない（モックの注記にあった「利用者名」は誤りで、実装は含む）（HandlesPrefillLinks::generatePrefillLink と同じ）。 --}}
<x-mary-modal wire:model="showPrefillModal" class="backdrop-blur" title="" box-class="max-w-lg w-full" role="dialog" aria-modal="true" aria-label="{{ __('ledger.prefill.modal_title') }}"
    x-init="$watch('$wire.showPrefillModal', (value) => { if (value) { $nextTick(() => setTimeout(() => { const t = $el.querySelector('.shared-url-textarea'); if (t) { t.focus(); t.select(); } }, 200)); } })">
    <div data-ll-form-prefill>
        <h3 class="flex items-center gap-2 text-lg font-bold">
            <x-mary-icon name="o-qr-code" class="h-6 w-6 text-primary" />{{ __('ledger.prefill.modal_title') }}
        </h3>
        <p class="mt-1 mb-3 text-sm opacity-80">{{ __('ledger.form_v2.prefill_description') }}</p>
        <x-common.qr-share-layout compact
            urlLabel="{{ __('ledger.prefill.url_label') }}"
            qrCodeDescription="{{ __('ledger.prefill.qr_code_description') }}"
            :url="$this->generatedPrefillURL"
            :qrCode="$this->prefillQRCode"
            :downloadName="$this->prefillDownloadFileName"
            copySuccessMessage="{{ __('ledger.prefill.copy_success') }}"
            qrCodeUnavailableTitle="{{ __('ledger.prefill.qr_code_unavailable_title') }}"
            qrCodeUnavailableMessage="{{ __('ledger.prefill.qr_code_unavailable') }}">
            <x-slot:warnings>
                @if ($this->prefillUrlIsLong)
                    <div class="alert alert-warning alert-soft px-3 py-2 text-xs">
                        <x-mary-icon name="o-exclamation-triangle" class="h-4 w-4 shrink-0" />
                        <span>{{ __('ledger.prefill.long_url_warning') }}</span>
                    </div>
                @endif
            </x-slot:warnings>
            <x-slot:closeButton>
                <x-mary-button label="{{ __('ledger.form_v2.close') }}" class="ll-tap-primary" icon="o-x-mark" @click="$wire.showPrefillModal = false" />
            </x-slot:closeButton>
        </x-common.qr-share-layout>
    </div>
</x-mary-modal>
