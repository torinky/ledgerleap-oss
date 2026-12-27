<?php

namespace App\Jobs;

use App\Imports\LedgerImport;
use App\Services\Embedding\LedgerChunkWriter;
use App\Services\Embedding\RuriChunkFormatter;
use App\Services\EmbeddingService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 取り込みで版を作った行の RAG の索引を、まとめて積む（#498 §11.2）。
 *
 * 計画 §2.7 は締めで 100 件ずつ積む形である。行ごとに ProcessLedgerForRagJob を積むと、
 * 1 万行の取り込みで 1 万ジョブが既定キューを埋め、締めのジョブがその後ろで待つ。
 * このジョブが 1 つの窓を受け持ち、中の行を順に処理する。
 *
 * 専用キュー `rag-index`（`redis-long-running` 接続）で動かす。埋め込みは外部サービス待ちで
 * 1 ジョブが長くなりうるため、既定接続の `retry_after=90` では再配送される。
 */
class ProcessLedgerBatchForRagJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * 埋め込みの外部サービスが一瞬落ちたときに備えて 2 回試す。1 で失敗すると、その窓（100 行）が
     * 索引されないまま残り、再取り込みでは §2.8 の「変わらない」に分類されて再索引されない（#498 §11.2）。
     */
    public $tries = 2;

    /**
     * @param  list<int>  $ledgerIds  版を作った行の ID
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly array $ledgerIds,
    ) {
        $this->onConnection('redis-long-running');
        $this->onQueue('rag-index');
    }

    public function handle(EmbeddingService $embeddingService, RuriChunkFormatter $formatter): void
    {
        if (! config('rag.enabled', false) || $this->ledgerIds === []) {
            return;
        }

        // 締めのジョブと同じく、キューのワーカーでは tenancy が未初期化のことがある。
        // Ledger::find がテナントで絞れるよう、明示して初期化する。
        LedgerImport::runInTenant($this->tenantId, function () use ($embeddingService, $formatter): void {
            foreach ($this->ledgerIds as $ledgerId) {
                // 前の取り込みのバッチが同じ版を索引済みなら、埋め込みを繰り返さない（費用が二重にかかる）。
                // 取り込みを続けると、前のバッチが残るうちに次のバッチが同じ行を積む。
                if (LedgerChunkWriter::isBodyIndexed($this->tenantId, (int) $ledgerId)) {
                    continue;
                }

                // 1 行の処理は既存のジョブと同じ規則を使う。ここで呼ぶことでジョブ数を減らす。
                (new ProcessLedgerForRagJob((int) $ledgerId))->handle($embeddingService, $formatter);
            }
        });
    }
}
