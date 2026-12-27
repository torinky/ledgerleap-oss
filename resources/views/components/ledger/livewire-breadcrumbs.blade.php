@props([
    'thisLedgerDefine' => (object)['title'=>null,'id'=>null] ,
    'breadcrumbs'=>[],
    'isLivewire' => true,
    // 検索範囲に当たったフォルダ名を強調する（Issue #419 後続）。
    // 既定は空であり、8 箇所ある既存の呼び出しは無変更で従来どおり動く。
    'scopeTokens' => [],
    'scopePartialMatch' => false,
    // 最後に足す 1 つ（編集の画面の、記録の名前と詳細へのリンク）。
    'tailLabel' => null,
    'tailUrl' => null,
])

@if(!empty($breadcrumbs))
    @php
        // collectヘルパとlast()メソッドで安全に最後の要素を取得
        $currentBreadcrumbFolder = collect($breadcrumbs)->last();
    @endphp
    <div class="flex flex-col md:flex-row md:items-center gap-2 md:gap-4 w-full max-w-full">
        <div class="breadcrumbs text-sm overflow-x-auto min-w-0 shrink">
            <ul class="m-0 p-0">
                @foreach($breadcrumbs as $bKey => $folder)
                    @if(is_null($folder->parent_id))
                        <li class="whitespace-nowrap">
                            @if($isLivewire)
                                <a href="#" wire:click.prevent="changeCurrentFolder({{$folder->id}})"
                                   wire:key="bread_folder_{{$folder->id}}"
                                   class="inline-flex items-center gap-1">
                                    <i class="fas fa-home"></i>{{ __('ledger.breadcrumb_top') }}
                                </a>
                            @else
                                <a href="{{ \App\Support\LedgerListUrl::index(query: ['cf' => $folder->id]) }}"
                                   class="inline-flex items-center gap-1 hover:opacity-75">
                                    <i class="fas fa-home"></i>{{ __('ledger.breadcrumb_top') }}
                                </a>
                            @endif
                        </li>
                    @else
                        <li class="whitespace-nowrap">
                            @if($isLivewire)
                                <a href="#" wire:click.prevent="changeCurrentFolder({{$folder->id}})"
                                   wire:key="bread_folder_{{$folder->id}}"
                                   class="inline-flex items-center gap-1">
                                    <i class="fas fa-folder-open"></i><span>{!! \App\Helpers\SearchHelper::highlightScopeName($folder->title, $scopeTokens, $scopePartialMatch) !!}</span>
                                </a>
                            @else
                                <a href="{{ \App\Support\LedgerListUrl::index(query: ['cf' => $folder->id]) }}"
                                   class="inline-flex items-center gap-1 hover:opacity-75">
                                    <i class="fas fa-folder-open"></i><span>{!! \App\Helpers\SearchHelper::highlightScopeName($folder->title, $scopeTokens, $scopePartialMatch) !!}</span>
                                </a>
                            @endif
                        </li>
                    @endif
                @endforeach
                @if(!is_null($thisLedgerDefine->title))
                    <li class="whitespace-nowrap inline-flex items-center gap-1">
                        <i class="fas fa-book-open"></i>{{$thisLedgerDefine->title}}
                    </li>
                @endif
                @if($tailLabel && $tailUrl)
                    <li class="whitespace-nowrap" data-ll-crumb-record><a href="{{ $tailUrl }}" class="inline-flex max-w-64 items-center gap-1 truncate hover:opacity-75">{{ $tailLabel }}</a></li>
                @endif
            </ul>
        </div>
        @if($currentBreadcrumbFolder)
            <div class="flex flex-wrap items-center gap-1 shrink-0">
                @foreach($currentBreadcrumbFolder->getAllRoles() as $role)
                    <span class="badge badge-sm badge-primary truncate max-w-full">
                        {{ $role->name }}
                    </span>
                @endforeach
            </div>
        @endif
    </div>
@endif
