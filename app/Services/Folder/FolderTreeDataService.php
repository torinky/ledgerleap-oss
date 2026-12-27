<?php

namespace App\Services\Folder;

use App\Models\Folder;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\FavoriteFolderService;
use App\Services\Search\SearchScopeCandidateService;
use App\Support\Folder\FolderBranchIndexBuilder;
use App\Support\Folder\FolderCountIndexBuilder;
use Illuminate\Database\Eloquent\Collection;
use Kalnoy\Nestedset\Collection as NestedSetCollection;

/**
 * フォルダツリーを描くのに要るデータを 1 回で組み立てる。
 *
 * 旧フォルダツリー（App\Livewire\Folder\Tree）と新一覧のツリー表が同じ結果を使うため、
 * 以前は Folder\Tree::mount() に閉じていた取得と索引の構築をここへ移した（#514）。
 * このクラスはテナントが初期化済みであることを前提にする。呼び出し側で初期化すること。
 *
 * 件数はメタデータ層であり、読み取り権限の無いフォルダでも見せる（Issue #357）。
 * 台帳定義名とタグ名は権限で絞る（PUCS §2.5、Issue #362）。
 */
class FolderTreeDataService
{
    public function __construct(
        private WritableFolderRepository $writableFolderRepository,
        private FavoriteFolderService $favoriteFolderService,
        private SearchScopeCandidateService $candidateService,
    ) {}

    /**
     * ツリー描画に必要な一式を返す。
     *
     * @return array{
     *     folders: Collection<int, Folder>,
     *     folderCountMap: array<int, array{defines: int, records: int, subtree_defines: int, subtree_records: int}>,
     *     folderFilterIndex: array{terms: array<int, array{t: string, d: array<int, array{n: string, r: int, g: array<int, string>}>}>, parents: array<int, int|null>},
     *     favoriteFolderIds: array<int, bool>,
     *     manageableFolderIds: array<int, int>,
     *     writableFolderIds: array<int, int>,
     *     readableFolderIds: array<int, int>,
     * }
     */
    public function build(?User $user): array
    {
        $folders = $this->loadFolders();

        return [
            'folders' => $folders,
            'folderCountMap' => FolderCountIndexBuilder::build($folders),
            'folderFilterIndex' => FolderBranchIndexBuilder::build(
                $folders,
                $user ? $this->candidateService->displayableScopeIndexByFolder($user) : [],
            ),
            'favoriteFolderIds' => $this->favoriteStates($user, $folders),
            'manageableFolderIds' => $user ? $this->writableFolderRepository->getManageableFolderIds($user) : [],
            'writableFolderIds' => $user ? $this->writableFolderRepository->getWritableFolderIds($user) : [],
            'readableFolderIds' => $user ? $this->writableFolderRepository->getReadableFolderIds($user) : [],
        ];
    }

    /**
     * ツリーの骨格とお気に入りだけを返す。件数、絞り込み索引、権限を使わない呼び出し元向け（#514 のツリー表）。
     *
     * @return array{folders: Collection<int, Folder>, favoriteFolderIds: array<int, bool>}
     */
    public function buildForNavigation(?User $user): array
    {
        $folders = $this->loadFolders();

        return [
            'folders' => $folders,
            'favoriteFolderIds' => $this->favoriteStates($user, $folders),
        ];
    }

    /**
     * 全フォルダを子孫と台帳定義つきで一括取得し、children を張る。
     *
     * 台帳定義は題の昇順（同じ題は id 順）に並べる（DF-B09。旧の一覧と同じ）。
     * kalnoy/nestedset の descendants を 1 回で取り、NestedSetCollection::linkNodes() で
     * children リレーションへ配る。クエリ数は階層の深さに依存しない（Sprint 4）。
     *
     * @return Collection<int, Folder>
     */
    public function loadFolders(): Collection
    {
        $folders = Folder::whereIsRoot()
            ->with([
                'ledgerDefines' => fn ($query) => $query->withLedgersCount()->orderBy('title')->orderBy('id'),
                'descendants' => function ($query) {
                    $query->with(['ledgerDefines' => fn ($subQuery) => $subQuery->withLedgersCount()->orderBy('title')->orderBy('id')])
                        ->defaultOrder();
                },
            ])
            ->get();

        foreach ($folders as $root) {
            $allNodes = new NestedSetCollection(array_merge([$root], $root->descendants->all()));
            $allNodes->linkNodes();
        }

        return $folders;
    }

    /**
     * ツリーに含まれる全フォルダのお気に入り登録状態を一括取得する（NAV-07）。
     * 行ごとの個別クエリ（N+1）を避ける。
     *
     * @param  Collection<int, Folder>  $folders
     * @return array<int, bool>
     */
    private function favoriteStates(?User $user, Collection $folders): array
    {
        if (! $user || ! tenant()) {
            return [];
        }

        $allFolderIds = [];
        foreach ($folders as $root) {
            $allFolderIds[] = $root->id;
            foreach ($root->descendants as $descendant) {
                $allFolderIds[] = $descendant->id;
            }
        }

        return $this->favoriteFolderService->favoriteStatesFor($user, tenant(), $allFolderIds);
    }
}
