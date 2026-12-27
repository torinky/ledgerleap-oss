<?php

namespace App\Services;

use App\Models\FavoriteFolder;
use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Support\Collection;

/**
 * お気に入りフォルダの登録・解除・一覧取得を担う（NAV-07「お気に入りフォルダ」）。
 *
 * ナビは全画面で描画されるため、{@see listFor()} は limit 件数の単一クエリに抑え、
 * 読み取り権限フィルタ（{@see WritableFolderRepository}）を `whereIn` で同一クエリに
 * 組み込む。削除済みフォルダは `Folder` の SoftDeletes グローバルスコープにより
 * `folder` リレーションが null になるため、追加のクエリなしで除外できる。
 * NAV-06 の {@see FolderViewHistoryService} と同じ流儀。
 */
class FavoriteFolderService
{
    public const DEFAULT_LIMIT = 5;

    public function __construct(private readonly WritableFolderRepository $folderRepository) {}

    /**
     * お気に入りの登録・解除をトグルする。
     *
     * @return bool トグル後の登録状態（true: 登録済み, false: 未登録）
     */
    public function toggle(User $user, Tenant $tenant, Folder $folder): bool
    {
        $favorite = FavoriteFolder::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('folder_id', $folder->id)
            ->first();

        if ($favorite) {
            $favorite->delete();

            return false;
        }

        FavoriteFolder::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'folder_id' => $folder->id,
        ]);

        return true;
    }

    /**
     * 登録済みのお気に入りフォルダを登録順（新しい順）に返す。
     *
     * 読み取り権限のないフォルダ、削除済みフォルダは含まれない。
     *
     * @return Collection<int, Folder> 親フォルダ（{@see Folder::$parent}）を eager load 済み
     */
    public function listFor(User $user, Tenant $tenant, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $readableFolderIds = $this->folderRepository->getReadableFolderIds($user);

        if (empty($readableFolderIds)) {
            return collect();
        }

        return FavoriteFolder::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->whereIn('folder_id', $readableFolderIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->with('folder.parent')
            ->get()
            ->pluck('folder')
            ->filter()
            ->values();
    }

    /**
     * 指定フォルダ群のお気に入り登録状態を一括取得する（ツリー描画時の N+1 回避用）。
     *
     * @param  array<int, int>  $folderIds
     * @return array<int, bool> フォルダID => 登録済みか
     */
    public function favoriteStatesFor(User $user, Tenant $tenant, array $folderIds): array
    {
        if (empty($folderIds)) {
            return [];
        }

        $favoritedIds = FavoriteFolder::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->whereIn('folder_id', $folderIds)
            ->pluck('folder_id')
            ->all();

        $favoritedSet = array_flip($favoritedIds);

        $states = [];
        foreach ($folderIds as $folderId) {
            $states[$folderId] = isset($favoritedSet[$folderId]);
        }

        return $states;
    }
}
