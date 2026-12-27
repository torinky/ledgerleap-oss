<?php

namespace App\Livewire\UiPreview;

use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Ledger;
use App\Repositories\WorkflowTaskRepository;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * G2-a R6（#630）の本番 Blade 試作。未処理タスクの一覧と、一覧の上に開く記録の読むシート。
 *
 * 一覧の行の「詳細」で、一覧の読むドロワー（x-ledger-v2.read-pane）を開く（Livewire の往復は 0 回、本文は GET record-bodies）。`ledgerId` を渡すと、同じ本文を全画面で出す（案 C の「全画面」）。
 * 承認、戻す、引き受けのボタンは描くだけで配線していない（往復と読み込みの段を測る試作のため）。
 * テナントは `InitializesTenantContext` が、更新の往復でも初期化する（Livewire の更新はテナントの経路を通らない）。
 * 閲覧の判定は `LedgerPolicy::view` を、開くたびに確かめる。
 * `scale` は描画だけを増やす計測用の値で、問い合わせの件数は増えない。
 */
class ApprovalPrototype extends Component
{
    use InitializesTenantContext;

    #[Locked]
    public ?int $fullId = null;

    #[Locked]
    public int $scale = 1;

    public function mount(?int $ledgerId = null, int $scale = 1): void
    {
        $this->scale = max(1, min($scale, 100));
        if ($ledgerId !== null) {
            Gate::authorize('view', Ledger::query()->findOrFail($ledgerId));
            $this->fullId = $ledgerId;
        }
    }

    /** 滞留時間の並べ順（changed_at）。'asc' は古い順。 */
    public string $sort = 'asc';

    /** 承認した行（試作は戻すので、行を一覧から外す代わりにここへ入れる）。 */
    public array $done = [];

    /** 操作の実行（WorkflowActionHost）のあと、一覧を描き直す。 */
    #[On('workflowUpdated')]
    public function refreshTasks(): void {}

    public function sortToggle(): void
    {
        $this->sort = $this->sort === 'asc' ? 'desc' : 'asc';
    }

    /**
     * 往復の計測用。計測用の複製（`R6TMP-`）だけを、トランザクションの中で承認して戻す。通知とキューは偽にする。
     * 承認の実体（WorkflowService::approve）の時間と、承認のあと一覧を描き直す時間を測る。通知の組み立ては含まない。
     */
    public function approveTask(int $id): void
    {
        $ledger = Ledger::query()->findOrFail($id);
        Gate::authorize('view', $ledger);
        abort_unless(str_starts_with((string) $ledger->default_sort_value, 'R6TMP-'), 403);

        Queue::fake();
        Notification::fake();
        DB::beginTransaction();
        try {
            app(WorkflowService::class)->approve($id, (int) Auth::id());
        } finally {
            DB::rollBack();
        }
        $this->done[] = $id;
    }

    #[Computed]
    public function ledger(): ?Ledger
    {
        $ledger = $this->fullId ? Ledger::query()->with(['define', 'latestDiff', 'creator'])->find($this->fullId) : null;
        if ($ledger) {
            Gate::authorize('view', $ledger);
        }

        return $ledger;
    }

    /** 一覧の問い合わせ。シートの島だけを描き直す往復では、読まれないので走らない。 */
    #[Computed]
    public function tasks()
    {
        if ($this->fullId) {
            return collect();
        }
        // 試作のため、リポジトリの私的な問い合わせを借りて並べ替える（本番は並べ順をリポジトリの引数にする）。
        $build = new \ReflectionMethod(WorkflowTaskRepository::class, 'buildPendingTasksQuery');

        return $build->invoke(app(WorkflowTaskRepository::class), Auth::user(), $this->tenantId, null)
            ->whereNotIn('ledgers.id', $this->done)
            ->orderBy('ledgers.changed_at', $this->sort)
            ->paginate(100)
            ->getCollection()
            ->load('define', 'creator');
    }

    public function render()
    {
        return view('livewire.ui-preview.approval-prototype');
    }
}
