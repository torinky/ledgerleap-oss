<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? $attributes->get('title') ?? 'page' }} | {{ config('ledgerleap.branding.app_name', config('app.name', 'LedgerLeap')) }}</title>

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
                document.documentElement.setAttribute("data-theme", "{{ config('daisyui.themes.dark') }}");
            } else {
                document.documentElement.classList.remove('dark');
                document.documentElement.setAttribute("data-theme", "{{ config('daisyui.themes.light') }}");
            }
        })();
    </script>

    <!-- Fonts -->
    {{--    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700&display=swap"> --}}

    <!-- Styles  Scripts -->
    @vite(['resources/sass/app.scss'])
    @if (config('ledgerleap.features.ledger_v2'))
        {{-- 表示の設定の橋（view-prefs-bridge）が書く data-density に、操作の大きさを効かせる（G1-b #629）。 --}}
        @vite(['resources/css/ledger-view-prefs.css'])
    @endif
    @stack('stylesheets')

</head>

<body class="font-sans antialiased {{ $attributes->get('class') }}">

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
    @if (! empty($adminAnnouncements) && ! request()->routeIs('notifications.index', 'ledger.index', 'ledgersByFolderId', 'ledgersByDefineId', 'ledgerDefine.index', 'ledgerDefinesByFolderId'))
        <x-admin.announcement-stack :announcements="$adminAnnouncements" />
    @endif

    <div class="fixed top-0 w-full z-60">
        @include('layouts.daisyuiNavigation', ['showDrawerButton' => true, 'standaloneViewSettings' => (bool) config('ledgerleap.features.ledger_v2')])

        @if (isset($header))
            <!-- Page Heading -->
            <header class=" {{ $header->attributes->get('class') }}">
                <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                    {{ $header }}
                </div>
            </header>
        @endif
    </div>


    {{--        <div class="drawer drawer-mobile"> --}}
    <div class="drawer xl:drawer-open" style="padding-top: 5rem;">

        <input id="app-drawer" type="checkbox" class="drawer-toggle" />

        {{--
            サイドバー幅をレスポンシブに変化させる。
            xl: 256px (w-64) / 2xl: 288px (w-72) / 3xl+: 320px (w-80)
            コンテンツ領域 (pl) も同じ幅を確保する。
        --}}
        <main class="drawer-content min-h-screen xl:pl-64 2xl:pl-72">
            {{ $slot }}
        </main>
        {{-- NAV-05: drawer-side は共通部品化。xl 以上は常設サイドバーのため閉じるボタンを隠す。 --}}
        <x-folder-drawer-side :persistent-at-xl="true">
            {{ $drawer ?? '' }}
        </x-folder-drawer-side>
    </div>

    {{-- グローバルモーダル --}}
    @livewire('attached-file.text-preview-modal')

    <div class="xl:pl-64 2xl:pl-72 relative">
        @include('partials.app-footer')
    </div>

    @if (config('ledgerleap.features.ledger_v2'))
        @include('layouts.partials.view-prefs-bridge')
    @endif
    <x-ledger.import-edit-confirm />
    @stack('scripts')
    @livewireScriptConfig
    @vite(['resources/js/app.js'])
</body>

</html>
