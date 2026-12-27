@props([
    'ledgerRecord',
    'columnDefine',
    'canView' => false,
    'allAttachments' => null,
    'pendingAttachmentsByLedger' => null,
    'highlightKeyword' => null,
    'currentTenantId' => null,
    'selectedFileId' => null,
    'expandableObserveResize' => true,
    'variant' => null,
    // 添付の見せ方（#514）。icon / compact / full。旧一覧は既定の compact のまま。
    'fileMode' => 'compact',
    // 添付セル（livewire:ledger.records-table-row）の wire:key の接尾辞。
    // 同じ記録×列のセルが一覧の主セル・行の展開・読むドロワーに並ぶとキーが重複し、
    // 別モード（compact と full）のインスタンスが取り違えられる。場所ごとに変える。
    'keySuffix' => '',
    // 記事（textarea）を省略せず全文で出す（#514 の行の展開）。読み手のドロワーを使わない。
    'articleExpanded' => false,
    // 記録の名前のセルを詳細への本物のリンクにする（v2 の一覧の行。右クリック、⌘、中ボタンで別のタブや分割表示に開ける）。
    'detailHref' => null,
])
{{-- 記録 1 件の 1 列分のセルの中身（権限なし、添付列、空、通常の列）。
     旧一覧の表（table-row）と新一覧の表とカードが共有する。td や li などの入れ物は呼び出し側が持つ。 --}}
@php
    use App\Helpers\SearchHelper;
    $searchKeywords = SearchHelper::extractKeywords($highlightKeyword);
    $allAttachments = collect($allAttachments);
@endphp
@php
    $isAttachmentColumn =
        in_array($columnDefine->type ?? null, ['file', 'files']) ||
        in_array($columnDefine->input_type ?? null, ['file', 'files']);
    $isMockAttachmentColumn = \App\Services\Ledger\MockAttachmentService::isMockColumn(
        $columnDefine->id ?? null,
    );
@endphp
@if (!$canView)
    <x-ledger.not-authorized-message />
@elseif($isMockAttachmentColumn && \App\Services\Ledger\MockAttachmentService::isEnabled())
    @php
        $mockFiles = \App\Services\Ledger\MockAttachmentService::getMockFiles();
        $mockColumnId = config('mock.attachment.column_id', -1);
        // モックファイルに対してもヒット判定を行う
        foreach ($mockFiles as &$mf) {
            $mf['is_hit'] = SearchHelper::isFileDataHit($mf, $searchKeywords);
        }
        unset($mf); // 参照を解除してサイドエフェクトを防ぐ
    @endphp
    <x-ledger.attachment-list :files="$mockFiles" mode="compact" :column-id="$mockColumnId" :tenant-id="$currentTenantId"
        :search="$highlightKeyword" :selected-file-id="$selectedFileId" />
    <x-ledger.attachment-list :files="$mockFiles" mode="icon-only" :column-id="$mockColumnId" :tenant-id="$currentTenantId"
        :search="$highlightKeyword" :selected-file-id="$selectedFileId" />
    <x-ledger.attachment-list :files="$mockFiles" mode="full" :column-id="$mockColumnId" :tenant-id="$currentTenantId"
        :search="$highlightKeyword" :selected-file-id="$selectedFileId" />
@elseif($isAttachmentColumn)
    @php
        // 添付待ち（#498 スプリント 4b）。親（records-section / related-ledgers）が
        // 表示中の行の ID で 1 回だけ引いた結果から、このセル（レコード×カラム）分だけ絞り込む。
        $pendingFilesForCell = ($pendingAttachmentsByLedger ?? collect())
            ->get($ledgerRecord->id, collect())
            ->where('column_id', $columnDefine->id)
            ->values();
        // 添付の見せ方（#514）。設定は icon / compact / full、部品は icon-only / compact / full を取る。
        $attachmentListMode = $fileMode === 'icon' ? 'icon-only' : $fileMode;
    @endphp
    <livewire:ledger.records-table-row
        :ledgerId="$ledgerRecord->id"
        :columnId="$columnDefine->id"
        :highlightKeyword="$highlightKeyword"
        :canView="$canView"
        :currentTenantId="$currentTenantId"
        :selectedFileId="$selectedFileId"
        :pendingFiles="$pendingFilesForCell"
        :mode="$attachmentListMode"
        wire:key="ledger-attachment-cell-{{ $ledgerRecord->id }}-{{ $columnDefine->id }}{{ $keySuffix }}{{ $attachmentListMode === 'compact' ? '' : '-'.$attachmentListMode }}"
        defer />
