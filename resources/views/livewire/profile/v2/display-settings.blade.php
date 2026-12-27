{{-- プロフィール v2 の「表示の設定」の中身（#671）。値は利用者メニューと同じ。
     片方を変えたら、`ll-view-prefs`（大きさ）と `ll-theme`（明暗）で、もう片方の見た目をそろえる。 --}}
<div class="space-y-3 text-sm" x-data
     @ll-view-prefs.window="if ($wire.density !== $event.detail.density || $wire.textSize !== $event.detail.text) $wire.syncPreferences()">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1" data-m="表示: 明暗">
        @include('components.theme-toggle', ['row' => true])
        <span class="text-xs text-base-content/70">{{ __('ledger.profile_v2.display.saved_device') }}</span>
    </div>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1" data-m="表示: 操作の大きさ">
        <label for="pf-density" class="w-32 shrink-0 text-base-content/70">{{ __('ledger.view_options.density') }}</label>
        <select id="pf-density" class="select w-56" wire:model.live="density">
            @foreach (\App\Livewire\Ledger\V2\IndexManager::DENSITIES as $value)
                <option value="{{ $value }}">{{ __('ledger.view_options.densities.'.$value) }}</option>
            @endforeach
        </select>
        <span class="text-xs text-base-content/70">{{ __('ledger.profile_v2.display.saved_account') }}</span>
    </div>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1" data-m="表示: 文字の大きさ">
        <span class="w-32 shrink-0 text-base-content/70" id="pf-text-label">{{ __('ledger.view_options.text_size') }}</span>
        <div class="join" role="group" aria-labelledby="pf-text-label">
            @foreach (\App\Livewire\Ledger\V2\IndexManager::TEXT_SIZES as $value)
                <button type="button" class="btn join-item ll-tap-secondary" wire:click="$set('textSize', '{{ $value }}')"
                        :class="$wire.textSize === '{{ $value }}' && 'btn-active'" :aria-pressed="$wire.textSize === '{{ $value }}'">{{ __('ledger.view_options.text_sizes.'.$value) }}</button>
            @endforeach
        </div>
        <span class="text-xs text-base-content/70">{{ __('ledger.profile_v2.display.saved_account') }}</span>
    </div>
</div>
