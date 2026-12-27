<?php

namespace App\Mcp\Tools;

use App\Mcp\Helpers\TranslationHelper;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * ワークフロータスク引き継ぎMCPツール
 *
 * ワークフロータスクの担当者を変更（引き継ぎ）します。
 * 既存のWorkflowService::claimTaskを活用します。
 */
class ClaimWorkflowTaskTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Claim a workflow task (take over as assignee) with Japanese translations
        Requires the view_ledgers permission and read access to the folder of the record, the same as the web screens.
MARKDOWN;

    public function schema(JsonSchema $schema): array
    {
        return [
            'ledger_id' => $schema->integer()->description('The ID of the ledger task to claim.')->required(),
            'comments' => $schema->string()->description('Optional comments for the claim action.'),
        ];
    }

    public function handle(Request $request, WorkflowService $workflowService): Response
    {
        // authenticateOrError() は認証失敗時に説明的な安全なメッセージを持つ
        // Response をそのまま返す（詳細をクライアントへ見せてよい既知の失敗のため）
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        try {
            $ledgerId = (int) $request->get('ledger_id');
            $comments = $request->get('comments');

            if (! $ledgerId) {
                return Response::error(trans('ledger.error.ledger_id_required'));
            }

            // 台帳の存在確認
            $ledger = Ledger::with(['define.folder', 'creator', 'latestDiff'])->find($ledgerId);
            if (! $ledger) {
                return Response::error(trans('ledger.error.ledger_not_found'));
            }

            // 画面（WorkflowActionHost::begin）と同じく、先に記録を見る権限を確かめる
            if (Gate::forUser($user)->denies('view', $ledger)) {
                return $this->permissionError(trans('ledger.access_and_permissions.no_permission'));
            }

            // タスク引き継ぎ実行
            try {
                $updatedLedger = $workflowService->claimTask($ledger, $user, $comments);

                // 成功レスポンス構築
                $response = $this->buildClaimSuccessResponse($updatedLedger, $user, $comments);

                return Response::json($response);
            } catch (\Throwable $e) {
                // WorkflowService::claimTask() は業務ルール違反時に翻訳済みの
                // ユーザー向けメッセージを持つ Exception を送出する（内部情報は含まない）。
                // このメッセージはそのままクライアントへ返し、AI エージェントが
                // 引き継げない理由をユーザーへ説明できるようにする。
                return Response::error($e->getMessage());
            }
        } catch (\Throwable $e) {
            return $this->safeErrorResponse($e, self::class);
        }
    }

    /**
     * 引き継ぎ成功レスポンスの構築
     */
    private function buildClaimSuccessResponse(Ledger $ledger, User $claimer, ?string $comments): array
    {
        $latestDiff = $ledger->latestDiff;
        $status = $ledger->status->value;
        $statusLabel = $ledger->status->label();

        // 新しい担当者名
        $newAssigneeName = $claimer->name;

        // タスクタイプの判定
        $taskType = match ($status) {
            'PENDING_INSPECTION' => trans('ledger.workflow.inspection_pending'),
            'PENDING_APPROVAL' => trans('ledger.workflow.approval_pending'),
            default => trans('ledger.workflow.pending_tasks')
        };

        $summary = trans('ledger.workflow.task_claimed_successfully_with_details', [
            'task_type' => $taskType,
            'assignee' => $newAssigneeName,
        ]);

        return TranslationHelper::buildSuccessResponse(
            $summary,
            [
                'ledger' => [
                    'id' => $ledger->id,
                    'title' => $this->extractLedgerTitle($ledger),
                    'status' => $status,
                    'status_label' => $statusLabel,
                    'new_assignee' => $newAssigneeName,
                    'new_assignee_id' => $claimer->id,
                ],
                'claimed_at' => now()->toISOString(),
                'comments' => $comments,
            ]
        );
    }

    /**
     * 台帳タイトルの抽出
     */
    private function extractLedgerTitle(Ledger $ledger): string
    {
        $fallbackTitle = $ledger->define?->title ?? trans('ledger.title_unknown');

        if (! $ledger->define || ! $ledger->define->column_define || empty($ledger->content)) {
            return $fallbackTitle;
        }

        // 最初のカラムの値を取得
        $firstColumn = collect($ledger->define->column_define)->first();
        if ($firstColumn && isset($ledger->content[$firstColumn->id])) {
            $titleValue = $ledger->content[$firstColumn->id];
            if (! empty($titleValue) && is_string($titleValue)) {
                return $titleValue;
            }
        }

        return $fallbackTitle;
    }
}
