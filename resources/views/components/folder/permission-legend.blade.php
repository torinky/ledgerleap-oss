{{-- 権限の印の凡例（2026-11-25、案 A）。ツリーの上に 1 行で置く。マイポータルと台帳リスト v2 で同じ。
     閲覧のみ（印なし）は説明しない。読めないフォルダーは薄く出るので、印の無い行と見分けられる（2026-11-26、#647）。 --}}
<p {{ $attributes->class('flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-base-content/60') }}
   aria-label="{{ __('ledger.folder_permission.legend_label') }}" data-ll-folder-permission-legend>
    <span class="inline-flex items-center gap-1 whitespace-nowrap"><x-folder.permission-mark level="manage" />{{ __('ledger.folder_permission.legend_manage') }}</span>
    <span class="inline-flex items-center gap-1 whitespace-nowrap"><x-folder.permission-mark level="write" />{{ __('ledger.folder_permission.legend_write') }}</span>
    <span class="inline-flex items-center gap-1 whitespace-nowrap"><x-folder.permission-mark level="none" /><span class="text-base-content/45">{{ __('ledger.folder_permission.legend_none') }}</span></span>
</p>
