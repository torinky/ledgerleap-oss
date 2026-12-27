<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use Illuminate\Support\Facades\DB;

/**
 * 台帳定義ごとの件数、ステータスの内訳、スコア、最新の更新を、索引だけで数える（#516）。
 *
 * 記録 60 万件で、GROUP BY を使う集計は 1 本で 5〜12 秒かかる（Mroonga のストレージモードは、
 * GROUP BY で行を読む）。台帳 1 つとステータス 1 つの COUNT(*) は索引だけで数えられ、
 * 10 万件で 0.2 秒に収まる。ここでは GROUP BY を、台帳ごと、ステータスごとの COUNT(*) へ分ける。
 *
 * 数える範囲は、検索語と列フィルタが無い通常の一覧に限る。全文検索（MATCH）と併せて索引を指名できないため、
 * 呼び出し側が範囲を確かめる。TenantScope の絞り込みは外さない（Ledger::query() が掛ける）。
 * 範囲外の問い合わせは従来の経路が担い、値は同じになる。
 */
class LedgerDefineAggregates
{
    /** この件数以下なら、GROUP BY 1 本で数える（読む行を上限で切る）。 */
    private const SMALL_LIMIT = 20000;

    private int $smallLimit = self::SMALL_LIMIT;

    /** statusBreakdown() が件数の少ない経路で一緒に畳んだスコア。含まれる台帳定義の scores() が使う。 */
    private ?array $smallScores = null;

    /**
     * GROUP BY 1 本で数える件数の上限を替えた複製を返す。試験が、件数の多い経路（索引だけの COUNT(*)）を通すために使う。
     */
    public function withSmallLimit(int $limit): static
    {
        $clone = clone $this;
        $clone->smallLimit = $limit;

        return $clone;
    }

    /**
     * 台帳定義ごとのステータス別の件数。記録のある台帳定義だけを返す。
     *
     * ステータスごとの合計が、台帳定義の全件と合わないとき（想定外のステータスの値）は null を返す。
     * 呼び出し側は GROUP BY の従来の経路に戻る。
     *
     * @param  array<int, int>  $defineIds
     * @return array<int, array<string, int>>|null 台帳定義 ID => [ステータス => 件数]
     */
    public function statusBreakdown(array $defineIds): ?array
    {
        if ($defineIds === []) {
            return [];
        }

        // 件数が少ないときは、台帳とステータスの GROUP BY 1 本で済ませる。読む行の数を上限で切るので、
        // 件数が多いとき（記録 60 万件）も、この問い合わせは 2 万行で終わる。
        $capped = Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_STATUS)
            ->whereIn('ledgers.ledger_define_id', $defineIds)
            ->select(['ledgers.ledger_define_id', 'ledgers.status', 'ledgers.composite_score'])
            ->limit($this->smallLimit + 1)
            ->toBase();
        $rows = DB::query()->fromSub($capped, 'capped')
            ->selectRaw('ledger_define_id, status, COUNT(*) AS aggregate')
            ->selectRaw('SUM(CASE WHEN composite_score > 0 THEN 1 ELSE 0 END) AS positive_count')
            ->selectRaw('SUM(CASE WHEN composite_score > 0 THEN composite_score ELSE 0 END) AS score_sum')
            ->selectRaw('MAX(composite_score) AS score_max')
            ->selectRaw('MIN(composite_score) AS score_min')
            ->groupBy('ledger_define_id', 'status')
            ->orderBy('ledger_define_id')
            ->orderBy('status')
            ->get();
        if ($rows->sum('aggregate') <= $this->smallLimit) {
            $result = [];
            $scores = [];
            foreach ($rows as $row) {
                $id = (int) $row->ledger_define_id;
                $result[$id][(string) $row->status] = (int) $row->aggregate;
                // 同じ行から、スコアも畳む。scores() が、同じ台帳定義の組なら、これを返す。
                $scores[$id] = [
                    'count' => ($scores[$id]['count'] ?? 0) + (int) $row->positive_count,
                    'sum' => ($scores[$id]['sum'] ?? 0.0) + (float) $row->score_sum,
                    'max' => max($scores[$id]['max'] ?? 0.0, (float) $row->score_max),
                    'min' => isset($scores[$id]) ? min($scores[$id]['min'], (float) $row->score_min) : (float) $row->score_min,
                ];
            }
            $this->smallScores = ['ids' => array_map('intval', $defineIds), 'scores' => $scores];
            // 並びは、渡された台帳定義の順。
            $ordered = [];
            foreach ($defineIds as $defineId) {
                if (isset($result[(int) $defineId])) {
                    $ordered[(int) $defineId] = $result[(int) $defineId];
                }
            }

            return $ordered;
        }

