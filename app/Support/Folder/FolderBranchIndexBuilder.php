<?php

namespace App\Support\Folder;

use App\Models\Folder;

/**
 * フォルダツリーの絞り込み索引を構築する（Issue #339、ADD-20c / #362、IMP-10 / #363）。
 *
 * 返すのは 2 つの平坦な配列である。
 *
 * - `terms`: フォルダ ID => `['t' => 自身のタイトル, 'd' => 自身の台帳定義]`
 * - `parents`: フォルダ ID => 親フォルダ ID（ルートは `null`）
 *
 * `d` の各要素は `['n' => 定義名, 'r' => レコード件数, 'g' => タグ名の配列]` である。
 * ADD-20c の Phase 3 までは追加語を 1 本の文字列（`x`）へ連結していたが、Phase 4 で
 * 絞り込み中の件数を出すために台帳定義の単位へ戻した。件数を数えるには、どの名前が
 * どの定義のものかと、その定義が何件のレコードを持つかが要る。キーを 1 文字にしてあるのは
 * 索引が Livewire の公開プロパティとして毎回の往復に載るためで、意図は本表が持つ。
 *
 * **祖先や子孫の名前は連結しない。**
 * IMP-10 以前は各行へ「自身＋全祖先＋全子孫」を連結した branch 文字列を持たせていた。
 * 1 つの名前がその行と全祖先の行に複製されるため、索引の総量がフォルダ数に対して
 * 線形にならず、341 フォルダで 153 KB、ADD-20c の追加語を入れると 414 KB
 * （最長行 88 KB）に達した。Livewire の公開プロパティなので、操作のたびに同じ
 * バイト列がブラウザからサーバーへも送り返されていた。
 *
 * 祖先と子孫への波及は `resources/js/components/folder-tree-filter.js` が親子関係を
 * 辿って求める。波及の規則（フォルダ名一致は部分木、追加語一致はその枠組みだけ）は
 * 同ファイルの表に置いた。本クラスは名前を集めるだけで、一致も波及も判定しない。
 *
 * 権限の判定も持たない。索引に入れてよい台帳定義は
 * `App\Services\Search\SearchScopeCandidateService::displayableScopeIndexByFolder()` が決める
 * （設計 §7「候補生成は 1 経路にまとめる」）。
 */
class FolderBranchIndexBuilder
{
    /**
     * `$scopeIndex` は「フォルダID => そのフォルダ自身の台帳定義」で、呼び出し側が権限で絞ったものを渡す。
     *
     * @param  iterable<Folder>  $roots  children リレーションが読み込み済みのルートフォルダ群
     * @param  array<int, array<int, array{name: string, records: int, tags: array<int, string>}>>  $scopeIndex
     * @return array{
     *     terms: array<int, array{t: string, d: array<int, array{n: string, r: int, g: array<int, string>}>}>,
     *     parents: array<int, int|null>
     * }
     */
    public static function build(iterable $roots, array $scopeIndex = []): array
    {
        $index = ['terms' => [], 'parents' => []];

        foreach ($roots as $root) {
            self::walk($root, null, $scopeIndex, $index);
        }

        return $index;
    }

    /**
     * @param  array<int, array<int, array{name: string, records: int, tags: array<int, string>}>>  $scopeIndex
     * @param  array{terms: array<int, array{t: string, d: array<int, array{n: string, r: int, g: array<int, string>}>}>, parents: array<int, int|null>}  $index
     */
    private static function walk(Folder $folder, ?int $parentId, array $scopeIndex, array &$index): void
    {
        // ルートフォルダは components/folder/tree.blade.php で実タイトルを表示せず
        // 常に __('ledger.folder.root')（"Top"）として表示される。索引に実タイトルを
        // 含めると、画面には出ないはずのタイトルが HTML ソースに漏れるため、
        // 表示文言と同じ値を使う（Issue #339）。
        $ownTitle = $folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title;

        $index['terms'][$folder->id] = [
            't' => self::normalizeTerm($ownTitle),
            'd' => self::normalizeDefines($scopeIndex[$folder->id] ?? []),
        ];
        $index['parents'][$folder->id] = $parentId;

        foreach ($folder->children as $child) {
            self::walk($child, (int) $folder->id, $scopeIndex, $index);
        }
    }

    /**
     * 同名の台帳定義は 1 件にまとめ、件数は合算する。
     *
     * 一致判定は名前に対して行われるため、同名の定義が 2 件あると同じ語で 2 回数えられる。
     * 検索カードのファセット（`SearchScopeCandidateService::facetsForDefineIds()`）が
     * 名前で重複排除しているのに合わせる。件数を落とすとレコード件数の合計が実際より
     * 少なくなるため、まとめる側で足す。
     *
     * @param  array<int, array{name: string, records: int, tags: array<int, string>}>  $defines
     * @return array<int, array{n: string, r: int, g: array<int, string>}>
     */
    private static function normalizeDefines(array $defines): array
    {
        $merged = [];

        foreach ($defines as $define) {
            $name = self::normalizeTerm((string) ($define['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            if (! isset($merged[$name])) {
                $merged[$name] = ['n' => $name, 'r' => 0, 'g' => []];
            }

            $merged[$name]['r'] += (int) ($define['records'] ?? 0);

            foreach ($define['tags'] ?? [] as $tag) {
                $tagName = self::normalizeTerm((string) $tag);

                if ($tagName !== '') {
                    $merged[$name]['g'][$tagName] = $tagName;
                }
            }
        }

        foreach ($merged as $name => $define) {
            $merged[$name]['g'] = array_values($define['g']);
        }

        return array_values($merged);
    }

    /**
     * 索引に載せる語の唯一の正規化規則。フォルダ名にも追加語にも同じものを当てる。
     *
     * `folder-tree-filter.js` の `normalize()` が入力側へ同じ規則を当てる
     * （`String.prototype.normalize('NFKC')` + 小文字化 + 空白畳み込み）。
     * 両側で規則が違うと、「営業　日報」（全角空白）や「ﾚﾎﾟｰﾄ」（半角カナ）を
     * 画面表示どおり打った利用者に対して行が黙って消える。
     *
     * ADD-20c では追加語をフォルダ名の側（小文字化のみ）へ揃えて二重規則を消したが、
     * それは揃えただけで半角と全角の揺れは残っていた。本チケットで両側を NFKC へ寄せて解消する。
     */
    private static function normalizeTerm(string $value): string
    {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);

        if ($normalized !== false) {
            $value = $normalized;
        }

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}
