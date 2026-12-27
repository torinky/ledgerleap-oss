{{-- 管理者が発行した API キーを 1 回だけ見せる（#672）。値は、発行の応答のイベントから Alpine の変数へ入れ、閉じたら消す。
     受け取ったら表を描き直させ、応答が画面の属性（wire:effects）に残した値を上書きする。 --}}
<div x-data="{ name: '', value: '', copied: false }"
     x-on:ll-api-key-issued.window="name = $event.detail.name; value = $event.detail.value; copied = false; $nextTick(() => $dispatch('open-modal', { id: 'll-api-key-issued' })); setTimeout(() => Livewire.dispatch('ll-api-key-received'))"
     x-on:close-modal.window="if ($event.detail.id === 'll-api-key-issued') { name = ''; value = '' }">
    <x-filament::modal id="ll-api-key-issued" :heading="__('api_key.issued.title')" :description="__('api_key.issued.once')" :close-by-clicking-away="false" :close-by-escaping="false" width="lg">
        <div>
            <p>{{ __('api_key.issued.name') }}: <span x-text="name"></span></p>
            <x-filament::input.wrapper>
                <x-filament::input type="text" readonly x-ref="value" x-bind:value="value" x-on:focus="$el.select()" :aria-label="__('api_key.title')" />
            </x-filament::input.wrapper>
        </div>
        <x-slot name="footerActions">
            {{-- 安全でない接続では navigator.clipboard が無いので、値の欄を選んで写す。 --}}
            <x-filament::button icon="heroicon-o-clipboard-document" x-on:click="$refs.value.focus(); $refs.value.select(); copied = document.execCommand('copy')">
                <span x-text="copied ? {{ \Illuminate\Support\Js::from(__('api_key.issued.copied')) }} : {{ \Illuminate\Support\Js::from(__('api_key.issued.copy')) }}"></span>
            </x-filament::button>
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'll-api-key-issued' })">{{ __('api_key.issued.close') }}</x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
