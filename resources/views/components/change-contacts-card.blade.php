@props(['contacts'])
{{-- 変更の問い合わせ先の部品（DF-H09、Q24）。アクセスと権限のパネルと、読めない台帳の「変更を頼む人を見る」の層が共有する。 --}}
@php
    $holders = $contacts['holders'];
    $holderTotal = $holders->count();
    $showFilter = $holderTotal > \App\Services\ChangeContactService::FILTER_THRESHOLD;
    $unknown = __('ledger.change_contacts.unknown');
@endphp
<x-mary-card class="bg-base-100 border border-base-300 shadow" shadow data-pd-contacts>
    <x-slot:title>
        <div class="flex items-start gap-3">
            <x-mary-icon name="o-user-group" class="text-primary mt-0.5"/>
            <h3 class="text-xl font-semibold text-base-content">{{ __('ledger.change_contacts.title') }}</h3>
        </div>
    </x-slot:title>
    <p class="text-sm text-base-content/70">{{ __('ledger.change_contacts.hint') }}</p>
    <dl class="mt-3 space-y-2 text-sm">
        <div class="flex flex-wrap items-baseline gap-x-2" data-pd-contact="creator">
            <dt class="w-full shrink-0 font-bold text-base-content/70 sm:w-32">{{ __('ledger.change_contacts.creator') }}</dt>
            <dd class="font-medium">{{ $contacts['creator']?->name ?? $unknown }}
                @if ($contacts['createdAt'])<span class="font-normal text-base-content/60">{{ __('ledger.change_contacts.created_on', ['date' => $contacts['createdAt']->format('Y-m-d')]) }}</span>@endif</dd>
        </div>
        <div class="flex flex-wrap items-baseline gap-x-2" data-pd-contact="modifier">
            <dt class="w-full shrink-0 font-bold text-base-content/70 sm:w-32">{{ __('ledger.change_contacts.modifier') }}</dt>
            <dd class="font-medium">{{ $contacts['modifier']?->name ?? $unknown }}
                @if ($contacts['modifiedAt'])<span class="font-normal text-base-content/60">{{ __('ledger.change_contacts.modified_on', ['date' => $contacts['modifiedAt']->format('Y-m-d H:i')]) }}</span>@endif</dd>
        </div>
        <div class="flex flex-wrap items-start gap-x-2" data-pd-contact="holders"
             x-data="{ q: '', all: false, limit: 3, filtered: {{ $showFilter ? 'true' : 'false' }}, hays: @js($holders->map(fn ($h) => mb_strtolower($h->user->name.' '.$h->via))->all()),
                       get needle() { return this.q.trim().toLowerCase() },
                       get searching() { return this.needle !== '' },
                       show(i) { return this.searching ? this.hays[i].includes(this.needle) : (! this.filtered || this.all || i < this.limit) },
                       get hits() { return this.hays.filter(h => h.includes(this.needle)).length } }">
            <dt class="w-full shrink-0 font-bold text-base-content/70 sm:w-32">{{ __('ledger.change_contacts.holders') }}</dt>
            <dd class="min-w-0 w-full flex-1 sm:w-auto">
                @if ($holderTotal === 0)
                    <span class="text-base-content/60">{{ __('ledger.change_contacts.none') }}</span>
                @else
                    @if ($showFilter)
                        <label class="input input-sm mb-2 flex w-full max-w-sm items-center gap-1">
                            <x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60"/>
                            <input type="search" class="w-full" x-model="q" data-pd-contact-search
                                   placeholder="{{ __('ledger.change_contacts.search') }}" aria-label="{{ __('ledger.change_contacts.search') }}">
                        </label>
                    @endif
                    <ul class="space-y-1" data-pd-holders>
                        @foreach ($holders as $i => $holder)
                            <li data-pd-holder x-show="show({{ $i }})"
                                @if ($showFilter && $i >= 3) style="display: none" @endif class="flex flex-wrap items-center gap-x-2">
                                <span class="font-medium">{{ $holder->user->name }}</span>
                                <span class="badge badge-ghost badge-sm gap-1"><x-mary-icon name="{{ $holder->level->icon() }}" class="h-3 w-3"/>{{ $holder->level->label() }}</span>
                                <span class="text-xs text-base-content/60">{{ $holder->via }}</span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($showFilter)
                        <button type="button" class="btn btn-ghost btn-sm mt-1 px-1" x-show="! all && ! searching" @click="all = true" data-pd-contact-more>
                            {{ __('ledger.change_contacts.more', ['count' => $holderTotal - 3]) }}
                        </button>
                        <p class="mt-1 text-sm text-base-content/60" x-show="searching && hits === 0" x-cloak data-pd-contact-none
                           x-text="@js(__('ledger.change_contacts.none_found', ['query' => '__Q__'])).replace('__Q__', q.trim())"></p>
                    @endif
                @endif
            </dd>
        </div>
    </dl>
</x-mary-card>
