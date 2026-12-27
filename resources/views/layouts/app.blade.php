<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? ($attributes->get('title') ?? 'page') }} | {{ config('ledgerleap.branding.app_name', config('app.name', 'LedgerLeap')) }}</title>

    <link rel="icon" href="{{ asset(config('ledgerleap.branding.favicon', 'favicon.svg')) }}">
    <link rel="apple-touch-icon" href="{{ asset(config('ledgerleap.branding.favicon', 'favicon.svg')) }}">
    <meta name="theme-color" content="#3b82f6">

    <script>
        // On page load or when changing themes, best to add inline in `head` to avoid FOUC.
        (function() {
            // 'theme' キーでローカルストレージからテーマを取得
            const theme = localStorage.getItem('theme');
            // OSのダークモード設定をフォールバックとして使用
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            // ローカルストレージに設定があればそれを使い、なければOSの設定に従う
            const isDark = theme === 'dark' || (!theme && prefersDark);

            if (isDark) {
                // FilamentとTailwind用の 'dark' クラスを適用
                document.documentElement.classList.add('dark');
                // DaisyUI用のテーマ属性を設定
                document.documentElement.setAttribute('data-theme', '{{ config('daisyui.themes.dark') }}');
            } else {
                document.documentElement.classList.remove('dark');
                document.documentElement.setAttribute('data-theme', '{{ config('daisyui.themes.light') }}');
            }
        })();
    </script>
    <!-- Fonts -->
    {{--        <link rel="preconnect" href="https://fonts.bunny.net"> --}}
    {{--        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" /> --}}

    <!-- Scripts -->
    @vite(['resources/sass/app.scss'])
    @if (config('ledgerleap.features.ledger_v2'))
        {{-- 表示の設定の橋（view-prefs-bridge）が書く data-density に、操作の大きさを効かせる（G1-b #629）。 --}}
        @vite(['resources/css/ledger-view-prefs.css'])
    @endif
    @stack('stylesheets')


</head>

<body class="font-sans antialiased {{ $attributes->get('class') ?? 'bg-base-200' }}">

    {{-- Tier 0: Global Progress Bar (Livewire通信中のみ表示) --}}
    <x-mary-loading wire:loading.delay class="text-primary fixed top-0 w-full h-1 z-110" />

    <div x-data>
        <template x-teleport="body">
            <x-mary-toast />
        </template>
    </div>

    {{-- #498 §3 スプリント 3b: 本人の CSV 取り込みの進行を、どの画面でも右上に出す。
         ナビゲーションの下に置く（top-24）。テナント文脈が無い画面（central route）では出さない
         （BelongsToTenant のスコープが効かないままクエリを投げないため）。 --}}
    @auth
        @if (tenancy()->initialized)
            <livewire:ledger.import-progress-toast />
        @endif
    @endauth

    @php($adminAnnouncements = app(\App\Services\AdminAnnouncementService::class)->notificationCenterAnnouncements())
    @if (! empty($adminAnnouncements) && ! request()->routeIs('notifications.index'))
        <x-admin.announcement-stack :announcements="$adminAnnouncements" />
    @endif

    {{--
        NAV-05: テナントに紐づく画面のみ、フォルダツリーのグローバルドロワーを搭載する。
        appWithDrawer.blade.php と異なり xl 以上でも常設化せず、常にオーバーレイとして開閉する
        （drawer クラスに xl:drawer-open を付けない）。ツリー本体は Livewire lazy 属性で
        遅延ロードし、ドロワーを開く（checkbox が checked になり画面内に入る）まで
        フォルダ取得クエリを発行しない。テナントを持たないセントラル系画面（マイポータル選択等）
        ではドロワー自体を出さない。
    --}}
    @if (tenant())
        <div class="drawer">
            <input id="app-drawer" type="checkbox" class="drawer-toggle" />
            <div class="drawer-content min-h-screen">
                @include('layouts.daisyuiNavigation', ['showDrawerButton' => true, 'drawerAlwaysOverlay' => true, 'standaloneViewSettings' => (bool) config('ledgerleap.features.ledger_v2')])

                <!-- Page Heading -->
                @if (isset($header))
                    <header class=" {{ $header->attributes->get('class') }}">
                        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                            {{ $header }}
                        </div>
                    </header>
                @endif

                <!-- Page Content -->
                <main>
                    {{ $slot }}
                </main>
            </div>
            <x-folder-drawer-side :persistent-at-xl="false">
                <div class="w-full min-w-0">
                    {{--
                        tenant-id を明示的に渡す（#[Lazy] + tenant トラップ対策）。
                        lazy 化された子コンポーネントの初回ロードは Livewire の汎用 update
                        エンドポイントへの POST となり、{tenant} ルートパラメータを持たないため
                        request()->route() 経由の解決に失敗する。mount パラメータとして渡した
                        値は lazy の dehydrate/rehydrate を跨いで保持されるため、これが唯一
                        確実にテナントを伝搬できる経路になる。
                    --}}
                    <livewire:folder.tree lazy :click-navigates-to-ledger-list="true" :tenant-id="tenant()->id" wire:key="global-folder-tree-drawer" />
                </div>
            </x-folder-drawer-side>
        </div>
    @else
        <div class="min-h-screen">
            @include('layouts.daisyuiNavigation', ['standaloneViewSettings' => (bool) config('ledgerleap.features.ledger_v2')])

            <!-- Page Heading -->
            @if (isset($header))
                <header class=" {{ $header->attributes->get('class') }}">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endif

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>
        </div>
    @endif
    @if (config('ledgerleap.features.ledger_v2'))
        @include('layouts.partials.view-prefs-bridge')
    @endif
    <x-ledger.import-edit-confirm />
    @include('partials.app-footer')
    @stack('scripts')
    @livewireScriptConfig
    @vite([request()->routeIs('ledgerDefine.edit', 'notifications.index') ? 'resources/js/app-with-sortable.js' : 'resources/js/app.js'])
    <script>
        // テーマを適用する関数
        function applyTheme() {
            const theme = localStorage.getItem('theme');
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            const isDark = theme === 'dark' || (!theme && prefersDark);

            if (isDark) {
                document.documentElement.classList.add('dark');
                document.documentElement.setAttribute('data-theme', '{{ config('daisyui.themes.dark') }}');
            } else {
                document.documentElement.classList.remove('dark');
                document.documentElement.setAttribute('data-theme', '{{ config('daisyui.themes.light') }}');
            }
        }

        // Livewireのページ遷移後にテーマを再適用
        document.addEventListener('livewire:navigated', applyTheme);
    </script>
    @livewire('attached-file.text-preview-modal')
</body>

</html>
