{{-- プロフィール v2 の「はじめに」の中身（#671）。押したあとは、いつ出るかとマイポータルへの道に変わる。 --}}
<div class="flex flex-wrap items-center gap-3">
    @if (! $reopened)
        <button type="button" class="btn btn-soft ll-tap-secondary" wire:click="reopen" wire:loading.attr="disabled" data-m="はじめに: 表示">
            <x-mary-icon name="o-information-circle" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.intro.show') }}
        </button>
    @endif
    <div role="status" class="flex flex-wrap items-center gap-3" @if ($reopened) data-m="はじめに: 表示した後" @endif>
        @if ($reopened)
            <span class="flex items-center gap-2 text-sm"><x-mary-icon name="o-check" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.intro.shown') }}</span>
            <a class="btn btn-soft ll-tap-secondary" href="{{ $portalUrl }}"><x-mary-icon name="o-arrow-right" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.intro.open_portal') }}</a>
        @endif
    </div>
</div>
