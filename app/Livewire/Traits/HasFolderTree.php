<?php

namespace App\Livewire\Traits;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Services\UserService;
use Illuminate\Support\Collection;
use Kalnoy\Nestedset\Collection as NestedSetCollection;

trait HasFolderTree
{
    /**
     * @var array|Collection
     */
    public $folderRecords = [];

    /**
     * @var array|Collection
     */
    public $folderIdNameMap = [];

    /**
     * フォルダの階層構造を取得してマッピングを初期化する
     *
     * 候補は、利用者が指定の段の権限を持つフォルダに絞る（#561）。
     * 選べるフォルダの祖先は、階層の形を保つため選べない行として残し、選べる子孫を持たないフォルダは出さない。
     * 候補は表示のためで、保存の側は Policy で判定し直す。
     */
    protected function initializeFolderTree(?int $selectedFolderId = null, FolderPermissionType $permission = FolderPermissionType::WRITE): void
    {
        $this->folderRecords = [];
        $folders = Folder::orderBy('_lft')->get();
        $allowedIds = $this->allowedFolderIds($folders, $permission);
        $pathIds = Folder::ancestorIdsWithin($folders, $allowedIds);
        // toTree() は入れ子集合のコレクションのメソッド。木を作る前に、そのコレクションへ組み直す
        $nodes = NestedSetCollection::make($folders->all())->toTree();

        $traverse = function ($folders, $prefix = '-') use (&$traverse, $allowedIds, $pathIds) {
            foreach ($folders as $folder) {
                $isAllowed = in_array($folder->id, $allowedIds, true);
                if (! $isAllowed && ! in_array($folder->id, $pathIds, true)) {
                    continue;
                }

                $folder->title = $prefix.' '.$folder->title;
                $folder->setAttribute('selectable', $isAllowed);
                $this->folderRecords[] = $folder;

                $traverse($folder->children, $prefix.'-');
            }
        };

        $traverse($nodes);
        $this->folderRecords = collect($this->folderRecords);

        $this->folderIdNameMap = $this->folderRecords->mapWithKeys(function ($folderRecord) use ($selectedFolderId) {
            $selectable = (bool) $folderRecord->getAttribute('selectable');

            return [
                $folderRecord->id => [
                    'id' => $folderRecord->id,
                    'name' => $folderRecord->title,
                    'selected' => $selectable && $folderRecord->id == $selectedFolderId,
                    'disabled' => ! $selectable,
                ],
            ];
        });
    }

    /**
     * 候補のうち、選べるフォルダの ID を返す
     *
     * @return array<int, int>
     */
    protected function selectableFolderIds(): array
    {
        return collect($this->folderIdNameMap)
            ->reject(fn ($option) => $option['disabled'] ?? false)
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function allowedFolderIds(Collection $folders, FolderPermissionType $permission): array
    {
        $user = auth()->user();
        if (! $user || $folders->isEmpty()) {
            return [];
        }

        return app(UserService::class)->folderIdsWithPermission($user, $folders, $permission);
    }
}
