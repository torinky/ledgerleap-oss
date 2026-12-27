<?php

namespace App\Enums;

/**
 * ledger_diffs.change_source の値（#498 §2.3）。
 *
 * 版がどの経路で作られたかを表す。画面での編集は EDIT、それ以外は CSV 取り込みである。
 * 履歴タブ（LedgerHistoryManager、スプリント 3）はこの値で表示文言を切り替える。
 */
enum LedgerDiffChangeSource: string
{
    case EDIT = 'edit';
    case IMPORT_CREATE = 'import_create';
    case IMPORT_REVIVE = 'import_revive';
    case IMPORT_UPDATE = 'import_update';
    case IMPORT_FILL_APPROVED = 'import_fill_approved';
    case IMPORT_CHANGE_APPROVED = 'import_change_approved';
    case IMPORT_ATTACH = 'import_attach';

    /**
     * 履歴タブに出す表示文言のキー（計画書 §2.3 の表）。
     *
     * 'ledger.import' はトップレベルの文字列キー（lang/ja/ledger/ui.php の import => 'インポート'）
     * と衝突するため、'import.change_source.*' ではなく 'import_change_source.*' を使う。
     * lang/ja/ledger.php は各モジュールを array_merge するだけで、同名キーは配列同士でも
     * 深いマージをせず後勝ちで上書きされる（#498 §3 で判明）。
     */
    public function labelKey(): string
    {
        return match ($this) {
            self::EDIT => 'ledger.import_change_source.edit',
            self::IMPORT_CREATE => 'ledger.import_change_source.import_create',
            self::IMPORT_REVIVE => 'ledger.import_change_source.import_revive',
            self::IMPORT_UPDATE => 'ledger.import_change_source.import_update',
            self::IMPORT_FILL_APPROVED => 'ledger.import_change_source.import_fill_approved',
            self::IMPORT_CHANGE_APPROVED => 'ledger.import_change_source.import_change_approved',
            self::IMPORT_ATTACH => 'ledger.import_change_source.import_attach',
        };
    }

    public function isImport(): bool
    {
        return $this !== self::EDIT;
    }
}
