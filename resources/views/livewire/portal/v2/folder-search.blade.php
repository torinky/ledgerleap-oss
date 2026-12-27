{{-- フォルダーから探す。絞り込みと、全フォルダーの表。段は字下げで、開閉は端末に残す。 --}}
@php
    $t = 'ledger.portal_v2.folders.';
    $managed = count(array_filter($rows, fn (array $row) => $row['permission'] === \App\Enums\FolderPermissionType::ADMIN->value));
@endphp
<div x-data="folderTreeFilter(@js($folderFilterIndex))">
    <x-v2.section id="portal-folders" class="ll-jump-target" kind="folders" :title="__($t.'title')" :level="3" :count="count($rows)" data-m="ポータル: フォルダーから探す">
        @if ($rows === [])
            <p class="text-sm">{{ __($t.'empty') }}</p>
        @else
            <div data-m="ポータル: フォルダーの表" x-data="{
                    parents: @js(array_column($rows, 'parent', 'id')),
                    openState: (function () { try { return JSON.parse(localStorage.getItem('portalFolderTree') || '{}'); } catch (e) { return {}; } })(),
                    managedOnly: false,
                    isOpen(id) { return this.openState[id] !== false; },
                    toggle(id) {
                        this.openState[id] = ! this.isOpen(id);
                        try { localStorage.setItem('portalFolderTree', JSON.stringify(this.openState)); } catch (e) {}
                    },
                    shown(id, managed) {
                        if (this.managedOnly && ! managed) return false;
                        if (this.isFiltering || this.managedOnly) return this.isVisible(id);
                        for (let up = this.parents[id]; up; up = this.parents[up]) if (! this.isOpen(up)) return false;
                        return true;
                    },
                }">
                <x-mary-input x-model="q" icon="o-magnifying-glass" class="input-sm w-full" placeholder="{{ __($t.'filter') }}" aria-label="{{ __($t.'filter') }}" data-m="ポータル: 絞り込み" />
                {{-- すべて管理できる人と、1 つも管理できない人には、切り替えても変わらないので出さない。 --}}
                @if ($managed > 0 && $managed < count($rows))
                    <div class="mt-2 flex w-fit gap-0.5 rounded-lg border border-base-content/50 p-0.5 text-xs" role="group" aria-label="{{ __($t.'scope') }}">
                        @foreach (['false' => [__($t.'scope_all'), count($rows)], 'true' => [__($t.'scope_managed'), $managed]] as $value => [$label, $count])
                            <button type="button" class="cursor-pointer rounded-md px-2.5 py-1 tabular-nums" :class="managedOnly === {{ $value }} && 'bg-neutral font-semibold text-neutral-content'" :aria-pressed="managedOnly === {{ $value }}" @click="managedOnly = {{ $value }}">{{ $label }} {{ $count }}</button>
                        @endforeach
                    </div>
                @endif
                <x-v2.list-table class="mt-1" :head="[[__($t.'column_folder')], [__($t.'column_records'), 'text-right'], [__($t.'column_last'), 'text-right max-sm:hidden'], [__($t.'column_permission')]]" scroll>
                    @foreach ($rows as $row)
                        @php($permission = \App\Enums\FolderPermissionType::tryFrom((string) $row['permission']))
                        @php($manage = $permission === \App\Enums\FolderPermissionType::ADMIN)
                        <tr wire:key="portal-folder-{{ $row['id'] }}" x-show="shown({{ $row['id'] }}, {{ $manage ? 'true' : 'false' }})" data-ll-folder-permission="{{ $row['permission'] ?? 'none' }}">
                            <td>
                                <span class="flex items-start gap-1" style="padding-left: {{ $row['depth'] }}rem">
                                    @if ($row['branch'])
                                        <button type="button" class="mt-0.5 grid size-4 flex-none cursor-pointer place-items-center rounded text-base-content/50 hover:text-base-content" @click="toggle({{ $row['id'] }})" :aria-expanded="isOpen({{ $row['id'] }}).toString()" aria-label="{{ __($t.'toggle', ['name' => $row['name']]) }}"><x-mary-icon name="o-chevron-right" class="h-3.5 w-3.5 transition-transform" ::class="isOpen({{ $row['id'] }}) && 'rotate-90'" /></button>
                                    @else
                                        <span class="size-4 flex-none"></span>
                                    @endif
                                    <x-mary-icon name="o-folder" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" />
                                    @if ($permission)
                                        <x-v2.text-link :href="$row['url']">{{ $row['name'] }}</x-v2.text-link>
                                    @else
                                        <span class="min-w-0 break-words text-base-content/60">{{ $row['name'] }}</span>
                                    @endif
                                </span>
                            </td>
                            <td class="text-right text-xs tabular-nums">{{ number_format($row['records']) }}</td>
                            <td class="text-right max-sm:hidden"><x-v2.date :at="$row['last']" /></td>
                            <td>
                                @if ($manage)
                                    <span class="tooltip tooltip-left" data-tip="{{ __($t.'open_access') }}"><button type="button" class="flex cursor-pointer items-center gap-1 whitespace-nowrap rounded text-xs underline decoration-base-content/30 underline-offset-4 hover:decoration-base-content focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="$dispatch('portal-open-access', { id: {{ $row['id'] }} })" aria-label="{{ __('ledger.portal_v2.owner.access_title', ['name' => $row['name']]) }}"><x-mary-icon :name="$permission->heroicon()" class="h-3.5 w-3.5 flex-none" />{{ $permission->label() }}</button></span>
                                @elseif ($permission)
                                    <x-v2.permission-label :permission="$permission" />
                                @else
                                    <span class="tooltip tooltip-left" data-tip="{{ __('ledger.folder_permission.none') }}" tabindex="0"><span class="flex items-center gap-1 whitespace-nowrap text-xs text-base-content/60"><x-mary-icon name="o-no-symbol" class="h-3.5 w-3.5 flex-none" />{{ __('ledger.folder_permission.label_none') }}</span></span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-v2.list-table>
                <div x-show="hasNoMatch" x-cloak>
                    <x-ledger.empty-message />
                </div>
            </div>
        @endif
    </x-v2.section>
</div>
