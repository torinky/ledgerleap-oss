<x-mail::message>

## {{ __('ledger.mail.greeting.hang_file_alert') }}

{{ __('ledger.mail.body.line1.hang_file_alert') }}

@foreach ($counts as $category => $count)
* **{{ $category }}**: {{ $count }} 件
@endforeach

@if ($rows->isNotEmpty())
**{{ __('ledger.mail.label.hang_file_alert_rows') }}**

@foreach ($rows as $row)
- ID {{ $row->id }} / {{ $row->ledger_id }} / {{ $row->filename }} / {{ $row->status->value }} / {{ optional($row->last_progress_at)->format('Y-m-d H:i:s') ?? '-' }}
@endforeach
@endif

@if ($hiddenCount > 0)
{{ __('ledger.mail.label.hang_file_alert_hidden', ['count' => $hiddenCount]) }}
@endif

{{ __('ledger.mail.body.line2.hang_file_alert') }}

<x-mail::button :url="$adminUrl">
{{ __('ledger.mail.action.hang_file_alert_admin') }}
</x-mail::button>

{{ __('ledger.mail.footer.hang_file_alert') }}<br>
{{ config('app.name') }}
</x-mail::message>
