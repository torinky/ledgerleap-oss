@props(['runId' => null])

{{-- 台帳リストの注意（#501 §2.6）。CSV 取り込みの実行中だけ出す。説明ブロックとは独立している。
     実行中の取り込みの番号は呼び出し側が渡す（ここではクエリを投げない）。 --}}
@if ($runId)
    <div role="alert" {{ $attributes->class(['alert alert-warning', 'mt-4' => ! $attributes->has('class')]) }} data-testid="ledger-import-running-notice">
        <i class="fas fa-triangle-exclamation"></i>
        <div>
            <div class="font-bold">{{ __('ledger.import_edit.list_notice', ['id' => $runId]) }}</div>
            <div class="text-sm">{{ __('ledger.import_edit.list_notice_detail') }}</div>
        </div>
    </div>
@endif
