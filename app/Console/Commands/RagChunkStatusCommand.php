<?php

namespace App\Console\Commands;

use App\Models\Ledger;
use App\Models\LedgerChunk;
use App\Services\RagSearchService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RagChunkStatusCommand extends Command
{
    protected $signature = 'rag:chunk-status';

    protected $description = 'Show the status of ledger chunking for RAG.';

    public function handle(RagSearchService $ragSearchService)
    {
        $this->info('Checking RAG Chunking Status...');

        $this->reportVectorSearchReadiness($ragSearchService);

        $totalLedgers = Ledger::count();

        if ($totalLedgers === 0) {
            $this->info('No ledgers found in the database.');

            return 0;
        }

        $chunkedLedgers = Ledger::whereIn(
            'id',
            LedgerChunk::query()->select('ledger_id')->distinct()
        )->count();
        $pendingLedgers = $totalLedgers - $chunkedLedgers;

        $this->table(
            ['Metric', 'Count', 'Percentage'],
            [
                ['Total Ledgers', $totalLedgers, '100%'],
                ['Chunked Ledgers', $chunkedLedgers,
                    round($chunkedLedgers / $totalLedgers * 100, 1).'%'],
                ['Pending Ledgers', $pendingLedgers,
                    round($pendingLedgers / $totalLedgers * 100, 1).'%'],
            ]
        );

        $totalChunks = DB::table('ledger_chunks')->count();
        $this->info("\nTotal chunks created: {$totalChunks}");

        return 0;
    }

    /**
     * ベクトル検索の土台（Mroonga の UDF mroonga_command）が使えるかを出す（#616）。
     *
     * 索引ができていても UDF が無ければ意味検索は 0 件になる。件数だけを見て安心しないように、
     * 検索の可否を先に出す。
     */
    private function reportVectorSearchReadiness(RagSearchService $ragSearchService): void
    {
        if (! config('rag.enabled', false)) {
            $this->line('Vector search: RAG is disabled (rag.enabled=false).');

            return;
        }

        if ($ragSearchService->vectorSearchReady()) {
            $this->info('Vector search: ready (mroonga_command is registered).');

            return;
        }

        $this->warn('Vector search: unavailable. mroonga_command is not registered on this MySQL server, so semantic search returns no results even when chunks exist.');
        $this->line("  Fix: CREATE FUNCTION mroonga_command RETURNS STRING SONAME 'ha_mroonga.so';");
    }
}
