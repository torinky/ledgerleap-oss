@props(['saved' => false, 'part'])
{{-- プロフィール v2 の保存と、保存した知らせ（2 秒で消える）。 --}}
<div class="flex flex-wrap items-center gap-3">
    <button type="submit" class="btn btn-primary ll-tap-primary" data-m="{{ $part }}"><x-mary-icon name="o-check" class="h-5 w-5 shrink-0" />{{ __('Save') }}</button>
    @if ($saved)
        <span class="text-sm text-base-content/70" role="status" x-data="{ show: true }" x-show="show" x-transition x-init="setTimeout(() => show = false, 2000)">{{ __('Saved.') }}</span>
    @endif
</div>
