<?php

namespace Tests\Traits;

use App\Services\EmbeddingService;

/**
 * Embedding サービスが使えない状態を、待たずに再現する。
 *
 * 検索語を入れると、検索候補の取得が SearchKeywordService から EmbeddingService::embed() を呼ぶ。
 * embed() はサービスが生きるまで最大 60 秒待つ（waitUntilReady）。CI にはこのサービスが無く、
 * RagSearchService だけをモックしてもこの経路が残って、1 件で 61〜125 秒かかっていた。
 * 本番の呼び出し側は例外を受けて候補を空にするので、ここでも例外を投げて同じ結果にする。
 */
trait FakesUnavailableEmbeddingService
{
    protected function fakeUnavailableEmbeddingService(): void
    {
        $this->mock(EmbeddingService::class)
            ->shouldIgnoreMissing()
            ->shouldReceive('embed')
            ->andThrow(new \RuntimeException('embedding service is not available in tests'));
    }
}
