{{-- v2 部品: empty-state（P1 #598、旧の置き場所 components/ledger-v2/empty-state）。引数は下の @props のとおり。
     状態: action と action-click があればボタンを 1 つ出す。スロットがあれば、その下に入口を並べる。
     表示の設定: 文字は text-sm と text-base に、ボタンは ll-tap-secondary に従う。色は base-content の不透明度で、明暗に追従する。 --}}
@props([
    'icon' => 'fa-folder-open',
    'title' => '',
    'body' => '',
    'action' => null,
    'actionIcon' => null,
    // ボタンを押したときの Alpine の式（$wire.xxx など）。
    'actionClick' => null,
])
{{-- 新一覧の空の状態（モック v15 の .emptybox）。中央に大きなアイコン、見出し、説明、ボタンを 1 つ。
     未選択、条件に合う記録が 0 件、枠組みが 0 件の 3 つで使う。旧一覧と共有の x-ledger.alert は使わない（閉じられる黄色の帯になるため）。 --}}
<div {{ $attributes->class('flex flex-col items-center gap-1 px-4 py-12 text-center text-base-content/70') }}>
    <i class="fas {{ $icon }} text-2xl" aria-hidden="true"></i>
    <h4 class="mt-2 text-base font-bold text-base-content">{{ $title }}</h4>
    <p class="text-sm">{{ $body }}</p>
    @if ($action && $actionClick)
        <button type="button" class="btn btn-sm mt-2 ll-tap-secondary" @click="{{ $actionClick }}">
            @if ($actionIcon)<i class="fas {{ $actionIcon }}" aria-hidden="true"></i>@endif
            {{ $action }}
        </button>
    @endif
    {{-- ボタンの代わり、または並べて出す入口（リンクなど）。記録が 0 件の台帳の「新規追加」に使う（#590）。 --}}
    @if ($slot->isNotEmpty())
        <div class="mt-2 flex flex-wrap items-center justify-center gap-2">{{ $slot }}</div>
    @endif
</div>
