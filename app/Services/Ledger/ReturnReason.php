<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;

/**
 * 差し戻された記録の、直近の理由を取り出す（G2-b3、#636。R5 の問い 1）。
 *
 * 状態が「作成中/編集中」で、直近の版が差し戻しの印（returned_at）を持つときだけ、理由、戻した人、日時を返す。
 * 理由は、その版のコメントの利用者が書いた部分（system-info を除く）。
 * 閲覧の権限は見ない。呼び出し側が閲覧を通した記録だけを渡すこと。
 */
class ReturnReason
{
    /**
     * @return array{reason: string, by: string, at: string}|null
     */
    public function forLedger(Ledger $ledger): ?array
    {
        if ($ledger->status !== WorkflowStatus::DRAFT || ! $ledger->define?->workflow_enabled) {
            return null;
        }

        $diff = $ledger->latestDiff;
        $returnedAt = $diff?->returned_at;
        // Mroonga は NULL の日時を 0000-00-00 で返す（Carbon では紀元前になる）。実在する日時だけを差し戻しとみなす。
        if (! $diff || ! $returnedAt || $returnedAt->year < 2000) {
            return null;
        }

        $comment = trim((string) (explode("\n--- system-info ---\n", (string) $diff->comments)[0] ?? ''));

        return [
            'reason' => $comment,
            'by' => (string) ($diff->modifier?->name ?? ''),
            'at' => $returnedAt->format('Y-m-d H:i'),
        ];
    }
}