        // 件数が多いときは、台帳ごと、ステータスごとの COUNT(*)（索引だけで数えられる）。
        $result = [];
        foreach ($defineIds as $defineId) {
            $total = Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_STATUS)
                ->where('ledgers.ledger_define_id', $defineId)
                ->count();
            if ($total === 0) {
                continue;
            }
            $statuses = [];
            foreach (WorkflowStatus::cases() as $case) {
                $count = Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_STATUS)
                    ->where('ledgers.ledger_define_id', $defineId)
                    ->where('ledgers.status', $case->value)
                    ->count();
                if ($count > 0) {
                    $statuses[$case->value] = $count;
                }
            }
            if (array_sum($statuses) !== $total) {
                return null;
            }
            ksort($statuses);
            $result[(int) $defineId] = $statuses;
        }

        return $result;
    }

    /**
     * 台帳定義ごとの差戻しの数（作成中のうち、直近の履歴に差し戻し日時があるもの）。
     *
     * @param  array<int, int>  $defineIds
     * @return array<int, int>
     */
    public function returnedCounts(array $defineIds): array
    {
        return Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_STATUS)
            ->whereIn('ledgers.ledger_define_id', $defineIds)
            ->statusFilter(Ledger::STATUS_RETURNED)
            ->toBase()
            ->selectRaw('ledgers.ledger_define_id AS define_id, COUNT(*) AS aggregate')
            ->groupBy('ledgers.ledger_define_id')
            ->pluck('aggregate', 'define_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * 台帳定義ごとの、スコアが正の記録の件数と合計と最大値、全記録の最小値。
     *
     * 正のスコアの記録だけを索引の範囲で読む。スコアの無い記録（0）は読まない。
     *
     * @param  array<int, int>  $defineIds
     * @return array<int, array{count: int, sum: float, max: float, min: float}> 渡した台帳定義すべて（記録が無ければ 0）
     */
    public function scores(array $defineIds): array
    {
        if ($this->smallScores !== null && array_diff(array_map('intval', $defineIds), $this->smallScores['ids']) === []) {
            return array_intersect_key($this->smallScores['scores'], array_flip(array_map('intval', $defineIds)));
        }

        $positives = Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_SCORE)
            ->whereIn('ledgers.ledger_define_id', $defineIds)
            ->where('ledgers.composite_score', '>', 0)
            ->toBase()
            ->selectRaw('ledgers.ledger_define_id AS define_id, COUNT(*) AS positive_count, SUM(ledgers.composite_score) AS score_sum, MAX(ledgers.composite_score) AS score_max')
            ->groupBy('ledgers.ledger_define_id')
            ->get()
            ->keyBy('define_id');

        $result = [];
        foreach ($defineIds as $defineId) {
            $row = $positives->get($defineId);
            $positive = (int) ($row->positive_count ?? 0);
            // 最小値は、正のスコアのある台帳だけ、索引の端 1 件から引く（正が無ければ、使われない）。
            $min = $positive > 0
                ? (float) Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_SCORE)
                    ->where('ledgers.ledger_define_id', $defineId)
                    ->orderBy('ledgers.composite_score')
                    ->toBase()
                    ->value('composite_score')
                : 0.0;
            $result[(int) $defineId] = [
                'count' => $positive,
                'sum' => (float) ($row->score_sum ?? 0),
                'max' => (float) ($row->score_max ?? 0),
                'min' => $min,
            ];
        }

        return $result;
    }

    /**
     * 台帳定義ごとの、記録の更新日の最大。記録の無い台帳定義は含めない。値は 'Y-m-d H:i:s' の文字列。
     *
     * @param  array<int, int>  $defineIds
     * @return array<int, string>
     */
    public function latestUpdatedAt(array $defineIds): array
    {
        $result = [];
        foreach ($defineIds as $defineId) {
            $latest = Ledger::query()->fromIndex(Ledger::INDEX_DEFINE_UPDATED)
                ->where('ledgers.ledger_define_id', $defineId)
                ->toBase()
                ->max('ledgers.updated_at');
            if ($latest !== null) {
                $result[(int) $defineId] = (string) $latest;
            }
        }

        return $result;
    }
}
