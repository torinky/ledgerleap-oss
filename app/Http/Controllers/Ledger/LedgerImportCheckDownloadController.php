<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Services\Ledger\LedgerImportCheckCsv;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 「確認結果の CSV」を渡す（#633）。本人、期限、権限の判定は {@see LedgerImportCheckCsv::download()} に集約する。
 */
class LedgerImportCheckDownloadController extends Controller
{
    /**
     * 権限が無ければ 403、期限切れ、捨てた確認、ほかの人の確認は 404 になる。
     */
    public function __invoke(Request $request, LedgerImportCheckCsv $checkCsv, int $ledgerDefineId, string $checkId): StreamedResponse
    {
        return $checkCsv->download($request->user(), $ledgerDefineId, $checkId);
    }
}
