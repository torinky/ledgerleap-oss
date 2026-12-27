<?php

namespace App\Support\Folder;

use App\Models\Folder;

/**
 * フォルダツリーに出す台帳の枠組み数とレコード件数のインデックスを構築する（ADD-19 / Issue #357）。
 *
 * 各フォルダに対し、直下の枠組み数とレコード件数、および配下を含む合計を割り当てる。
 * バッジは直下の値を出し、ツールチップで配下を含む合計を併記する。
 *
 * ビューが `$folder->ledgerDefines` を直接たどらず本インデックスを引くのは、
 * `FolderBranchIndexBuilder` と同じ理由による。Livewire の公開プロパティとして
 * 素の配列を渡せば、モデルの再取得やリレーションの再読み込みに依存せず描画できる。
 * 呼び出し側は `ledgerDefines` を `withCount('ledgers')` つきで eager load しておくこと。
 * 読み込まれていない場合、レコード件数は 0 として扱う。
 *
 * 権限による絞り込みは行わない。ツリーは元から全フォルダを描画しており（Issue #352）、
 * 件数もメタデータ層として権限に関係なく見せる方針である（Issue #357）。
 */
class FolderCountIndexBuilder
{
    /**
     * @param  iterable<Folder>  $roots  children と ledgerDefines が読み込み済みのルートフォルダ群
     * @return array<int, array{defines: int, records: int, subtree_defines: int, subtree_records: int}>
     */
    public static function build(iterable $roots): array
    {
        $map = [];
        foreach ($roots as $root) {
            self::walk($root, $map);
        }

        return $map;
    }

    /**
     * 自身と配下を集計し、部分木の合計を親へ返す。
     *
     * @param  array<int, array{defines: int, records: int, subtree_defines: int, subtree_records: int}>  $map
     * @return array{defines: int, records: int} 部分木（自身を含む）の合計
     */
    private static function walk(Folder $folder, array &$map): array
    {
        $ownDefines = 0;
        $ownRecords = 0;

        foreach ($folder->ledgerDefines as $define) {
            $ownDefines++;
            $ownRecords += (int) ($define->ledgers_count ?? 0);
        }

        $subtreeDefines = $ownDefines;
        $subtreeRecords = $ownRecords;

        foreach ($folder->children as $child) {
            $childTotals = self::walk($child, $map);
            $subtreeDefines += $childTotals['defines'];
            $subtreeRecords += $childTotals['records'];
        }

        $map[$folder->id] = [
            'defines' => $ownDefines,
            'records' => $ownRecords,
            'subtree_defines' => $subtreeDefines,
            'subtree_records' => $subtreeRecords,
        ];

        return ['defines' => $subtreeDefines, 'records' => $subtreeRecords];
    }
}
