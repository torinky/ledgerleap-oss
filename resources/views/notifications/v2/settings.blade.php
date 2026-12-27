{{-- 通知の設定（v2、G2-b2 #635。R4-3 のモック）。別のページ。入口は利用者メニュー（個人設定）にだけ置く。 --}}
<x-v2.page :title="__('ledger.notification.settings.title')">
    <main class="min-h-0 flex-1 overflow-y-auto p-4">
        <div class="mx-auto w-full max-w-3xl space-y-4">
            <div class="flex items-center gap-2" data-m="設定: 画面">
                <x-mary-icon name="o-bell" class="h-5 w-5" />
                <h1 class="text-xl font-bold">{{ __('ledger.notification.settings.title') }}</h1>
            </div>
            <livewire:notifications.settings :v2="true" />
        </div>
    </main>
</x-v2.page>
