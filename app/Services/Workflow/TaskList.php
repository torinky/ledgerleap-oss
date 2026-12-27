<?php

namespace App\Services\Workflow;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\User;
use App\Repositories\WorkflowTaskRepository;
use App\Services\Ledger\RecordDisplayName;
use App\Services\Ledger\RelatedEvidence;
use App\Services\UserService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * 通知とタスク（v2）のタスクのタブに出す件数と行。
 *
 * タブと絞り込みの件数は、その画面に並ぶものと同じ数にする。
 * 並ぶのは、自分の番のタスク、引き受けられるタスク、ほかの担当者を待っている自分の申請の 3 つで、同じレコードは重ならない。
 */
class TaskList
{
    public const TURN = 'turn';

    public const CLAIMABLE = 'claimable';

    public const SUBMISSION = 'submission';

    /** 行に添える中身の文字数。1 行に収まらない分は画面で省くので、全部は渡さない。 */
    private const SUMMARY_LENGTH = 160;

    public function __construct(
        private WorkflowTaskRepository $repository,
        private UserService $userService,
        private RecordDisplayName $names,
    ) {}

    /**
     * 絞り込みごとの件数。`mine` は自分の申請だけ、ほかは 3 つの合計。
     *
     * @param  string|null  $tenantId  指定時はそのスペースだけ（null は全スペース）
     * @return array{all: int, inspection: int, approval: int, mine: int}
     */
    public function counts(User $user, ?string $tenantId = null): array
    {
        $inTenant = fn ($query) => $tenantId === null ? $query : $query->where('tenant_id', $tenantId);
        $turn = $this->repository->countPendingTasksForUser($user, $tenantId);
        $submissions = [
            'inspection' => $inTenant($this->repository->submissionsAwaitingInspection($user))->count(),
            'approval' => $inTenant($this->repository->submissionsAwaitingApproval($user))->count(),
        ];
        $claimable = $inTenant($this->userService->getClaimableTasks($user))->countBy(fn (Ledger $ledger) => $ledger->status->value);

        $inspection = $turn['inspection'] + $submissions['inspection'] + $claimable->get(WorkflowStatus::PENDING_INSPECTION->value, 0);
        $approval = $turn['approval'] + $submissions['approval'] + $claimable->get(WorkflowStatus::PENDING_APPROVAL->value, 0);

        return [
            'all' => $inspection + $approval,
            'inspection' => $inspection,
            'approval' => $approval,
            'mine' => $submissions['inspection'] + $submissions['approval'],
        ];
    }

    /**
     * 行を台帳ごとにまとめる。台帳の並びは、渡された並びで先に出てくる順。
     *
     * @param  Collection<int, Ledger>  $ledgers
     * @param  array<int, int>|null  $totals  台帳定義の ID => 件数。一部の行だけを渡すときに、全体の件数を出すため。null なら渡された行を数える
     * @return Collection<int, array{define_id: int, title: string, tenant_id: string, count: int, rows: list<array<string, mixed>>}>
     */
    public function groups(Collection $ledgers, string $kind, ?array $totals = null): Collection
    {
        // 名前（RecordDisplayName）は台帳の列を読むので、台帳定義は全部の列を読み込む。
        // 必須ロールの進み具合は、フォルダーと 2 種類のロールを一覧の分だけまとめて読む（行ごとに問い合わせない）。
        (new \Illuminate\Database\Eloquent\Collection($ledgers->all()))
            ->load(['define', 'define.folder.requiredInspectorRoles', 'define.folder.requiredApproverRoles', 'creator:id,name', 'latestDiff']);

        // 中身の文字は、その台帳を読める人にだけ添える（行を開いたときの本文と同じ条件）
        $readable = $ledgers->pluck('define')->unique('id')->mapWithKeys(fn ($define) => [$define->id => Gate::allows('ledgerView', $define)]);

        return $ledgers->groupBy('ledger_define_id')->map(fn (Collection $rows, int $defineId) => [
            'define_id' => $defineId,
            'title' => (string) $rows->first()->define->title,
            'tenant_id' => (string) $rows->first()->tenant_id,
            'count' => $totals[$defineId] ?? $rows->count(),
            'rows' => array_values($rows->map(fn (Ledger $ledger) => $this->row($ledger, $kind, $readable[$defineId]))->all()),
        ])->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Ledger $ledger, string $kind, bool $readable): array
    {
        $approval = $ledger->status === WorkflowStatus::PENDING_APPROVAL;
        $progress = $ledger->define->workflow_enabled ? $ledger->getRequiredRolesProgressDetails()[$approval ? 'approval' : 'inspection'] : null;

        $name = $this->names->describe($ledger, $ledger->define->column_define->filter(fn ($c) => ($c->display_level ?? 1) <= 1), (string) $ledger->define->title);

        return [
            'id' => (int) $ledger->id,
            'version' => (int) $ledger->version,
            'tenant_id' => (string) $ledger->tenant_id,
            'name' => $name,
            'summary' => $readable ? $this->summary($ledger, $name->label) : [],
            'status' => $ledger->status,
            'roles' => $progress === null ? null : [
                'approval' => $approval,
                'done' => $progress['completed_count'],
                'total' => $progress['total_count'],
                'pending' => $progress['pending_roles']->pluck('name'),
            ],
            'applicant' => (string) $ledger->creator?->name,
            'updated_at' => $ledger->updated_at,
            'editable' => $kind === self::SUBMISSION && ! $ledger->isLocked(),
        ];
    }

    /**
     * 開かなくても何の申請か分かるように、名前のほかの値を、表示レベルの上のもの（概要に出る列）から並べる。
     *
     * @return list<array{column: string, value: string}>
     */
    private function summary(Ledger $ledger, ?string $name): array
    {
        $parts = [];
        $length = 0;
        foreach ($ledger->define->column_define->sortBy([['display_level', 'asc'], ['order', 'asc']]) as $column) {
            if ($column->type === 'files' || $length >= self::SUMMARY_LENGTH) {
                continue;
            }
            $value = RelatedEvidence::columnText($ledger, $column);
            if ($value === '' || $value === $name) {
                continue;
            }
            $unit = $column->type === 'number' ? (string) ($column->options['unit'] ?? '') : '';
            $value = Str::limit($value, self::SUMMARY_LENGTH - $length, '…').$unit;
            $length += mb_strlen($value);
            $parts[] = ['column' => (string) $column->name, 'value' => $value];
        }

        return $parts;
    }
}
