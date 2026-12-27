<?php

namespace App\Livewire\Ledger\V2;

use App\Enums\WorkflowStatus;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Ledger;
use App\Models\Tenant;
use App\Services\Ledger\RecordActions;
use App\Services\WorkflowService;
use App\Support\TenantAccess;
use App\Traits\WorkflowActions;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Mary\Traits\Toast;

/**
 * 読むドロワーの操作の帯（承認申請、承認、戻す）を受けて実行する部品（G2-b1、#634）。
 *
 * ドロワーは操作を押されると、window に `ll-reader-action`（action、ledgerId）を送る。この部品がそれを受け、
 * コメントの確認（v2 のダイアログ）を出して、実行する。判定と実行は既存の `WorkflowActions` と `WorkflowService` をそのまま使う
 * （承認で次の承認者が要るときの分岐、承認申請の承認者の選択、二重実行の防止）。
 * 古い操作の帯を押しても、実行は WorkflowService の判定（can*）で止まる。
 *
 * 承認者の選択は、`workflow.workflow-assignee-modal` の v2 の見た目（v2 のダイアログ）を載せて使う。
 */
class WorkflowActionHost extends BaseLivewireComponent
{
    use AuthorizesRequests;
    use InitializesTenantContext;
    use Toast;
    use WorkflowActions;

    public Ledger $ledgerRecord;

    /** コメントの確認のダイアログが開いているか。 */
    public bool $dialogOpen = false;

    /** 実行する操作（approve、return_to_draft、request_approval_with_comment）。 */
    #[Locked]
    public string $dialogAction = '';

    public string $dialogComment = '';

    public function boot(WorkflowService $workflowService): void
    {
        $this->bootWorkflowActions($workflowService);
    }

    /** ドロワーの帯の操作を受ける。action は request_approval、approve、return のいずれか。 */
    #[On('ll-reader-action')]
    public function begin(string $action, int $ledgerId, ?string $tenantId = null): void
    {
        // スペースをまたぐ画面（通知とタスク）では、記録のスペースを合図が持つ。入れる人だけが、そのスペースの記録を扱える。
        if (filled($tenantId) && (string) $tenantId !== (string) tenant('id')) {
            abort_unless(TenantAccess::canAccessTenantId((string) $tenantId), 403);
            tenancy()->initialize(Tenant::findOrFail($tenantId));
            $this->tenantId = (string) $tenantId;
        }

        $ledger = Ledger::query()->with(['define.folder', 'latestDiff'])->findOrFail($ledgerId);
        Gate::authorize('view', $ledger);
        $this->ledgerRecord = $ledger;
        $this->dialogComment = '';
        $this->resetValidation();

        match ($action) {
            'request_approval' => $this->openApproverSelectModal(),
            'approve' => $this->canApprove() ? $this->openCommentModal('approve') : $this->deny(),
            'return' => $this->openReturnToDraftModal(),
            // 引き受けられない人にも、ダイアログを開いて理由を出す（実行ボタンは無効）。判定は WorkflowService::claimDenial の 1 つだけ。
            'claim' => $this->claimOffered() ? $this->openCommentModal('claim') : $this->deny(),
            default => $this->deny(),
        };
    }

    /** 既存の既定は、コメントを別の部品へイベントで渡す。この部品では、自分の v2 のダイアログで受ける。 */
    public function openCommentModal(string $actionType): void
    {
        if ($actionType === 'request_approval_with_comment' && is_null($this->selectedApproverId)) {
            $this->warning(__('ledger.workflow.select_approver_first'));
            $this->openApproverSelectModal();

            return;
        }

        $this->dialogAction = $actionType;
        $this->dialogOpen = true;
    }

    /** ダイアログの実行ボタン。戻すは理由が必須。 */
    public function confirmDialog(): void
    {
        $this->validate([
            'dialogComment' => $this->dialogAction === 'return_to_draft' ? 'required|string|max:1000' : 'nullable|string|max:1000',
        ], [], ['dialogComment' => __('ledger.workflow.comments')]);

        $action = $this->dialogAction;
        $comment = $this->dialogComment;

        // 引き受けられない人は、ボタンが無効で押せない。呼び出しで来ても、実行しない（claimTask も検査する）。
        if ($action === 'claim' && $this->claimDenial() !== null) {
            return;
        }

        $this->closeDialog();

        if ($action === 'claim') {
            $this->claim($comment);
            $this->dispatch('ll-reader-refresh', ledgerId: $this->ledgerRecord->id);

            return;
        }

        $this->handleActionWithComment($action, $this->ledgerRecord->id, $comment);
        // 状態が替わったかどうかによらず、ドロワーに取り直しを知らせる（承認で次の承認者を選ぶ分岐は workflowUpdated の側で知らせる）。
        $this->dispatch('ll-reader-refresh', ledgerId: $this->ledgerRecord->id);
    }

