<?php

namespace App\Enums;

/**
 * ledger_imports.status の値（#498 §2.7、§2.8）。
 */
enum LedgerImportStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';

    public function isInProgress(): bool
    {
        return $this === self::QUEUED || $this === self::RUNNING;
    }
}
