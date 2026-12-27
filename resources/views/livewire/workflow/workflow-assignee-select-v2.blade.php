{{-- 担当者の候補の一覧（v2、G2-b1 #634。R4-2 のモック）。検索欄と、ラジオつきの行。選んだ行は、ラジオと面と枠で示す。
     選んだ行の枠は、一覧の角丸で途切れないように、先頭と最後の行に角丸を持たせて内側に描く（R4-2 の記録 §5b）。
     組み済みの CSS に無いクラスを避け、選んだ状態の面と枠はインラインの style で書く。 --}}
<div class="w-full" data-m="ダイアログ: 担当者を選ぶ">
    <label class="input input-bordered flex w-full items-center gap-2" data-m="ダイアログ: 担当者の検索">
        <x-mary-icon name="o-magnifying-glass" class="h-4 w-4" />
        <input type="search" class="grow" wire:model.live.debounce.300ms="searchQuery" placeholder="{{ __('ledger.workflow.assignee_search_placeholder') }}" aria-label="{{ __('ledger.workflow.assignee_search_placeholder') }}">
    </label>

    <ul class="mt-2 max-h-72 divide-y divide-base-300 overflow-y-auto rounded-box border border-base-300" role="listbox" data-m="ダイアログ: 候補の一覧">
        @forelse ($options as $user)
            @php
                $picked = (int) $selectedUserId === (int) $user->id;
                $radius = ($loop->first ? 'var(--radius-box) var(--radius-box)' : '0 0').' '.($loop->last ? 'var(--radius-box) var(--radius-box)' : '0 0');
                $rowStyle = $picked
                    ? 'background: color-mix(in oklab, var(--color-primary) 20%, transparent); box-shadow: inset 0 0 0 2px color-mix(in oklab, var(--color-primary-content) 60%, transparent); border-radius: '.$radius.';'
                    : '';
            @endphp
            <li role="option" aria-selected="{{ $picked ? 'true' : 'false' }}" wire:key="assignee-{{ $user->id }}"
                class="flex cursor-pointer items-center gap-3 p-3 {{ $picked ? '' : 'hover:bg-base-200' }}" style="{{ $rowStyle }}"
                wire:click="$set('selectedUserId', {{ $user->id }})" data-m="ダイアログ: 候補の行">
                <input type="radio" class="radio radio-sm shrink-0" @checked($picked) tabindex="-1" aria-hidden="true">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-neutral text-sm text-neutral-content" aria-hidden="true">{{ mb_substr($user->name, 0, 1) }}</span>
                <span class="min-w-0 grow">
                    <span class="block truncate font-semibold">{{ $user->name }}</span>
                    <span class="block truncate text-xs opacity-70">{{ trim(($user->custom_organization_name ?? '').($user->custom_organization_name && $user->custom_roles_string ? ' / ' : '').($user->custom_roles_string ?? '')) }}</span>
                </span>
                <span class="flex items-center gap-1">
                    @foreach (($user->custom_reason_presentations ?? []) as $presentation)
                        @if ($presentation['icon'])
                            <span class="tooltip tooltip-left" data-tip="{{ __($presentation['tooltip_key']) }}" tabindex="0">
                                <x-mary-icon :name="$presentation['icon']" class="h-4 w-4 opacity-70" />
                            </span>
                        @endif
                    @endforeach
                </span>
            </li>
        @empty
            <li class="p-4 text-center text-sm text-base-content/60">{{ $roleType === 'inspector' ? __('ledger.workflow.no_inspectors_found') : __('ledger.workflow.no_approvers_found') }}</li>
        @endforelse
    </ul>
    @error('selectedUserId') <span class="mt-1 block text-xs text-error">{{ $message }}</span> @enderror
</div>
