<?php

namespace App\Services\Ledger;

use Illuminate\Support\Carbon;

/**
 * 台帳リスト（新一覧）の「期間」。記録の作成日（ledgers.created_at）で絞る。
 *
 * 範囲の計算はここだけに置く。一覧、件数、意味検索、CSV 出力が同じ範囲で絞るため（#485 と同じ理由）。
 */
class LedgerListPeriod
{
    public const THIS_MONTH = 'this_month';

    public const LAST_MONTH = 'last_month';

    public const LAST_3_MONTHS = 'last_3_months';

    /** 選べる値。空文字は指定なし（既定）。 */
    public const OPTIONS = [self::THIS_MONTH, self::LAST_MONTH, self::LAST_3_MONTHS];

    /** 不正値（URL、保存した検索、クライアントの書き換え）は指定なしに直す。 */
    public static function normalize(mixed $period): string
    {
        return is_string($period) && in_array($period, self::OPTIONS, true) ? $period : '';
    }

    /**
     * 期間の開始と終了（両端を含む）。指定なし、不正値は null。
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public static function range(string $period): ?array
    {
        $now = now();

        return match ($period) {
            self::THIS_MONTH => [$now->copy()->startOfMonth(), $now->copy()],
            self::LAST_MONTH => [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            self::LAST_3_MONTHS => [$now->copy()->subMonthsNoOverflow(3)->startOfDay(), $now->copy()],
            default => null,
        };
    }

    /**
     * 解決後の範囲を日付で表した鍵（例: 2026-10-01..2026-10-06）。指定なしは空文字。
     *
     * 「今月」のような相対の名前は日が変わると指す範囲が変わる。件数の署名と CSV のファイル名に名前だけを入れると、
     * 月や日をまたいだときに古い範囲の件数やファイルを使い回すので、こちらを入れる。
     */
    public static function rangeKey(string $period): string
    {
        $range = self::range($period);

        return $range === null ? '' : $range[0]->toDateString().'..'.$range[1]->toDateString();
    }
}
