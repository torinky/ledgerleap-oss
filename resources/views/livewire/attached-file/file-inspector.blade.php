@php
    $mockData = $this->mockData;
    $mockCreatorName = $this->mockCreatorName;
    $performanceEnabled = config('ledgerleap.performance.enabled', false);
    $drawerOpenMetricEnabled = config('ledgerleap.performance.metrics.drawer_open', true);
    $tabSwitchMetricEnabled = config('ledgerleap.performance.metrics.tab_switch', true);
    $fiDiagEnabled = config('ledgerleap.debug.file_inspector_diag_logs', false);
@endphp

<div x-data="{
    drawerOpen: @entangle('drawerOpen'),
    isLoading: @entangle('isLoading'),
    @if($performanceEnabled)
    performanceMetrics: {
        drawerOpenStart: null,
        drawerOpenEnd: null,
        tabSwitchTimes: []
    },
    @endif

    init() {
        @if($performanceEnabled && $drawerOpenMetricEnabled)
        this.$watch('isLoading', (value) => {
            if (!value && this.performanceMetrics.drawerOpenStart) { this.measureDrawerOpened(); }
        });
        @endif
        @if($fiDiagEnabled)
        console.debug('[FI-DIAG] outer x-data init() called, drawerOpen=' + this.drawerOpen + ', isLoading=' + this.isLoading);
        @endif
    },

    {{-- Toast notification handled via Alpine --}}
    notify(title, type = 'success') {
        const icon = '';
        const css = type === 'success' ? 'alert-success' : 'alert-error';
        this.$dispatch('mary-toast', {
            toast: {
                type,
                title,
                description: '',
                icon,
                css
            }
        });
    }@if($performanceEnabled && $drawerOpenMetricEnabled),

    {{-- Performance measurement: Drawer open --}}
    measureDrawerOpen() {
        this.performanceMetrics.drawerOpenStart = performance.now();
        console.log('[FileInspector Performance] Drawer open started at:', this.performanceMetrics.drawerOpenStart);
    },
    measureDrawerOpened() {
        if (this.performanceMetrics.drawerOpenStart) {
            this.performanceMetrics.drawerOpenEnd = performance.now();
            const duration = this.performanceMetrics.drawerOpenEnd - this.performanceMetrics.drawerOpenStart;
            console.log('[FileInspector Performance] Drawer open duration:', duration.toFixed(2), 'ms');
            // リセット
            this.performanceMetrics.drawerOpenStart = null;
        }
    }@endif
    @if($performanceEnabled && $tabSwitchMetricEnabled),
    {{-- Performance measurement: Tab switch --}}
    measureTabSwitch(fromTab, toTab) {
        const start = performance.now();
        requestAnimationFrame(() => {
            const duration = performance.now() - start;
            console.log('[FileInspector Performance] Tab switch:', fromTab, '->', toTab, duration.toFixed(2), 'ms');
            this.performanceMetrics.tabSwitchTimes.push({ from: fromTab, to: toTab, duration });
        });
    }
    @endif

}"
     @keydown.escape.window="drawerOpen = false; $wire.close()"
     @file-inspector-selection-changed.window="
        @if($fiDiagEnabled)console.debug('[FI-DIAG] file-inspector-selection-changed received, fileId=' + ($event.detail.selectedFileId ?? 'null'));@endif
        const url = new URL(window.location.href); if ($event.detail.selectedFileId) { url.searchParams.set('file', $event.detail.selectedFileId); } else { url.searchParams.delete('file'); } window.history.replaceState({}, '', url);
     "
     @open-file-inspector.window="
        @if($fiDiagEnabled)console.debug('[FI-DIAG] open-file-inspector fired, id=' + ($event.detail.id ?? 'null'));@endif
        drawerOpen = true;
        isLoading = true;
        @if($performanceEnabled && $drawerOpenMetricEnabled)measureDrawerOpen();@endif
        $wire.openInspector($event.detail)
     "
     @open-in-new-tab.window="window.open($event.detail.url, '_blank')"
     class="relative z-50">

    {{-- Drawer overlay --}}
    <div x-show="drawerOpen" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200"
         x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0" @click="drawerOpen = false; $wire.close()"
         class="fixed inset-0 bg-base-content/20 backdrop-blur-xs z-55" aria-hidden="true"></div>

    {{-- Drawer content --}}
    {{-- aria-modal の面なので、開いたら中へフォーカスを入れて外へ出さず、閉じたら開いた部品へ戻す（x-trap、#518）。
         読み込み中は操作できる部品が無いので、面そのもの（tabindex=-1）で受ける。 --}}
    <div x-show="drawerOpen" x-trap="drawerOpen" tabindex="-1" x-transition:enter="transition ease-out duration-300 transform"
         x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
         x-transition:leave="transition ease-in duration-200 transform" x-transition:leave-start="translate-x-0"
         x-transition:leave-end="translate-x-full"
          class="fixed inset-y-0 right-0 w-full md:w-[600px] bg-base-100 shadow-2xl flex flex-col focus:outline-hidden z-60 overflow-hidden"
         role="dialog" aria-modal="true" aria-labelledby="drawer-title" x-cloak>

        {{-- Skeleton UI (Always rendered, controlled by isLoading) --}}
        @include('livewire.attached-file.file-inspector.skeleton')

        {{-- Actual Content (shown when file is loaded) --}}
        @if ($file)
            <div x-show="!isLoading"
                 x-transition:enter="transition ease-out duration-200 delay-100"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 x-transition:leave="transition ease-in duration-150"
                 x-transition:leave-start="opacity-100"
                 x-transition:leave-end="opacity-0"
                  class="flex flex-col flex-1 h-full min-w-0 overflow-x-hidden"
                 x-cloak>
                @include('livewire.attached-file.file-inspector.header')

                @include('livewire.attached-file.file-inspector.quick-actions')
                @include('livewire.attached-file.file-inspector.preview')

                {{-- Scrollable tab area only --}}
                <div class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden relative min-w-0" style="scrollbar-width: thin;">
                    <div class="flex flex-col min-h-[400px] px-2 pb-2 relative min-w-0 overflow-x-hidden"
                        @if($performanceEnabled && $tabSwitchMetricEnabled)
                            x-data="{
                                previousTab: 'content',
                                init() {
                                    this.$watch('$wire.selectedTab', (value, oldValue) => {
                                        if (oldValue && value !== oldValue) {
                                            // タブ切り替え時間を測定
                                            const start = performance.now();
                                            requestAnimationFrame(() => {
                                                const duration = performance.now() - start;
                                                console.log('[FileInspector Performance] Tab switch:', oldValue, '->', value, duration.toFixed(2), 'ms');
                                            });
                                            this.previousTab = value;
                                        }
                                    });
                                }
                            }"
                        @endif>
                        {{-- Tier 2: Tab switching loading overlay REMOVED per user request (Reference: Phase 6 remediation) --}}
                        <x-mary-tabs wire:model="selectedTab"
                                     class="w-full min-w-0 overflow-x-hidden"
                                     tabsClass="flex-nowrap overflow-x-auto"
                                     activeClass="tab-active border-b-0">

                            <x-mary-tab name="content" label="{{ __('ledger.file_inspector.tabs.content') }}"
                                        icon="o-document-text"
                                        class="w-full max-w-full min-w-0 overflow-x-hidden shadow-md tab-content bg-base-100 border-base-300 p-6 border-t-0 relative"
                            >
                                @include('livewire.attached-file.file-inspector.tabs.content')
                            </x-mary-tab>

                            <x-mary-tab name="details" label="{{ __('ledger.file_inspector.tabs.details') }}"
                                        icon="o-information-circle"
                                        class="w-full max-w-full min-w-0 overflow-x-hidden shadow-md tab-content bg-base-100 border-base-300 p-6 border-t-0 relative"
                            >
                                @if ($this->isTabLoaded('details'))
                                    <x-element.loading-overlay tier="2" target="selectedTab" />
                                @else
                                    <x-element.loading-overlay tier="2" target="selectedTab">
                                        <div class="space-y-4 p-2 w-full animate-pulse">
                                            <div class="h-6 bg-base-300 rounded w-40 shimmer"></div>
                                            <x-element.skeleton-table rows="6" cols="2" />
                                            <x-element.skeleton-list items="3" />
                                        </div>
                                    </x-element.loading-overlay>
                                @endif

                                @include('livewire.attached-file.file-inspector.tabs.details')
                            </x-mary-tab>

                            <x-mary-tab name="history" label="{{ __('ledger.file_inspector.tabs.history') }}"
                                        icon="o-clock"
                                        class="w-full max-w-full min-w-0 overflow-x-hidden shadow-md tab-content bg-base-100 border-base-300 p-6 border-t-0 relative"
                            >
                                @if ($this->isTabLoaded('history'))
                                    <x-element.loading-overlay tier="2" target="selectedTab" />
                                @else
                                    <x-element.loading-overlay tier="2" target="selectedTab">
                                        <div class="space-y-4 p-2 w-full animate-pulse">
                                            <div class="h-6 bg-base-300 rounded w-44 shimmer"></div>
                                            <x-element.skeleton-list items="6" />
                                            <div class="h-px bg-base-200 my-4"></div>
                                            <div class="h-6 bg-base-300 rounded w-36 shimmer"></div>
                                            <x-element.skeleton-list items="5" />
                                        </div>
                                    </x-element.loading-overlay>
                                @endif

                                @include('livewire.attached-file.file-inspector.tabs.history')
                            </x-mary-tab>

                            <x-mary-tab name="permissions" label="{{ __('ledger.file_inspector.tabs.permissions') }}"
                                        icon="o-shield-check"
                                        class="w-full max-w-full min-w-0 overflow-x-hidden shadow-md tab-content bg-base-100 border-base-300 p-6 border-t-0 relative"
                            >
                                @if ($this->isTabLoaded('permissions'))
                                    <x-element.loading-overlay tier="2" target="selectedTab" />
                                @else
                                    <x-element.loading-overlay tier="2" target="selectedTab">
                                        <div class="space-y-4 p-2 w-full animate-pulse">
                                            <div class="h-6 bg-base-300 rounded w-52 shimmer"></div>
                                            <x-element.skeleton-table rows="4" cols="3" />
                                            <x-element.skeleton-list items="3" />
                                        </div>
                                    </x-element.loading-overlay>
                                @endif

                                @include('livewire.attached-file.file-inspector.tabs.permissions')
                            </x-mary-tab>
                        </x-mary-tabs>
                    </div>
                </div>

                @include('livewire.attached-file.file-inspector.footer')
            </div>
        @endif
    </div>
</div>
