<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    {{-- 題が「A | 製品名」の形に収まらない画面は documentTitle に製品名を除いた題を渡す。製品名は「 - 」で続ける（記録の詳細。#636 S3）。 --}}
    <title>@if (! empty($documentTitle)){{ $documentTitle }} - @else{{ $title ?? $attributes->get('title') ?? 'page' }} | @endif{{ config('ledgerleap.branding.app_name', config('app.name', 'LedgerLeap')) }}</title>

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
    @vite(['resources/sass/app.scss', 'resources/css/ledger-list-v2.css', 'resources/css/ledger-view-prefs.css', 'resources/css/ledger-form-v2.css'])
    @stack('stylesheets')

</head>

{{-- 台帳リスト再設計（#503）の新一覧のレイアウト。
     appWithDrawer と違い、画面全体を使う（トップバー、検索バンド、レール、一覧が重なる）。
     トップバーは既存のナビを流用する。高さは .ll-shell の --ll-topbar-h で受ける。 --}}
<body class="font-sans antialiased overflow-hidden bg-base-200 text-base-content {{ $attributes->get('class') }}">

    <x-mary-loading wire:loading.delay class="text-primary fixed top-0 w-full h-1 z-110" />

    <div x-data>
        <template x-teleport="body">
            <x-mary-toast />
        </template>
    </div>

    @auth
        @if (tenancy()->initialized)
            <livewire:ledger.import-progress-toast />
        @endif
    @endauth

    {{ $slot }}

    @livewire('attached-file.text-preview-modal')
    <x-ledger.import-edit-confirm />
    @stack('scripts')
    @livewireScriptConfig
    @vite(['resources/js/app-v2.js'])
</body>

</html>
