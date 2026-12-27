{{-- 続きから。最近編集と最近見たフォルダーの 2 つのタブ。取り込みで作った記録は 1 行にまとめる。
     どちらも空なら欄ごと出さない（hidden）。作業中が無く最近見たフォルダーがあるときは、そちらのタブで開く。 --}}
@php($t = 'ledger.portal_v2.continue.')
<div @if ($workRows === [] && $importRows === [] && $recentFolders === []) hidden @endif>
<x-v2.section kind="continue" :title="__($t.'title')" :level="3" data-m="ポータル: 続きから">
    <div role="tablist" aria-label="{{ __($t.'title') }}" class="mb-1 flex w-fit max-w-full flex-wrap gap-0.5 rounded-lg border border-base-content/50 p-0.5 text-xs">
        @foreach (['work' => 'o-pencil-square', 'recent' => 'o-clock'] as $value => $icon)
            <button type="button" role="tab" aria-selected="{{ $tab === $value ? 'true' : 'false' }}" wire:click="selectTab('{{ $value }}')" data-m="ポータル: 続きから {{ $value }}"
                    class="flex cursor-pointer items-center gap-1 rounded-md px-2 py-1 {{ $tab === $value ? 'bg-neutral font-semibold text-neutral-content' : '' }}"><x-mary-icon :name="$icon" class="h-3.5 w-3.5 flex-none" />{{ __($t.'tab_'.$value) }}</button>
        @endforeach
    </div>

    @if ($tab === 'work')
        @if ($workRows === [] && $importRows === [])
            <p class="mt-2 text-sm">{{ __($t.'empty_work') }}</p>
        @else
            <x-v2.list-table :head="[[__($t.'column_name')], [__($t.'column_status')], [__($t.'column_date'), 'text-right']]">
                @foreach ($importRows as $import)
                    <tr wire:key="portal-import-{{ $import['import_id'] }}" data-m="ポータル: 取り込みの完了">
                        <td><span class="flex items-start gap-1.5"><x-mary-icon name="o-arrow-up-tray" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><x-v2.text-link :href="$import['url']">{{ $import['define'] !== '' ? $import['define'] : __($t.'import') }}</x-v2.text-link></span></td>
                        <td class="text-xs">{{ __($t.'import_done', ['count' => number_format($import['count'])]) }}</td>
                        <td class="text-right"><x-v2.date :at="$import['at']" /></td>
                    </tr>
                @endforeach
                @foreach ($workRows as $row)
                    <tr wire:key="portal-work-{{ $row['ledger_id'] }}" data-ll-record-id="{{ $row['ledger_id'] }}">
                        <td><span class="flex items-start gap-1.5"><x-mary-icon name="o-document-text" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><x-v2.text-link :href="$row['url']">{{ filled($row['identifier']) ? $row['identifier'] : '#'.$row['ledger_id'] }} {{ $row['title'] }}</x-v2.text-link></span></td>
                        <td class="whitespace-nowrap text-xs">{{ $row['status_label'] }}</td>
                        <td class="text-right"><x-v2.date :at="$row['date']" /></td>
                    </tr>
                @endforeach
            </x-v2.list-table>
        @endif
    @elseif ($recentFolders === [])
        <p class="mt-2 text-sm">{{ __($t.'empty_recent') }}</p>
    @else
        <x-v2.list-table :head="[[__($t.'column_folder')], [__($t.'column_records'), 'text-right']]">
            @foreach ($recentFolders as $folder)
                <tr wire:key="portal-recent-folder-{{ $folder['folder_id'] }}">
                    <td><span class="flex items-start gap-1.5"><x-mary-icon name="o-folder" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><span class="min-w-0"><x-v2.text-link :href="$folder['url']">{{ $folder['name'] }}</x-v2.text-link>@if ($folder['parent'])<span class="block text-xs text-base-content/60">{{ $folder['parent'] }}</span>@endif</span></span></td>
                    <td class="text-right text-xs tabular-nums">{{ number_format($folder['count']) }}</td>
                </tr>
            @endforeach
        </x-v2.list-table>
    @endif
</x-v2.section>
</div>
