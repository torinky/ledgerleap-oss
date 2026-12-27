@props([
    'initialNotificationCount' => 0,
    'taskCounts' => ['all' => 0, 'inspection' => 0, 'approval' => 0, 'mine' => 0],
    'activeTab' => 'tasks',
    'adminAnnouncements' => [],
    'filterTenantId' => null,
    'filterTenantName' => null,
    'filterTaskType' => null,
])
{{-- 通知とタスク（v2、G2-b2 #635。R4-3 のモック）。ledger_v2 が ON のときだけ NotificationController が返す。旧は notifications/index.blade.php。
     スペースの外のルート（/notifications）。URL の問い合わせ（tab、type、tenant）は旧と同じ。
     読むドロワー（x-ledger-v2.read-pane）と操作の実行（WorkflowActionHost）は、行が合図で渡すスペースを使う。 --}}
@php
    $paneTenant = $filterTenantId ?? tenant('id') ?? app(\App\Services\TenantAccessService::class)->getAccessibleTenants(auth()->user())->first()?->id ?? '-'; // 所属するスペースが無い人は仮の値（URL を組むためだけ。行を開くときは行のスペースに替わる）
    $tab = fn (string $name, array $extra = []) => route('notifications.index', array_filter(['tab' => $name, 'tenant' => $filterTenantId] + $extra));
