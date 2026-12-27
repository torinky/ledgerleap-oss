{{--
    件数バッジを開いたときに出る中身（ADD-20b / Issue #360）

    設計: 内部の設計メモ §2・§3

    **1 列に混ぜ、チップの見た目だけで分ける**（ADD-20c / 2026-08-09 の指摘）。

    印は 2 つあり、直交する。

    | 印 | 意味 |
    |---|---|
    | 塗りつぶし / 破線の枠 | この検索結果に含まれる / 名前は一致するが含まれない |
    | `#` のアイコンの有無 | 打った語がその名前に含まれる / 含まれない |

    `#` の印が要るのは、**結果集合のファセットには語に当たっていないものも入る**からである。
    `#営業` は台帳の枠組み「営業日報」に当たり、その枠組みのレコードが結果になる。
    すると同じ枠組みに付いた「日次報告」のようなタグもファセットへ入るが、こちらは
    語に当たっていない。印が無いと、なぜそのチップが並んでいるのかが読めない。

    当初は「名前のみ一致」の見出しを立てて段を分けていたが、冗長だった。
    種類（タグ / フォルダ / 台帳の枠組み）ごとに 2 段できるため、3 種を開くと 6 段になる。
    見出しを落とし、区別はチップ自身に持たせる。語はツールチップが持つ
    （`origin_content` / `origin_content_hit` / `origin_name`）。

    ファセットの件数は現在の結果集合に対して数える（Search Patterns / A List Apart）。
    名前だけの一致は、正本 PUCS §2.5 の「正式名を覚えていないが断片だけ思い出せる」場面で
    必要になる。本文にヒットが無くても名前で見つけられなければならないため、消さずに残す。

    **並び順は「結果に含まれるもの → 名前だけ」で固定する。** 混ぜたうえで順序まで崩すと、
    塗りの違いを 1 つずつ確かめないと読めなくなる。
--}}

@php
    $scopeOpen = collect($scopeExpandedKinds ?? []);
    $scopeFacetGroups = collect($scopeCandidateGroups ?? [])
        ->filter(fn ($g) => $scopeOpen->contains($g['kind']) && $g['total'] > 0);
    $scopeNameGroups = collect($scopeNameMatchGroups ?? [])
        ->filter(fn ($g) => $scopeOpen->contains($g['kind']) && $g['total'] > 0);

    // 打った語がその名前に含まれているか。**これが `#` の印を出す条件である。**
    //
    // 結果集合のファセットには、語に当たっていないものも入る。`#営業` は台帳定義
    // 「営業日報」に当たり、その定義のレコードが結果になる。すると同じ定義に付いた
    // 「日次報告」のようなタグもファセットへ入るが、こちらは語に当たっていない。
    // 印を付けないと、なぜそのチップが並んでいるのかが読めない。
    //
    // 突き合わせは名前で行う。トークンは文字列であってオブジェクトを指さない（設計 §1）。
    $scopeTokenList = collect($scopeActiveTokens ?? [])
        ->map(fn ($token) => mb_strtolower(trim((string) $token)))
        ->filter(fn ($token) => $token !== '')
        ->all();
    $scopeHitsToken = function (string $label) use ($scopeTokenList): bool {
        $needle = mb_strtolower(trim($label));

        foreach ($scopeTokenList as $token) {
            if (mb_strpos($needle, $token) !== false) {
                return true;
            }
        }

        return false;
    };

    // その名前そのものが条件に入っているか。入っているチップは押すと**外れる**（トグル）。
    // 絞り込んだ場所で解除できるようにするため（2026-08-09 の実機指摘）。
    $scopeIsApplied = fn (string $label): bool => in_array(mb_strtolower(trim($label)), $scopeTokenList, true);
@endphp

