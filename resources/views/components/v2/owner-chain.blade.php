{{-- v2 部品: owner-chain（#658、ADR 10）。情報オーナーを、小さい単位から順に番号を付けて並べる。
     単位は `ChangeContactService::units()` の戻り（記録、台帳の枠組み、フォルダー）。各単位は人の行（x-v2.person）で出す。
     書けない人にも出す部品なので、中身とリンクは出さない。出すのは名前、役目、日付、メールのボタンだけ。
     `disclosed` が false のときは何も出さない（「別々の組織」の設定や、除外したスペースで責任の層も閉じるときに、呼び手が渡す）。 --}}
@props([
    // `ChangeContactService::units()` の戻り。
    'units',
    // 単位ごとの問い合わせの対象。キーは record、define、folder。値は `ContactMail::href()` の第 3 引数（kind を含む）。
    'abouts' => [],
    // false なら責任の層を出さない。
    'disclosed' => true,
    // 先頭の 1 文を出すか。
    'showHint' => true,
    // メールの URL に使うテナントの ID。無ければ今のテナント。
    'tenantId' => null,
    // 'access' はアクセスと権限の面（モック r4-access-related）。単位の題を大きく、責任の説明文と、変更の権限を持つ人の札、管理のロールと組織、検索、「あと n 人」を足す。
    'variant' => 'default',
    // access のとき、フォルダーの管理の人の数が多い人数の境目（これを超えると先頭 3 人だけ出し、検索と「あと n 人」を出す）。
    'foldAbove' => 6,
    // access のとき、フォルダーの管理の人の範囲。'manage' は管理だけ、'write' は書き込み以上（読めない台帳の頼む先）。
    'holderScope' => 'manage',
    // access のとき、フォルダーの管理の人を、決まった高さの枠の中で 1 ページずつ読み、検索欄の語でサーバーが絞る形にする（#685）。
    // null なら全員を描く（今までの形）。配列は `PermissionDisplay::holderView()` の paging（total、matched、more、query、shown）。
    // 呼び手は、検索の語（`holderQuery`）と、つづきを読む呼び出し（`loadMoreHolders`）を持つ Livewire の部品でなければならない。
    'holderPaging' => null,
])
@php
    $fmt = fn ($when) => $when ? \Illuminate\Support\Carbon::parse($when)->format('Y-m-d') : null;
