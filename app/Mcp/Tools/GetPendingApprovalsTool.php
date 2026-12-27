<?php

namespace App\Mcp\Tools;

use App\Enums\WorkflowStatus;
use App\Mcp\Helpers\ResponseHelper;
use App\Mcp\Helpers\TranslationHelper;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\User;
use App\Services\Ledger\RecordDisplayName;
use App\Services\WorkflowService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 承認待ちタスク取得MCPツール
 *
 * ユーザーに割り当てられた承認待ち・点検待ちタスクを取得し、
 * 既存の翻訳キーを活用した自然な日本語で表示します。
 */
#[IsReadOnly]
class GetPendingApprovalsTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Get pending approval and inspection tasks assigned to the user with Japanese translations.
        The task title uses only display level 1 columns, falling back to the ledger definition name and record ID.
        `deadline` is null when the user cannot view the record (view_ledgers and read access to the folder).
MARKDOWN;

    public function schema(JsonSchema $schema): array
    {
        return [
            'format' => $schema->string()->description('The format of the response. "raw" (default) returns JSON data. "summary" returns a human-readable summary.')
                ->enum(['raw', 'summary'])->default('raw'),
            'limit' => $schema->integer()->description('The maximum number of tasks to return. Default: 50.')
                ->default(50),
            'sort_by' => $schema->string()->description('Field to sort by: "created_at" (default), "updated_at", "title", "urgency", "deadline".')
                ->enum(['created_at', 'updated_at', 'title', 'urgency', 'deadline'])->default('created_at'),
            'sort_direction' => $schema->string()->description('Sort direction: "asc" or "desc". Default: "asc".')
                ->enum(['asc', 'desc'])->default('asc'),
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
            $format = $request->get('format', 'raw');
            $limit = (int) $request->get('limit', 50);
            $sortBy = $request->get('sort_by', 'created_at');
            $sortDirection = $request->get('sort_direction', 'asc');

            // ユーザーに割り当てられた承認・点検待ちタスクを取得
            $pendingTasks = $this->getPendingTasksForUser($user, $limit, $sortBy, $sortDirection);

            $inspectionTasks = $pendingTasks['inspections'];
            $approvalTasks = $pendingTasks['approvals'];

            // ResponseHelperを使用してレスポンス構築
            $response = ResponseHelper::buildWorkflowTasksResponse(
                $inspectionTasks,
                $approvalTasks,
                $format
            );

            // 緊急度による並び替え情報を追加
            if ($sortBy === 'urgency') {
                $response['sort_info'] = [
                    'sorted_by' => trans('ledger.priority.label'),
                    'direction' => $sortDirection === 'desc' ? trans('ledger.sort.high_to_low') : trans('ledger.sort.low_to_high'),
                ];
            }

            return Response::json($response);
        } catch (\Throwable $e) {
            return $this->safeErrorResponse($e, self::class);
        }
    }

    /**
     * ユーザーの承認待ち・点検待ちタスクを取得
     */
    private function getPendingTasksForUser(
        User $user,
        int $limit,
        string $sortBy,
        string $sortDirection
    ): array {
        // 既存のWorkflowTaskRepositoryのロジックを参考に実装
        $inspectionQuery = Ledger::where('status', WorkflowStatus::PENDING_INSPECTION)
            ->whereHas('latestDiff', function ($query) use ($user) {
                $query->where('inspector_id', $user->id);
            })
            ->with(['define', 'creator', 'latestDiff', 'define.folder']);

        $approvalQuery = Ledger::where('status', WorkflowStatus::PENDING_APPROVAL)
            ->whereHas('latestDiff', function ($query) use ($user) {
                $query->where('approver_id', $user->id);
            })
            ->with(['define', 'creator', 'latestDiff', 'define.folder']);

        // ソート条件の適用
        $this->applySorting($inspectionQuery, $sortBy, $sortDirection);
        $this->applySorting($approvalQuery, $sortBy, $sortDirection);

        $inspectionTasks = $inspectionQuery->limit($limit)->get()
            ->map(function ($ledger) use ($user) {
                return $this->formatTaskForResponse($ledger, 'inspection', $user);
            })->toArray();

        $approvalTasks = $approvalQuery->limit($limit)->get()
            ->map(function ($ledger) use ($user) {
                return $this->formatTaskForResponse($ledger, 'approval', $user);
            })->toArray();

        return [
            'inspections' => $inspectionTasks,
            'approvals' => $approvalTasks,
        ];
    }

    /**
     * ソート条件の適用
     */
    private function applySorting($query, string $sortBy, string $sortDirection): void
    {
        $direction = strtolower($sortDirection) === 'desc' ? 'desc' : 'asc';

        switch ($sortBy) {
            case 'created_at':
            case 'updated_at':
                $query->orderBy($sortBy, $direction);
                break;
            case 'title':
                $query->orderBy('content->title', $direction);
                break;
            case 'urgency':
                // 作成日時の逆順で緊急度を判定 (古いものほど緊急)
                $query->orderBy('created_at', $direction === 'desc' ? 'asc' : 'desc');
                break;
            case 'deadline':
                // 期限がある場合の並び替え（カスタムロジック）
                $query->orderByRaw("JSON_EXTRACT(content, '$.deadline') $direction");
                break;
            default:
                $query->orderBy('created_at', 'asc');
        }
    }

    /**
     * タスクをレスポンス用にフォーマット
     */
    public function formatTaskForResponse(Ledger $ledger, string $type, User $user): array
    {
        // 画面のタスクの一覧と同じく、記録を見られない人には名前までを出し、中身の値（期限）は出さない
        $deadline = Gate::forUser($user)->allows('view', $ledger) ? $this->getDeadlineFromContent($ledger) : null;
        $ageDays = $ledger->created_at->diffInDays(now());

        $define = $ledger->getRelationValue('define');
        $title = app(RecordDisplayName::class)->forRecord(
            $ledger,
            collect($define?->column_define)->filter(fn ($column) => ($column->display_level ?? 1) <= 1),
            $define->title ?? trans('ledger.title_unknown'),
        );

        return [
            'id' => $ledger->id,
            'title' => $title,
            'type' => $type,
            'status' => $ledger->status->value,
            'status_label' => TranslationHelper::translateWorkflowStatus($ledger->status->value),
            'assignee_name' => $this->getAssigneeName($ledger),
            'creator_name' => $ledger->creator?->name ?? trans('ledger.unknown'),
            'folder_name' => $ledger->define?->folder?->name ?? '',
            'created_at' => $ledger->created_at->toISOString(),
            'updated_at' => $ledger->updated_at->toISOString(),
            'age_days' => $ageDays,
            'age_text' => TranslationHelper::formatAgeDays($ageDays),
            'deadline' => $deadline,
            'priority' => $this->calculatePriority($ledger, $deadline),
        ];
    }

    /**
     * Ledgerのcontentから期限を抽出
     */
    private function getDeadlineFromContent(Ledger $ledger): ?string
    {
        if (! $ledger->define || ! $ledger->define->column_define || empty($ledger->content)) {
            return null;
        }

        // 期限らしいカラムを探す
        foreach ($ledger->define->column_define as $columnDefine) {
            if (isset($ledger->content[$columnDefine->id])) {
                $columnName = strtolower($columnDefine->name ?? '');
                $deadlineNames = ['deadline', '期限', '締切', '期日', 'due'];

                foreach ($deadlineNames as $deadlineName) {
                    if (str_contains($columnName, strtolower($deadlineName))) {
                        return $ledger->content[$columnDefine->id];
                    }
                }
            }
        }

        return null;
    }

    /**
     * 担当者名の取得
     */
    private function getAssigneeName(Ledger $ledger): string
    {
        $latestDiff = $ledger->latestDiff;
        if (! $latestDiff) {
            return trans('ledger.unassigned');
        }

        if ($ledger->status === WorkflowStatus::PENDING_INSPECTION) {
            return $latestDiff->inspector?->name ?? trans('ledger.unassigned');
        } elseif ($ledger->status === WorkflowStatus::PENDING_APPROVAL) {
            return $latestDiff->approver?->name ?? trans('ledger.unassigned');
        }

        return trans('ledger.unassigned');
    }

    /**
     * 優先度の計算
     */
    private function calculatePriority(Ledger $ledger, ?string $deadline): string
    {
        $ageDays = $ledger->created_at->diffInDays(now());

        // 期限がある場合
        if ($deadline) {
            try {
                $deadlineDate = Carbon::parse($deadline);
                $daysUntilDeadline = now()->diffInDays($deadlineDate, false);

                if ($daysUntilDeadline < 0) {
                    return trans('ledger.priority.overdue');
                } elseif ($daysUntilDeadline <= 1) {
                    return trans('ledger.priority.urgent');
                } elseif ($daysUntilDeadline <= 3) {
                    return trans('ledger.priority.high');
                }
            } catch (\Exception $e) {
                // 日付パースに失敗した場合は滞留時間による判定にフォールバック
            }
        }

        // 滞留時間による判定
        if ($ageDays >= 7) {
            return trans('ledger.priority.high');
        } elseif ($ageDays >= 3) {
            return trans('ledger.priority.medium');
        }

        return trans('ledger.priority.low');
    }
}
