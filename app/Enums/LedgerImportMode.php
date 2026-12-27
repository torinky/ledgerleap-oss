<?php

namespace App\Enums;

use App\Imports\LedgerImport;

/**
 * ledger_imports.mode の値（#498 §2.10）。
 *
 * 画面・取り込み処理は今のとおり LedgerImport::MODE_* の整数を使う。
 * この enum は ledger_imports 表への保存・表示だけに使い、fromLegacyMode() で相互に変換する。
 */
enum LedgerImportMode: string
{
    case OVERWRITE = 'overwrite';
    case CREATE = 'create';
    case REPLACE = 'replace';

    public static function fromLegacyMode(int $mode): self
    {
        return match ($mode) {
            LedgerImport::MODE_INSERT => self::CREATE,
            LedgerImport::MODE_DESTOROY => self::REPLACE,
            default => self::OVERWRITE,
        };
    }

    public function toLegacyMode(): int
    {
        return match ($this) {
            self::OVERWRITE => LedgerImport::MODE_UPDATE,
            self::CREATE => LedgerImport::MODE_INSERT,
            self::REPLACE => LedgerImport::MODE_DESTOROY,
        };
    }
}
