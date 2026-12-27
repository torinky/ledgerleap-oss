@props([
    'ledgerDefine',
    'records',
    'columns',
    'breadcrumbs' => [],
    'overallStats' => null,
    'shape' => 'table',
    'canCreate' => false,
    'canUpdate' => false,
    'canView' => false,
    // 読めない理由（LedgerDefinePolicy::ledgerViewDenial）。'feature' か 'folder'、読めるなら null。
    'viewDenial' => null,
    'currentTenantId' => null,
    // いま開いているフォルダー。台帳の置かれたフォルダーと違うときだけ、2 行目に場所を出す（場所は帯が担う）。
    'currentFolderId' => null,
    'search' => '',
    'orderBy' => 'default',
    'orderAsc' => true,
    'defaultSortColumns' => [],
    'selectedFileId' => null,
    'selectedLedgerId' => null,
    'selectedColumnId' => null,
    'activeImportRunId' => null,
    // 意味検索モードか。オンで検索語があるとき true（§33）。帯の色相を semantic にするか composite にするかの分岐に使う。
    'showRelevance' => false,
    // 表示レベルで絞った全列（非表示の列も含む。列マネージャで再表示するため）と、この台帳定義の列の設定。
    'allColumns' => null,
    'columnPref' => ['hidden' => [], 'widths' => [], 'pin' => 0, 'folded' => false, 'order' => []],
    // 流れの中のこの台帳の範囲（V2\IndexManager::flowRanges）。from と to は台帳の中の 0 始まり、to は含まない。
    'flowRange' => null,
    // ページの送り方（pages / load）。load では続きの案内を「もっと読み込む」に向ける（決定 10）。
    'streamMode' => 'pages',
    // 段階読み込みで続きを読み込めるか。上限に達したら台帳ごとの「もっと読み込む」も出さない。
    'canLoadMore' => false,
    // この台帳のステータスの内訳（全条件の AND で数えた値、決定 13）と、いま絞っているステータス。
    'statusCounts' => [],
    'hitCount' => null,
    'activeStatus' => '',
    // 添付の見せ方（#514、モック v15 の data-filemode）。利用者ごとに全体で 1 つ。
    'fileMode' => 'compact',
    // 台帳の情報パネルの「最新の記録」（#514）。V2\IndexManager が定義ごとに 1 回の GROUP BY で引いた 'Y-m-d H:i:s' 文字列か null。
    'latestRecordAt' => null,
    // 台帳定義を管理（設定）できるか（LedgerDefinePolicy::update）。設定ボタンの有効・無効に使う。
    'canManage' => false,
    // CSV エクスポートの検索条件（旧一覧 ledgerDefine/header と同じく Export コンポーネントへ渡す。§1.2、#514）。
    'keywords' => [],
    'filter' => [],
    'exportOptions' => [],
    // 関連レコード（#668 案 R5）。true なら、台帳の見出しから一覧だけの操作（新規追加、CSV、列の表示、台帳の情報、件数の内訳、タグ）を外し、
    // 列の頭は文字だけ、レコードの名前の右に「つながり」の列を足す。形は表とカードの両方を出し、部品の箱の幅（container query）で切り替える（shape="both"）。
    'related' => false,
    // 当たった手がかり。記録 ID => ['hits' => []]。
    'relatedMeta' => [],
    // 同じ台帳が 2 つの群に出るとき、開閉の合図と id を分ける名前（num、name、similar、weak）。一覧では空。
    'scope' => '',
])
{{-- 新一覧の台帳定義ごとの区間（台帳ヘッダ + 記録の表またはカード）。
     台帳ヘッダは一覧の上端に留まる（sticky）。表の行とセルは旧一覧と共有の部品を使い、
     編集と詳細のリンク、鍵、スコアとワークフローのバッジ、AutoLink、添付、記事の「もっと見る」を落とさない。
     S4 では先頭固定の状態、右端固定の操作、列幅のリサイズ、列マネージャを足す（機能対応表）。 --}}
