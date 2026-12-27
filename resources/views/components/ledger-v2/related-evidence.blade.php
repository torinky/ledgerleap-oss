@props([
    // 関連レコード（台帳定義を読み込み済み）と、当たった手がかり（`RelatedLedgerService::discover()` の hits）。
    'ledger',
    'hits' => [],
])
{{-- つながりの根拠。どの列に何と書かれているかを、前後の文を添えて出す。一致した文字だけに印を付ける。
     内容が近いだけの記録は、共通する語か、本文の書き出しを出す。近さの割合は、ほとんどの記録が同じ値になり比べられないので出さない。 --}}
@foreach (\App\Services\Ledger\RelatedEvidence::for($ledger, $hits) as $e)
    <span class="ll-evidence" data-ll-reason="{{ $e['kind'] }}">
        @if ($e['kind'] === 'word')
            <span class="ll-evidence-col">{{ __('ledger.v2_related.evidence_words') }}</span>
            @foreach ($e['words'] as $word)<mark>{{ $word }}</mark> @endforeach
        @else
            @if (($e['column'] ?? '') !== '')<span class="ll-evidence-col">{{ $e['column'] }}</span>@endif
            <span>{{ $e['before'] }}@if ($e['match'] !== '')<mark>{{ $e['match'] }}</mark>@endif{{ $e['after'] }}</span>
        @endif
    </span>
@endforeach
