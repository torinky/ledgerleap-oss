{{-- 必須ロールの点検と承認の進み具合の小さな札（「1/2」。#644）。通知とタスクの行で、状態の札の隣に置く。
     数は Ledger::getRequiredRolesProgressDetails() の結果を渡す（ここでは数えない）。必須ロールが無ければ何も出さない。
     まだのロールの名前は title と読み上げで持つ。 --}}
@props([
    'approval' => false,   // true なら承認の分、false なら点検の分
    'done' => 0,
    'total' => 0,
    'pending' => [],       // まだのロールの名前
])
@if ((int) $total > 0)
    @php
        $names = collect($pending)->filter()->implode('、');
        $label = $approval
            ? __('ledger.workflow.roles_progress_approval', ['done' => $done, 'total' => $total])
            : __('ledger.workflow.roles_progress_inspection', ['done' => $done, 'total' => $total]);
        $label .= $names !== '' ? __('ledger.workflow.roles_progress_pending', ['roles' => $names]) : '';
    @endphp
    <x-v2.count native :label="$label" {{ $attributes->merge(['data-m' => '通知: 必須ロールの進み具合']) }}>{{ $done }}/{{ $total }}</x-v2.count>
@endif
