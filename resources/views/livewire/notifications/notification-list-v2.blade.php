{{-- 通知の一覧（v2、G2-b2 #635。R4-3 のモック）。未読は背景を薄く、未読の点、1 件ずつ既読にするボタン、すべて既読にする。
     行き先は、通知の link（記録は詳細、定義とフォルダーは新一覧）。旧は notification-list.blade.php。 --}}
<div class="relative space-y-3" wire:poll.30s="refreshAnnouncements" data-m="通知: 通知の一覧">
    <x-element.loading-overlay tier="2" target="markAsRead,markAllAsRead,previousPage,nextPage,gotoPage" />
    @php
        $hasAdminAnnouncements = filled($announcementItems ?? null);
        $hasWorkflowNotifications = $notifications->isNotEmpty();
    @endphp

    @if ($hasAdminAnnouncements)
        <x-admin.announcement-feed :announcements="$announcementItems" :respect-dismissed="false" :dismissible="false" />
    @endif

    @if ($hasWorkflowNotifications)
        <div class="flex flex-wrap items-center gap-2">
            <span class="badge badge-neutral badge-sm" aria-label="{{ __('ledger.unread') }}">{{ __('ledger.unread') }} {{ $workflowNotificationCount }}</span>
            <button type="button" wire:click="markAllAsRead" class="btn btn-ghost btn-sm ll-tap-secondary" data-m="通知: すべて既読">
                <x-mary-icon name="o-check" class="h-4 w-4" />{{ __('ledger.mark_all_as_read') }}
            </button>
        </div>

        {{-- 題名、日時、操作の列は、いちばん長い中身の幅で止めて左に寄せ、余りは右端に置く（.ll-notice-list）。
             広い画面で題名と操作が離れると、どの行の操作か分からなくなるため。行のどこを押しても行き先を開く。 --}}
        <ul class="ll-notice-list">
            @foreach ($notifications as $notification)
                @php
                    $display = $notification->displayData;
                    $unread = (bool) $display['is_unread'];
                @endphp
                <li wire:key="notification-{{ $notification->id }}" class="ll-notice {{ $display['link'] ? 'll-notice--link' : '' }}">
                    <span class="ll-notice-dot {{ $unread ? 'bg-primary' : '' }}" aria-hidden="true"></span>
                    <div class="ll-notice-body">
                        <div class="text-sm leading-6 {{ $unread ? 'font-semibold' : '' }}">{!! $display['message'] !!}</div>
                        @if (filled($display['comments'] ?? null))
                            <div class="mt-1 rounded-box bg-base-200 p-2 text-sm text-base-content/80">{!! nl2br(e($display['comments'])) !!}</div>
                        @endif
                        @if (filled($display['changes_formatted'] ?? null))
                            <div class="mt-2 overflow-x-auto rounded-box border border-base-300 p-2">{!! $display['changes_formatted'] !!}</div>
                        @endif
                    </div>
                    <div class="ll-notice-when">{{ $display['timestamp'] }}</div>
                    <div class="ll-notice-ops">
                        @if ($display['link'])
                            <a href="{{ $display['link'] }}" class="btn btn-sm ll-tap-secondary ll-notice-open" data-m="通知: 通知の行き先"><x-mary-icon name="o-eye" class="h-4 w-4" />{{ __('ledger.workflow.detail_short') }}</a>
                        @endif
                        @if ($unread)
                            <button type="button" wire:click="markAsRead('{{ $notification->id }}')" class="btn btn-ghost btn-sm btn-square ll-tap-secondary" aria-label="{{ __('ledger.mark_as_read') }}" title="{{ __('ledger.mark_as_read') }}" data-m="通知: 既読にする">
                                <x-mary-icon name="o-check" class="h-5 w-5" />
                            </button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        <div class="flex justify-center pt-2">{!! $notifications->links('components.common.pagination-links', ['position' => 'notification']) !!}</div>
    @elseif (! $hasAdminAnnouncements)
        <div class="rounded-box border border-base-300 p-8 text-center">
            <x-mary-icon name="o-bell" class="mx-auto h-10 w-10 text-base-content/40" />
            <p class="mt-3 text-base font-medium">{{ __('ledger.no_notification') }}</p>
        </div>
    @endif
</div>
