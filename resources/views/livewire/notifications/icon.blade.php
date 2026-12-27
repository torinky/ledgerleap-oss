<div>
    <div class="indicator">
        <a href="{{ route('notifications.index') }}" data-m="外枠: 通知のベル"
           wire:poll.30s="refreshCounts"
           aria-label="{{ __('ledger.notifications') }}: {{ $notificationCount > 99 ? '99+' : $notificationCount }}"
                @class([
                    'btn  btn-circle btn-sm',
                    'btn-ghost' => ($notificationCount == 0),
                    'btn-info' => ($notificationCount > 0),
                    'btn-active' => request()->routeIs('notifications.index')
                ])
        >

            {{-- バッジを右上に配置。通知系（未読通知＋アナウンス）の件数のみを表示する --}}
            <span class="indicator-item indicator-top indicator-end">
                @if($notificationCount > 0)
                    <span
                        class="badge badge-xs badge-secondary tooltip tooltip-bottom"
                        data-tip="{{ __('ledger.notifications') }}: {{ $notificationCount }}"
                        data-notification-count="{{ $notificationCount }}"
                    >
                        {{ $notificationCount > 99 ? '99+' : $notificationCount }}
                    </span>
                @endif
            </span>

            <x-mary-icon name="o-bell" class="h-5 w-5" />
        </a>
    </div>
</div>

