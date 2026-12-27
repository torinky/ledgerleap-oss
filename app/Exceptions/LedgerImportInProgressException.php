<?php

namespace App\Exceptions;

/**
 * CSV 取り込みの実行中で、MCP と REST からの更新を断るときに投げる（#501 §2.8）。
 *
 * 人は確認を経て越えられるが、AI は確認の画面を経られない。理由と取り込みの番号を返して断る。
 */
class LedgerImportInProgressException extends \Exception
{
    public function __construct(public readonly int $ledgerImportId)
    {
        parent::__construct("A CSV import (#{$ledgerImportId}) is in progress for this ledger definition.");
    }
}
