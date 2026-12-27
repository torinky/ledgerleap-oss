{{-- v2 部品: date。一覧の日付の列。日だけを出し、時刻は title で見せる。at は「Y-m-d H:i」の文字。 --}}
@props(['at'])
@if ($at !== '')<time datetime="{{ str_replace(' ', 'T', $at) }}" title="{{ $at }}" {{ $attributes->class('whitespace-nowrap font-mono text-xs tabular-nums text-base-content/70') }}>{{ substr($at, 0, 10) }}</time>@endif
