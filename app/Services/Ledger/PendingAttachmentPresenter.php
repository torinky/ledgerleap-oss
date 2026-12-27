<?php

namespace App\Services\Ledger;

use App\Models\LedgerImportAttachment;

/**
 * 添付待ち（`LedgerImportAttachment`）を、`attachment-list` コンポーネントが描く
 * 「不活性の添付」の配列形へ変換する（#498 スプリント 4b）。
 *
 * `ColumnHtmlService::prepareFilesData()` と `RecordsTableRow::buildFiles()` の
 * どちらからも同じ形を作れるよう、変換ロジックをここへ一本化する。
 */
class PendingAttachmentPresenter
{
    /**
     * @return array{
     *     id: null,
     *     column_id: int,
     *     filename: string,
     *     pending: true,
     *     pending_status: string,
     *     ledger_import_id: int,
     *     ledger_import_attachment_id: int,
     *     is_hit: false,
     * }
     */
    public static function toFileArray(LedgerImportAttachment $pending): array
    {
        return [
            'id' => null,
            'column_id' => $pending->column_id,
            'filename' => $pending->filename,
            'pending' => true,
            'pending_status' => $pending->status->value ?? 'pending',
            'ledger_import_id' => $pending->ledger_import_id,
            'ledger_import_attachment_id' => $pending->id,
            'is_hit' => false,
        ];
    }
}
