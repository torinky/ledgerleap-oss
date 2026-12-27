{{-- プレビューの下部バー。保存ではなく「入力内容を確認」（検証だけ）。レコードは登録されない。
     広い幅と狭い幅の両方で出すため、2 つのクラスを同じ要素に付ける（container query で片方ずつ表示される作り）。 --}}
<x-v2.savebar class="ll-savebar-wide ll-savebar-narrow" data-ll-form-savebar data-ll-preview-savebar>
    @include('livewire.ledger.v2.partials.savebar-indicators', ['narrow' => false])
    <span class="ll-sb-sp"></span>
    <span class="text-xs text-base-content/60 max-sm:hidden" data-ll-preview-not-stored>{{ __('ledger.define_v2.preview.not_stored') }}</span>
    <button type="button" class="btn btn-primary ll-tap-primary gap-1.5 whitespace-nowrap" @click="submitted = true" wire:click.prevent="tryValidate"
            data-ll-save-action data-ll-save-primary data-ll-preview-check>
        <x-mary-icon name="o-check-badge" class="h-5 w-5" />{{ __('ledger.define_v2.preview.check') }}
    </button>
</x-v2.savebar>
