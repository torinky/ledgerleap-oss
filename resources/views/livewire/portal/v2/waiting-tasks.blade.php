{{-- 未処理の申請。点検待ち、承認待ち、差し戻し。権限が無い種類は枠を出さず、1 つも無い人には欄ごと出さない（hidden）。 --}}
@php
    $t = 'ledger.portal_v2.waiting.';
    $tasksUrl = fn (string $type) => route('notifications.index', ['tenant' => $this->resolveTenantId(), 'tab' => 'tasks', 'type' => $type]);
    $kinds = [
        'inspection' => ['icon' => 'o-magnifying-glass', 'follows' => false, 'url' => $tasksUrl('inspection')],
        'approval' => ['icon' => 'o-check-badge', 'follows' => true, 'url' => $tasksUrl('approval')],
        'returned' => ['icon' => 'o-arrow-uturn-left', 'follows' => false, 'url' => null],
    ];
    $cells = [];
    foreach ($counts as $kind => $count) {
        $cells[] = [$kinds[$kind]['icon'], __($t.$kind), __($t.$kind.'_tip'), $count, $count > 0 ? $kinds[$kind]['url'] : null, $kinds[$kind]['follows']];
    }
@endphp
<div @if ($counts === []) hidden @endif>
    @if ($counts !== [])
        <x-v2.section kind="tasks" :title="__($t.'title')" :level="3" :count="array_sum($counts)" data-m="ポータル: 未処理の申請">
            {{-- 種類が 1 つだけの人には、題の件数と同じ数になるので、枠を出さない。 --}}
            @includeWhen(count($cells) > 1, 'livewire.portal.v2.partials.cells', ['items' => $cells])
            @if ($rows === [])
                <p class="mt-3 flex items-center gap-2 text-sm"><x-mary-icon name="o-check-circle" class="h-4 w-4 flex-none text-success" />{{ __($t.'none') }}</p>
            @else
                <ul class="mt-2 max-h-96 divide-y divide-base-200 overflow-y-auto">
                    @foreach ($rows as $row)
                        <li class="py-2 text-sm" wire:key="portal-waiting-{{ $row['ledger_id'] }}" data-ll-record-id="{{ $row['ledger_id'] }}">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-mary-icon :name="$kinds[$row['kind']]['icon']" class="h-4 w-4 flex-none text-base-content/70" />
                                <span class="text-xs text-base-content/70">{{ __($t.$row['kind']) }}</span>
                                @include('livewire.portal.v2.partials.record-label', ['identifier' => $row['identifier'], 'id' => $row['ledger_id']])
                                <span class="min-w-0 break-words font-medium">{{ $row['title'] }}</span>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-2 pl-6">
                                <a href="{{ $row['returned'] ? $row['edit_url'] : $row['url'] }}" class="btn btn-sm {{ $row['returned'] ? 'btn-soft' : 'btn-primary' }}">
                                    <x-mary-icon :name="$row['returned'] ? 'o-pencil-square' : 'o-arrow-right'" class="h-4 w-4 flex-none" />{{ __($t.'go_'.$row['kind']) }}
                                </a>
                                <span class="line-clamp-2 min-w-0 text-xs text-base-content/70">{{ $row['returned'] && filled($row['reason']) ? __($t.'reason', ['reason' => $row['reason']]) : ($row['returned'] ? $row['date'] : $row['age']) }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-v2.section>
    @endif
</div>
