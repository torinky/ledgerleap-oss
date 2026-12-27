{{-- 問い合わせへの対応の、一覧のダイアログの 1 行。行き先の無い行はリンクにしない。フォルダーの行は、管理する人とアクセスと権限も開ける。 --}}
@php
    $t = 'ledger.portal_v2.owner.';
    $icon = ['folders' => 'o-folder', 'defines' => 'o-book-open', 'records' => 'o-book-open', 'marks' => 'o-view-columns'][$kind];
@endphp
<li class="flex min-h-[max(var(--ll-hit),var(--ll-row-h))] flex-wrap items-center gap-x-3 gap-y-1 text-sm" wire:key="portal-owner-{{ $kind }}-{{ $item['id'] }}">
    <span class="flex min-w-0 items-center gap-1.5">
        <x-mary-icon :name="$icon" class="h-4 w-4 flex-none text-base-content/60" />
        @if ($item['url'])<x-v2.text-link :href="$item['url']" arrow>{{ $item['name'] }}</x-v2.text-link>@else<span class="min-w-0 break-words">{{ $item['name'] }}</span>@endif
        @isset($item['count'])<x-v2.count show-zero :value="$item['count']" />@endisset
    </span>
    @if ($kind === 'folders')
        <button type="button" class="btn btn-soft btn-sm" title="{{ __($t.'others_title', ['name' => $item['name']]) }}" wire:click="openPeople({{ $item['id'] }})" data-m="情報オーナー: 一緒に管理する人"><x-mary-icon name="o-user-group" class="h-4 w-4 flex-none" />{{ __($t.'others') }}<x-v2.count show-zero :value="$item['others']" /></button>
        <button type="button" class="btn btn-soft btn-sm" title="{{ __($t.'access_title', ['name' => $item['name']]) }}" @click="$wire.showList = false; $dispatch('portal-open-access', { id: {{ $item['id'] }} })"><x-mary-icon name="o-shield-check" class="h-4 w-4 flex-none" />{{ __($t.'access') }}</button>
    @endif
</li>
