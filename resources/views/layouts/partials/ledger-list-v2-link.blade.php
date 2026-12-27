{{-- 台帳リスト再設計 (#503) の新一覧へのリンク。フラグ ledger_v2 が ON のときだけ呼ばれる。 --}}
<li>
    <a href="{{ route('ledgerV2.index', ['tenant' => tenant()->id]) }}" @class(['menu-active' => request()->routeIs('ledgerV2.*')])>
        <x-mary-icon name="o-sparkles" class="w-4 h-4" />
        {{ __('ledger.navigation.list_v2') }}
    </a>
</li>
