<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\LedgerDiff;
use App\Models\User;

/**
 * 詳細の見出しの、ワークフローの段（作成、点検、承認）と、段ごとの証跡を作る（#636 案 D）。
 *
 * 値は LedgerDiff と Ledger::getRequiredRolesProgressDetails() から取る。新しい集計の規則は持たない。
 * - 点検した人と日時は、今の版の点検の差分（inspector_id と inspected_at を持つもの）から、役割ごとに引く。
 *   点検の差分は完了した役割の ID を積み上げるので、前の差分に無かった役割を、その差分の点検者の役割とみなす。
 * - 内容を変えた差分（状態が作成中で、点検の印が無い）に当たったら、そこより前の点検は今の版の点検に数えない。
 * 閲覧の権限は見ない。呼び出し側が閲覧を通した記録だけを渡すこと。
 */
class WorkflowEvidence
{
    /** 段の状態。done 済、current 今、todo まだ、warn 承認済みなのに点検が未了、returned 差し戻し中の作成。 */
    public const DONE = 'done';

    public const CURRENT = 'current';

    public const TODO = 'todo';

    public const WARN = 'warn';

    public const RETURNED = 'returned';

    /**
     * @param  array<string, mixed>  $progress  Ledger::getRequiredRolesProgressDetails() の結果
     * @return array{
     *     stages: list<array{key: string, state: string, rows: list<array<string, mixed>>}>,
     *     turn: array{stage: string, assignee: ?User, roles: string}|null,
     *     requested: array{by: ?User, at: string}|null,
     *     approved: array{by: ?User, at: ?string}|null,
     * }
     */
    public function forLedger(Ledger $ledger, array $progress): array
    {
        $status = $ledger->status;
        $latest = $ledger->latestDiff;
        $requestedAt = $this->date($latest?->requested_at);
        $returnedAt = $this->date($latest?->returned_at);
        $returned = $status === WorkflowStatus::DRAFT && $returnedAt !== null;

        $inspections = $this->inspections($ledger, $progress);
        $inspectionRoles = $progress['inspection']['total_roles'] ?? collect();
        $approvalRoles = $progress['approval']['total_roles'] ?? collect();
        $inspectionDone = (($progress['inspection']['total_count'] ?? 0) > 0)
            ? (bool) ($progress['inspection']['is_all_completed'] ?? false)
            : $inspections !== [];

        $stages = [];

        // 作成
        $createRows = [['kind' => 'created', 'by' => $ledger->creator, 'at' => $ledger->created_at?->format('Y-m-d H:i')]];
        if ($requestedAt !== null && ! $returned) {
            $createRows[] = ['kind' => 'requested', 'by' => $latest?->modifier, 'at' => $requestedAt, 'same_as_creator' => $latest?->modifier?->id === $ledger->creator?->id];
        }
        if ($returned) {
            $createRows[] = ['kind' => 'returned', 'by' => $latest?->modifier, 'at' => $returnedAt, 'reason' => app(ReturnReason::class)->forLedger($ledger)['reason'] ?? ''];
        }
        $stages[] = [
            'key' => 'create',
            'state' => $returned ? self::RETURNED : ($status === WorkflowStatus::DRAFT ? self::CURRENT : self::DONE),
            'rows' => $createRows,
        ];

        // 点検。必須の役割が無く、点検の跡も無く、今も点検待ちでなければ、段ごと出さない。
        $hasInspection = ($progress['inspection']['total_count'] ?? 0) > 0 || $inspections !== [] || $status === WorkflowStatus::PENDING_INSPECTION;
        if ($hasInspection) {
            $rows = [];
            if ($inspectionRoles->isNotEmpty()) {
                foreach ($inspectionRoles as $role) {
                    $hit = $inspections[$role->id] ?? null;
                    $rows[] = $hit
                        ? ['kind' => 'inspected', 'role' => $role->name, 'by' => $hit['by'], 'at' => $hit['at']]
                        : ['kind' => 'inspect_todo', 'role' => $role->name];
                }
            } else {
                foreach ($inspections as $hit) {
                    $rows[] = ['kind' => 'inspected', 'role' => null, 'by' => $hit['by'], 'at' => $hit['at']];
                }
            }
            $stages[] = [
                'key' => 'inspect',
                'state' => $inspectionDone ? self::DONE : ($status === WorkflowStatus::APPROVED ? self::WARN : ($status === WorkflowStatus::PENDING_INSPECTION ? self::CURRENT : self::TODO)),
                'rows' => $rows,
            ];
        }

        // 承認
        $hasApproval = ($progress['approval']['total_count'] ?? 0) > 0 || in_array($status, [WorkflowStatus::PENDING_APPROVAL, WorkflowStatus::APPROVED], true);
        if ($hasApproval) {
            $approvedAt = $status === WorkflowStatus::APPROVED ? $this->date($latest?->approved_at) : null;
            $rows = [];
            if ($approvedAt !== null && $latest?->approver) {
                $rows[] = ['kind' => 'approved', 'by' => $latest->approver, 'at' => $approvedAt];
            } else {
                $names = $approvalRoles->map(fn ($r) => $r->name)->filter()->implode('、');
                $rows[] = ['kind' => 'approve_todo', 'roles' => $names];
            }
            $stages[] = [
                'key' => 'approve',
                'state' => $status === WorkflowStatus::APPROVED ? self::DONE : ($status === WorkflowStatus::PENDING_APPROVAL ? self::CURRENT : self::TODO),
                'rows' => $rows,
            ];
        }

        $turn = null;
        if (in_array($status, [WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL], true)) {
            $isInspect = $status === WorkflowStatus::PENDING_INSPECTION;
            $key = $isInspect ? 'inspection' : 'approval';
            $turn = [
                'stage' => $isInspect ? 'inspect' : 'approve',
                'assignee' => $isInspect ? $latest?->inspector : $latest?->approver,
                'roles' => collect($progress[$key]['pending_roles'] ?? [])->map(fn ($r) => $r->name)->filter()->implode('、'),
            ];
        }

        return [
            'stages' => $stages,
            'turn' => $turn,
            'requested' => $turn !== null && $requestedAt !== null ? ['by' => $latest?->modifier, 'at' => $requestedAt] : null,
            'approved' => $status === WorkflowStatus::APPROVED && $latest?->approver
                ? ['by' => $latest->approver, 'at' => $this->date($latest->approved_at)]
                : null,
        ];
    }

