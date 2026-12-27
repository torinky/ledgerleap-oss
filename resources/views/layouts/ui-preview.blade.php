<!DOCTYPE html>
<html lang="ja" data-theme="corporate">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'UI 試作' }}</title>
    @vite(['resources/sass/app.scss', 'resources/css/ledger-list-v2.css', 'resources/css/ledger-view-prefs.css'])

</head>
<body class="overflow-hidden bg-base-200 text-base-content">
    {{ $slot }}

    {{-- production の layout と同じく @livewireScriptConfig を出し、MaryUI 部品の wire:key による
         Livewire 自動アセット注入（二重読み込み）を抑える。 --}}
    @livewireScriptConfig
    @vite(['resources/js/app.js'])

    <script>
        /*
         * S1 骨格のための最小クライアント側処理。
         * 状態（検索・ドロワー・ページング）は Livewire へ移した（App\Livewire\UiPreview\LedgerListMock）。
         * ここには、Livewire に載せる必要の無い局所的な見た目処理だけを残す。
         */
        (function () {
            function llSync() {
                const head = document.getElementById('ll-define-head');
                const root = document.querySelector('.ll-shell');
                const searchband = document.getElementById('ll-searchband');
                if (!head || !root) { return; }
                root.style.setProperty('--ll-sec-head-h', head.offsetHeight + 'px');
                root.style.setProperty('--ll-chrome-h', (3.375 * 16 + (searchband ? searchband.offsetHeight : 96)) + 'px');
            }

            window.llOpenModal = function () {
                const dlg = document.getElementById('preview-modal');
                if (dlg) {
                    dlg.classList.add('modal-open');
                    if (typeof dlg.showModal === 'function') { dlg.showModal(); }
                }
            };

            window.llFireToast = function () {
                window.dispatchEvent(new CustomEvent('mary-toast', {
                    detail: { toast: {
                        title: '保存しました',
                        description: '現在の検索条件を保存しました（ダミー）',
                        css: 'alert-success',
                        icon: '<i class="fa-solid fa-check"></i>',
                        position: 'toast-top toast-end',
                        timeout: 8000,
                    } },
                }));
            };

            document.addEventListener('DOMContentLoaded', function () {
                llSync();
                window.addEventListener('resize', llSync);
            });

            // Livewire 再描画（morph）のあとにも --ll-chrome-h / --ll-sec-head-h を再同期する。
            document.addEventListener('livewire:init', function () {
                Livewire.hook('morphed', function () { llSync(); });
            });
        })();
    </script>
</body>
</html>
