@props(['ledgerRecord', 'showScore' => true])
{{-- 記録のスコア（意味検索の類似度、総合スコア）とワークフローの状態のバッジ。
     旧一覧の表（table-row）と新一覧の表とカードが共有する。 --}}
@php
    // 表示するスコアとその種類を決定（関連レコードのカードは、スコアの代わりに関連の理由の札を出すので showScore を false にする）
    $displayScore = null;
    $scoreType = null;
    $scoreClass = '';

    if (! $showScore) {
        // スコアは出さない
    } elseif (isset($ledgerRecord->semantic_score) && $ledgerRecord->semantic_score > 0) {
        // セマンティックスコアが存在する場合（セマンティック検索モード）
        $displayScore = $ledgerRecord->semantic_score;
        $scoreType = 'semantic';
        // 類似度スコア (0.0-1.0) に基づく色分け
        $scoreClass = match (true) {
            $displayScore >= 0.8 => 'badge-success',
            $displayScore >= 0.6 => 'badge-primary',
            $displayScore >= 0.4 => 'badge-info',
            $displayScore > 0 => 'badge-ghost',
            default => '',
        };
    } elseif ($ledgerRecord->composite_score > 0) {
        // 通常の総合スコア
        $displayScore = $ledgerRecord->composite_score;
        $scoreType = 'composite';
        $scoreClass = match (true) {
            $displayScore >= 70 => 'badge-success',
            $displayScore >= 40 => 'badge-primary',
            $displayScore >= 20 => 'badge-info',
            $displayScore > 0 => 'badge-ghost',
            default => '',
        };
    }

    // ステータスに応じたアイコンを決定 (Enumから取得)
    $statusIcon = $ledgerRecord->status->icon();
@endphp

@if ($displayScore !== null)
    <span class="badge badge-lg {{ $scoreClass }} flex items-center gap-1 tooltip"
        data-tip="{{ $scoreType === 'semantic' ? __('ledger.semantic_score_tooltip') : __('ledger.composite_score_tooltip') }}">
        @if ($scoreType === 'semantic')
            <i class="fas fa-brain"></i> {{-- セマンティックスコアアイコン --}}
            {{ number_format($displayScore * 100, 1) }}% {{-- 0.0-1.0 を 0-100% に変換 --}}
        @else
            <i class="fas fa-star"></i> {{-- 総合スコアアイコン --}}
            {{ number_format($displayScore, 1) }}
        @endif
    </span>
@endif

@if ($ledgerRecord->define->workflow_enabled && $ledgerRecord->status)
    <span class="badge badge-lg {{ $ledgerRecord->status->colorClass() }} flex items-center gap-1">
        <i class="{{ $statusIcon }}"></i> {{-- ステータスアイコン --}}
        {{ $ledgerRecord->status->label() }}
    </span>
@endif
