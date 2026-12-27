<?php

namespace App\Services\Search;

use App\Enums\SearchScopeKind;

/**
 * 検索範囲の候補 1 件（ADD-20b / Issue #360）。
 *
 * `label` は画面に出す表示名であり、モデルの生の値とは限らない。
 * ルートフォルダは実タイトルではなく `__('ledger.folder.root')` を持つ（Issue #339）。
 */
final class SearchScopeCandidate
{
    public const MATCH_PREFIX = 0;

    public const MATCH_PARTIAL = 1;

    public function __construct(
        public readonly SearchScopeKind $kind,
        public readonly int $id,
        public readonly string $label,
        public readonly int $matchType = self::MATCH_PARTIAL,
    ) {}

    /**
     * 並び順の比較キー。設計 §3: 前方一致 > 部分一致、同じなら名前の短い順。
     *
     * 件数の降順にはしない。ここは探索であり、利用者は既に目当ての名前を思い浮かべている。
     * 件数降順だと大きいフォルダが常に上に来て、目当ての短い名前が畳まれた部分へ沈む（W-5）。
     */
    public function sortKey(): array
    {
        return [$this->matchType, mb_strlen($this->label), $this->label];
    }

    /**
     * @return array{kind: string, id: int, label: string, match_type: int}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'id' => $this->id,
            'label' => $this->label,
            'match_type' => $this->matchType,
        ];
    }
}