@else
    @if (empty($ledgerRecord->content[$columnDefine->id]))
        {{--                    @php \Log::info('Debug table-row: content empty', ['id' => $columnDefine->id, 'content' => $ledgerRecord->content]); @endphp --}}
        <x-ledger.empty-message class="flex w-full justify-center" />
    @else
        @php
            // ColumnHtmlServiceでHTMLを生成し、もっと見るの表示可否は
            // expandable-content 側の実測（overflow）に委ねる。
            $columnHtml = ColumnHtml::setAttachmentCollection(
                $allAttachments->get($ledgerRecord->id, collect())->keyBy('hashedbasename'),
            )
                ->setAttachmentContents($ledgerRecord->content_attached[$columnDefine->id] ?? [])
                ->setSource('table-row')
                ->setVariant($variant)
                ->show(
                    $columnDefine,
                    $ledgerRecord->content[$columnDefine->id],
                    $canView,
                    [],
                    '',
                    false,
                    $ledgerRecord,
                    $highlightKeyword,
                    $currentTenantId,
                );
            $columnHtmlString = $columnHtml->toHtml();
        @endphp
        @if ($variant === 'v2' && ($columnDefine->type ?? null) === 'textarea' && $articleExpanded)
            {{-- 行の展開（#514）: 記事を省略せず全文で出す。 --}}
            <div class="prose prose-sm max-w-none dark:prose-invert">{!! $columnHtmlString !!}</div>
        @elseif ($variant === 'v2' && ($columnDefine->type ?? null) === 'textarea')
            {{-- 新一覧の記事セル（#514、#553 S2）: 省略した本文と「全文」ボタン。
                 全文は読むドロワー（#ll-readpane）が口（ledgerV2.recordBodies）から取りに行く。
                 押すと合図（ll-open-reader）を送るだけで、一覧の部品は描き直さない。
                 旧一覧（variant が v2 でない）の振る舞いは変えない。 --}}
            <div class="ll-read-cell">
                <div class="ll-read-preview">{!! $columnHtmlString !!}</div>
                <button type="button" class="btn btn-sm btn-ghost mt-1 gap-1 ll-tap-secondary"
                        @click="$dispatch('ll-open-reader', { ledgerId: {{ $ledgerRecord->id }}, columnId: {{ $columnDefine->id }} })"
                        title="{{ __('ledger.v2_grid.read_full') }}" aria-label="{{ __('ledger.v2_grid.read_full') }}">
                    <i class="fas fa-file-lines text-sm"></i> {{ __('ledger.v2_grid.read_full') }}
                </button>
            </div>
        @else
        @php
            // 名前のセルは、値全体が詳細への本物のリンクになる。値の中の自動リンク（識別番号の短縮リンクなど）は外して入れ子を避ける。
            // ボタンなどの操作が値の中にあるときは、リンクにしない。
            if ($detailHref && ($variant ?? null) === 'v2') {
                $plainHtml = preg_replace('~</?a\b[^>]*>~i', '', $columnHtmlString);
                if (! preg_match('/<(button|input|select|textarea)[\s>]/i', $plainHtml)) {
                    $columnHtmlString = '<a href="'.e($detailHref).'" class="ll-name-link" data-ll-record-link>'.$plainHtml.'</a>';
                }
            }
        @endphp
        {{-- IMP-01c 対策1: <x-expandable-content> の直書き化（行ループ内で最高頻度・約90回/リクエスト）。ブロック内側の行は resources/views/components/expandable-content.blade.php とバイト単位で同一になるよう、コンポーネント側のインデントのまま複製している（ブロック先頭行のインデントのみ差分が残り、往復あたり約1.6KBのペイロード増。計測はコミット 9699f577 参照）。$attributes は本呼び出し側では常に空のため merge() の結果は静的な class="transition-all duration-500" に一致する。コンポーネント本体は ledgerDefine.header 等の他の呼び出し元向けに変更せず残している。本体のマークアップを変更する際はこの直書きブロックも同時に更新すること（ExpandableContentComponentTest の契約テストがトリップワイヤー）。 --}}
        <div x-data="expandableContent({
    maxHeight: '6rem',
    observeResize: @js($expandableObserveResize),
})" x-intersect.once.threshold.10="activate()" class="relative">
    <div x-ref="content" :class="{ 'overflow-hidden': !expanded }" :style="contentStyle"
        class="transition-all duration-500">
        {!! $columnHtmlString !!}
    </div>

    <button x-show="showToggle" @click="toggle()" type="button" class="btn btn-sm btn-ghost w-full mt-2 gap-2">
        <span x-text="expanded ? '{{ __('ledger.show_less') }}' : '{{ __('ledger.show_more') }}'"></span>
        <i class="fas text-sm transition-transform duration-200"
:class="{
    'fa-chevron-up': expanded,
    'fa-chevron-down': !expanded
}"></i>
    </button>
</div>
        @endif
    @endif
@endif