@endphp
@php $access = $variant === 'access'; @endphp
@if ($disclosed && count($units) > 0)
    <div {{ $attributes->class(['ll-owner-chain']) }} data-ll-owner-chain>
        @if ($showHint)
            <p class="text-xs opacity-70" data-ll-owner-hint>{{ __('ledger.owner.hint') }}</p>
        @endif
        <ol class="{{ $access ? 'mt-4 text-sm' : 'mt-2 space-y-3' }}" @if ($access) data-m="アクセス: 聞く順" @endif>
            @foreach ($units as $index => $unit)
                @php
                    $about = $abouts[$unit['unit']] ?? null;
                    $title = match ($unit['unit']) {
                        'record' => __('ledger.owner.unit_record'),
                        // 名前を渡さない呼び手（所属していないスペースの検索結果。台帳の枠組みとフォルダーの名前は構造の層で、見せない）は、括弧を付けない。
                        'define' => ($about['name'] ?? '') !== '' ? __('ledger.owner.unit_define', ['name' => $about['name']]) : __('ledger.owner.unit_define_bare'),
                        default => ($about['name'] ?? '') !== '' ? __('ledger.owner.unit_folder', ['name' => $about['name']]) : __('ledger.owner.unit_folder_bare'),
                    };
                    $creator = $unit['creator'];
                    $modifier = $unit['modifier'];
                    // 作った人と直近の変更者が同じ人なら、1 行にまとめる。
                    $same = $creator && $modifier && $creator->id === $modifier->id;
                    $people = [];
                    if ($creator) {
                        $people[] = [$creator, [$same ? __('ledger.owner.role_both') : __('ledger.owner.role_creator'), $fmt($unit['createdAt'])], null];
                    }
                    if ($modifier && ! $same) {
                        $people[] = [$modifier, [__('ledger.owner.role_modifier'), $fmt($unit['modifiedAt'])], null];
                    }
                    foreach ($unit['holders'] as $holder) {
                        $people[] = [$holder->user, [$holder->via, $holder->super ? __('ledger.owner.role_system') : null], $holder->level];
                    }
                @endphp
                @php
                    $isFolder = $unit['unit'] === 'folder';
                    $paged = $access && $isFolder && $holderPaging !== null;
                    $foldable = ! $paged && $access && $isFolder && count($unit['holders']) > $foldAbove;
                    $holderCount = $paged ? $holderPaging['total'] : count($unit['holders']);
                    $scopeText = $access ? __('ledger.access_v2.unit_scope_'.$unit['unit'].($unit['unit'] === 'folder' && $holderScope === 'write' ? '_write' : '')) : null;
                    $roleOrg = $access && $isFolder ? collect($unit['holders'])->pluck('via')->filter()->unique()->values() : collect();
                @endphp
                <li class="{{ $access ? 'relative grid grid-cols-[1.75rem_minmax(0,1fr)] gap-x-3 pb-9 last:pb-0 after:absolute after:bottom-1 after:left-[0.8125rem] after:top-9 after:w-0.5 after:bg-base-content/30 after:content-[\'\'] last:after:hidden' : 'flex gap-3' }}" data-ll-owner-unit="{{ $unit['unit'] }}"
                    @if ($access && $isFolder) data-m="アクセス: 変更の権限を持つ人" @endif
                    @if ($foldable) x-data="{ q: '', all: false, show(i, t) { const q = this.q.trim().toLowerCase(); return q ? t.includes(q) : (this.all || i < 3); }, hits() { const q = this.q.trim().toLowerCase(); return q ? [...this.$root.querySelectorAll('[data-hold-text]')].filter(e => e.dataset.holdText.includes(q)).length : 1; } }" @endif>
                    <span class="{{ $access ? 'grid size-7 place-items-center self-start rounded-full bg-primary text-sm font-bold text-primary-content' : 'badge ll-tag border-base-300 bg-base-300 text-base-content badge-sm mt-0.5 shrink-0 self-start' }} font-mono tabular-nums" @if ($access) data-ll-owner-step @endif>{{ $index + 1 }}</span>
                    <div class="min-w-0 {{ $access ? '' : 'grow' }}">
                        <p class="{{ $access ? 'text-base font-semibold' : 'text-xs opacity-70' }}">{{ $title }}</p>
                        @if ($access)<p class="text-xs opacity-70">{{ $scopeText }}</p>@endif
                        @if ($unit['unit'] === 'folder')
                            <p class="mt-0.5 text-xs font-semibold" data-ll-owner-ask data-m="{{ $access ? 'アクセス: アクセスの変更はここから' : '活動: アクセスの変更はここから' }}">{{ __('ledger.owner.ask_access') }}</p>
                        @endif
                        @if ($people === [] && ! ($paged && $holderPaging['total'] > 0))
                            <p class="mt-1 text-xs opacity-70" data-ll-owner-absent>{{ __('ledger.owner.absent') }}</p>
                        @else
                            @if ($access && $isFolder)
                                <p class="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs" data-m="アクセス: 管理のロールと組織"><span class="font-semibold opacity-70">{{ __('ledger.access_v2.role_org') }}</span>
                                    @foreach ($roleOrg as $label)
                                        <span class="badge ll-tag badge-ghost badge-sm gap-1"><x-mary-icon name="o-tag" class="h-3.5 w-3.5" />{{ $label }}</span>
                                    @endforeach
                                </p>
                                @if ($paged)
                                    <label class="input input-sm mt-2 flex w-full max-w-sm items-center gap-1" style="position: relative; overflow: hidden" data-m="アクセス: 問い合わせ先の検索"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60" />
                                        <input type="search" class="min-w-0 grow" wire:model.live.debounce.300ms="holderQuery" placeholder="{{ __('ledger.access_v2.holder_search_paged') }}" aria-label="{{ __('ledger.access_v2.holder_search_paged') }}" data-ll-holder-search>
                                        {{-- 検索中の進み具合の線（細い不定の線）。500ms を超えたときだけ出す。台帳リスト v2 の `ll-busybar` を欄の下端に置く（Livewire が往復の間だけ inline の display:block を置く） --}}
                                        <span class="ll-busybar" style="position: absolute; left: 0; right: 0; bottom: 0; top: auto; height: 2px" wire:loading.delay.longer.block wire:target="holderQuery" aria-hidden="true" data-ll-holder-busy></span></label>
                                    @if ($holderPaging['query'] !== '')
                                        <p class="mt-1 text-xs opacity-70" data-ll-holder-count aria-live="polite">{{ __('ledger.access_v2.holder_showing', ['total' => $holderPaging['total'], 'matched' => $holderPaging['matched']]) }}</p>
                                    @endif
                                @endif
                                @if ($foldable)
                                    <label class="input input-sm mt-2 flex w-full max-w-sm items-center gap-1" data-m="アクセス: 問い合わせ先の検索"><x-mary-icon name="o-magnifying-glass" class="h-4 w-4 opacity-60" />
                                        <input type="search" class="min-w-0 grow" x-model="q" placeholder="{{ __('ledger.access_v2.holder_search') }}" aria-label="{{ __('ledger.access_v2.holder_search') }}"></label>
                                @endif
                            @endif
                            {{-- 絞り込み中だけ、今の一覧を薄くする（Tier 2）。次のページを読む間は薄くしない --}}
                            @if ($paged)<div wire:loading.class.delay.longer="opacity-50" wire:target="holderQuery" style="transition: opacity .2s">@endif
                            <div class="ll-people {{ $access ? (($foldable || $paged) ? 'mt-2' : ($isFolder ? 'mt-4' : 'mt-3')) : 'mt-1' }} {{ $paged ? 'max-h-56 overflow-y-auto overscroll-contain' : '' }}" @if ($paged) data-ll-holder-box tabindex="0" role="region" aria-label="{{ __('ledger.access_v2.holder_box') }}" wire:loading.attr.delay.longer="aria-busy" wire:target="holderQuery,loadMoreHolders" @endif @if ($access) data-m="{{ $isFolder ? 'アクセス: 人の行（変更の権限を持つ人）' : 'アクセス: 人の行（情報オーナー）' }}" @elseif ($index === 0) data-m="情報オーナー: 人の行" @endif>
                                @foreach ($people as $pi => [$user, $sub, $level])
                                    @php $personName = \App\Services\ChangeContactService::displayName($user); @endphp
                                    <x-v2.person :name="$personName" :email="$user->email" :sub="$sub" :about="$about" :tenant-id="$tenantId"
                                        :data-hold-text="mb_strtolower($personName.' '.implode(' ', array_filter($sub)))" x-show="{{ $foldable ? 'show('.$pi.', $el.dataset.holdText)' : 'true' }}">
                                        @if ($access && $level)
                                            <x-v2.perm-badge :permission="$level" />
                                        @endif
                                    </x-v2.person>
                                @endforeach
                                @if ($paged && $holderPaging['matched'] === 0)
                                    <p class="p-3 text-sm opacity-70" data-ll-holder-none>{{ __('ledger.access_v2.holder_none') }}</p>
                                @endif
                                {{-- つづきを読む間、枠の下端に人の行と同じ形の骨組みを 2 行出す（500ms を超えたときだけ）。文字は出さず、読み上げには残す。
                                     形と余白と区切りは本物の人の行（`.ll-person`）と同じなので、置き換わってもずれない。 --}}
                                @if ($paged && $holderPaging['more'])
                                    <div class="hidden" wire:loading.delay.longer.block wire:target="loadMoreHolders" data-ll-holder-loading>
                                        <span class="sr-only" role="status">{{ __('ledger.access_v2.holder_loading') }}</span>
                                        @foreach ([0, 1] as $skeletonRow)
                                            <div class="ll-person" aria-hidden="true" @if ($loop->last) style="border-bottom: 0" @endif>
                                                <span class="ll-person__av ll-skeleton" style="height: auto; border-radius: 9999px"></span>
                                                <span class="ll-person__main">
                                                    <span class="ll-skeleton" style="width: {{ $skeletonRow === 0 ? '6rem' : '5rem' }}; height: .875rem; margin: .3125rem 0"></span>
                                                    <span class="ll-skeleton" style="width: {{ $skeletonRow === 0 ? '12rem' : '10rem' }}; max-width: 100%; height: .625rem; margin: .25rem 0"></span>
                                                </span>
                                                <span class="ll-person__act">
                                                    <span class="ll-skeleton" style="width: 3.5rem; height: 1.75rem; border-radius: .5rem"></span>
                                                    <span class="ll-skeleton" style="width: 2.25rem; height: 2.25rem; border-radius: 9999px"></span>
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                {{-- つづきの読み込み。読み込みごとに目印を作り直す（records.blade.php の ll-sentinel と同じ。同じ要素だと、見えたままのとき二度と発火しない） --}}
                                @if ($paged && $holderPaging['more'])
                                    <div class="h-4" data-ll-holder-sentinel wire:key="ll-holder-sentinel-{{ $holderPaging['shown'] }}" x-intersect.margin.80px="$wire.loadMoreHolders()"></div>
                                @endif
                            </div>
                            @if ($paged)</div>@endif
                            @if ($foldable)
                                <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" x-show="!all && !q.trim()" @click="all = true" data-m="アクセス: ほか n 人">{{ __('ledger.access_v2.holder_more', ['count' => $holderCount - 3]) }}</button>
                                <p class="mt-1 text-sm opacity-70" x-show="q.trim() && hits() === 0" x-cloak>{{ __('ledger.access_v2.holder_none') }}</p>
                            @endif
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
@endif
