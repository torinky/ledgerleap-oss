<?php

namespace App\Services;

use App\Models\Folder;
use App\Models\FolderViewHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Support\Collection;

/**
 * フォルダの台帳一覧閲覧履歴を記録・取得する（NAV-06「最近使ったフォルダ」）。
 *
 * ナビゲーションは全画面で描画されるため、{@see recentFor()} は limit 件数の
 * 単一クエリに抑え、読み取り権限フィルタ（{@see WritableFolderRepository}）を
 * `whereIn` で同一クエリに組み込む。削除済みフォルダは `Folder` の
 * SoftDeletes グローバルスコープにより `folder` リレーションが null になるため、
 * 追加のクエリなしで除外できる。
 */
class FolderViewHistoryService
{
    public const DEFAULT_LIMIT = 3;

    public function __construct(private readonly WritableFolderRepository $folderRepository) {}

    /**
     * フォルダの台帳一覧閲覧を記録する。同一フォルダの再訪は viewed_at を更新する（upsert）。
     */
    public function record(User $user, Tenant $tenant, Folder $folder): void
    {
        FolderViewHistory::updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'folder_id' => $folder->id,
            ],
            [
                'viewed_at' => now(),
            ]
        );
    }

    /**
     * 直近閲覧したフォルダを新しい順に返す。
     *
     * 読み取り権限のないフォルダ、削除済みフォルダは含まれない。
     *
     * @return Collection<int, Folder> 親フォルダ（{@see Folder::$parent}）を eager load 済み
     */
    public function recentFor(User $user, Tenant $tenant, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $readableFolderIds = $this->folderRepository->getReadableFolderIds($user);

        if (empty($readableFolderIds)) {
            return collect();
        }

        return FolderViewHistory::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->whereIn('folder_id', $readableFolderIds)
            ->orderByDesc('viewed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->with('folder.parent')
            ->get()
            ->pluck('folder')
            ->filter()
            ->values();
    }
}