@endphp
<x-v2.page :title="__('ledger.notifications_and_tasks')">
    <div class="flex min-h-0 flex-1 flex-col" x-data="{ taskCounts: @js($taskCounts), notificationCount: {{ (int) $initialNotificationCount }}, oldestFirst: false,
             activeTab: @js($activeTab), leaving: false,
             {{-- タブは画面を読み直さずに切り替える。中身は、はじめて開いたときに骨組みを出してから読む（各部品の lazy）。別のタブで開く押し方はリンクのまま --}}
             openTab(name, e) {
                 if (e.metaKey || e.ctrlKey || e.shiftKey) { return; }
                 e.preventDefault();
                 this.activeTab = name;
                 const url = new URL(window.location.href);
                 url.searchParams.set('tab', name);
                 window.history.replaceState(window.history.state, '', url);
             } }"
         @pageshow.window="leaving = false"
         @update-task-counts.window="taskCounts = $event.detail.counts"
         @update-tab-count.window="if ($event.detail.tab === 'notifications') { notificationCount = $event.detail.count }">
        <main class="min-h-0 flex-1 overflow-y-auto p-4">
            <div class="w-full space-y-4">
                <div class="flex items-center gap-2" data-m="通知: 見出し" data-ll-focus-dim>
                    <x-mary-icon name="o-bell" class="h-5 w-5" />
                    <h1 class="text-xl font-bold">{{ __('ledger.notifications_and_tasks') }}</h1>
                </div>

                {{-- タブと面は、レコードの詳細と同じ（tabs-lift と ll-tabs-panel）。タスクの件数は、このタブに並ぶものの合計。 --}}
                <div>
                <div role="tablist" class="tabs tabs-lift ll-tabs-join flex-nowrap overflow-x-auto" data-m="通知: タブ" data-ll-focus-dim>
                    <a role="tab" href="{{ $tab('tasks') }}" class="tab inline-flex flex-nowrap items-center gap-1 whitespace-nowrap {{ $activeTab === 'tasks' ? 'tab-active' : '' }}" :class="{ 'tab-active': activeTab === 'tasks' }"
                       aria-selected="{{ $activeTab === 'tasks' ? 'true' : 'false' }}" :aria-selected="activeTab === 'tasks' ? 'true' : 'false'" @click="openTab('tasks', $event)">
                        <x-mary-icon name="o-briefcase" class="h-4 w-4" />{{ __('ledger.workflow.tasks_tab') }}
                        <span class="badge badge-neutral badge-sm" x-text="taskCounts.all" data-ll-task-total>{{ $taskCounts['all'] }}</span>
                    </a>
                    <a role="tab" href="{{ $tab('notifications', ['type' => null]) }}" class="tab inline-flex flex-nowrap items-center gap-1 whitespace-nowrap {{ $activeTab === 'notifications' ? 'tab-active' : '' }}" :class="{ 'tab-active': activeTab === 'notifications' }"
                       aria-selected="{{ $activeTab === 'notifications' ? 'true' : 'false' }}" :aria-selected="activeTab === 'notifications' ? 'true' : 'false'" @click="openTab('notifications', $event)">
                        <x-mary-icon name="o-bell" class="h-4 w-4" />{{ __('ledger.notifications') }}
                        <span class="badge badge-neutral badge-sm" x-text="notificationCount">{{ (int) $initialNotificationCount }}</span>
                    </a>
                    <a role="tab" href="{{ route('notifications.index', ['tab' => 'activity']) }}" class="tab inline-flex flex-nowrap items-center gap-1 whitespace-nowrap {{ $activeTab === 'activity' ? 'tab-active' : '' }}" :class="{ 'tab-active': activeTab === 'activity' }"
                       aria-selected="{{ $activeTab === 'activity' ? 'true' : 'false' }}" :aria-selected="activeTab === 'activity' ? 'true' : 'false'" @click="openTab('activity', $event)">
                        <x-mary-icon name="o-clock" class="h-4 w-4" />{{ __('ledger.activity.title') }}
                    </a>
                </div>
                <section class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4">

                <div class="space-y-6" x-show="activeTab === 'tasks'" @if ($activeTab !== 'tasks') x-cloak @endif data-ll-notify-panel="tasks">
                    {{-- 絞り込み。種類は切替のボタンの組、スペースは別のボタン。状態は URL（type、tenant）に持つ。 --}}
                    <div class="flex flex-wrap items-center gap-2" data-m="通知: 絞り込みの帯" data-ll-focus-dim>
                        {{-- 切替のボタンの組（ll-seg。buttons-and-icons.md「切替のボタンの組」）。選んだものは aria-current で示す。
                             「すべて」のキー null は配列のキーで '' になるので、文字列にして比べる --}}
                        <div class="ll-seg" role="group" aria-label="{{ __('ledger.workflow.task_filter_type') }}">
                            @foreach ([null => 'all', 'inspection' => 'inspection', 'approval' => 'approval', 'mine' => 'mine'] as $value => $key)
                                <a href="{{ $tab('tasks', ['type' => $value]) }}" class="ll-seg-btn ll-tap-secondary {{ (string) $filterTaskType === (string) $value ? 'is-active' : '' }}" @if ((string) $filterTaskType === (string) $value) aria-current="true" @endif @click="leaving = ! ($event.metaKey || $event.ctrlKey || $event.shiftKey)" data-ll-task-filter="{{ $key }}">{{ __('ledger.workflow.task_filter_'.$key) }}<span class="ml-1.5 font-mono tabular-nums opacity-80" x-text="taskCounts.{{ $key }}">{{ $taskCounts[$key] }}</span></a>
                            @endforeach
                        </div>
                        <button type="button" class="btn btn-ghost btn-sm ll-tap-secondary" @click="oldestFirst = ! oldestFirst; $dispatch('tasks-sort', { direction: oldestFirst ? 'asc' : 'desc' })"
                                title="{{ __('ledger.workflow.tasks_sort_age') }}" data-m="通知: 滞留時間で並べる">
                            <span x-show="oldestFirst" x-cloak><x-mary-icon name="o-bars-arrow-up" class="h-4 w-4" /></span><span x-show="! oldestFirst"><x-mary-icon name="o-bars-arrow-down" class="h-4 w-4" /></span>{{ __('ledger.workflow.age') }}
                        </button>
                        @if ($filterTenantId && $filterTenantName)
                            <span class="text-sm" data-m="通知: スペースの絞り込み">{{ __('ledger.workflow.tenant_filter_active', ['tenant' => $filterTenantName]) }}</span>
                            <a href="{{ route('notifications.index', array_filter(['tab' => 'tasks', 'type' => $filterTaskType])) }}" class="btn btn-soft btn-sm ll-tap-secondary"><x-mary-icon name="o-x-mark" class="h-4 w-4" />{{ __('ledger.workflow.tenant_filter_show_all') }}</a>
                        @endif
                    </div>

                    {{-- 絞り込みは画面を読み直す。押したらすぐ骨組みに替える --}}
                    <div x-show="leaving" x-cloak><x-v2.tab-skeleton /></div>
                    <div class="space-y-6" x-show="! leaving">
                    {{-- 「自分の申請」で絞ったときは、件数と並ぶものを合わせるため、自分の番のタスクは出さない --}}
                    @if ($filterTaskType !== 'mine')
                    <livewire:notifications.v2.my-tasks :key="'v2-my-tasks'" :lazy="$activeTab !== 'tasks'" :filter-tenant-id="$filterTenantId" :filter-task-type="$filterTaskType" />
                    @endif
                    <livewire:notifications.v2.other-tasks :key="'v2-other-tasks'" :lazy="$activeTab !== 'tasks'" :filter-tenant-id="$filterTenantId" :filter-task-type="$filterTaskType" />
                    </div>
                </div>
                <div class="space-y-6" x-show="activeTab === 'notifications'" @if ($activeTab !== 'notifications') x-cloak @endif data-ll-notify-panel="notifications">
                    @if ($filterTenantId && $filterTenantName)
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm" data-m="通知: スペースの絞り込み">{{ __('ledger.workflow.tenant_filter_active', ['tenant' => $filterTenantName]) }}</span>
                            <a href="{{ route('notifications.index', ['tab' => 'notifications']) }}" class="btn btn-soft btn-sm ll-tap-secondary"><x-mary-icon name="o-x-mark" class="h-4 w-4" />{{ __('ledger.workflow.tenant_filter_show_all') }}</a>
                        </div>
                    @endif
                    @livewire('notifications.notification-list', ['adminAnnouncements' => $adminAnnouncements, 'filterTenantId' => $filterTenantId, 'v2' => true, 'lazy' => $activeTab !== 'notifications'])
                </div>
                <div x-show="activeTab === 'activity'" @if ($activeTab !== 'activity') x-cloak @endif data-ll-notify-panel="activity">
                    {{-- プロフィールの「自分のキーの履歴を見る」は、対象の種類を選んだ形で開く（#666）。 --}}
                    @livewire('common.activity-history-v2', ['filterByKind' => request()->query('kind') === 'api_key' ? 'api_key' : '', 'lazy' => $activeTab !== 'activity'])
                </div>
                </section>
                </div>
            </div>
        </main>

        {{-- 読むドロワーと、操作の実行。行が合図で渡すスペースを使う（スペースをまたぐ画面）。 --}}
        <x-ledger-v2.read-pane :tenant="$paneTenant" :actions="true" />
        <livewire:ledger.v2.workflow-action-host />
        {{-- 読むドロワーの添付のプレビュー。台帳リストとレコードの詳細と同じ部品が open-file-inspector を受ける。閲覧の権限は部品が確かめる。 --}}
        <livewire:attached-file.file-inspector wire:key="file-inspector-notifications-v2" />
    </div>
</x-v2.page>
