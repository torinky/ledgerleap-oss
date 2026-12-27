<?php

namespace App\Services\Ledger;

use App\Models\SavedSearch;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * 保存済み検索の作成、一覧、削除を管理する。
 *
 * 検索条件は IndexManager::currentSearchConditions() が組み立てる
 * URL パラメータ形式の配列をそのまま JSON カラムに保存する。
 * 復元可否の判定は SearchHistoryService::canRestore() を再利用する。
 */
class SavedSearchService
{
    public const DEFAULT_MAX_PER_USER = 20;

    /**
     * NAV-08: ナビの「保存済み検索」サブグループに表示する既定件数。
     */
    public const DEFAULT_NAV_LIMIT = 5;

    public function __construct(private readonly SearchHistoryService $historyService) {}

    /**
     * 1 ユーザー 1 テナントあたりの上限件数。config で運用調整できる。
     */
    public function maxPerUser(): int
    {
        return (int) config('ledgerleap.saved_search.max_per_user', self::DEFAULT_MAX_PER_USER);
    }

    /**
     * 検索条件に名前を付けて保存する。
     *
     * @throws ValidationException 名前が空、上限超過、名前重複、または検索条件重複のとき
     */
    public function save(User $user, string $name, array $conditions): SavedSearch
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages([
                'name' => __('ledger.saved_search.name_invalid'),
            ]);
        }

        $owned = SavedSearch::where('user_id', $user->id);

        if ((clone $owned)->count() >= $this->maxPerUser()) {
            throw ValidationException::withMessages([
                'name' => __('ledger.saved_search.limit_reached', ['max' => $this->maxPerUser()]),
            ]);
        }

        if ((clone $owned)->where('name', $name)->exists()) {
            throw ValidationException::withMessages([
                'name' => __('ledger.saved_search.name_duplicated'),
            ]);
        }

        // Issue #295: 名前が異なっていても検索条件そのものが同じなら重複として弾く。
        // conditions は IndexManager::currentSearchConditions()/buildSavedSearchConditions() が
        // 常に同じキー集合を決定的に生成するため、キー順の違いは通常発生しないが、
        // 'l'/'f'（フォルダ・台帳IDのリスト）は選択順によって配列の並びが変わり得るため、
        // 再帰的にキーをソートし、リスト配列（連番キー）は値もソートしたうえで比較する。
        $normalizedConditions = $this->normalizeConditionsForComparison($conditions);

        $duplicate = (clone $owned)->get()->first(
            fn (SavedSearch $saved) => $this->normalizeConditionsForComparison($saved->conditions ?? []) === $normalizedConditions
        );

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'name' => __('ledger.saved_search.conditions_duplicated', ['name' => $duplicate->name]),
            ]);
        }

        return SavedSearch::create([
            'user_id' => $user->id,
            'name' => $name,
            'conditions' => $conditions,
        ]);
    }

    /**
     * 検索条件配列を比較用に正規化する。
     *
     * キーを再帰的にソートし、連番（リスト形式）の配列は値もソートすることで、
     * キー順やフォルダ・台帳の選択順の違いによる誤判定（重複なのに未検出／
     * 重複でないのに検出）を防ぐ。
     */
    private function normalizeConditionsForComparison(array $conditions): array
    {
        ksort($conditions);

        foreach ($conditions as $key => $value) {
            if (is_array($value)) {
                $normalized = $this->normalizeConditionsForComparison($value);

                if (array_is_list($normalized)) {
                    sort($normalized);
                }

                $conditions[$key] = $normalized;
            }
        }

        return $conditions;
    }

    /**
     * 保存済み検索の一覧を名前順で返す。
     *
     * $onlyRestorable が true のとき、読取権限のないフォルダを含む条件を除外する。
     */
    public function list(User $user, bool $onlyRestorable = true): Collection
    {
        $searches = SavedSearch::where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        if ($onlyRestorable) {
            $searches = $searches->filter(
                fn (SavedSearch $saved) => $this->historyService->canRestore($saved->conditions ?? [], $user)
            )->values();
        }

        return $searches;
    }

    /**
     * NAV-08: ナビの「保存済み検索」サブグループに表示する最新の保存済み検索を返す。
     *
     * ナビは全画面で描画されるため、{@see FolderViewHistoryService::recentFor()} と同様に
     * limit 件数に抑えた単一クエリのみを実行する（`idx_saved_search_owner` を利用）。
     * テナント分離は {@see SavedSearch} の `BelongsToTenant` グローバルスコープに任せる。
     */
    public function recentFor(User $user, int $limit = self::DEFAULT_NAV_LIMIT): Collection
    {
        return SavedSearch::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * 本人の保存済み検索を 1 件返す。他人のものは null。
     */
    public function find(User $user, int $savedSearchId): ?SavedSearch
    {
        return SavedSearch::where('user_id', $user->id)->find($savedSearchId);
    }

    /**
     * 本人の保存済み検索のみ削除する。他人のものは false を返す。
     */
    public function delete(User $user, int $savedSearchId): bool
    {
        return (bool) $this->find($user, $savedSearchId)?->delete();
    }

    /**
     * 再実行の記録として last_used_at を更新する。
     */
    public function markUsed(User $user, int $savedSearchId): void
    {
        $this->find($user, $savedSearchId)?->update(['last_used_at' => now()]);
    }
}
