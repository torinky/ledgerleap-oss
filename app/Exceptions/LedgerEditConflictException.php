<?php

namespace App\Exceptions;

use App\Models\Ledger;
use App\Models\LedgerDiff;

/**
 * 画面を開いた時点の版（ledgers.latest_diff_id）から、保存の時点で版が進んでいたときに投げる（#501）。
 *
 * 保存の書き込み関数（LedgerService::saveDirectly、WorkflowService::saveDraft、saveEditedRecord）が、
 * 何も書く前に投げる。画面はこれを受けて衝突のダイアログを開く。
 * 照合は等しいかどうかだけで行い、版の行の ID の大小は見ない。
 */
class LedgerEditConflictException extends \Exception
{
    /**
     * @param  int  $ledgerId  衝突したレコード
     * @param  int  $expectedDiffId  画面を開いた時点の版（版が無ければ 0）
     * @param  int  $actualDiffId  保存の時点の版（版が無ければ 0）
     * @param  LedgerDiff|null  $currentDiff  今の版の行（相手が誰か、どの経路かの手がかり）
     */
    public function __construct(
        public readonly int $ledgerId,
        public readonly int $expectedDiffId,
        public readonly int $actualDiffId,
        public readonly ?LedgerDiff $currentDiff = null,
    ) {
        parent::__construct("Ledger {$ledgerId} was changed after it was opened (expected diff {$expectedDiffId}, actual {$actualDiffId}).");
    }

    /**
     * 期待値と今の版が違うときだけ投げる。
     *
     * @param  Ledger  $ledger  読み直した直後のレコード
     */
    public static function assertUnchanged(Ledger $ledger, ?int $expectedDiffId): void
    {
        if ($expectedDiffId === null) {
            return;
        }

        // Mroonga では NULL が 0 で返る。版の無い行は 0 として比べる。
        $actual = (int) $ledger->latest_diff_id;
        if ($actual === $expectedDiffId) {
            return;
        }

        throw new self(
            (int) $ledger->id,
            $expectedDiffId,
            $actual,
            $actual > 0 ? LedgerDiff::find($actual) : null
        );
    }
}
