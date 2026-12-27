{{--
    フォルダーの木の権限の印（2026-11-25、案 A）。マイポータルと台帳リスト v2 のツリーが同じ部品を使う。
    フォルダーのアイコンの右下に小さな丸を重ねる。歯車は管理できる、鉛筆はレコードを作り、直せる。
    閲覧のみには印を付けない（旧ポータルの担当フォルダーの欄 MP-C04 と同じ）。読めないフォルダーはアイコンを薄くする。
    色は使わない（design-detail § 15）。意味は title と aria-label に出す。

    level: manage / write / read / none（App\Support\FolderPermissionLevel が決める）
    openExpr: Alpine の式。真ならフォルダーを開いた形にする（台帳リスト v2 の開閉に追従させるとき）
--}}
@props(['level' => 'read', 'openExpr' => null])
@php
    $label = __('ledger.folder_permission.'.$level);
    $badge = ['manage' => 'fa-gear', 'write' => 'fa-pen'][$level] ?? null;
@endphp
<span {{ $attributes->class('relative inline-grid h-4 w-[1.6rem] flex-none place-items-center justify-items-start') }}
      title="{{ $label }}" aria-label="{{ $label }}" role="img" data-ll-folder-permission-mark="{{ $level }}">
    @if ($openExpr)
        <i class="fas fa-folder text-[0.95rem] {{ $level === 'none' ? 'text-base-content/20' : 'text-base-content/45' }}"
           x-bind:class="({{ $openExpr }}) ? 'fa-folder-open' : 'fa-folder'" aria-hidden="true"></i>
    @else
        <i class="fas fa-folder text-[0.95rem] {{ $level === 'none' ? 'text-base-content/20' : 'text-base-content/45' }}" aria-hidden="true"></i>
    @endif
    @if ($badge)
        <span class="absolute right-[0.1rem] bottom-[-5px] grid size-[0.95rem] place-items-center rounded-full bg-base-100 text-[0.58rem] text-base-content ring-1 ring-base-content/35" aria-hidden="true">
            <i class="fas {{ $badge }}"></i>
        </span>
    @endif
</span>
