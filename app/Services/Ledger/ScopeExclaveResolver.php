<?php

namespace App\Services\Ledger;

use App\Models\Folder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 対象を今いるフォルダの外へも広げたとき（#551）の、対象の母集団（要約の m）の作り方。
 *
 * 母集団 = 今いるフォルダの部分木 ∪ 飛地の部分木。
 * 飛地は、今いるフォルダの経路（今いるフォルダとその祖先）から外れた部分木のうち、最上位で対象の台帳を含むものとする。
 * 最上位に限るのは、外しているの畳み（部分木ごと外れていればフォルダ名 1 つ）が二重にならないためである。
 *
 * 要約（App\Livewire\Ledger\V2\FolderTree）と、畳んだレールの件数印（App\Livewire\Ledger\V2\IndexManager）が
 * 同じ規則を使うために置く（計画 §2.4）。片方だけ直すと、ツリーとレールで数値が食い違う。
 *
 * 読み取り権限で絞るかは呼び出し側が決める。ツリーは絞らない（件数はメタデータ層。Issue #357）。
 */
class ScopeExclaveResolver
{
    /**
     * 母集団を解く。今いるフォルダの部分木と、飛地の部分木を合わせて返す。
     *
     * @param  Collection<int, Folder>  $folders  ツリーの根（children と ledgerDefines を張ったもの）
     * @param  array<int, int>  $selected  対象に選ばれている台帳定義 ID
     * @return array{roots: array<int, Folder>, folderIds: array<int, int>, defineIds: array<int, int>, included: int} roots は母集団の最上位（今いるフォルダと飛地）。folderIds と defineIds は重複を除く。今いるフォルダが引けないときは空にする。
     */
    public function resolve(Collection $folders, ?int $currentFolderId, array $selected): array
    {
        $index = $this->index($folders);
        // 今いるフォルダが指定されているのに引けないときは、母集団を空にする。
        // フラグ false の descendantsAndSelf も 0 件になるので、根へ吸い寄せて食い違わせない。
        $current = $currentFolderId === null
            ? $folders->first()
            : ($index[$currentFolderId] ?? null);

        $roots = [];
        if ($current instanceof Folder) {
            $roots[] = $current;

            if ($selected !== []) {
                $onPath = array_flip($this->pathIds($index, (int) $current->id));
                $inSubtree = array_flip($this->idsOf($this->subtree($current)));
                foreach ($folders as $folder) {
                    $this->collectExclaveRoots($folder, $onPath, $inSubtree, $selected, $roots);
                }
            }
        }

        $folderIds = [];
        $defineIds = [];
        foreach ($roots as $root) {
            foreach ($this->subtree($root) as $folder) {
                $folderIds[] = (int) $folder->id;
                foreach ($folder->ledgerDefines as $define) {
                    $defineIds[] = (int) $define->id;
                }
            }
        }

        $folderIds = array_values(array_unique($folderIds));
        $defineIds = array_values(array_unique($defineIds));

        return [
            'roots' => $roots,
            'folderIds' => $folderIds,
            'defineIds' => $defineIds,
            'included' => count(array_intersect($defineIds, $selected)),
        ];
    }

    /**
     * 飛地の最上位を集める。今いるフォルダの経路は降りて子を見る。経路の外は、対象を含めば飛地、含まなければ降りない。
     *
     * @param  array<int, int>  $onPath  今いるフォルダとその祖先（id => 1）
     * @param  array<int, int>  $inSubtree  今いるフォルダの部分木（id => 1）
     * @param  array<int, int>  $selected
     * @param  array<int, Folder>  $roots
     */
    private function collectExclaveRoots(Folder $folder, array $onPath, array $inSubtree, array $selected, array &$roots): void
    {
        $id = (int) $folder->id;

        if (isset($inSubtree[$id])) {
            return;   // 今いるフォルダの部分木は母集団の基準に含まれる。
        }

        if (isset($onPath[$id])) {
            // 祖先は自分を飛地にしない。子（今いるフォルダの兄弟や、そのまた兄弟）は飛地になりうる。
            foreach ($folder->children as $child) {
                $this->collectExclaveRoots($child, $onPath, $inSubtree, $selected, $roots);
            }

            return;
        }

        if (count(array_intersect($this->defineIds($folder), $selected)) === 0) {
            return;   // 対象を含まない部分木は飛地ではない。
        }

        $roots[] = $folder;   // 飛地の最上位。子孫は数えない（外しているの畳みが二重にならない）。
    }

    /**
     * ツリー全体を ID で引けるようにする（フォルダ ID => モデル）。
     *
     * @param  Collection<int, Folder>  $folders
     * @return array<int, Folder>
     */
    private function index(Collection $folders): array
    {
        $map = [];
        foreach ($folders as $root) {
            $this->flatten($root, $map);
        }

        return $map;
    }

    /**
     * @param  array<int, Folder>  $map
     */
    private function flatten(Folder $folder, array &$map): void
    {
        $map[(int) $folder->id] = $folder;
        foreach ($folder->children as $child) {
            $this->flatten($child, $map);
        }
    }

    /**
     * 今いるフォルダとその祖先の ID（今いるフォルダ自身を含む）。
     *
     * @param  array<int, Folder>  $index
     * @return array<int, int>
     */
    private function pathIds(array $index, int $currentFolderId): array
    {
        $ids = [];
        $id = $currentFolderId;
        $guard = 0;

        while (isset($index[$id]) && $guard < 100) {
            $ids[] = $id;
            $parentId = $index[$id]->parent_id;
            $id = $parentId === null ? 0 : (int) $parentId;
            $guard++;
        }

        return $ids;
    }

    /**
     * フォルダ自身と、その子孫。
     *
     * @return array<int, Folder>
     */
    private function subtree(Folder $folder): array
    {
        $nodes = [$folder];
        foreach ($folder->children as $child) {
            $nodes = array_merge($nodes, $this->subtree($child));
        }

        return $nodes;
    }

    /**
     * フォルダと、その子孫が持つ台帳定義 ID。
     *
     * @return array<int, int>
     */
    private function defineIds(Folder $folder): array
    {
        $ids = [];
        foreach ($this->subtree($folder) as $node) {
            foreach ($node->ledgerDefines as $define) {
                $ids[] = (int) $define->id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, Folder>  $folders
     * @return array<int, int>
     */
    private function idsOf(array $folders): array
    {
        return array_map(fn (Folder $folder) => (int) $folder->id, $folders);
    }
}