    public function closeDialog(): void
    {
        $this->dialogOpen = false;
        $this->dialogAction = '';
        $this->dialogComment = '';
        $this->resetValidation();
    }

    /** 実行に成功したら、ドロワーと一覧に取り直しを知らせる（WorkflowActions は workflowUpdated を送る）。 */
    #[On('workflowUpdated')]
    public function notifyRefresh(): void
    {
        $this->dispatch('ll-reader-refresh', ledgerId: $this->ledgerRecord->id);
    }

    /** 帯が「引き受ける」を出す人だけが、ダイアログを開ける。判定は帯と同じ RecordActions を通す（閲覧だけの人は、合図を直接送っても開けない）。 */
    private function claimOffered(): bool
    {
        return in_array('claim', app(RecordActions::class)->forUser(Auth::user(), $this->ledgerRecord), true);
    }

    /** 引き受けられない理由の種類（not_pending など）。引き受けられるなら null。 */
    private function claimDenial(): ?string
    {
        return app(WorkflowService::class)->claimDenial(Auth::user(), $this->ledgerRecord->loadMissing(['define.folder', 'latestDiff']));
    }

    /**
     * 引き受けのダイアログに出す、押す前の材料と、引き受けられない理由。
     *
     * @return array{denied: ?string, lead: string, notice: string, next: string, assignee: ?string, waiting: ?string}
     */
    private function claimView(): array
    {
        $ledger = $this->ledgerRecord;
        $inspection = $ledger->status === WorkflowStatus::PENDING_INSPECTION;
        $role = $inspection ? 'inspector' : 'approver';
        $stage = $inspection ? 'inspection' : 'approval';
        $diff = $ledger->latestDiff;
        $assignee = $inspection ? $diff?->inspector : $diff?->approver;

        $denial = $this->claimDenial();
        $denied = match ($denial) {
            null => null,
            'applicant' => __("ledger.workflow.claim_denied_applicant_{$stage}"),
            'no_permission' => __("ledger.workflow.claim_denied_no_permission_{$stage}"),
            'already_assignee' => __('ledger.workflow.claim_denied_already_assignee'),
            default => __('ledger.workflow.claim_denied_not_pending'),
        };

        $age = $diff?->created_at
            ? str_replace('ヶ月', 'か月', $diff->created_at->copy()->locale('ja')->diffForHumans(['parts' => 1, 'syntax' => CarbonInterface::DIFF_ABSOLUTE]))
            : null;

        return [
            'denied' => $denied,
            'lead' => __("ledger.workflow.claim_lead_{$role}"),
            'notice' => $assignee ? __('ledger.workflow.claim_notice_both') : __('ledger.workflow.claim_notice_creator'),
            'next' => __("ledger.workflow.claim_next_{$role}"),
            'assignee' => $assignee?->name,
            'waiting' => $assignee && $age ? __('ledger.workflow.claim_waiting', ['age' => $age]) : null,
        ];
    }

    /** 引き受け。担当者が自分に替わる。実行は WorkflowService::claimTask が改めて検査する。 */
    private function claim(?string $comment): void
    {
        try {
            app(WorkflowService::class)->claimTask($this->ledgerRecord->refresh(), Auth::user(), $comment);
            $this->success(__('ledger.workflow.task_claimed_successfully'));
            $this->dispatch('workflowUpdated');
        } catch (\Exception $e) {
            $this->error(__('ledger.workflow.task_claim_failed'), $e->getMessage());
        }
    }

    private function deny(): void
    {
        $this->error(__('messages.error.unauthorized'));
    }

    public function render()
    {
        return view('livewire.ledger.v2.workflow-action-host', [
            'claim' => $this->dialogOpen && $this->dialogAction === 'claim' && isset($this->ledgerRecord) ? $this->claimView() : null,
            'title' => match ($this->dialogAction) {
                'approve' => __('ledger.workflow.approve'),
                'return_to_draft' => __('ledger.workflow.return_to_draft'),
                'request_approval_with_comment' => __('ledger.workflow.request_approval_short'),
                'claim' => __('ledger.workflow.claim_action'),
                default => __('ledger.workflow.comments'),
            },
            'tone' => $this->dialogAction === 'return_to_draft' ? 'btn-warning' : 'btn-success',
            'icon' => match ($this->dialogAction) {
                'return_to_draft' => 'o-arrow-uturn-left',
                'claim' => 'o-hand-raised',
                default => 'o-check-badge',
            },
        ]);
    }
}
