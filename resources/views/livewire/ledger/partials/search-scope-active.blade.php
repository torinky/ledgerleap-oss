{{--
    検索範囲で絞り込み中のトークン表示とリセット（ADD-20b / Issue #360）

    設計: 内部の設計メモ §6

    Helios の applied filters は Container / Label / Tag list / Bulk clear の 4 要素からなり、
    Bulk clear を必須と定めている。ここはその Label + Tag list + Bulk clear にあたる。

    総称は「検索範囲」であり「グループ名」ではない。後者は ledger.forms.form.group_name
    （台帳定義のフォーム項目グループ）で既に別の意味を持つ。
--}}

@if (!empty($scopeActiveTokens))
    <div class="flex flex-wrap gap-2 items-center justify-center pb-2 md:pb-0" data-search-scope-active>
        <span class="text-xs shrink-0">
            <i class="fas fa-filter mr-1 opacity-50"></i>{{ __('ledger.search_scope.active_heading') }}
        </span>

        @foreach ($scopeActiveTokens as $token)
            <div class="badge badge-secondary badge-md gap-1 py-3 shadow-sm border-none"
                 wire:key="scope-active-{{ md5($token) }}">
                <span class="font-bold">#{{ $token }}</span>
                {{--
                    当たり判定を 24px 角まで広げる（2026-08-09 実機指摘）。
                    以前は 13×14px で、文字のある「すべてクリア」だけが操作に見え、
                    個別の解除が存在しないと受け取られていた。
                    `-mr-1` は広げた padding のぶんチップが間延びしないよう戻すためのもの。
                --}}
                <button type="button"
                        class="opacity-80 hover:opacity-100 cursor-pointer leading-none
                               flex items-center justify-center w-6 h-6 -mr-1 rounded-full
                               hover:bg-secondary-content/20"
                        wire:click="removeScopeToken(@js($token))"
                        aria-label="{{ __('ledger.search_scope.remove_token') }}"
                        title="{{ __('ledger.search_scope.remove_token') }}">
                    <i class="fas fa-xmark text-xs"></i>
                </button>
            </div>
        @endforeach

        {{-- 「すべてクリア」は畳んだ状態でも見える位置に置く（設計 W-8）。
             現状の clearSearch() は search を空にするだけでフォルダと台帳の選択が残るため、
             その穴を埋めるのが本ボタンである（設計 §6）。 --}}
        <button type="button"
                class="btn btn-xs btn-ghost text-error gap-1"
                wire:click="clearAllConditions"
                title="{{ __('ledger.search_scope.clear_all_tooltip') }}">
            <i class="fas fa-rotate-left text-[10px]"></i>
            {{ __('ledger.search_scope.clear_all') }}
        </button>
    </div>
@endif
