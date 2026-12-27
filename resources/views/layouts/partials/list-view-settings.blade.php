{{-- 新一覧（V2）の per-user 表示設定。利用者メニューの中に置く。wire:model は IndexManager の同名プロパティ。 --}}
@php
    $lvsRows = [
        ['density', 'fa-grip', 'density', 'densities', \App\Livewire\Ledger\V2\IndexManager::DENSITIES],
        ['textSize', 'fa-font', 'text_size', 'text_sizes', \App\Livewire\Ledger\V2\IndexManager::TEXT_SIZES],
        ['shape', 'fa-shapes', 'shape', 'shapes', \App\Livewire\Ledger\V2\IndexManager::SHAPES],
        ['fileMode', 'fa-paperclip', 'file_mode', 'file_modes', \App\Livewire\Ledger\V2\IndexManager::FILE_MODES],
    ];
    // 台帳フォーム（新）では、見やすさの 2 つ（表示、文字）だけを出す。一覧の形、列フィルタ、件数は、フォームの部品に無く、押しても効かない（#526）。
    $formOnly = $formSettingsOnly ?? false;
    if ($formOnly) {
        $lvsRows = array_slice($lvsRows, 0, 2);
    }
@endphp
<li class="border-t border-base-content/10 my-2 !h-0 min-h-0 !p-0"></li>
<li class="menu-title">{{ __($menuTitleKey ?? 'ledger.view_options.menu_title') }}</li>
@foreach ($lvsRows as [$prop, $icon, $labelKey, $optsKey, $values])
    {{-- 見やすさ（押す大きさと読む大きさ）と、一覧の形と中身を分ける。2 つの設定は別の問題を解く（引き継ぎ §10）。 --}}
    @if ($prop === 'density')
        <li class="menu-title !pb-0 !pt-1 text-[10px]">{{ __('ledger.view_options.group_legibility') }}</li>
    @elseif ($prop === 'shape')
        <li class="menu-title !pb-0 !pt-2 text-[10px]">{{ __('ledger.view_options.group_list') }}</li>
    @endif
    <li class="!bg-transparent hover:!bg-transparent">
        <label class="flex items-center justify-between gap-2 !px-[10px] !py-1 hover:!bg-transparent">
            <span class="whitespace-nowrap text-xs"><i class="fa-solid {{ $icon }}" aria-hidden="true"></i> {{ __('ledger.view_options.'.$labelKey) }}</span>
            <select class="select select-xs w-auto font-bold" wire:model.live="{{ $prop }}">
                @foreach ($values as $v)
                    <option value="{{ $v }}">{{ __('ledger.view_options.'.$optsKey.'.'.$v) }}</option>
                @endforeach
            </select>
        </label>
    </li>
@endforeach
@unless ($formOnly)
{{-- 列フィルタ（列見出しの下の入力欄）の出し入れ。検索のたびに変えるものではないので、1 行目から移した（#514 §5-17）。 --}}
<li class="!bg-transparent hover:!bg-transparent">
    <label class="flex items-center justify-between gap-2 !px-[10px] !py-1 hover:!bg-transparent" title="{{ __('ledger.column_prefs.column_filter_title') }}">
        <span class="whitespace-nowrap text-xs"><i class="fa-solid fa-filter" aria-hidden="true"></i> {{ __('ledger.column_prefs.column_filter') }}</span>
        <input type="checkbox" class="toggle toggle-sm toggle-primary" data-ll-colfilter-button
               wire:click="toggleColumnFilter" @checked($columnFilter ?? true) aria-pressed="{{ ($columnFilter ?? true) ? 'true' : 'false' }}">
    </label>
</li>
{{-- 1 ページの件数（#514 §5-18）。検索のたびに変えるものではないので、検索オプションから移した。 --}}
<li class="!bg-transparent hover:!bg-transparent">
    <label class="flex items-center justify-between gap-2 !px-[10px] !py-1 hover:!bg-transparent">
        <span class="whitespace-nowrap text-xs"><i class="fa-solid fa-list" aria-hidden="true"></i> {{ __('ledger.per_page') }}</span>
        <select class="select select-xs w-auto font-bold" wire:model.live="perPage" data-ll-per-page>
            @foreach (\App\Livewire\Ledger\V2\IndexManager::PER_PAGE_OPTIONS as $n)
                <option value="{{ $n }}">{{ $n }}</option>
            @endforeach
        </select>
    </label>
</li>
@endunless
