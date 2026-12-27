@props(['id', 'messages' => []])
{{-- プロフィール v2 の欄の誤り。1 つの欄に 1 文だけ出す。 --}}
@if ($messages)
    <span id="{{ $id }}" class="flex items-start gap-1 text-xs text-error" role="alert" {{ $attributes }}><x-mary-icon name="o-exclamation-triangle" class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ collect($messages)->first() }}</span>
@endif
