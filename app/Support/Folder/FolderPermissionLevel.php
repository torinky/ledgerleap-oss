<?php

namespace App\Support\Folder;

use App\Enums\FolderPermissionType;
use App\Models\User;
use App\Repositories\WritableFolderRepository;

/**
 * フォルダーの木に出す権限の印の段階を決める（2026-11-25、マイポータルと台帳リスト v2 のツリーで共通）。
 *
 * 段階は manage（管理できる）、write（レコードを作り、直せる）、read（閲覧のみ）、none（閲覧権限なし）。
 * 判定は WritableFolderRepository の 3 つの ID の集合に任せ、上の段階を優先する（旧ツリーの印と同じ順）。
 * 印の見た目は x-folder.permission-mark。
 */
final class FolderPermissionLevel
{
    /**
     * @param  array<int, true>  $manageable  フォルダー ID を鍵にした集合
     * @param  array<int, true>  $writable
     * @param  array<int, true>  $readable
     */
    private function __construct(
        private readonly array $manageable,
        private readonly array $writable,
        private readonly array $readable,
    ) {}

    public static function forUser(User $user, ?WritableFolderRepository $repository = null): self
    {
        $repository ??= app(WritableFolderRepository::class);

        return self::fromIds(
            $repository->getManageableFolderIds($user),
            $repository->getWritableFolderIds($user),
            $repository->getReadableFolderIds($user),
        );
    }

    /**
     * @param  array<int, int|string>  $manageable
     * @param  array<int, int|string>  $writable
     * @param  array<int, int|string>  $readable
     */
    public static function fromIds(array $manageable, array $writable, array $readable): self
    {
        $set = fn (array $ids): array => array_fill_keys(array_map('intval', $ids), true);

        return new self($set($manageable), $set($writable), $set($readable));
    }

    /**
     * フォルダーごとの、いちばん上の権限の段（閲覧、書き込み、点検、承認、管理）。読めないフォルダーは含まない。
     *
     * @return array<int, FolderPermissionType>
     */
    public static function highestFor(User $user, ?WritableFolderRepository $repository = null): array
    {
        $repository ??= app(WritableFolderRepository::class);
        $levels = [];
        foreach (FolderPermissionType::accessPermissions() as $permission) {
            $ids = $permission === FolderPermissionType::ADMIN
                ? $repository->getManageableFolderIds($user)
                : $repository->getAccessibleFolderIds($user, $permission);
            foreach ($ids as $id) {
                $levels[(int) $id] = $permission;
            }
        }

        return $levels;
    }

    public function of(int $folderId): string
    {
        return match (true) {
            isset($this->manageable[$folderId]) => 'manage',
            isset($this->writable[$folderId]) => 'write',
            isset($this->readable[$folderId]) => 'read',
            default => 'none',
        };
    }
}