@php
    $recordIds = collect($records)->pluck('id')->filter()->values()->all();
    // 添付待ち（#498）。表示中の行の ID で 1 回だけ引く。行ごとに問い合わせない。
    $pendingAttachmentsByLedger = app(\App\Services\Ledger\PendingAttachmentLookupService::class)->forLedgerIds($recordIds);
    // レコード先頭のスコアの帯（#514 S5 item3）。意味検索オンなら意味的類似度、そうでなければ総合スコアを、
    // 濃さ 15〜100% へ写す（モック v15 の scoreAlpha）。色相はモードのクラス（ll-band--semantic / ll-band--composite）が決める。
    // 帯はどちらのモードでも出す（利用者の指示 2026-10-05。提案 §33 の単色・意味検索のみを上書き）。
    $band = function ($record) use ($showRelevance, $related) {
        // 関連レコードは、意味の近い候補の群（showRelevance）だけ帯を付ける。識別番号の一致の行は帯なし（総合スコアの帯も出さない）。
        if ($related && ! $showRelevance) {
            return null;
        }
        if ($showRelevance && isset($record->semantic_score)) {
            $sc = max(0, min(1, ((float) $record->semantic_score * 100 - 40) / 55));

            return [
                'mode' => 'semantic',
                'percent' => (int) round(15 + 85 * $sc),
                'tooltip' => __('ledger.semantic_score_tooltip'),
                'label' => __('ledger.v2_grid.relevance'),
                'value' => number_format((float) $record->semantic_score * 100, 1).'%',
            ];
        }
        if (($record->composite_score ?? 0) > 0) {
            $sc = max(0, min(1, (float) $record->composite_score / 100));

            return [
                'mode' => 'composite',
                'percent' => (int) round(15 + 85 * $sc),
                'tooltip' => __('ledger.composite_score_tooltip'),
                'label' => __('ledger.scoring.composite_score'),
                'value' => number_format((float) $record->composite_score, 1),
            ];
        }

        return null;
    };
    $allColumns = $allColumns ?? $columns;
    // 行の展開（#514）。開いている記録の ID 集合を Alpine（表の x-data の openIds）で持つ。
    // サーバは hidden を焼かず、morph で戻らないようにする（2026-10-05 §6 落とし穴「パネルが勝手に閉じる」）。
    // 行の展開の「変更履歴」と「添付の合計」は、#553 S1 で本文の口（ledgerV2.recordBodies）の側で取るため、
    // 一覧の初回描画では LedgerRowDetails を引かない。
    $widths = $columnPref['widths'] ?? [];
    // 幅を 1 つでも指定したら、固定レイアウトにして、指定の無い列は既定の幅にする。
    $fixedLayout = ! empty($widths);
    // 状態の列はワークフローがある台帳だけに出す（#514）。無い台帳は列ごと出さない。
    $hasStatus = (bool) $ledgerDefine->workflow_enabled;
    // id と合図の識別。関連では同じ台帳が 2 つの群に出うるので、群の名前を足す（一覧は台帳の ID だけ）。
    $sid = $ledgerDefine->id.($scope !== '' ? '-'.$scope : '');
    // 固定列の幅。文字の大きさに追従するよう、rem で持つ。操作の列だけ、ボタンの拡大に合わせて拡大率も掛ける（px だと、文字を大きくしたときラベルがはみ出す、#514 §5-21）。
    // 状態（ワークフローがあるときだけ）、更新日時、操作。データ列の幅だけが、利用者が決める px である。
    // 状態と更新日時の中身（バッジ、日時の文字）は操作の拡大率では大きくならないため、拡大率は掛けない（掛けると余白が広がる）。
    $wStatus = '11rem'; // 行頭の開閉ボタン（K4）の分を含む
    $wUpdated = '9.5rem';
    $wActions = 'calc(8.25rem * var(--ll-ctl-scale, 1))';
    $dataWidthSum = $fixedLayout ? $columns->sum(fn ($c) => (int) ($widths[(int) $c->id] ?? 160)) : 0;
    $tableWidth = $fixedLayout
        ? 'calc('.$dataWidthSum.'px + '.($hasStatus ? $wStatus.' + ' : '').$wUpdated.' + '.$wActions.')'
        : null;
    // ルートのフォルダの名前は「/」。経路には出さない（フォルダの帯と同じ）。
    $pathNames = collect($breadcrumbs)->map(fn ($f) => $f->title ?? $f->name ?? '')->filter(fn ($t) => $t !== '' && $t !== '/')->implode(' › ');
    // たたむ（決定 11）。行を隠すだけで、件数とページの区切りは変えない。
    // 切り替えは画面側（Alpine）で行い、保存だけを描画なしで送る。初めの描画はサーバの値で隠しておく（ちらつかせない）。
    $folded = (bool) ($columnPref['folded'] ?? false);
    // 関連レコードは台帳の情報パネルを持たないので、タグと機密区分は求めない（一覧と同じ判定の重い部分）。
    if ($related) {
        $userTags = collect();
        $effectiveConf = null;
        $confHasLevel = false;
        $confEditUrl = null;
        $confFolderSheetId = null;
    } else {
        // 台帳の情報パネルのタグ（#514）。利用者が付け外しできるタグだけを出す。分類（システムのタグ）は出さない（IMP-06c、旧 Tags と同じ）。
        $userTags = $ledgerDefine->tags->filter(fn ($tag) => ! $tag->isSystemSourced())->values();
        // 台帳の情報パネルの機密区分（#514）。定義の直接設定 → フォルダ → 祖先の順。folder と folder.ancestors は defineRecords が eager load 済み。
        $effectiveConf = \App\Services\ConfidentialityLevelService::getEffectiveLevel($ledgerDefine);
        // どこにも設定が無い（source が null）なら「指定なし」。フォルダから取ったら「（フォルダから継承）」の注記を添える。
        $confSourceType = $effectiveConf['source']['type'] ?? null;
        $confHasLevel = $confSourceType !== null;
        // 機密区分チップの行き先（#576 X12）。区分を決めている元を同じタブで開く。
        // 台帳の定義が元なら定義の編集（LedgerDefinePolicy::update）、フォルダが元なら一覧の上のフォルダのシート（FolderPolicy::update）。
        // どちらも開く先で検査し直す。ここは、押せない人にリンクを出さないための出し分け。
        $confEditUrl = null;
        $confFolderSheetId = null;
        if ($confHasLevel && ($effectiveConf['source']['id'] ?? null)) {
            $confSourceId = (int) $effectiveConf['source']['id'];
            if ($confSourceType === 'ledger_define' && auth()->user()?->can('update', $ledgerDefine)) {
                $confEditUrl = route('ledgerDefine.edit', ['tenant' => $currentTenantId, 'ledgerDefineId' => $confSourceId]);
            } elseif ($confSourceType === 'folder') {
                $confSourceFolder = collect([$ledgerDefine->folder])->merge($ledgerDefine->folder?->ancestors ?? [])->filter()->firstWhere('id', $confSourceId);
                if ($confSourceFolder && auth()->user()?->can('update', $confSourceFolder)) {
                    $confEditUrl = route('folder.edit', ['tenant' => $currentTenantId, 'folder' => $confSourceId]);
                    $confFolderSheetId = $confSourceId;
                }
            }
        }
    }
@endphp

