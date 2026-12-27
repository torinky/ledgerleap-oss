@props([
    'initialNotificationCount' => 0,
    'initialTaskCount' => 0,
    'activeTab' => 'notifications',
    'filterTenantId' => null,
    'filterTenantName' => null,
    'filterTaskType' => null,
])

<x-app-layout :title="__('ledger.notifications')">
    <x-slot name="header">
        <x-mary-header :title="__('ledger.notifications')" icon="o-bell" separator>
            <x-slot:actions>
                <div class="flex flex-wrap items-center gap-2 ">
                    <span class="badge badge-secondary gap-2">
                        <x-mary-icon name="o-bell" class="" />
                        <span>{{ __('ledger.notifications') }}</span>
                        <span class="badge badge-secondary ">{{ $initialNotificationCount }}</span>
                    </span>
                    <span class="badge badge-info gap-2">
                        <x-mary-icon name="o-briefcase" class="" />
                        <span>{{ __('ledger.workflow.pending_tasks') }}</span>
                        <span class="badge badge-info ">{{ $initialTaskCount }}</span>
                    </span>
                    <span class="badge badge-outline gap-2">
                        <x-mary-icon name="o-clock" class="" />
                        <span>{{ __('ledger.activity.title') }}</span>
                    </span>
                </div>
            </x-slot:actions>
        </x-mary-header>
    </x-slot>

    <div
        x-data="{
            notificationCount: {{ (int) $initialNotificationCount }},
            activityCount: 0,
            taskCount: {{ (int) $initialTaskCount }},
            updateCount(event) {
                if (event.detail.tab === 'notifications') {
                    this.notificationCount = event.detail.count;
                } else if (event.detail.tab === 'activity') {
                    this.activityCount = event.detail.count;
                } else if (event.detail.tab === 'tasks') {
                    this.taskCount = event.detail.count;
                }
            },
        }"
        @update-tab-count.window="updateCount($event)"
        class="py-4 sm:py-6"
    >
        <div class="mx-auto w-full max-w-screen-2xl space-y-4 sm:px-6 lg:px-8 2xl:px-10">
            <div class="overflow-hidden rounded-2xl border border-base-300 bg-base-100 shadow-sm">
                <div class="tabs-lifted tabs tabs-xl">
                    <a href="{{ route('notifications.index', array_filter(['tab' => 'tasks', 'tenant' => $filterTenantId, 'type' => $filterTaskType])) }}"
                       class="tab text-base sm:text-lg font-semibold {{ $activeTab === 'tasks' ? 'tab-active' : '' }}"
                       @if ($activeTab === 'tasks') aria-selected="true" @endif
                       role="tab">
                        <span class="flex items-center gap-2">
                            <x-mary-icon name="o-briefcase" class="w-5 h-5" />
                            <span>{{ __('ledger.workflow.pending_tasks') }}</span>
                            <span class="badge badge-info badge-sm" x-text="taskCount"></span>
                        </span>
                    </a>
                    <a href="{{ route('notifications.index', array_filter(['tab' => 'notifications', 'tenant' => $filterTenantId])) }}"
                       class="tab text-base sm:text-lg font-semibold {{ $activeTab === 'notifications' ? 'tab-active' : '' }}"
                       @if ($activeTab === 'notifications') aria-selected="true" @endif
                       role="tab">
                        <span class="flex items-center gap-2">
                            <x-mary-icon name="o-bell" class="w-5 h-5" />
                            <span>{{ __('ledger.notifications') }}</span>
                            <span class="badge badge-secondary badge-sm" x-text="notificationCount"></span>
                        </span>
                    </a>
                    <a href="{{ route('notifications.index', ['tab' => 'activity']) }}"
                       class="tab text-base sm:text-lg font-semibold {{ $activeTab === 'activity' ? 'tab-active' : '' }}"
                       @if ($activeTab === 'activity') aria-selected="true" @endif
                       role="tab">
                        <span class="flex items-center gap-2">
                            <x-mary-icon name="o-clock" class="w-5 h-5" />
                            <span>{{ __('ledger.activity.title') }}</span>
                            <span class="badge badge-outline badge-sm" x-text="activityCount"></span>
                        </span>
                    </a>
                </div>

                @if ($activeTab === 'tasks')
                    <div class="tab-content bg-base-100 border-base-300 p-4 sm:p-6" role="tabpanel">
                        <div class="space-y-6">
                            {{-- NAV-15: 組織既定フィルタの絞り込み状態を明示し、解除への導線を出す --}}
                            @if ($filterTenantId && $filterTenantName)
                                <div class="flex flex-wrap items-center gap-2 rounded-xl border border-info/30 bg-info/10 px-4 py-2 text-sm" data-nav15-tenant-filter-banner>
                                    <x-mary-icon name="o-funnel" class="w-4 h-4 text-info" />
                                    <span>{{ __('ledger.workflow.tenant_filter_active', ['tenant' => $filterTenantName]) }}</span>
                                    <a href="{{ route('notifications.index', array_filter(['tab' => 'tasks', 'type' => $filterTaskType])) }}"
                                       class="link link-primary text-xs">
                                        {{ __('ledger.workflow.tenant_filter_show_all') }}
                                    </a>
                                </div>
                            @endif

                            <div class="rounded-2xl border border-base-200 bg-base-200/40 p-4 sm:p-5">
                                <livewire:workflow.pending-list :key="'pending-list-main'"
                                    :filter-tenant-id="$filterTenantId" :filter-task-type="$filterTaskType" />
                            </div>

                            <div class="rounded-2xl border border-base-200 bg-base-200/40 p-4 sm:p-5">
                                <livewire:workflow.other-related-tasks-list :key="'other-related-tasks-main'"
                                    :filter-tenant-id="$filterTenantId" :filter-task-type="$filterTaskType" />
                            </div>
                        </div>
                    </div>
                @elseif ($activeTab === 'notifications')
                    <div class="tab-content bg-base-100 border-base-300 p-4 sm:p-6" role="tabpanel">
                        {{-- NAV-16: 組織既定フィルタが有効な場合はその旨を明示し、解除への導線を出す --}}
                        @if ($filterTenantId && $filterTenantName)
                            <div class="mb-2 flex flex-wrap items-center gap-2 rounded-xl border border-info/30 bg-info/10 px-4 py-2 text-sm" data-nav16-tenant-filter-banner>
                                <x-mary-icon name="o-funnel" class="w-4 h-4 text-info" />
                                <span>{{ __('ledger.workflow.tenant_filter_active', ['tenant' => $filterTenantName]) }}</span>
                                <a href="{{ route('notifications.index', ['tab' => 'notifications']) }}"
                                   class="link link-primary text-xs">
                                    {{ __('ledger.workflow.tenant_filter_show_all') }}
                                </a>
                            </div>
                        @else
                            {{-- 組織既定フィルタが未指定の場合は、従来どおり全組織横断であることを明示する --}}
                            <div class="mb-2 text-xs opacity-60" data-nav15-notifications-global-label>
                                {{ __('ledger.notification.global_scope_label') }}
                            </div>
                        @endif

                        @livewire('notifications.notification-list', ['adminAnnouncements' => $adminAnnouncements, 'filterTenantId' => $filterTenantId])
                    </div>
                @elseif ($activeTab === 'activity')
                    <div class="tab-content bg-base-100 border-base-300 p-4 sm:p-6" role="tabpanel">
                        @livewire('common.activity-history-display')
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>

