{{-- 記録の詳細の道具の帯（#636 S1。見出しの下、種別のタブの上に 1 本。全タブ共通。メモ §11.1）。
      表示レベル、すべて開く・すべて折りたたむ、目次、すべてコピー。直近の変更の帯は本文の上にある。
      本文（record-body の variant=page）とは window のイベント（ll-rb-cmd / ll-rb-state）でやり取りする。
      効かないタブでは押せなくし、理由は情報の印を押すと出る 1 行で言う。
      @param array $sections 目次の初期値（本文の節。{name, changed, fields}）
      @param int $displayLevel 表示レベルの初期値 --}}
@props(['sections' => [], 'displayLevel' => 3])
@php
    $secs = collect($sections)->values()->map(fn (array $section, int $i) => [
        'i' => $i, 'name' => $section['name'], 'changed' => (bool) $section['changed'],
        'count' => count($section['fields']), 'visible' => true, 'open' => true,
    ])->all();
@endphp
<div class="ll-rb ll-rb--page ll-rb--common mt-3" data-m="詳細: 道具の面" data-ll-detail-tools wire:ignore
     x-data="llDetailTools({ level: {{ (int) $displayLevel }}, secs: @js($secs), why: @js(['partial' => __('ledger.v2_record.why_partial'), 'all' => __('ledger.v2_record.why_all')]) })"
     x-effect="tab = activeTab"
     @ll-rb-state.window="onState($event.detail)">
    <div class="ll-rb-bar" data-m="詳細: 道具の帯">
        <div class="ll-rb-bar-in" data-ll-focus-dim>
            @isset($ident)
                <span x-show="nameOut" x-cloak class="ll-rb-ident flex items-center gap-2 text-sm font-semibold" data-m="本文: レコード名（帯）">{{ $ident }}</span>
            @endisset
            <button type="button" class="btn btn-sm ll-rb-action ll-rb-copy-all"
                    data-m="本文: すべてコピー" :class="copied && 'is-done'" :disabled="! ok('copy')"
                    @click="copy($event)"
                    title="{{ __('ledger.v2_record.copy_all') }}" aria-label="{{ __('ledger.v2_record.copy_all') }}">
                <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-4 w-4" />
                <x-mary-icon name="o-check" class="ll-copy-on h-4 w-4" />
                <span class="ll-rb-btn-label">{{ __('ledger.v2_record.copy_all') }}</span>
            </button>
            <div class="relative shrink-0" x-show="caption() !== ''" x-cloak data-m="詳細: 使えない理由">
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-icon-btn"
                        @click="whyOpen = ! whyOpen" :aria-expanded="whyOpen ? 'true' : 'false'"
                        aria-label="{{ __('ledger.v2_record.tools_why') }}" title="{{ __('ledger.v2_record.tools_why') }}">
                    <x-mary-icon name="o-information-circle" class="h-4 w-4" />
                </button>
                <p x-show="whyOpen" x-cloak @click.outside="whyOpen = false" role="status"
                   class="absolute left-0 top-full z-30 mt-1 w-64 rounded-box border border-base-300 bg-base-100 p-2 text-xs shadow-lg" x-text="caption()"></p>
            </div>
            <div class="ll-rb-tools">
                <x-ledger-v2.rb-level data-m="本文: 表示レベル" off="! ok('level')" ::title="ok('level') ? '' : caption()" />
                {{-- 狭い幅は「目次」の 1 ボタンに畳む（CSS の入れ物の幅で出し分ける）。 --}}
                <div class="ll-rb-tocfold relative shrink-0" data-m="詳細: 目次（畳んだ形）">
                    <button type="button" class="btn btn-sm ll-rb-action" :disabled="! ok('toc')"
                            @click="tocOpen = ! tocOpen" :aria-expanded="tocOpen ? 'true' : 'false'" aria-haspopup="true"
                            title="{{ __('ledger.v2_record.toc') }}">
                        <x-mary-icon name="o-list-bullet" class="h-4 w-4" />{{ __('ledger.v2_record.toc_folded') }}
                        <span class="badge border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" x-text="visibleSecs().length"></span>
                    </button>
                    <ul x-show="tocOpen && ok('toc')" x-cloak @click.outside="tocOpen = false"
                        class="menu absolute left-0 top-full z-30 mt-1 w-64 rounded-box border border-base-300 bg-base-100 shadow-lg">
                        <template x-for="s in visibleSecs()" :key="s.i">
                            <li><a @click="go(s.i)"><span x-text="s.name"></span></a></li>
                        </template>
                    </ul>
                </div>
                <x-ledger-v2.rb-modes data-m="本文: 開き方" off="! ok('open')" ::title="ok('open') ? '' : caption()" />
                <nav class="ll-rb-toc ll-rb-tocnav" data-m="本文: 目次" aria-label="{{ __('ledger.v2_record.toc') }}" x-show="ok('toc')">
                    <template x-for="s in visibleSecs()" :key="s.i">
                        <button type="button" class="ll-rb-toc-item"
                                :class="{ 'is-current': active === s.i, 'is-folded': ! s.open }"
                                :aria-current="active === s.i ? 'true' : 'false'"
                                @click="go(s.i)" :title="s.name">
                            <span class="ll-rb-toc-name" x-text="short(s.name)"></span>
                            <span class="ll-rb-chg-ico" x-show="s.changed" title="{{ __('ledger.v2_record.section_changed') }}" aria-label="{{ __('ledger.v2_record.section_changed') }}"></span>
                            <span class="ll-rb-count" x-text="s.count"></span>
                        </button>
                    </template>
                </nav>
            </div>
        </div>
    </div>
</div>
