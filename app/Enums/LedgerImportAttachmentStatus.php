<?php

namespace App\Enums;

/**
 * ledger_import_attachments.status の値（#498 §2.9、§2.10）。
 */
enum LedgerImportAttachmentStatus: string
{
    case PENDING = 'pending';
    case ATTACHED = 'attached';
    case MISSING = 'missing';
    case DUPLICATE = 'duplicate';

    /**
     * 編集画面でレコードを編集できる利用者が取り下げた（#498 スプリント 4b）。
     * `ledger-import:attach-files` コマンドの対象から外れる。
     */
    case CANCELLED = 'cancelled';
}
