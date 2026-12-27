{{-- 元の台帳の 1 件（候補の行と、元が決まっているときの札で共有）。モック v13: スペース、フォルダーのパス、秘密区分、閲覧できるか。
     閲覧できない元は説明を出さない（$c['description'] が null）。 --}}
<div class="{{ $fixed ? 'mt-1 flex flex-wrap items-start gap-2 rounded-box border border-base-300 bg-base-200/50 p-2' : '' }}" data-define="source-card">
    @if ($fixed)<x-mary-icon name="o-book-open" class="h-5 w-5 flex-none"/>@endif
    <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
            <span class="font-medium">{{ $c['title'] }}</span>
            <span class="badge border-base-300 bg-base-300 text-base-content badge-sm">{{ __('ledger.define_v2.create.columns_count', ['count' => $c['columns']]) }}</span>
            @if ($c['level'] !== 'public')<span class="badge badge-warning badge-sm">{{ $c['level_label'] }}</span>@endif
        </div>
        <div class="flex min-w-0 flex-wrap items-center gap-x-2 text-xs text-base-content/60">
            <span class="inline-flex items-center gap-1"><x-mary-icon name="o-building-office-2" class="h-3 w-3 flex-none"/>{{ $c['space'] }}</span>
            <span class="min-w-0 truncate">{{ $c['path'] }}</span>
        </div>
        <div class="mt-0.5 flex items-start gap-1 text-xs {{ $c['readable'] ? 'text-base-content/70' : 'text-warning' }}">
            <x-mary-icon :name="$c['readable'] ? 'o-eye' : 'o-lock-closed'" class="mt-0.5 h-3.5 w-3.5 flex-none"/>
            <span>{{ $c['readable'] ? __('ledger.define_v2.create.readable') : __('ledger.define_v2.create.unreadable') }}</span>
        </div>
        @if ($c['readable'] && ($c['description'] ?? '') !== '')
            <p class="mt-0.5 line-clamp-2 text-xs text-base-content/60">{{ \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', preg_replace('/^[#>\-*\s]+/mu', '', strip_tags($c['description'])))), 120) }}</p>
        @endif
    </div>
    @if ($fixed)
        <button type="button" class="btn btn-ghost btn-xs flex-none" wire:click="clearSource"><x-mary-icon name="o-arrow-path" class="h-3 w-3"/>{{ __('ledger.define_v2.create.source_change') }}</button>
    @endif
</div>