<section class="ll-define-section" wire:key="ll-define-section-{{ $sid }}" data-ledger-define-section="{{ $ledgerDefine->id }}" @if ($related) data-ll-related data-scope="{{ $scope }}" @endif
         x-data="{ folded: @js($folded), descOpen: false, allOpen: false, tagsOpen: false }" :data-folded="folded ? '' : null" @if ($folded) data-folded @endif
         @ll-expand-state.window="if (Number($event.detail.define) === Number($el.dataset.ledgerDefineSection) && ($event.detail.scope ?? '') === '{{ $scope }}') allOpen = $event.detail.open"
         @ll-scroll-to-define.window="if (Number($event.detail.id) === {{ $ledgerDefine->id }}) folded = false"
         @ll-unfold.window="if (Number($event.detail.id) === {{ $ledgerDefine->id }}) { folded = false; @if (! $related) $wire.setFold({{ $ledgerDefine->id }}, false) @endif }">
    <header class="ll-define-head ll-glass border-b border-base-300" id="ll-define-head-{{ $sid }}" @if ($related) data-ll-related data-m="関連: 台帳の見出し（一覧と同じ）" @endif>
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-1" style="min-height: 3rem">
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn"
                    @click="folded = ! folded{{ $related ? '' : '; $wire.setFold('.$ledgerDefine->id.', folded)' }}"
                    aria-expanded="{{ $folded ? 'false' : 'true' }}" :aria-expanded="folded ? 'false' : 'true'"
                    aria-controls="ll-define-body-{{ $sid }}"
                    aria-label="{{ __('ledger.fold.toggle', ['title' => $ledgerDefine->title]) }}" title="{{ __('ledger.fold.tip') }}" data-ll-fold>
                <x-mary-icon name="o-chevron-down" class="ll-fold-chevron h-4 w-4" />
            </button>
            <x-mary-icon name="o-book-open" class="h-5 w-5 shrink-0 text-base-content/60" />
            <a class="ll-hit-link min-w-0 max-w-[32rem] truncate font-bold hover:underline" title="{{ $ledgerDefine->title }}"
               href="{{ \App\Support\LedgerListUrl::byDefine($ledgerDefine->id, $currentTenantId) }}">{{ $ledgerDefine->title }}</a>
            {{-- 機密区分のチップ（モック v15 の .dh-name .conf、#514）。台帳ごとに、継承も含めた有効な区分を出す。指定が無ければ出さない。 --}}
            @if ($confHasLevel)
                @php
                    $confTitle = __($effectiveConf['inherited'] ? 'ledger.v2_grid.conf_chip_inherited' : 'ledger.v2_grid.conf_chip_direct', ['label' => $effectiveConf['label']]);
                @endphp
                <x-v2.confidentiality :level="$effectiveConf['level']" :label="$effectiveConf['label']" :href="$confEditUrl" data-ll-define-conf="{{ $effectiveConf['level'] }}"
                      title="{{ $confTitle }}{{ $confEditUrl ? __('ledger.v2_grid.conf_chip_edit') : '' }}"
                      :extra="$confFolderSheetId ? ['wire:click.prevent' => 'openFolderSheet('.$confFolderSheetId.')'] : []" />
            @endif
            {{-- 件数は、いまの条件に合う件数（モック v15 の dh-meta）。内訳チップと同じ基準。全件数は台帳の情報パネルの「件数」にある。
                 条件に合う件数が分からないとき（段階読み込みの前など）は全件数を出す。 --}}
            @php
                $headCount = $hitCount ?? ($overallStats['count'] ?? null);
            @endphp
            @if ($related)
                {{-- 関連の件数は、この群のこの台帳の全体の数（ページ内の数ではない）。一部だけを出している群では、数が合わないので出さない（null）。 --}}
                @if ($hitCount !== null)
                    <x-v2.count data-ll-define-count icon="o-document-text" :value="$hitCount" show-zero
                        :label="__('ledger.v2_related.define_count_label', ['count' => number_format((int) $hitCount)])" />
                @endif
            @elseif ($headCount !== null)
                @php
                    $headFiltered = $hitCount !== null && $overallStats && (int) $hitCount !== (int) ($overallStats['count'] ?? 0);
                @endphp
                <x-v2.count data-ll-define-count icon="o-document-text" :value="$headCount" show-zero
                    :label="$headFiltered
                        ? __('ledger.v2_grid.define_hit_count_tip', ['hit' => number_format($headCount), 'total' => number_format($overallStats['count'] ?? 0)])
                        : __('ledger.v2_grid.define_count_label', ['count' => number_format($headCount)])" />
            @endif
            @if ($flowRange)
                <x-v2.count data-ll-define-range x-show="! folded" icon="o-document-text" :style="$folded ? 'display: none' : null"
                    :label="__('ledger.flow.page_range', ['from' => number_format($flowRange['from'] + 1), 'to' => number_format($flowRange['to'])])">{{ number_format($flowRange['from'] + 1) }}〜{{ number_format($flowRange['to']) }}</x-v2.count>
            @endif
            @if ($ledgerDefine->workflow_enabled && ! $related)
                <span class="badge badge-outline badge-sm gap-1"><x-mary-icon name="o-arrow-path-rounded-square" class="h-3 w-3" /> {{ __('ledger.navigation.workflow') }}</span>
                {{-- 内訳チップ（モック v15 の .dh-chip.cbtn）。押すと一覧全体をそのステータスで絞り、もう一度押すと外す。たたむと隠す。 --}}
                <span class="inline-flex flex-wrap items-center gap-1" data-ll-status-chips x-show="! folded" @if ($folded) style="display: none" @endif>
                    @foreach (\App\Livewire\Ledger\V2\IndexManager::STATUS_CHIPS as $statusValue)
                        @php
                            $statusCount = (int) ($statusCounts[$statusValue] ?? 0);
                            // 差戻しは状態ではなく、作成中のうち差し戻されたものの印（Ledger::STATUS_RETURNED）。
                            $isReturnedChip = $statusValue === \App\Models\Ledger::STATUS_RETURNED;
                            $statusEnum = $isReturnedChip ? null : \App\Enums\WorkflowStatus::from($statusValue);
                            $chipLabel = $isReturnedChip ? __('ledger.status_chip.returned') : $statusEnum->label();
                            $chipClass = $isReturnedChip ? 'badge-error badge-outline' : $statusEnum->colorClass();
                            $chipIcon = $isReturnedChip ? 'fas fa-rotate-left' : $statusEnum->icon();
                            $isActive = $activeStatus === $statusValue;
                        @endphp
                        @continue($statusCount === 0 && ! $isActive)
                        <button type="button" wire:key="ll-status-{{ $ledgerDefine->id }}-{{ $statusValue }}"
                                class="badge badge-sm gap-1 ll-tap-secondary cursor-pointer {{ $chipClass }} {{ $isActive ? 'ring-2 ring-primary' : '' }}"
                                wire:click="toggleStatusFilter('{{ $statusValue }}')" aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                                title="{{ $isReturnedChip ? __('ledger.status_chip.returned_tip') : __('ledger.status_chip.tip', ['status' => $chipLabel]) }}">
                            <i class="{{ $chipIcon }}" aria-hidden="true"></i> {{ $chipLabel }} <span class="badge border-base-300 bg-base-300 text-base-content badge-xs font-mono tabular-nums">{{ number_format($statusCount) }}</span>
                        </button>
                    @endforeach
                </span>
            @endif
            {{-- 操作ボタンの群れ。デスクトップは今までどおり同じ行に並べ（display: contents）、
                 モバイルは折り返さず横にスクロールする 1 行にする（3 段に積んで最初の画面を押し下げない、#514 §5-19）。 --}}
            <div class="ll-define-actions">
            <span class="flex-1" data-gap-ok="台帳の見出しの操作は右端にまとめる"></span>
            {{-- 行をすべて展開 / たたむ（#514 §5-22）。列見出しの先頭の矢印だけでは見つけにくいため、台帳ヘッダに文字つきで出す。
                 表の形のときだけ（カードは最初から全項目が見える）。状態は表の Alpine（openIds）にあり、イベントで受け渡す。 --}}
            @if ($shape !== 'card')
                @if ($related)<span class="hidden @min-[840px]:block">@endif
                <button type="button" class="btn btn-sm ll-tap-secondary whitespace-nowrap" data-ll-expand-all
                        x-show="! folded" @if ($folded) style="display: none" @endif
                        @click="$dispatch('ll-toggle-expand', { define: Number($el.closest('[data-ledger-define-section]').dataset.ledgerDefineSection), scope: '{{ $scope }}' })"
                        :aria-pressed="allOpen ? 'true' : 'false'">
                    <x-mary-icon name="o-chevron-double-down" class="h-4 w-4 transition-transform duration-200" ::class="allOpen ? 'rotate-180' : ''" />
                    <span x-text="allOpen ? @js(__('ledger.v2_grid.expand_all_collapse')) : @js(__('ledger.v2_grid.expand_all'))">{{ __('ledger.v2_grid.expand_all') }}</span>
                </button>
                @if ($related)</span>@endif
            @endif
            @unless ($related)
            <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                <button type="button" class="btn btn-sm ll-tap-secondary whitespace-nowrap" @click="open = ! open" :aria-expanded="open" data-ll-act="cols">
                    <x-mary-icon name="o-view-columns" class="h-4 w-4" /> {{ __('ledger.column_prefs.title') }}
                </button>
                <div x-show="open" x-cloak x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-pop-from" x-transition:enter-end="ll-anim-pop-to"
                     x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-pop-to" x-transition:leave-end="ll-anim-pop-from"
                     class="absolute right-0 top-full z-50 mt-1 w-72 rounded-box border border-base-300 bg-base-100 p-3 shadow-xl">
                    <x-ledger-v2.column-list :defineId="$ledgerDefine->id" :allColumns="$allColumns" :columnPref="$columnPref" />
                    <label class="mt-3 flex items-center gap-2 border-t border-base-300 pt-2 text-sm">
                        <span>{{ __('ledger.column_prefs.pin') }}</span>
                        <select class="select select-sm w-24" wire:change="setColumnPin({{ $ledgerDefine->id }}, $event.target.value)">
                            @foreach (range(0, \App\Services\Ledger\LedgerListPreferences::PIN_MAX) as $n)
                                <option value="{{ $n }}" @selected((int) ($columnPref['pin'] ?? 0) === $n)>{{ $n === 0 ? __('ledger.column_prefs.pin_none') : $n }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="button" class="btn btn-ghost btn-sm mt-2 w-full" wire:click="resetColumns({{ $ledgerDefine->id }})">
                        {{ __('ledger.column_prefs.reset') }}
                    </button>
                </div>
            </div>
            @if ($canCreate)
                <a class="btn btn-primary btn-sm ll-tap-primary whitespace-nowrap"
                   href="{{ route('ledger.create', ['tenant' => $currentTenantId, 'ledgerDefineId' => $ledgerDefine->id]) }}"
                   target="ledgerCreate_{{ $ledgerDefine->id }}">
                    <x-mary-icon name="o-plus-circle" class="h-4 w-4" /> {{ __('common.create') }}
                </a>
            @endif

            {{-- CSV エクスポート（§1.2、#514）。旧一覧 ledgerDefine/header と同じ出し分け。 --}}
            @if ($canView)
                <span class="contents" data-ll-act="export">
                <livewire:ledger.export :ledgerDefineId="$ledgerDefine->id"
                                        :ledgerDefineTitle="$ledgerDefine->title"
                                        :$ledgerDefine
                                        :$keywords
                                        :$filter
                                        :options="$exportOptions ?? []"
                                        wire:key="ledger_export-{{ $ledgerDefine->id }}" />
                </span>
            @else
                <div class="tooltip" data-tip="{{ __('ledger.not_allow_view') }}">
                    <button class="btn btn-outline btn-secondary bg-base-200/30 btn-sm" disabled>
                        <i class="fas fa-upload"></i>
                        {{ __('ledger.export_csv') }}
                    </button>
                </div>
            @endif

            {{-- CSV インポート（§1.2、#514）。旧一覧 ledgerDefine/header と同じ出し分け。 --}}
            @if ($canCreate)
                <span class="contents" data-ll-act="import">
                <livewire:ledger.v2.import-drawer :ledgerDefineId="$ledgerDefine->id"
                                                  wire:key="ledger_import-{{ $ledgerDefine->id }}" />
                </span>
            @else
                <div class="tooltip" data-tip="{{ __('ledger.not_allow_create') }}">
                    <button class="btn btn-outline btn-secondary bg-base-200/30 btn-sm" disabled>
                        <i class="fas fa-download"></i>
                        {{ __('ledger.import_entry.button') }}
                    </button>
                </div>
            @endif

            {{-- 台帳の情報（#514、モック v15 の .dh-info）。説明と事実を開閉する。モックの .dh-act の最後に置く。 --}}
            <button type="button" class="btn btn-ghost btn-sm ll-tap-secondary whitespace-nowrap"
                    @click="descOpen = ! descOpen" :aria-expanded="descOpen"
                    aria-controls="ll-define-desc-{{ $ledgerDefine->id }}"
                    title="{{ __('ledger.v2_grid.define_info') }}" aria-label="{{ __('ledger.v2_grid.define_info') }}"
                    data-ll-define-info>
                <x-mary-icon name="o-information-circle" class="h-4 w-4" /> {{ __('ledger.v2_grid.define_info') }}
                <x-mary-icon name="o-chevron-down" class="h-4 w-4 transition-transform" ::class="descOpen ? 'rotate-180' : ''" />
            </button>
            @endunless
            </div>
        </div>
        {{-- 2 行目: フォルダのパス、最新の記録の日付、意味検索の要約、台帳のタグ（モック v15 の .dh-sub）。
             タグは押すとその語で絞る（検索範囲の語 `#名前` を足す、#514 §5-23）。2 つまでと「+n」で、「+n」を押すと全部を出す。
             付け外しは台帳の情報パネルに置く。狭い幅は折り返す。 --}}
        @php
            // 意味検索の要約（.dh-score）。意味検索オンで検索語があるときだけ、このページの意味的類似度の平均と最高。
            $semScores = $showRelevance && ! $related ? collect($records)->pluck('semantic_score')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v * 100) : collect();
        @endphp
        @php
            // 場所は帯（現在地と対象）が担う。台帳が現在のフォルダーに直に置かれているときは出さず、
            // 飛地やサブフォルダーの台帳（帯と違う場所）だけ、台帳ごとの場所として残す。
            $showPath = $pathNames !== '' && ($related || (int) $ledgerDefine->folder_id !== (int) $currentFolderId);
        @endphp
        @if ($showPath || $userTags->isNotEmpty() || $latestRecordAt || $semScores->isNotEmpty())
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 pb-1 pl-[3.25rem] pr-3 text-xs text-base-content/60" data-ll-define-subrow>
                @if ($showPath)
                    <span class="flex min-w-0 max-w-full items-center gap-1.5" data-ll-define-path>
                        <x-mary-icon name="o-folder" class="h-3.5 w-3.5 shrink-0" />
                        <span class="min-w-0 truncate" title="{{ $pathNames }}">{{ $pathNames }}</span>
                    </span>
                @endif
                @if ($latestRecordAt)
                    <span class="tooltip flex items-center gap-1 font-mono" data-ll-define-latest data-tip="{{ __('ledger.v2_grid.define_latest_tip') }}">
                        <x-mary-icon name="o-clock" class="h-3.5 w-3.5 shrink-0" />
                        {{ __('ledger.v2_grid.define_latest_short', ['date' => \Illuminate\Support\Carbon::parse($latestRecordAt)->format('Y-m-d')]) }}
                    </span>
                @endif
                @if ($semScores->isNotEmpty())
                    <span class="tooltip flex items-center gap-1 font-mono" data-ll-define-score data-tip="{{ __('ledger.v2_grid.define_score_tip') }}">
                        <x-mary-icon name="o-sparkles" class="h-3.5 w-3.5 shrink-0" />
                        {{ __('ledger.v2_grid.define_score_value', ['avg' => number_format($semScores->avg(), 1), 'max' => number_format($semScores->max(), 1)]) }}
                    </span>
                @endif
                @if ($userTags->isNotEmpty())
                    <span class="flex flex-wrap items-center gap-1" data-ll-define-tagrow>
                        @foreach ($userTags as $tag)
                            <button type="button" wire:key="ll-subtag-{{ $ledgerDefine->id }}-{{ $tag->id }}"
                                    class="badge badge-ghost badge-sm max-w-32 cursor-pointer gap-0.5 font-bold hover:badge-primary tooltip tooltip-bottom"
                                    @if ($loop->index >= 2) x-show="tagsOpen" style="display: none" @endif
                                    wire:click="applyScopeToken(@js($tag->name))"
                                    data-tip="{{ __('ledger.v2_grid.define_tag_filter', ['name' => $tag->name]) }}"
                                    aria-label="{{ __('ledger.v2_grid.define_tag_filter', ['name' => $tag->name]) }}">
                                <span class="text-primary">#</span><span class="truncate">{{ $tag->name }}</span>
                            </button>
                        @endforeach
                        @if ($userTags->count() > 2)
                            <button type="button" class="badge badge-ghost badge-sm cursor-pointer font-bold" data-ll-tags-more
                                    @click="tagsOpen = ! tagsOpen" :aria-expanded="tagsOpen ? 'true' : 'false'"
                                    :title="tagsOpen ? @js(__('ledger.v2_grid.define_tags_less')) : @js(__('ledger.v2_grid.define_tags_more', ['count' => $userTags->count() - 2]))">
                                <span x-show="! tagsOpen">+{{ $userTags->count() - 2 }}</span>
                                <span x-show="tagsOpen" style="display: none">{{ __('ledger.v2_grid.define_tags_close') }}</span>
                            </button>
                        @endif
                    </span>
                @endif
            </div>
        @endif
        {{-- IM-C08（#637）: CSV 取り込みの実行中だけ、編集を止めてよい旨の帯。詳細（livewire/ledger/v2/show）と同じ部品。 --}}
        @if ($activeImportRunId)
            <div class="px-3 pb-2" data-ll-define-import-notice>
                <x-ledger.import-running-notice :run-id="$activeImportRunId" class="items-start" />
            </div>
        @endif
        @unless ($related)
        {{-- 台帳の情報（#514）。説明（Markdown）と事実を開閉する。モック v15 の .dh-desc。 --}}
        {{-- 枠の形（モック v13 の list-drawer、R-G02）。説明があるときは台帳名の下に全幅の枠（説明、事実の行、タグ、台帳の管理）。
             説明が無いときは右寄せの枠にして、事実、タグ、台帳の管理を横に詰める（高さを取らない）。 --}}
        @php $hasDesc = filled($ledgerDefine->list_description); @endphp
        <div id="ll-define-desc-{{ $ledgerDefine->id }}" x-show="descOpen" x-collapse.duration.200ms x-cloak
             class="border-t border-base-300 px-3 py-2 {{ $hasDesc ? '' : 'flex justify-end' }}" data-ll-define-desc>
            <aside class="rounded-box border border-base-300 bg-base-200/50 p-2.5 text-sm {{ $hasDesc ? 'flex w-full flex-col gap-2' : 'flex w-full flex-wrap items-start gap-x-6 gap-y-2 lg:w-auto lg:max-w-5xl' }}"
                   data-ll-define-frame="{{ $hasDesc ? 'full' : 'compact' }}" aria-label="{{ __('ledger.v2_grid.define_info') }}">
                @if ($hasDesc)
                    <div class="prose prose-sm max-w-none dark:prose-invert" data-ll-define-description>
                        {!! \Illuminate\Support\Str::markdown($ledgerDefine->list_description) !!}
                    </div>
                @endif
                @php $sectionLine = $hasDesc ? 'border-t border-base-300 pt-2' : ''; @endphp
                {{-- 事実（#514、モック v15 の .dh-facts）。ヘッダに無い情報だけ。横に並べ、幅が足りなければ折り返す。 --}}
                <dl class="flex flex-wrap gap-x-5 gap-y-1 {{ $sectionLine }}" data-ll-define-facts>
                    <div class="flex gap-2"><dt class="font-bold text-base-content/60">{{ __('ledger.v2_grid.define_latest_record') }}</dt>
                        <dd class="font-mono">
                            @if ($latestRecordAt)
                                {{ \Illuminate\Support\Carbon::parse($latestRecordAt)->format('Y-m-d H:i') }}
                            @else
                                —
                            @endif
                        </dd></div>
                    <div class="flex gap-2"><dt class="font-bold text-base-content/60">{{ __('ledger.v2_grid.define_updated') }}</dt>
                        <dd class="font-mono">{{ $ledgerDefine->updated_at?->format('Y-m-d H:i') }}</dd></div>
                        {{-- 件数とワークフローは台帳ヘッダの件数とバッジが、機密区分は台帳ヘッダのチップが担う。
                             チップが出ない「指定なし」の台帳だけ、ここに 1 行残す（ヘッダに何も無い理由を示すため）。 --}}
                        @unless ($confHasLevel)
                            <div class="flex gap-2"><dt class="font-bold text-base-content/60">{{ __('ledger.v2_grid.define_confidentiality') }}</dt>
                            <dd class="min-w-0 break-words" data-ll-define-unclassified>{{ __('ledger.v2_grid.define_confidentiality_none') }}</dd></div>
                        @endunless
                        <div class="flex min-w-0 gap-2"><dt class="font-bold text-base-content/60">{{ __('ledger.v2_grid.define_path') }}</dt>
                        <dd class="min-w-0 break-words">{{ $pathNames ?: __('ledger.folder.root') }}</dd></div>
                    </dl>

                    {{-- タグ（#514、モック v15 の .dh-tags）。誰でも付け外しできる。 --}}
                    <div class="{{ $sectionLine }}" data-ll-define-tags>
                        <div class="text-xs font-bold text-base-content/60">
                            {{ __('ledger.v2_grid.define_tags_heading') }}
                            <span class="font-normal text-base-content/40">{{ __('ledger.v2_grid.define_tags_note') }}</span>
                        </div>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5" x-data="{ adding: false, name: '' }">
                            @foreach ($userTags as $tag)
                                <span wire:key="ll-tag-{{ $ledgerDefine->id }}-{{ $tag->id }}" class="badge badge-ghost badge-sm gap-1 pr-1 font-bold">
                                    <span class="text-primary">#</span>{{ $tag->name }}
                                    <button type="button" wire:click="removeTag({{ $ledgerDefine->id }}, {{ $tag->id }})"
                                            class="opacity-50 hover:opacity-100" title="{{ __('ledger.v2_grid.define_tag_remove', ['name' => $tag->name]) }}"
                                            aria-label="{{ __('ledger.v2_grid.define_tag_remove', ['name' => $tag->name]) }}">
                                        <x-mary-icon name="o-x-mark" class="h-3 w-3" />
                                    </button>
                                </span>
                            @endforeach
                            <button type="button" x-show="! adding" x-cloak class="btn btn-ghost btn-xs border border-dashed border-base-300 font-bold"
                                    @click="adding = true; $nextTick(() => $refs.taginput?.focus())"
                                    title="{{ __('ledger.v2_grid.define_tag_add') }}">
                                <x-mary-icon name="o-plus" class="h-3 w-3" /> {{ __('ledger.v2_grid.define_tag_add_label') }}
                            </button>
                            <input x-ref="taginput" x-show="adding" x-cloak x-model="name" type="text" maxlength="{{ \App\Livewire\Ledger\V2\IndexManager::TAG_NAME_MAX }}"
                                   class="input input-xs w-28" placeholder="{{ __('ledger.v2_grid.define_tag_placeholder') }}"
                                   aria-label="{{ __('ledger.v2_grid.define_tag_add') }}"
                                   @keydown.enter.prevent="if (name.trim() !== '') { $wire.addTag({{ $ledgerDefine->id }}, name); name = ''; adding = false; }"
                                   @keydown.escape="adding = false"
                                   @blur="if (name.trim() === '') { adding = false; }">
                        </div>
                    </div>

                    {{-- 台帳の情報の操作（#514、モック 内部の設計メモ）。確かめる、変える、作るの 3 組。
                         誰でも使う確かめる組を先に、管理者の変える組、作る組の順に置く。ボタンは 5 つとも二次の見た目（.ll-define-groups .btn）。 --}}
                    <div class="{{ $sectionLine }}" data-ll-define-manage>
                        <div class="ll-define-groups">
                            {{-- 確かめる。開く操作（IndexManager::authorizedModalResourceName）は ledgerView で調べ直す。読めない人には押せなくし、黙って終わらせない（#593） --}}
                            <div class="ll-define-group" data-ll-define-group="check">
                                <div class="text-xs font-bold text-base-content/60">{{ __('ledger.v2_grid.define_group_check') }}</div>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    @unless ($canView)
                                        {{-- 読めない人にも変更の問い合わせ先は出す（SC6）。開く先は問い合わせ先だけの層で、役割の権限、活動履歴、記録の中身は出さない --}}
                                        <button type="button" class="btn btn-sm" data-ll-define-ask data-ll-define-ask-noread
                                                wire:click="openChangeContacts({{ $ledgerDefine->id }})"
                                                title="{{ __('ledger.change_contacts.ask_hint_noread') }}">
                                            <x-mary-icon name="o-user-group" class="h-4 w-4" /> {{ __('ledger.change_contacts.ask') }}
                                        </button>
                                    @endunless
                                    <button type="button" class="btn btn-sm" @disabled(! $canView)
                                            wire:click="openPermissionModal('LedgerDefine', {{ $ledgerDefine->id }}, @js($ledgerDefine->title))">
                                        <x-mary-icon name="o-shield-check" class="h-4 w-4" /> {{ __('ledger.access_and_permissions.title') }}
                                    </button>
                                    <button type="button" class="btn btn-sm" @disabled(! $canView)
                                            wire:click="openActivityModal('LedgerDefine', {{ $ledgerDefine->id }}, @js($ledgerDefine->title))">
                                        <x-mary-icon name="o-clock" class="h-4 w-4" /> {{ __('ledger.activity.title') }}
                                    </button>
                                </div>
                                @unless ($canView)
                                    <p class="mt-1.5 max-w-sm text-xs text-base-content/70" data-ll-define-noread="{{ $viewDenial === 'feature' ? 'feature' : 'folder' }}">{{ $viewDenial === 'feature' ? __('ledger.change_contacts.cannot_read_feature') : __('ledger.change_contacts.cannot_read') }}</p>
                                @endunless
                            </div>

                            {{-- 変える。管理権限が無ければ押せない形で残し、理由を添える（DF-H09、SC6） --}}
                            <div class="ll-define-group" data-ll-define-group="change">
                                <div class="text-xs font-bold text-base-content/60">{{ __('ledger.v2_grid.define_group_change') }}</div>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    @if ($canManage)
                                        {{-- 定義の編集の該当のタブを直接開く（DefineEdit の ?tab=settings / columns、R-G03） --}}
                                        <a class="btn btn-sm" href="{{ route('ledgerDefine.edit', ['tenant' => $currentTenantId, 'ledgerDefineId' => $ledgerDefine->id, 'tab' => 'settings']) }}"
                                           data-ll-define-setting>
                                            <x-mary-icon name="o-cog-6-tooth" class="h-4 w-4" /> {{ __('ledger.define_v2.edit.tab_settings') }}
                                        </a>
                                        <a class="btn btn-sm" href="{{ route('ledgerDefine.edit', ['tenant' => $currentTenantId, 'ledgerDefineId' => $ledgerDefine->id, 'tab' => 'columns']) }}"
                                           data-ll-define-columns>
                                            <x-mary-icon name="o-queue-list" class="h-4 w-4" /> {{ __('ledger.define_v2.edit.tab_columns') }}
                                        </a>
                                    @else
                                        <button type="button" class="btn btn-sm" disabled title="{{ __('ledger.not_allow_manage') }}">
                                            <x-mary-icon name="o-cog-6-tooth" class="h-4 w-4" /> {{ __('ledger.define_v2.edit.tab_settings') }}
                                        </button>
                                        <button type="button" class="btn btn-sm" disabled title="{{ __('ledger.not_allow_manage') }}">
                                            <x-mary-icon name="o-queue-list" class="h-4 w-4" /> {{ __('ledger.define_v2.edit.tab_columns') }}
                                        </button>
                                    @endif
                                </div>
                                {{-- 読める人には問い合わせ先の場所を言う。問い合わせ先はアクセスと権限のダイアログにある（同じダイアログを開くボタンは重ねない） --}}
                                @if (! $canManage && $canView)
                                    <p class="mt-1.5 max-w-sm text-xs text-base-content/70" data-ll-define-change-note>{{ __('ledger.v2_grid.define_change_note') }}</p>
                                @endif
                            </div>

                            @if (app(\App\Services\UserService::class)->hasPermission(auth()->user(), 'create_ledger_defines'))
                                {{-- 作る。元の台帳が決まった状態で作成を開く（X10 の入口 3）。作る先は開いた先で、書き込めるフォルダーだけから選ぶ --}}
                                <div class="ll-define-group" data-ll-define-group="create">
                                    <div class="text-xs font-bold text-base-content/60">{{ __('ledger.v2_grid.define_group_create') }}</div>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        <a class="btn btn-sm" href="{{ route('ledgerDefine.create', ['tenant' => $currentTenantId, 'source' => $ledgerDefine->id]) }}"
                                           wire:click.prevent="openDefineCreate(true, {{ $ledgerDefine->id }})" data-ll-define-from-this>
                                            <x-mary-icon name="o-document-duplicate" class="h-4 w-4" /> {{ __('ledger.define_v2.create.entry_from_this') }}
                                        </a>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
            </aside>
        </div>
        @endunless
    </header>
    {{-- 縮小した張り付き（モバイル、案 M1）。台帳ヘッダの全体は台帳の先頭で今までどおり出て、張り付かない。
         全体が帯の下へ隠れると（JS が data-ll-head-out を付ける）、台帳名、機密区分、件数、⋯ の 1 行だけが帯の下に張り付く。
         操作（列の表示、新規追加、CSV、台帳の情報）は ⋯ のメニューに集め、台帳ヘッダの同じ部品へ渡す。広い幅では出さない。
         高さ 0 の枠に絶対配置で重ねるので、本文を押し下げない。 --}}
    @unless ($related)
    <div class="ll-define-mini" data-ll-define-mini
         x-data="{ m: false, goHead(act) {
             this.m = false;
             const sec = this.$el.closest('[data-ledger-define-section]');
             const main = document.querySelector('.ll-m-main');
             if (! sec || ! main) { return; }
             const band = document.querySelector('.ll-folderband');
             const top = sec.getBoundingClientRect().top - main.getBoundingClientRect().top - (band ? band.offsetHeight : 0);
             main.scrollBy({ top: top, behavior: 'instant' });
             if (act === 'info') { this.descOpen = true; return; }
             this.$nextTick(() => sec.querySelector('[data-ll-act=' + act + '] button')?.click());
         } }"
         @click.outside="m = false" @keydown.escape.window="m = false">
        <div class="ll-define-mini-in border-b border-base-300">
            <span class="min-w-0 flex-1 truncate font-bold" title="{{ $ledgerDefine->title }}">{{ $ledgerDefine->title }}</span>
            @if ($confHasLevel)
                <x-v2.confidentiality :level="$effectiveConf['level']" :label="$effectiveConf['label']" class="shrink-0" title="{{ $confTitle }}" />
            @endif
            @if ($headCount !== null)
                <x-v2.count class="shrink-0" icon="o-document-text" :value="$headCount" show-zero
                    :label="__('ledger.v2_grid.define_count_label', ['count' => number_format($headCount)])" />
            @endif
            <div class="relative shrink-0">
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="m = ! m" :aria-expanded="m"
                        aria-haspopup="menu" aria-label="{{ __('ledger.v2_grid.mini_more') }}" title="{{ __('ledger.v2_grid.mini_more') }}" data-ll-mini-more>
                    <x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5" />
                </button>
                <ul class="menu absolute right-0 top-full z-50 mt-1 w-56 rounded-box border border-base-300 bg-base-100 p-1 shadow" role="menu"
                    x-show="m" x-cloak style="display: none" data-ll-mini-menu>
                    <li role="none"><button type="button" role="menuitem" class="ll-tap-secondary" @click="goHead('cols')">
                        <x-mary-icon name="o-view-columns" class="h-4 w-4" /> {{ __('ledger.column_prefs.title') }}</button></li>
                    @if ($canCreate)
                        <li role="none"><a role="menuitem" class="ll-tap-secondary" target="ledgerCreate_{{ $ledgerDefine->id }}"
                               href="{{ route('ledger.create', ['tenant' => $currentTenantId, 'ledgerDefineId' => $ledgerDefine->id]) }}">
                            <x-mary-icon name="o-plus-circle" class="h-4 w-4" /> {{ __('common.create') }}</a></li>
                    @endif
                    @if ($canView)
                        <li role="none"><button type="button" role="menuitem" class="ll-tap-secondary" @click="goHead('export')">
                            <x-mary-icon name="o-arrow-up-tray" class="h-4 w-4" /> {{ __('ledger.export_csv') }}</button></li>
                    @endif
                    @if ($canCreate)
                        <li role="none"><button type="button" role="menuitem" class="ll-tap-secondary" @click="goHead('import')">
                            <x-mary-icon name="o-arrow-down-tray" class="h-4 w-4" /> {{ __('ledger.import_entry.button') }}</button></li>
                    @endif
                    <li role="none"><button type="button" role="menuitem" class="ll-tap-secondary" @click="goHead('info')">
                        <x-mary-icon name="o-information-circle" class="h-4 w-4" /> {{ __('ledger.v2_grid.define_info') }}</button></li>
                </ul>
            </div>
        </div>
    </div>

    @endunless

    <div class="px-3 py-1" data-ll-folded-note x-show="folded" @if (! $folded) style="display: none" @endif>
        <button type="button" class="btn btn-ghost btn-sm ll-tap-secondary text-base-content/70"
                @click="folded = false{{ $related ? '' : '; $wire.setFold('.$ledgerDefine->id.', false)' }}"
                aria-controls="ll-define-body-{{ $sid }}">
            <x-mary-icon name="o-bars-3" class="h-4 w-4" aria-hidden="true" /> {{ __('ledger.fold.note') }}
            <x-v2.count :label="__('ledger.fold.note_tip', ['count' => count($records)])">{{ count($records) }}</x-v2.count>
        </button>
    </div>
    <div id="ll-define-body-{{ $sid }}" x-show="! folded" x-collapse.duration.200ms @if ($folded) style="display: none" @endif data-ll-define-body>
    {{-- 台帳がページをまたぐときの案内（モック v15 の .cont）。たたんでもページは変わらないので、たたむ勧めは出さない（決定 11）。 --}}
    @if ($flowRange && $flowRange['from'] > 0)
        <div class="ll-cont px-3 py-1.5 text-sm text-base-content/70" data-ll-cont-prev>
            <x-mary-icon name="o-chevron-up" class="h-4 w-4 align-text-bottom" aria-hidden="true" />
            <x-v2.count icon="o-document-text" :label="__('ledger.flow.prev', ['to' => number_format($flowRange['from'])])">1〜{{ number_format($flowRange['from']) }}</x-v2.count>
            <button type="button" class="link link-primary" wire:click="previousPage('page')">{{ __('ledger.flow.prev_link') }}</button>
        </div>
    @endif
    @if ($shape === 'card' || $shape === 'both')
        @if ($shape === 'both')<div class="@min-[840px]:hidden" data-ll-related-cards data-m="関連: カードの列">@endif
        <div class="ll-cards px-3 py-2">
            @foreach ($records as $ledgerRecord)
                <x-ledger-v2.record-card :ledgerRecord="$ledgerRecord" :columns="$columns" :canUpdate="$canUpdate" :canView="$canView"
                    :currentTenantId="$currentTenantId" :search="$search" :pendingAttachmentsByLedger="$pendingAttachmentsByLedger"
                    :selectedFileId="$selectedFileId" :selectedLedgerId="$selectedLedgerId" :activeImportRunId="$activeImportRunId" :band="$band($ledgerRecord)"
                    :canDuplicate="$canCreate" :defineTitle="$ledgerDefine->title" :file-mode="$fileMode" :related="$relatedMeta[$ledgerRecord->id] ?? null" />
            @endforeach
        </div>
        @if ($shape === 'both')</div>@endif
    @endif
    @if ($shape !== 'card')
        @if ($shape === 'both')<div class="hidden @min-[840px]:block" data-ll-related-table data-m="関連: 表">@endif
        <table class="ll-table table table-zebra table-sm {{ $fixedLayout ? 'll-fixed' : 'w-full' }} {{ $hasStatus ? '' : 'll-no-status' }}" wire:key="ll-table-{{ $sid }}"
               @if ($related) data-ll-related data-scope="{{ $scope }}" @endif
               data-pin="{{ (int) ($columnPref['pin'] ?? 0) }}" data-define="{{ $ledgerDefine->id }}" data-has-status="{{ $hasStatus ? 1 : 0 }}"
               data-ll-record-bodies-url="{{ route('ledgerV2.recordBodies', ['tenant' => $currentTenantId]) }}"
               data-ll-record-body-loading="{{ __('ledger.v2_grid.records_loading') }}"
               data-ll-record-body-failed="{{ __('ledger.v2_grid.records_load_failed') }}"
               data-ll-record-body-retry="{{ __('ledger.v2_grid.records_retry') }}"
               data-ll-record-body-highlight="{{ $search }}"
               x-data="{ openIds: [], lastOpenId: null, get allRowIds() { return [...new Set([...this.$root.querySelectorAll('[data-ll-record-id]')].map((el) => Number(el.dataset.llRecordId)))]; }, get allOpen() { const all = this.allRowIds; return all.length > 0 && all.every((id) => this.openIds.includes(id)); }, toggleRow(id) { const i = this.openIds.indexOf(id); if (i >= 0) { this.openIds.splice(i, 1); this.lastOpenId = this.openIds.length ? this.openIds[this.openIds.length - 1] : null; const rowEl = document.getElementById('ledger-row-' + id); if (rowEl) { window.setTimeout(() => { if (document.activeElement !== document.body && document.activeElement !== rowEl) { return; } rowEl.scrollIntoView({ block: 'nearest' }); if (document.activeElement !== rowEl) { rowEl.focus({ preventScroll: true }); } }, 400); } } else { this.openIds.push(id); this.lastOpenId = id; window.llFetchRecordBody && window.llFetchRecordBody(id); } }, expandAll() { this.openIds = [...this.allRowIds]; this.lastOpenId = this.openIds.length ? this.openIds[this.openIds.length - 1] : null; window.llFetchRecordBodies && window.llFetchRecordBodies(this.allRowIds); }, collapseAll() { this.openIds = []; this.lastOpenId = null; }, closeRow(id) { const i = this.openIds.indexOf(Number(id)); if (i >= 0) { this.openIds.splice(i, 1); this.lastOpenId = this.openIds.length ? this.openIds[this.openIds.length - 1] : null; } } }"
               @ll-close-row.window="closeRow($event.detail.id)"
               @ll-toggle-expand.window="if (Number($event.detail.define) === Number($el.dataset.define) && ($event.detail.scope ?? '') === @js($scope)) { allOpen ? collapseAll() : expandAll() }"
               x-effect="$dispatch('ll-expand-state', { define: Number($el.dataset.define), scope: @js($scope), open: allOpen })"
               @if ($fixedLayout) style="table-layout: fixed; width: {{ $tableWidth }}" @endif>
            @if ($fixedLayout)
                <colgroup>
                    @if ($hasStatus)
                        <col style="width: {{ $wStatus }}">
                    @endif
                    @foreach ($columns as $col)
                        <col style="width: {{ (int) ($widths[(int) $col->id] ?? 160) }}px">
                    @endforeach
                    <col style="width: {{ $wUpdated }}">
                    <col style="width: {{ $wActions }}">
                </colgroup>
            @endif
            <thead>
                <x-ledger-v2.table-header :ledgerDefine="$ledgerDefine" :orderBy="$orderBy" :orderAsc="$orderAsc"
                    :columns="$columns" :defaultSortColumns="$defaultSortColumns" :pin="(int) ($columnPref['pin'] ?? 0)" :plain="$related" :related="$related" />
            </thead>
            <tbody>
                @foreach ($records as $ledgerRecord)
                    <x-ledger-v2.table-row :ledgerRecord="$ledgerRecord" :columns="$columns" :highlightKeyword="$search"
                        :canUpdate="$canUpdate" :canView="$canView" :canDuplicate="$canCreate"
                        :pendingAttachmentsByLedger="$pendingAttachmentsByLedger" :currentTenantId="$currentTenantId"
                        :selectedFileId="$selectedFileId" :selectedLedgerId="$selectedLedgerId" :selectedColumnId="$selectedColumnId"
                        :activeImportRunId="$activeImportRunId" :band="$band($ledgerRecord)" :file-mode="$fileMode" :related="$relatedMeta[$ledgerRecord->id] ?? null" />
                @endforeach
            </tbody>
        </table>
        @if ($shape === 'both')</div>@endif
    @endif
    @if ($flowRange && $flowRange['to'] < $flowRange['hits'])
        <div class="ll-cont px-3 py-1.5 text-sm text-base-content/70" data-ll-cont-next>
            <x-mary-icon name="o-chevron-down" class="h-4 w-4 align-text-bottom" />
            @if ($streamMode === 'load')
                <x-v2.count icon="o-document-text" :label="__('ledger.stream.cont_next', ['from' => number_format($flowRange['to'] + 1), 'to' => number_format($flowRange['hits'])])">{{ number_format($flowRange['to'] + 1) }}〜{{ number_format($flowRange['hits']) }}</x-v2.count>
                @if ($canLoadMore)
                    <button type="button" class="link link-primary" wire:click="loadMore">{{ __('ledger.stream.load_more') }}</button>
                @endif
            @else
                <x-v2.count icon="o-document-text" :label="__('ledger.flow.next', ['from' => number_format($flowRange['to'] + 1), 'to' => number_format($flowRange['hits'])])">{{ number_format($flowRange['to'] + 1) }}〜{{ number_format($flowRange['hits']) }}</x-v2.count>
                <button type="button" class="link link-primary" wire:click="nextPage('page')">{{ __('ledger.flow.next_link') }}</button>
            @endif
        </div>
    @endif
    </div>
</section>
