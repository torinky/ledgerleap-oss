<?php

namespace App\Jobs\Embedding;

use App\Enums\EmbeddingPurpose;
use App\Models\SearchQuery;
use App\Services\EmbeddingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ComputeQueryEmbedding implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public int $searchQueryId,
    ) {}

    public function handle(EmbeddingService $embeddingService): void
    {
        $query = SearchQuery::find($this->searchQueryId);

        if (! $query) {
            return;
        }

        $logChannel = config('rag.log_channel', 'stack');

        try {
            $vector = $embeddingService->embed($query->query_text, EmbeddingPurpose::SearchQuery);

            $query->update([
                'embedding' => serialize($vector),
            ]);

            Log::channel($logChannel)->info('Query embedding computed', [
                'query_id' => $query->id,
                'query_text' => $query->query_text,
            ]);
        } catch (\Exception $e) {
            Log::channel($logChannel)->warning('Query embedding failed', [
                'query_id' => $query->id,
                'query_text' => $query->query_text,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
