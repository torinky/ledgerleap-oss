@props(['name', 'label', 'id' => null, 'type' => 'text', 'value' => null, 'readonly' => false, 'messages' => [], 'part' => null])
{{-- プロフィール v2 の入力 1 つ（ラベル、欄、誤り）。閲覧のみの欄は name を持たず、送らない。 --}}
@php($fieldId = $id ?? 'pf-'.str_replace('_', '-', $name))
<div class="fieldset" @if ($part) data-m="{{ $part }}" @endif>
    <label for="{{ $fieldId }}" class="fieldset-legend text-xs">{{ $label }}</label>
    <input id="{{ $fieldId }}" type="{{ $type }}" @if (! $readonly) name="{{ $name }}" @endif @if ($type !== 'password') value="{{ $value }}" @endif
           @readonly($readonly) @if ($messages) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif
           {{ $attributes->class(['input w-full', 'bg-base-200/60' => $readonly, 'input-error' => (bool) $messages]) }}>
    <x-profile.v2.error :id="$fieldId.'-error'" :messages="$messages" :data-m="$part ? $part.'の誤り' : null" />
</div>
