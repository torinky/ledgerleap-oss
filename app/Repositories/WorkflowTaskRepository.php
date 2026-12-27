<?php

namespace App\Repositories;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

// Auth ファサードを追加

class WorkflowTaskRepository
{
    /**
     * @param  string|null  $tenantId  NAV-15: 指定時は該当テナントの Ledger（tenant_id 列、文字列 ID）のみに絞り込む
     * @param  string|null  $type  NAV-15: 'approval' で承認待ちのみ、'inspection' で点検待ちのみに絞り込む。
     *                             'mine' やそれ以外の値は本リポジトリの対象外（自分が担当者のキュー）のため、絞り込みを行わない
     */
    public function getPendingTasksForUser(User $user, int $perPage = 15, ?string $tenantId = null, ?string $type = null, string $direction = 'desc'): LengthAwarePaginator
    {
        $query = $this->buildPendingTasksQuery($user, $tenantId, $type)
            ->with(['creator:id,name', 'define:id,title,workflow_enabled,folder_id', 'latestDiff']); // latestDiff を Eager Load

        return $query
            ->orderBy('updated_at', $direction === 'asc' ? 'asc' : 'desc') // Ledger の更新日時でソート。既定は新しい順（旧の画面と同じ）、'asc' は滞留の長い順（v2）
            ->paginate($perPage, ['*'], pageName: 'task_page');
    }

    /**
     * NAV-16: ナビのバッジ件数用に、ページネーションなしで点検待ち/承認待ちの件数のみを返す。
     *
     * @param  string|null  $tenantId  指定時は該当テナントの Ledger のみに絞り込む（null は全組織横断）
     * @return array{inspection: int, approval: int}
     */
    public function countPendingTasksForUser(User $user, ?string $tenantId = null): array
    {
        $inspectionCount = (clone $this->buildPendingTasksQuery($user, $tenantId, 'inspection'))->count();
        $approvalCount = (clone $this->buildPendingTasksQuery($user, $tenantId, 'approval'))->count();

        return [
            'inspection' => $inspectionCount,
            'approval' => $approvalCount,
        ];
    }

    /**
     * 自分が申請し、ほかの人の点検を待っている記録。
     *
     * @return Builder<Ledger>
     */
    public function submissionsAwaitingInspection(User $user): Builder
    {
        return Ledger::query()
            ->where('creator_id', $user->id)
            ->where('status', WorkflowStatus::PENDING_INSPECTION)
            ->whereHas('latestDiff', function (Builder $query) use ($user) {
                $query->where('inspector_id', '!=', $user->id)
                    ->orWhere('inspector_id', 0); // Mroonga storage mode: 未割当は NULL ではなく 0 (#443)
            });
    }

    /**
     * 自分が申請したか点検を終え、ほかの人の承認を待っている記録。
     *
     * @return Builder<Ledger>
     */
    public function submissionsAwaitingApproval(User $user): Builder
    {
        return Ledger::query()
            ->where('status', WorkflowStatus::PENDING_APPROVAL)
            ->where(function (Builder $query) use ($user) {
                $query->where('creator_id', $user->id)
                    ->orWhereHas('latestDiff', fn (Builder $diff) => $diff->where('inspector_id', $user->id));
            })
            ->whereHas('latestDiff', function (Builder $query) use ($user) {
                $query->where('approver_id', '!=', $user->id)
                    ->orWhere('approver_id', 0); // Mroonga storage mode: 未割当は NULL ではなく 0 (#443)
            });
    }

    /**
     * getPendingTasksForUser / countPendingTasksForUser 共通のクエリ組み立て。
     *
     * @param  string|null  $tenantId  NAV-15: 指定時は該当テナントの Ledger のみに絞り込む
     * @param  string|null  $type  NAV-15: 'approval' で承認待ちのみ、'inspection' で点検待ちのみに絞り込む。
     *                             'mine' やそれ以外の値は両方を含める（従来どおり全件）。
     */
    private function buildPendingTasksQuery(User $user, ?string $tenantId, ?string $type)
    {
        // type='approval' なら点検待ち分岐を除外、type='inspection' なら承認待ち分岐を除外。
        // null / 'mine' / 未知の値は両方含める（従来どおり全件）。
        $includeInspection = $type !== 'approval';
        $includeApproval = $type !== 'inspection';

        $query = Ledger::query(); // <<<--- Ledger を起点にする

        $query->where(function ($outer) use ($user, $includeInspection, $includeApproval) {
            $hasBranch = false;

            if ($includeInspection) {
                // ステータスが点検待ちで、最新Diffの点検者が自分
                $outer->where(function ($query) use ($user) {
                    $query->where('status', WorkflowStatus::PENDING_INSPECTION)
                        ->whereHas('latestDiff', function ($diffQuery) use ($user) {
                            $diffQuery->where('inspector_id', $user->id);
                        });
                    // ToDo: ロール指定点検者
                });
                $hasBranch = true;
            }

            if ($includeApproval) {
                // ステータスが承認待ちで、最新Diffの承認者が自分
                $method = $hasBranch ? 'orWhere' : 'where';
                $outer->$method(function ($query) use ($user) {
                    $query->where('status', WorkflowStatus::PENDING_APPROVAL)
                        ->whereHas('latestDiff', function ($diffQuery) use ($user) {
                            $diffQuery->where('approver_id', $user->id);
                        });
                    // ToDo: ロール指定承認者
                });
            }
        });

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return $query;
    }
}
