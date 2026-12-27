{{-- 検索範囲のファセット（フォルダ、台帳定義、タグの 3 バッジと、名前が一致した候補）。
     旧一覧（index-manager）と新一覧（v2/index-manager）が共有する。
     @include は呼び出し元の変数を引き継ぐ。必要なのは、scopeCandidateGroups、scopeExpandedKinds、
     scopeActiveTokens、scopeNameMatchGroups、totalRecords、totalRecordsLoaded（どれも IndexManager 系の公開プロパティ）。 --}}
@if (!empty($scopeCandidateGroups))
    {{-- ADD-20c §7.4.1: 未反映のあいだ 4 つとも待機表現にする。判定は
         `ledgerSearchSuggest` が window のイベントで配る（帯と同じ 1 本）。 --}}
    <div class="mt-1 w-full rounded-box border border-base-300 bg-base-200/40 px-3 py-2"
         x-data="{
             searchPending: false,
             get scopeCountKnown() {
                 return Object.keys(this.$wire.scopeFacets || {}).length > 0;
             },
         }"
         @ledger-search-pending-changed.window="searchPending = $event.detail.pending"
         data-search-scope-region>
        {{-- タグ ▸ フォルダ ▸ 台帳定義 ▸ レコード。大きい括りから小さい括りへ進む連なりを
             シェブロンで示す。タグはフォルダをまたぐ横断的な括りなので最上位に置く。
             ラベルはツールチップへ回し、バッジはアイコンと数字だけにする。 --}}
        <div class="flex justify-center flex-wrap gap-3 items-center">
            @foreach ($scopeCandidateGroups as $group)
                @php $scopeOpen = in_array($group['kind'], $scopeExpandedKinds, true); @endphp
                @php
                    $scopeTip = $group['total'] > 0
                        ? __('ledger.search_scope.badge_tooltip', ['kind' => $group['label'], 'count' => $group['total']])
                        : __('ledger.search_scope.badge_tooltip_empty', ['kind' => $group['label']]);
                    // 押した 1 つだけを回すため、引数まで含めて対象を絞る。
                    // 引数を省くと 3 つのバッジが同時に回る。
                    $scopeLoadingTarget = "toggleScopeKind('{$group['kind']}')";
                @endphp
                <button type="button"
                        wire:key="scope-badge-{{ $group['kind'] }}"
                        data-search-scope-badge="{{ $group['kind'] }}"
                        {{-- 濃度は大→小の位置を示すので開閉で変えない。
                             開いていることは輪郭とシェブロンで示す。 --}}
                        class="badge badge-info tooltip h-8 flex items-stretch min-w-16 shadow-sm border-none cursor-pointer
                               {{ $group['tint'] }} {{ $scopeOpen ? 'ring-2 ring-info-content/40' : '' }}"
                        wire:click="toggleScopeKind(@js($group['kind']))"
                        wire:loading.attr="disabled"
                        wire:target="{{ $scopeLoadingTarget }}"
                        aria-expanded="{{ $scopeOpen ? 'true' : 'false' }}"
                        aria-label="{{ $scopeTip }}"
                        data-tip="{{ $scopeTip }}">
                    <div class="self-center flex items-center gap-2 text-base-content">
                        <i class="{{ $group['icon'] }} text-info-content/50"></i>
                        {{--
                            ADD-20c §7.4.1: 条件が未反映のあいだは数を出さない。
                            この 4 つは名前の一致数ではなく結果集合のファセットであり
                            （`facetsForDefineIds()`）、結果集合が決まるまで値が存在しない。
                            古い値を残すと、連ねた 4 つが別々の母集団を数える形になる
                            （Issue #360）。待機表現は record-count-badge と揃える。
                        --}}
                        {{--
                            ファセットが届いたかどうかは `$wire.scopeFacets` を直接見る。
                            サーバー側の真偽値を `x-show="… && false"` のように式へ焼き込むと、
                            Livewire の morph で属性の文字列が変わっても Alpine が式を
                            評価し直さないため、待機表現のまま固まる（2026-08-09 実機で確認）。
                            開発規約 の「Alpine スコープ内で Blade の条件分岐を使わない」と同じ形。
                        --}}
                        <span class="font-bold" x-show="!searchPending && scopeCountKnown">{{ $group['total'] }}</span>
                        <span class="font-bold animate-pulse" x-show="searchPending || !scopeCountKnown" x-cloak>…</span>
                        {{-- 開閉には往復があるため、シェブロンをスピナーへ差し替える（Tier 3）。 --}}
                        <i class="fas fa-chevron-{{ $scopeOpen ? 'up' : 'down' }} text-[9px] opacity-60"
                           wire:loading.remove
                           wire:target="{{ $scopeLoadingTarget }}"></i>
                        <span class="loading loading-spinner loading-xs"
                              wire:loading
                              wire:target="{{ $scopeLoadingTarget }}"></span>
                    </div>
                </button>
                <i class="fas fa-filter text-info/30 fa-rotate-270 text-[10px]"></i>
            @endforeach

            {{-- 連なりの終端。ヒットしたレコード件数は絞り込みの
                 行き着く先であり、他の 3 つと同じ群に属する。
                 中身は下の一覧そのものなのでトグルにはしない。
                 直前のシェブロンは上の @foreach が出している。 --}}
            @include('livewire.ledger.partials.record-count-badge', [
                'totalRecords' => $totalRecords,
                'totalRecordsLoaded' => $totalRecordsLoaded,
            ])
        </div>

        @include('livewire.ledger.partials.search-scope-matches', [
            'scopeCandidateGroups' => $scopeCandidateGroups,
            'scopeNameMatchGroups' => $scopeNameMatchGroups,
            'scopeExpandedKinds' => $scopeExpandedKinds,
            'scopeActiveTokens' => $scopeActiveTokens,
        ])
    </div>
@endif
