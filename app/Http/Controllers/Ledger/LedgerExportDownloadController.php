<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Services\Ledger\LedgerExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LedgerExportDownloadController extends Controller
{
    public function __construct(
        private readonly LedgerExportService $exportService,
    ) {}

    /**
     * CSVエクスポートファイルをダウンロードする
     *
     * 認可とファイル名の検証は {@see LedgerExportService::download()} に集約している。
     * 読めない定義は 403、その定義のものでないファイル名と存在しないファイルは 404 になる。
     */
    public function __invoke(Request $request, int $ledgerDefineId, string $filename): StreamedResponse
    {
        return $this->exportService->download($request->user(), $ledgerDefineId, $filename);
    }
}
