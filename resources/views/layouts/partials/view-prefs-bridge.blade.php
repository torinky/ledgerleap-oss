{{-- G1 外枠（#628、R3 の答え）: 旧のレイアウト（layouts.app、appWithDrawer）にも、利用者メニューの「表示の設定」を効かせる橋。
     ledger_v2 が ON のときだけ呼ぶ。保存は ViewSettingsMenu（LedgerListPreferences）が行い、ここは画面の属性だけ書き換える。
     文字の大きさは html の font-size（rem 指定の部品が追従する）。操作の大きさは body の data-density に書く。
     data-density が効く CSS は resources/css/ledger-view-prefs.css（G1-b #629 で ledger-list-v2.css から切り出した）。
     旧のレイアウトは ledger_v2 が ON のときだけ、それを読む。 --}}
@auth
    @php($llPrefs = app(\App\Services\Ledger\LedgerListPreferences::class)->forUser(auth()->user()))
    <script>
        (function () {
            var apply = function (density, text) {
                document.body.dataset.density = density;
                document.documentElement.style.fontSize = text === 'large' ? '115%' : '';
            };
            apply(@js($llPrefs['density']), @js($llPrefs['text_size']));
            window.addEventListener('ll-view-prefs', function (e) { apply(e.detail.density, e.detail.text); });
        })();
    </script>
@endauth
