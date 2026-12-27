<?php

namespace App\Mcp\Tools;

use App\Enums\WorkflowStatus;
use App\Exceptions\Workflow\InsufficientPermissionsException;
use App\Exceptions\Workflow\InvalidWorkflowActionException;
use App\Exceptions\Workflow\UnauthorizedWorkflowActionException;
use App\Exceptions\Workflow\WorkflowConditionException;
use App\Mcp\Helpers\ResponseHelper;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * 承認処理実行MCPツール
 *
 * ワークフロータスクの承認・差戻し処理を実行します。
 * 既存のWorkflowServiceを活用して、承認フロー全体を管理します。
 */
class ExecuteApprovalTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Execute workflow approval actions (approve, return to draft) with Japanese translations
        Requires the view_ledgers permission and read access to the folder of the record, the same as the web screens.
MARKDOWN;

    public function schema(JsonSchema $schema): array
    {
        return [
            'ledger_id' => $schema->integer()->description('The ID of the ledger to approve or return.')->required(),
            'action' => $schema->string()->description('The action to perform: "approve" or "return_to_draft".')
                ->enum(['approve', 'return_to_draft'])->required(),
            'comments' => $schema->string()->description('Optional comments for the approval or return action.'),
            'next_approver_id' => $schema->integer()->description('Optional ID of the next approver (if applicable).'),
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
            $action = $request->get('action'); // 'approve', 'return_to_draft'
            $comments = $request->get('comments');
            $nextApproverId = $request->get('next_approver_id') ? (int) $request->get('next_approver_id') : null;

            if (! $ledgerId) {
                return Response::error(trans('ledger.error.ledger_id_required'));
            }

            if (! in_array($action, ['approve', 'return_to_draft'])) {
                return Response::error(trans('ledger.error.invalid_action'));
            }

            $ledger = Ledger::with(['define.folder', 'latestDiff', 'creator'])->findOrFail($ledgerId);

            // 画面（WorkflowActionHost::begin）と同じく、先に記録を見る権限を確かめる
            if (Gate::forUser($user)->denies('view', $ledger)) {
                return $this->permissionError(trans('ledger.access_and_permissions.no_permission'));
            }

            // 権限チェック
            $authResult = $this->checkActionPermission($user, $ledger, $action, $workflowService);
            if ($authResult instanceof Response) {
                return $authResult;
            }

            // アクション実行
            $result = $this->executeAction(
                $action,
                $ledgerId,
                $user->id,
                $comments,
                $nextApproverId,
                $workflowService
            );

            if (! $result['success']) {
                return Response::error($result['message']);
            }

            // 成功レスポンス構築
            $response = ResponseHelper::buildApprovalExecutionResponse(
                true,
                $action,
                $result['new_status'] ?? null,
                $result['next_assignee'] ?? null
            );

            // 詳細情報を追加
            $response['ledger'] = [
                'id' => $ledger->id,
                'title' => $this->extractTitleFromLedger($ledger),
                'status' => $result['new_status'] ?? $ledger->status->value,
            ];

            return Response::json($response);
        } catch (InvalidWorkflowActionException $e) {
            return Response::error($e->getMessage());
        } catch (UnauthorizedWorkflowActionException $e) {
            return Response::error($e->getMessage());
        } catch (InsufficientPermissionsException $e) {
            return Response::error($e->getMessage());
        } catch (WorkflowConditionException $e) {
            return Response::error($e->getMessage());
        } catch (\Throwable $e) {
            return $this->safeErrorResponse($e, self::class);
        }
    }

    /**
     * アクション権限チェック
     */
    private function checkActionPermission(
        User $user,
        Ledger $ledger,
        string $action,
        WorkflowService $workflowService
    ): ?Response {
        switch ($action) {
            case 'approve':
                if (! $workflowService->canApprove($user, $ledger)) {
                    return Response::error(trans('ledger.workflow.error.cannot_approve'));
                }
                break;

            case 'return_to_draft':
                if (! $workflowService->canReturnToDraft($user, $ledger)) {
                    return Response::error(trans('ledger.workflow.error.cannot_return_to_draft'));
                }
                break;
        }

        return null; // 権限OK
    }

    /**
     * アクション実行
     */
    private function executeAction(
        string $action,
        int $ledgerId,
        int $userId,
        ?string $comments,
        ?int $nextApproverId,
        WorkflowService $workflowService
    ): array {
        try {
            $ledger = null;

            switch ($action) {
                case 'approve':
                    $ledger = $workflowService->approve(
                        $ledgerId,
                        $userId,
                        $comments,
                        $nextApproverId
                    );
                    break;

                case 'return_to_draft':
                    $ledger = $workflowService->returnToDraft(
                        $ledgerId,
                        $userId,
                        $comments
                    );
                    break;
            }

            if (! $ledger) {
                return [
                    'success' => false,
                    'message' => trans('ledger.error.operation_failed'),
                ];
            }

            // 次の担当者名を取得
            $nextAssigneeName = null;
            if ($ledger->status === WorkflowStatus::PENDING_APPROVAL && $ledger->latestDiff?->approver_id) {
                $nextApprover = User::find($ledger->latestDiff->approver_id);
                $nextAssigneeName = $nextApprover?->name;
            }

            return [
                'success' => true,
                'new_status' => $ledger->status->value,
                'next_assignee' => $nextAssigneeName,
            ];
        } catch (InvalidWorkflowActionException|UnauthorizedWorkflowActionException|InsufficientPermissionsException|WorkflowConditionException $e) {
            // WorkflowService が業務ルール違反時に送出する既知のドメイン例外は、
            // 内部情報を含まない翻訳済みメッセージのため、そのままクライアントへ返す
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            Log::channel('mcp')->error('['.self::class."] {$e->getMessage()}", [
                'exception' => get_class($e),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => $this->classifyExceptionMessage($e),
            ];
        }
    }

    /**
     * Ledgerからタイトルを抽出
     */
    private function extractTitleFromLedger(Ledger $ledger): string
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
