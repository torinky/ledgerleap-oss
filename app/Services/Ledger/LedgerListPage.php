<?php

namespace App\Services\Ledger;

use App\Models\Ledger;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator as SimplePaginator;
use Illuminate\Support\Collection;

/**
 * LedgerListRecords::fetch() の結果（1 ページ分の記録と、その付随情報）。
 *
 * @property-read SimplePaginator<int, Ledger>|LengthAwarePaginator<int, Ledger> $records ページに載った記録。通常検索は simplePaginate、意味検索は LengthAwarePaginator
 * @property-read Collection $defineRecords ページに載った記録が属する台帳定義（id をキー）
 * @property-read int $total 件数。counted が false のときは呼び出し側が渡した既知の件数
 * @property-read bool $counted このリクエストで数え直したか。数え直したときだけ facetDefineIds が入る
 * @property-read array<int, int>|null $facetDefineIds ヒットした記録を持つ台帳定義の ID。数え直さなかったときは null
 * @property-read array<string, float> $timings 性能ログ用の所要時間（ミリ秒）
 * @property-read array<int, array{hits: int, statuses: array<string, int>, score: float}>|null $defineCounts 台帳定義ごとの件数と内訳（流れの順）。
 *                 byDefine で数え直したときだけ入る。旧一覧と、数え直さなかったときは null
 */
final class LedgerListPage
{
    /**
     * @param  SimplePaginator<int, Ledger>|LengthAwarePaginator<int, Ledger>  $records
     * @param  array<int, int>|null  $facetDefineIds
     * @param  array<string, float>  $timings
     */
    public function __construct(
        public readonly Paginator $records,
        public readonly Collection $defineRecords,
        public readonly int $total,
        public readonly bool $counted,
        public readonly ?array $facetDefineIds,
        public readonly array $timings,
        public readonly ?array $defineCounts = null,
    ) {}
}
