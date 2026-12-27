{{-- 通知の設定の本体（v2）。説明、切り替えの一覧、保存。ロールで決まる項目は、無効の切り替えでなく、鍵つきの「オン」の札と一文で示す。 --}}
<div class="space-y-4">
    <p class="text-sm text-base-content/70" data-m="設定: 説明">{{ __('permission.settings_description') }}</p>

    <form wire:submit="save" class="space-y-3">
        <ul class="divide-y divide-base-300 rounded-box border border-base-300" data-m="設定: 項目の一覧">
            @forelse ($notificationSettings as $permissionName => $setting)
                <li class="flex items-start gap-3 p-3" wire:key="setting-{{ $permissionName }}">
                    <div class="min-w-0 flex-1">
                        <label for="toggle-{{ $permissionName }}" class="block font-semibold">{{ $setting['label'] }}</label>
                        @if (filled($setting['description']))
                            <p class="text-sm text-base-content/70">{{ $setting['description'] }}</p>
                        @endif
                        @if ($setting['disabled'])
                            <p class="mt-1 text-xs text-base-content/70">{{ __('permission.role_enforced_tooltip') }}</p>
                        @endif
                    </div>
                    @if ($setting['disabled'])
                        {{-- ロールで決まる項目。切り替えは出さず、鍵つきの「オン」の札だけ（無効の切り替えは、オンかオフかが読めなかった）。 --}}
                        <span class="badge badge-neutral gap-1 shrink-0" data-m="設定: 固定の状態"><x-mary-icon name="o-lock-closed" class="h-3 w-3" />{{ $setting['enabled'] ? __('permission.role_enforced_on') : __('permission.role_enforced_off') }}</span>
                    @else
                        <input type="checkbox" class="toggle shrink-0" id="toggle-{{ $permissionName }}" wire:model="notificationSettings.{{ $permissionName }}.enabled" data-m="設定: 切り替え">
                    @endif
                </li>
            @empty
                <li class="p-4 text-sm text-base-content/70">{{ __('permission.no_settings_available') }}</li>
            @endforelse
        </ul>

        <div class="flex justify-end">
            <button type="submit" class="btn btn-primary ll-tap-primary" wire:loading.attr="disabled" wire:target="save" @disabled(! $this->canSaveChanges()) data-m="設定: 保存">
                <x-mary-icon name="o-check" class="h-5 w-5" />{{ __('actions.save') }}
            </button>
        </div>
    </form>
</div>
