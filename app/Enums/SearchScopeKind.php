<?php

namespace App\Enums;

/**
 * 検索範囲の種類（ADD-20b / Issue #360）。
 *
 * 台帳レコードの集合に名前を与えるものが 3 種あり、利用者はその名前がどの種類かを
 * 覚えていない前提で扱う（`docs/function/PersonaUseCaseScenario.md` §2.5）。
 * 検索時は区別せずに当て、何に当たったかを結果側の見出しで示す。
 */
enum SearchScopeKind: string
{
    case Folder = 'folder';
    case LedgerDefine = 'ledger_define';
    case Tag = 'tag';

    /**
     * 件数カードのグループ見出しに使う翻訳キー。
     */
    public function labelKey(): string
    {
        return match ($this) {
            self::Folder => 'ledger.search_scope.kind.folder',
            self::LedgerDefine => 'ledger.search_scope.kind.ledger_define',
            self::Tag => 'ledger.search_scope.kind.tag',
        };
    }

    /**
     * 件数バッジの背景の濃さ。大きい括りほど濃くする。
     *
     * タグ ▸ フォルダ ▸ 台帳定義 ▸ レコード の連なりで、シェブロンに加えて濃度でも
     * 大→小を示す。元の実装（フォルダ `/90`、台帳定義 `/60`、レコード `/30`）が
     * 持っていた表現であり、タグを最上位に加えて 4 段へ広げたもの。
     * 終端のレコード件数バッジは `partials/record-count-badge.blade.php` が `/30` を持つ。
     */
    public function badgeTint(): string
    {
        return match ($this) {
            self::Tag => 'bg-info/90',
            self::Folder => 'bg-info/70',
            self::LedgerDefine => 'bg-info/50',
        };
    }

    /**
     * グループ見出しのアイコン（Font Awesome）。既存の件数バッジと同じ字形を使う。
     */
    public function icon(): string
    {
        return match ($this) {
            self::Folder => 'fas fa-folder-open',
            self::LedgerDefine => 'fas fa-book-open',
            self::Tag => 'fas fa-tag',
        };
    }

    /**
     * 件数バッジと候補グループの表示順。大きい括りから小さい括りへ並べる。
     *
     * タグはフォルダをまたいで複数の台帳定義を横断的にグループ化するため
     * （`docs/architecture/tag-design.md`）、階層に沿って閉じるフォルダより広い。
     * フォルダは配下の台帳定義を含み、台帳定義はレコードを含む。
     * この順にシェブロンで繋ぐことで、絞り込みが大→小へ進む連なりとして読める。
     *
     * @return array<int, self>
     */
    public static function ordered(): array
    {
        return [self::Tag, self::Folder, self::LedgerDefine];
    }
}
