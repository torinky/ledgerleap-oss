{{-- お気に入りのフォルダー。新着のあるものを先に 5 件、残りは押すと出す。星が無い人には、付け方を 1 文で出す。 --}}
@php
    $t = 'ledger.portal_v2.favorites.';
    $top = 5;
@endphp
<div>
    <x-v2.section kind="favorites" :title="__($t.'title')" :level="3" :count="$rows === [] ? null : count($rows)" data-m="ポータル: お気に入りのフォルダー">
        @if ($rows === [])
            <p class="text-sm">{{ __($t.'empty') }}</p>
        @else
            <div x-data="{ all: false }">
                <x-v2.list-table :head="[[__($t.'column_folder')], [__($t.'column_new'), 'text-right'], [__($t.'column_last'), 'text-right']]" scroll>
                    @foreach ($rows as $row)
                        <tr wire:key="portal-favorite-{{ $row['folder_id'] }}" @if ($loop->index >= $top) x-show="all" x-cloak @endif>
                            <td>
                                <span class="flex items-start gap-1.5"><x-mary-icon name="o-folder" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><span class="min-w-0"><x-v2.text-link :href="$row['url']">{{ $row['name'] }}</x-v2.text-link>@if ($row['parent'])<span class="block text-xs text-base-content/60">{{ $row['parent'] }}</span>@endif</span></span>
                            </td>
                            <td class="text-right">
                                @if ($row['updates'] > 0)
                                    <x-v2.count native tone="neutral" :label="__($t.'new_label')" show-zero :value="$row['updates']" />
                                @else
                                    <span class="text-xs text-base-content/60">{{ __($t.'no_change') }}</span>
                                @endif
                            </td>
                            <td class="text-right"><x-v2.date :at="$row['last']" /></td>
                        </tr>
                    @endforeach
                </x-v2.list-table>
                @if (count($rows) > $top)
                    <button type="button" class="btn btn-ghost btn-sm mt-1" x-show="! all" @click="all = true"><x-mary-icon name="o-chevron-down" class="h-4 w-4 flex-none" />{{ __($t.'more', ['count' => count($rows) - $top]) }}</button>
                @endif
            </div>
        @endif
    </x-v2.section>
</div>
