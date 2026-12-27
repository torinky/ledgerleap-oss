<?php

namespace App\Livewire\Ledger;

use App\Enums\LedgerImportStatus;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;

/**
 * 本人の CSV 取り込みの進行を、どの画面でも右上に出す常駐コンポーネント（#498 §3 スプリント 3b 設計 4、5）。
 *
 * レイアウト（appWithDrawer.blade.php、app.blade.php）へ 1 つだけ埋め込む。表示するのは
 * ログイン中の利用者自身が実行した取り込みだけで、他人の進行は出さない
 * （計画書 §3 スプリント 3b の決めてはいけないこと）。
 *
 * 進行中の取り込みがあるときだけ 3 秒ごとに問い合わせ、無いときは問い合わせない。
 * 取り込みを始めた直後は Import::importExcelCSV() が dispatch する 'import-started' イベントで
 * 即座に読み直す（poll の次回を待たない）。完了・失敗への遷移はここで検知し、
 * 「結果を見る」リンク付きの短命なカードを出す（Mary の x-mary-toast は使わない。
 * クリックで一覧を開く導線を自前で持つ必要があるため）。
 */
class ImportProgressToast extends BaseLivewireComponent
{
    // /livewire/update は {tenant} のルートを通らず tenancy が未初期化のまま届く。
    // 初回 GET で tenantId を控え、以後の要求で初期化し直す（InitializesTenantContext の説明を参照）。
    use InitializesTenantContext;

    /**
     * 直前に見た取り込みの状態（run_id => status 値）。完了・失敗への遷移の検知に使う。
     * ページを開いている間だけ保持し、リロードすれば追跡し直す（ベルの通知が恒久的な記録を持つ）。
     *
     * @var array<int, string>
     */
    public array $lastKnownStatuses = [];

    /**
     * 進行中から完了・失敗へ移ったのをこの画面で見届けた run_id。成功／失敗のトーストを出す根拠にする。
     * 開いた時点で既に終わっていた取り込みは出さない（ベルの通知が受け持つ）。
     *
     * @var list<int>
     */
    public array $notifiedRunIds = [];

    /**
     * 利用者が閉じた完了・失敗カードの run_id。閉じたカードは同じページ滞在中は出し直さない。
     *
     * @var list<int>
     */
    public array $dismissedRunIds = [];

    public function mount(): void
    {
        foreach ($this->recentRuns() as $run) {
            $this->lastKnownStatuses[$run->id] = $run->status->value ?? '';
        }
    }

    /**
     * 取り込みを始めた直後に Import コンポーネントが飛ばすイベント。進行中の一覧を即座に読み直す。
     */
    #[On('import-started')]
    public function checkProgress(): void
    {
        $inProgress = [LedgerImportStatus::QUEUED->value, LedgerImportStatus::RUNNING->value];
        $finished = [LedgerImportStatus::COMPLETED->value, LedgerImportStatus::FAILED->value];

        foreach ($this->recentRuns() as $run) {
            $previous = $this->lastKnownStatuses[$run->id] ?? null;
            $current = $run->status->value ?? '';

            // 進行中から終わった瞬間を見届けたときだけ、成功／失敗のトーストを出す。
            if ($previous !== null
                && in_array($previous, $inProgress, true)
                && in_array($current, $finished, true)
                && ! in_array($run->id, $this->notifiedRunIds, true)) {
                $this->notifiedRunIds[] = $run->id;
            }

            $this->lastKnownStatuses[$run->id] = $current;
        }
    }

    public function dismiss(int $runId): void
    {
        if (! in_array($runId, $this->dismissedRunIds, true)) {
            $this->dismissedRunIds[] = $runId;
        }
    }

    /**
     * 直近の取り込み（進行中と、直近に終わったもの）を本人分だけ読む。
     * user() のリレーションは使わず、表示に要るテナントと台帳定義名だけを引く。
     */
    private function recentRuns(): Collection
    {
        $userId = auth()->id();
        if ($userId === null || ! tenancy()->initialized) {
            return collect();
        }

        return LedgerImportRun::query()
            ->where('user_id', $userId)
            ->latest('id')
            ->limit(5)
            ->get();
    }

    public function render()
    {
        $runs = $this->recentRuns();

        // 進行中（poll を続ける根拠になる）。
        $activeRuns = $runs->filter(fn (LedgerImportRun $run) => $run->status?->isInProgress() ?? false)->values();

        // この画面で進行中から終わったのを見届けた取り込み（成功／失敗のトースト）。
        $finishedRuns = $runs
            ->filter(fn (LedgerImportRun $run) => in_array($run->id, $this->notifiedRunIds, true))
            ->reject(fn (LedgerImportRun $run) => in_array($run->id, $this->dismissedRunIds, true))
            ->values();

        // 索引の作成中は、取り込みが終わっていても問い合わせを続ける（ダイアログを閉じても追えるように）。
        $ragIndexPending = $finishedRuns->contains(fn (LedgerImportRun $run) => $run->ragIndexState() === 'running');

        $ledgerDefineTitles = LedgerDefine::query()
            ->whereIn('id', $runs->pluck('ledger_define_id')->unique())
            ->pluck('title', 'id');

        return view('livewire.ledger.import-progress-toast', [
            'activeRuns' => $activeRuns,
            'finishedRuns' => $finishedRuns,
            'ledgerDefineTitles' => $ledgerDefineTitles,
            'shouldPoll' => $activeRuns->isNotEmpty() || $ragIndexPending,
        ]);
    }
}
