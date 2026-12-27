{{-- はじめに。慣れていない人に出す。畳まない。要らない人は「表示しない」で全体を消し、プロフィールからまた出せる。
     ロールも権限も無い人の手順 1 は、管理者への連絡にする（#643）。 --}}
{{-- 根は常に置く。閉じた後に中身が空になると、Livewire が根の要素を見失って閉じる操作が落ちる（#648）。 --}}
@php($t = 'ledger.portal_v2.intro.')
<div @if ($dismissed) hidden @endif>
@if (! $dismissed)
    <x-v2.section kind="intro" :title="__($t.'title')" data-m="ポータル: はじめに">
        <x-slot:actions>
            <progress class="progress w-20" value="{{ $done }}" max="{{ $total }}" aria-label="{{ __($t.'progress_label') }}"></progress>
            <x-v2.count>{{ $done.'/'.$total }}</x-v2.count>
            <span class="tooltip tooltip-bottom" data-tip="{{ __($t.'close_tip') }}"><button type="button" class="btn btn-ghost btn-sm" wire:click="dismiss"><x-mary-icon name="o-x-mark" class="h-4 w-4 flex-none" />{{ __($t.'close') }}</button></span>
        </x-slot:actions>
        @php($steps = [
            $hasIdentity || $contact === null
                ? ['step_role', $hasIdentity, '#portal-roles']
                : ['step_ask', false, 'mailto:'.$contact['email'].'?subject='.rawurlencode(__('ledger.portal_v2.roles.ask_subject'))],
            ['step_star', $starred, '#portal-folders'],
            ['step_record', $recordOpened, '#portal-folders'],
            ['step_notification', $notificationSet, route('notifications.settings', tenant() ? ['tenant' => tenant()->id] : [])],
            ['step_contact', $contactSeen, '#portal-roles'],
        ])
        @php($current = collect($steps)->search(fn (array $step) => ! $step[1]))
        <ol class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
            @foreach ($steps as [$key, $stepDone, $href])
                @php($now = $loop->index === $current)
                <li @class(['flex items-start gap-2 rounded-lg border p-2.5 text-sm', 'border-neutral ring-1 ring-neutral' => $now, 'border-base-300' => ! $now, 'bg-base-200' => $stepDone]) @if ($now) aria-current="step" @endif>
                    @if ($stepDone)
                        <x-mary-icon name="o-check-circle" class="h-5 w-5 flex-none text-success" />
                    @else
                        <span class="grid size-5 flex-none place-items-center rounded-full text-xs font-semibold {{ $now ? 'bg-neutral text-neutral-content' : 'bg-base-300' }}">{{ $loop->iteration }}</span>
                    @endif
                    <span class="min-w-0">
                        <x-v2.text-link :href="$href" :arrow="! $stepDone" :wire:click="$key === 'step_contact' && ! $stepDone ? 'seeContact' : null" class="font-medium {{ $stepDone ? 'text-base-content/60' : '' }}">{{ __($t.$key) }}</x-v2.text-link>
                        <span class="mt-0.5 block text-xs text-base-content/70">{{ $stepDone ? __($t.'done') : __($t.$key.'_hint', ['name' => $contact['name'] ?? '']) }}</span>
                    </span>
                </li>
            @endforeach
        </ol>
    </x-v2.section>
@endif
</div>