@if ($scopeFacetGroups->isNotEmpty() || $scopeNameGroups->isNotEmpty())
    {{-- バッジ行の直下。あいだに何も挟まない（NN/g: Position the Tab List Above the Panel）。 --}}
    <div class="mt-2 pt-2 border-t border-base-300 flex flex-col gap-2 items-center"
         data-search-scope-matches>

        @foreach ($scopeOpen as $scopeKind)
            @php
                $facetGroup = $scopeFacetGroups->firstWhere('kind', $scopeKind);
                $nameGroup = $scopeNameGroups->firstWhere('kind', $scopeKind);
            @endphp

            @php
                // `scopeNameMatchGroups` は「名前が一致したもの全部」であり、結果集合に
                // 入っているものも含む。段を分けていたあいだは見出しが違いを言っていたが、
                // 1 列に混ぜると同じ名前が 2 回並ぶだけになる（2026-08-09 実機で確認）。
                // ここで差し引き、名前だけのものに絞る。
                // 突き合わせは名前で行う。トークンは文字列であってオブジェクトを指さない（設計 §1）。
                $facetLabels = collect($facetGroup['items'] ?? [])
                    ->map(fn ($item) => mb_strtolower(trim($item['label'])))
                    ->all();
                $nameOnlyItems = collect($nameGroup['items'] ?? [])
                    ->reject(fn ($item) => in_array(mb_strtolower(trim($item['label'])), $facetLabels, true))
                    ->values();
            @endphp

            @if ($facetGroup || $nameOnlyItems->isNotEmpty())
                <div class="flex flex-wrap gap-2 items-center justify-center"
                     wire:key="scope-matches-{{ $scopeKind }}"
                     data-search-scope-group="{{ $scopeKind }}">

                    {{-- 見出しは押したバッジと同じアイコンと語を繰り返し、どのバッジを開いた
                         結果なのかを辿れるようにする。 --}}
                    <span class="text-xs shrink-0 badge badge-info bg-info/60 border-none h-6 gap-1 text-info-content/80">
                        <i class="{{ ($facetGroup ?? $nameGroup)['icon'] }} opacity-60"></i>{{ ($facetGroup ?? $nameGroup)['label'] }}
                    </span>

                    {{-- 本文にヒットしたレコードが属するもの --}}
                    @if ($facetGroup)
                        @foreach ($facetGroup['items'] as $item)
                            @php
                                $itemHitsToken = $scopeHitsToken($item['label']);
                                $itemApplied = $scopeIsApplied($item['label']);
                            @endphp
                            {{-- 未適用ならトークンを追加する。置換にはしない（設計 §2、W-2）。
                                 適用中なら押すと外れる。 --}}
                            <button type="button"
                                    @class([
                                        'badge badge-md gap-1 py-3 cursor-pointer',
                                        'badge-secondary border-none' => ! $itemApplied,
                                        'badge-primary border-2 border-primary-content/40 font-bold' => $itemApplied,
                                    ])
                                    wire:key="scope-facet-{{ $scopeKind }}-{{ $item['id'] }}"
                                    wire:click="{{ $itemApplied ? 'removeScopeToken' : 'applyScopeToken' }}(@js($item['label']))"
                                    data-search-scope-origin="content"
                                    data-search-scope-hit="{{ $itemHitsToken ? '1' : '0' }}"
                                    data-search-scope-applied="{{ $itemApplied ? '1' : '0' }}"
                                    title="{{ $itemApplied
                                        ? __('ledger.search_scope.applied_toggle')
                                        : ($itemHitsToken
                                            ? __('ledger.search_scope.origin_content_hit')
                                            : __('ledger.search_scope.origin_content')) }}">
                                @if ($itemHitsToken)
                                    <i class="fas fa-hashtag text-[9px] opacity-70"></i>
                                @endif
                                <span>{{ $item['label'] }}</span>
                                @if ($itemApplied)
                                    <i class="fas fa-xmark text-[10px] opacity-80"></i>
                                @endif
                            </button>
                        @endforeach

                        @if ($facetGroup['overflow'] > 0)
                            <span class="badge badge-ghost badge-md py-3 opacity-70">
                                <span title="{{ __('ledger.search_scope.overflow', ['count' => $facetGroup['overflow']]) }}"><span aria-hidden="true">+{{ $facetGroup['overflow'] }}</span><span class="sr-only">{{ __('ledger.search_scope.overflow', ['count' => $facetGroup['overflow']]) }}</span></span>
                            </span>
                        @endif
                    @endif

                    {{-- 名前だけが一致したもの。見出しは立てず、破線と `#` のアイコンで区別する。 --}}
                    @if ($nameOnlyItems->isNotEmpty())
                        @foreach ($nameOnlyItems as $item)
                            @php $itemApplied = $scopeIsApplied($item['label']); @endphp
                            <button type="button"
                                    @class([
                                        'badge badge-md gap-1 py-3 cursor-pointer',
                                        'bg-transparent border border-dashed border-base-content/40 text-base-content/70 hover:border-secondary hover:text-secondary' => ! $itemApplied,
                                        'badge-primary border-2 border-dashed border-primary-content/40 font-bold' => $itemApplied,
                                    ])
                                    wire:key="scope-name-{{ $scopeKind }}-{{ $item['id'] }}"
                                    wire:click="{{ $itemApplied ? 'removeScopeToken' : 'applyScopeToken' }}(@js($item['label']))"
                                    data-search-scope-origin="name"
                                    data-search-scope-hit="1"
                                    data-search-scope-applied="{{ $itemApplied ? '1' : '0' }}"
                                    title="{{ $itemApplied
                                        ? __('ledger.search_scope.applied_toggle')
                                        : __('ledger.search_scope.origin_name') }}">
                                <i class="fas fa-hashtag text-[9px] opacity-70"></i><span>{{ $item['label'] }}</span>
                                @if ($itemApplied)
                                    <i class="fas fa-xmark text-[10px] opacity-80"></i>
                                @endif
                            </button>
                        @endforeach

                        @if (($nameGroup['overflow'] ?? 0) > 0)
                            <span class="badge badge-md py-3 bg-transparent border border-dashed border-base-content/25 text-base-content/50">
                                <span title="{{ __('ledger.search_scope.overflow', ['count' => $nameGroup['overflow']]) }}"><span aria-hidden="true">+{{ $nameGroup['overflow'] }}</span><span class="sr-only">{{ __('ledger.search_scope.overflow', ['count' => $nameGroup['overflow']]) }}</span></span>
                            </span>
                        @endif
                    @endif

                    {{-- グループの ×。その種類に一致しているトークンをまとめて外す。 --}}
                    @if (!empty($scopeActiveTokens ?? []))
                        {{-- 当たり判定を 24px 角まで広げる（2026-08-09 実機指摘）。理由は
                             `search-scope-active.blade.php` の同じ箇所に書いた。 --}}
                        <button type="button"
                                class="opacity-70 hover:opacity-100 cursor-pointer leading-none
                                       flex items-center justify-center w-6 h-6 rounded-full
                                       hover:bg-base-content/10"
                                wire:click="removeScopeKind(@js($scopeKind))"
                                aria-label="{{ __('ledger.search_scope.remove_kind', ['kind' => ($facetGroup ?? $nameGroup)['label']]) }}"
                                title="{{ __('ledger.search_scope.remove_kind', ['kind' => ($facetGroup ?? $nameGroup)['label']]) }}">
                            <i class="fas fa-xmark text-xs"></i>
                        </button>
                    @endif
                </div>
            @endif
        @endforeach

        {{-- 候補は権限で絞られる。0 件の解釈を誤らせないよう明示する（設計 W-9）。 --}}
        <p class="text-[10px] opacity-50 max-w-2xl text-center">
            {{ __('ledger.search_scope.permission_note') }}
        </p>
    </div>
@endif
