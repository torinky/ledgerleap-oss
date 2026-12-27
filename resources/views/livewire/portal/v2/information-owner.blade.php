{{--
    問い合わせへの対応（#662、2026-12-26 に作り直し）。
    問い合わせ先として名前が出る人にだけ出す。持たない人には根だけを隠して残し、列に空きを作らない。
    届いたときの 3 つの手順と、自分が問い合わせ先になる範囲。範囲の中身はダイアログに出す。
--}}
@php
    $t = 'ledger.portal_v2.owner.';
    $scopes = [
        'folders' => ['o-folder', $folderTotal],
        'defines' => ['o-book-open', $defineTotal],
        'records' => ['o-document-text', $recordTotal],
        'marks' => ['o-eye', $markTotal],
    ];
@endphp
<div @unless ($this->hasAny()) hidden @endunless>
    @if ($this->hasAny())
        {{-- プロフィールから来たときは、カードの頭に合わせる。上の節が後から届いて高さが変わる間は合わせ直し、利用者が触ったらやめる。 --}}
        <div id="portal-owner" class="ll-jump-target rounded-box"
             x-data="{
                 watcher: null,
                 follow() {
                     if (location.hash !== '#portal-owner') return;
                     const stop = () => this.watcher?.disconnect();
                     this.watcher = new ResizeObserver(() => this.$root.scrollIntoView());
                     this.watcher.observe(this.$root.closest('.ll-portal') ?? document.body);
                     ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach((name) => window.addEventListener(name, stop, { once: true, passive: true }));
                     setTimeout(stop, 5000);
                 },
                 destroy() { this.watcher?.disconnect(); },
             }" x-init="follow()">
            <x-v2.section kind="inquiry" :title="__($t.'title')" :level="3" data-m="ポータル: 問い合わせへの対応">
                <p class="mb-2 text-sm" data-m="情報オーナー: 案内">{{ __($t.'lead') }}</p>
                @include('livewire.portal.v2.partials.cells', ['items' => [
                    ['o-envelope-open', __($t.'step_open'), __($t.'step_open_tip'), null, null, false],
                    ['o-question-mark-circle', __($t.'step_decide'), __($t.'step_decide_tip'), null, null, true],
                    ['o-paper-airplane', __($t.'step_reply'), __($t.'step_reply_tip'), null, null, true],
                ]])
                <x-v2.list-table class="mt-2" :head="[[__($t.'column_scope')], [__($t.'column_count'), 'text-right']]">
                    @foreach ($scopes as $scope => [$icon, $count])
                        @if ($count > 0)
                            <tr wire:key="portal-owner-scope-{{ $scope }}" data-m="情報オーナー: 範囲 {{ $scope }}">
                                <td><span class="flex items-start gap-1.5"><x-mary-icon :name="$icon" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><x-v2.text-link wire:click="openList('{{ $scope }}')">{{ __($t.$scope) }}</x-v2.text-link></span></td>
                                <td class="text-right text-xs tabular-nums">{{ number_format($count) }}</td>
                            </tr>
                        @endif
                    @endforeach
                    @if ($unreadableTotal > 0)
                        <tr data-m="情報オーナー: 読めなくなったレコード">
                            <td><span class="flex items-start gap-1.5"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 flex-none text-base-content/60" /><span class="tooltip tooltip-right" data-tip="{{ __($t.'unreadable_tip') }}"><x-v2.text-link wire:click="openUnreadablePeople">{{ __($t.'unreadable') }}</x-v2.text-link></span></span></td>
                            <td class="text-right text-xs tabular-nums">{{ number_format($unreadableTotal) }}</td>
                        </tr>
                    @endif
                </x-v2.list-table>
            </x-v2.section>
        </div>

        {{-- 全件のダイアログ。375px では全画面。 --}}
        <x-mary-modal wire:model="showList" data-m="情報オーナー: 全件のダイアログ" boxClass="flex w-full max-w-2xl flex-col overflow-hidden p-0 max-sm:h-full max-sm:max-h-full max-sm:rounded-none [&>div]:flex [&>div]:min-h-0 [&>div]:grow [&>div]:flex-col">
            @if ($showList)
                @php($page = $this->listPage)
                <div tabindex="0" role="group" aria-label="{{ __($t.$kind) }}" class="flex items-center gap-2 border-b border-base-200 py-3 pl-4 pr-12 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" data-ll-modal-focus>
                    <x-mary-icon :name="$scopes[$kind][0]" class="h-5 w-5 shrink-0" />
                    <h2 class="min-w-0 truncate text-base font-semibold">{{ __($t.$kind) }}</h2>
                    <x-v2.count show-zero :value="$page['total']" />
                    @if ($kind === 'records')
                        <a href="{{ route('ledgerV2.index', ['tenant' => $this->resolveTenantId(), 'mine' => 1]) }}" class="btn btn-soft btn-sm" data-m="情報オーナー: 自分のレコードを台帳リストで"><x-mary-icon name="o-list-bullet" class="h-4 w-4 flex-none" />{{ __($t.'records_open') }}</a>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2 border-b border-base-200 px-4 py-2" data-m="情報オーナー: 全件の絞り込み">
                    <label class="input input-sm flex min-w-0 grow basis-48 items-center gap-2"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 shrink-0 opacity-60" /><input type="search" class="min-w-0 grow" wire:model.live.debounce.300ms="query" placeholder="{{ __($t.'list_filter') }}" aria-label="{{ __($t.'list_filter') }}"></label>
                    <label class="select select-sm w-auto shrink-0"><span class="label">{{ __($t.'list_sort') }}</span><select wire:model.live="sort" aria-label="{{ __($t.'list_sort') }}"><option value="recent">{{ __($t.'list_sort_recent') }}</option><option value="name">{{ __($t.'list_sort_name') }}</option></select></label>
                </div>
                <div class="min-h-0 grow overflow-y-auto px-4 py-2" data-m="情報オーナー: 全件の中身（カードと同じ表現）" wire:loading.class="opacity-50" wire:target="query,sort,more">
                    @forelse ($page['sections'] as $section)
                        <div class="mt-3 first:mt-0" data-m="情報オーナー: 全件の区切り" wire:key="portal-owner-section-{{ $kind }}-{{ $section['items'][0]['parentId'] }}">
                            <h3 class="sticky top-0 z-10 flex items-center gap-2 bg-base-100 py-1 text-sm font-semibold"><x-mary-icon name="o-folder-open" class="h-4 w-4 flex-none" />{{ $section['name'] }}<x-v2.count show-zero :value="$section['count']" /></h3>
                            <ul class="ml-2 border-l-2 border-base-300 pl-4">
                                @foreach ($section['items'] as $item)
                                    @include('livewire.portal.v2.partials.owner-item', ['kind' => $kind, 'item' => $item])
                                @endforeach
                            </ul>
                        </div>
                    @empty
                        <p class="py-8 text-center text-sm text-base-content/60">{{ __($t.'list_empty') }}</p>
                    @endforelse
                </div>
                <div class="flex flex-wrap items-center gap-2 border-t border-base-200 px-4 py-2 text-xs text-base-content/60" data-m="情報オーナー: 全件の送り">
                    <span class="tabular-nums" role="status">{{ __($t.'list_shown', ['shown' => $page['shown'], 'total' => $page['matched']]) }}</span>
                    @if ($page['shown'] < $page['matched'])
                        <button type="button" class="btn btn-soft btn-sm" wire:click="more" wire:loading.attr="disabled">{{ __($t.'list_more') }}</button>
                    @endif
                </div>
            @endif
        </x-mary-modal>

        {{-- 管理する人のダイアログ。人の行は情報オーナーの一覧と同じ部品（x-v2.person）。 --}}
        <x-mary-modal wire:model="showPeople" boxClass="w-full max-w-lg p-4 max-sm:h-full max-sm:max-h-full max-sm:rounded-none" data-m="情報オーナー: 管理する人のダイアログ">
            @if ($showPeople)
                @php($title = $peopleFolderId === null ? __($t.'people_unreadable') : __($t.'people_folder', ['name' => $this->dialogFolderName($peopleFolderId)]))
                <div tabindex="0" role="group" aria-label="{{ $title }}" class="mb-2 flex items-center gap-2 border-b border-base-300 pb-3 pr-8 focus-visible:outline-2 focus-visible:outline-primary" data-ll-modal-focus>
                    <x-mary-icon name="o-user-group" class="h-5 w-5 shrink-0" />
                    <h2 class="min-w-0 text-base font-semibold">{{ $title }}</h2>
                    <x-v2.count show-zero :value="$this->people->count()" />
                </div>
                <div class="ll-people">
                    @forelse ($this->people as $person)
                        <x-v2.person :name="$person['name']" :email="$person['email']" :mail-href="$person['mail']" />
                    @empty
                        <p class="py-4 text-sm text-base-content/70">{{ __($t.($peopleFolderId === null ? 'people_unreadable_none' : 'people_none')) }}</p>
                    @endforelse
                </div>
            @endif
        </x-mary-modal>
    @endif
</div>