    /**
     * 今の版の点検を、役割 ID をキーに返す。必須の役割が無い台帳では、点検ごとに 0 から連番で返す。
     *
     * @param  array<string, mixed>  $progress
     * @return array<int, array{by: ?User, at: string}>
     */
    private function inspections(Ledger $ledger, array $progress): array
    {
        $diffs = LedgerDiff::query()
            ->where('ledger_id', $ledger->id)
            ->with('inspector')
            ->orderByDesc('id')
            ->get();

        // 新しい順に、内容を変えた差分（点検の印が無い作成中）に当たるまでを、今の版の点検とする。
        $current = [];
        foreach ($diffs as $diff) {
            if ($diff->status === WorkflowStatus::DRAFT && $this->date($diff->inspected_at) === null) {
                break;
            }
            $current[] = $diff;
        }
        $current = array_reverse($current);

        $hasRoles = ($progress['inspection']['total_count'] ?? 0) > 0;
        $found = [];
        $seen = [];
        foreach ($current as $diff) {
            $at = $this->date($diff->inspected_at);
            if ($at === null || ! $diff->inspector_id || $diff->status !== WorkflowStatus::PENDING_APPROVAL) {
                continue;
            }
            $ids = (array) ($diff->completed_inspector_role_ids ?? []);
            $new = array_values(array_diff($ids, $seen));
            $seen = array_values(array_unique(array_merge($seen, $ids)));
            if ($hasRoles) {
                foreach ($new as $id) {
                    $found[(int) $id] = ['by' => $diff->inspector, 'at' => $at];
                }
            } else {
                $found[] = ['by' => $diff->inspector, 'at' => $at];
            }
        }

        return $found;
    }

    /** Mroonga は NULL の日時を 0000-00-00 で返す。実在する日時だけを文字にする。 */
    private function date(mixed $value): ?string
    {
        return $value && $value->year >= 2000 ? $value->format('Y-m-d H:i') : null;
    }
}
