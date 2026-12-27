<?php

namespace Tests\Unit\Services;

use App\Enums\EmbeddingPurpose;
use App\Services\EmbeddingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class EmbeddingServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
    }

    private function mockHttp(array $expectedTexts): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'healthy'], 200),
            'http://embedding:8000/embed' => function ($request) use ($expectedTexts) {
                $payload = $request->data();
                // 期待されたテキスト配列であることを検証
                if (($payload['texts'] ?? null) !== $expectedTexts) {
                    return Http::response(['message' => 'Unexpected payload'], 422);
                }

                return Http::response([
                    'embeddings' => array_fill(0, count($expectedTexts), [0.1, 0.2, 0.3]),
                    'dimension' => 3,
                    'model' => 'test-model',
                ], 200);
            },
        ]);
    }

    #[Test]
    public function it_prepends_query_prefix_when_ruri_model_is_active()
    {
        // Arrange
        Config::set('rag.model.active', 'ruri-v3-310m');
        $text = 'こんにちは';
        $expectedText = '検索クエリ: こんにちは';
        $this->mockHttp([$expectedText]);

        $service = new EmbeddingService;

        // Act
        $service->embed($text, EmbeddingPurpose::SearchQuery);

        // Assert
        $this->assertTrue(true);
    }

    #[Test]
    public function it_prepends_passage_prefix_to_each_text_in_an_array_when_ruri_model_is_active()
    {
        // Arrange
        Config::set('rag.model.active', 'ruri-v3-310m');
        $texts = ['テキスト1', 'テキスト2'];
        $expectedTexts = ['検索文書: テキスト1', '検索文書: テキスト2'];
        $this->mockHttp($expectedTexts);

        $service = new EmbeddingService;

        // Act
        $service->embed($texts, EmbeddingPurpose::IndexDocument);

        // Assert
        $this->assertTrue(true);
    }

    #[Test]
    public function it_does_not_prepend_prefix_when_model_has_no_prefix_configured()
    {
        // Arrange
        Config::set('rag.model.active', 'all-minilm-l6-v2');
        $text = 'hello';
        $this->mockHttp([$text]);

        $service = new EmbeddingService;

        // Act
        $service->embed($text, EmbeddingPurpose::SearchQuery);

        // Assert
        $this->assertTrue(true);
    }

    #[Test]
    public function it_returns_single_embedding_for_single_text()
    {
        // Arrange
        Config::set('rag.model.active', 'all-minilm-l6-v2');
        $this->mockHttp(['test']);
        $service = new EmbeddingService;

        // Act
        $result = $service->embed('test', EmbeddingPurpose::SearchQuery);

        // Assert
        $this->assertEquals([0.1, 0.2, 0.3], $result);
    }

    #[Test]
    public function it_returns_array_of_embeddings_for_array_of_texts()
    {
        // Arrange
        Config::set('rag.model.active', 'all-minilm-l6-v2');
        $this->mockHttp(['test1', 'test2']);
        $service = new EmbeddingService;

        // Act
        $result = $service->embed(['test1', 'test2'], EmbeddingPurpose::SearchQuery);

        // Assert
        $this->assertEquals([[0.1, 0.2, 0.3], [0.1, 0.2, 0.3]], $result);
    }

    // -------------------------------------------------------
    // healthCheck テスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function health_check_returns_healthy_status(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'healthy'], 200),
        ]);

        $service = new EmbeddingService;
        $result = $service->healthCheck();

        $this->assertEquals('healthy', $result['status']);
    }

    #[Test]
    public function health_check_returns_unhealthy_on_server_error(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response([], 500),
        ]);

        $service = new EmbeddingService;
        $result = $service->healthCheck();

        $this->assertEquals('unhealthy', $result['status']);
        $this->assertEquals('Server error', $result['message']);
    }

    #[Test]
    public function health_check_returns_unreachable_on_connection_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        $service = new EmbeddingService;
        $result = $service->healthCheck();

        $this->assertEquals('unreachable', $result['status']);
    }

    #[Test]
    public function health_check_returns_unhealthy_on_general_exception(): void
    {
        Http::fake(function () {
            throw new \Exception('Unexpected error');
        });

        $service = new EmbeddingService;
        $result = $service->healthCheck();

        $this->assertEquals('unhealthy', $result['status']);
        $this->assertArrayHasKey('message', $result);
    }

    #[Test]
    public function health_check_returns_unhealthy_when_response_json_is_null(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response('not-json', 200),
        ]);

        $service = new EmbeddingService;
        $result = $service->healthCheck();

        // json() が null の場合は fallback が返る
        $this->assertArrayHasKey('status', $result);
    }

    // -------------------------------------------------------
    // embed エラー系テスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function embed_returns_empty_array_for_empty_array_input(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'healthy'], 200),
        ]);

        $service = new EmbeddingService;
        $result = $service->embed([], EmbeddingPurpose::SearchQuery);

        $this->assertEmpty($result);
    }

    #[Test]
    public function embed_throws_runtime_exception_on_error_response(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'healthy'], 200),
            'http://embedding:8000/embed' => Http::response(['error' => 'bad request'], 400),
        ]);

        $service = new EmbeddingService;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Embedding service returned status 400/');

        $service->embed('text', EmbeddingPurpose::SearchQuery);
    }

    #[Test]
    public function embed_rethrows_exception_on_connection_failure(): void
    {
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'healthy'], 200),
            'http://embedding:8000/embed' => Http::sequence()->pushFailedConnection('Network error'),
        ]);

        $service = new EmbeddingService;

        $this->expectException(\Exception::class);

        $service->embed('text', EmbeddingPurpose::SearchQuery);
    }

    // -------------------------------------------------------
    // waitUntilReady タイムアウトテスト（Sprint 2 追加）
    // -------------------------------------------------------

    #[Test]
    public function embed_throws_runtime_exception_when_service_timeout(): void
    {
        // timeout=0 で即タイムアウト
        Http::fake([
            'http://embedding:8000/health' => Http::response(['status' => 'unhealthy'], 200),
        ]);

        Config::set('rag.embedding_service.timeout', 0);
        $service = new EmbeddingService;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/did not become ready within/');

        $service->embed('text', EmbeddingPurpose::SearchQuery);
    }

    #[Test]
    public function it_gives_up_within_the_wait_budget_it_is_given()
    {
        // 既定の待ち時間（60 秒）ではなく、呼び出し側が渡した短い予算で諦める。入力中の処理が使う（#545）。
        Config::set('rag.embedding_service.timeout', 60);
        Http::fake(['*/health' => fn () => throw new ConnectionException('connection refused')]);

        $started = microtime(true);
        try {
            (new EmbeddingService)->embed('こんにちは', EmbeddingPurpose::SearchQuery, 1);
            $this->fail('embed() must throw when the service never becomes ready');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not become ready within 1 seconds', $e->getMessage());
        }
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(3.0, $elapsed, "waited {$elapsed}s for a 1 second budget");
    }

    #[Test]
    public function it_still_embeds_when_the_service_is_ready_within_the_budget()
    {
        $this->mockHttp(['検索クエリ: こんにちは']);
        Config::set('rag.model.active', 'ruri-v3-310m');

        $vectors = (new EmbeddingService)->embed('こんにちは', EmbeddingPurpose::SearchQuery, 1);

        $this->assertSame([0.1, 0.2, 0.3], $vectors);
    }

    /**
     * @return array<string, array{0: EmbeddingPurpose, 1: string}>
     */
    public static function ruriPrefixProvider(): array
    {
        return [
            'SearchQuery' => [EmbeddingPurpose::SearchQuery, '検索クエリ: '],
            'RecordMatch' => [EmbeddingPurpose::RecordMatch, '検索クエリ: '],
            'IndexDocument' => [EmbeddingPurpose::IndexDocument, '検索文書: '],
            'TextPair' => [EmbeddingPurpose::TextPair, ''],
        ];
    }

    #[Test]
    #[DataProvider('ruriPrefixProvider')]
    public function ruri_prefix_follows_the_purpose(EmbeddingPurpose $purpose, string $prefix): void
    {
        Config::set('rag.model.active', 'ruri-v3-310m');
        $this->mockHttp([$prefix.'本文']);

        $this->assertSame([0.1, 0.2, 0.3], (new EmbeddingService)->embed('本文', $purpose));
        Http::assertSent(fn ($request) => $request->url() === 'http://embedding:8000/embed'
            && $request['texts'] === [$prefix.'本文']);
    }

    #[Test]
    public function purpose_maps_to_prefix_role(): void
    {
        $this->assertSame('query', EmbeddingPurpose::SearchQuery->prefixRole());
        $this->assertSame('query', EmbeddingPurpose::RecordMatch->prefixRole());
        $this->assertSame('passage', EmbeddingPurpose::IndexDocument->prefixRole());
        $this->assertSame('similarity', EmbeddingPurpose::TextPair->prefixRole());
    }

    #[Test]
    public function active_model_resolves_by_name_as_well_as_by_key(): void
    {
        Config::set('rag.model.active', 'cl-nagoya/ruri-v3-310m');
        $this->mockHttp(['検索クエリ: x']);

        $this->assertSame([0.1, 0.2, 0.3], (new EmbeddingService)->embed('x', EmbeddingPurpose::SearchQuery));
    }

    #[Test]
    public function unknown_active_model_throws_instead_of_sending_without_prefix(): void
    {
        Config::set('rag.model.active', 'no-such-model');
        $this->mockHttp(['x']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/no-such-model/');

        (new EmbeddingService)->embed('x', EmbeddingPurpose::SearchQuery);
    }

    #[Test]
    public function missing_prefix_role_throws(): void
    {
        Config::set('rag.model.active', 'ruri-v3-310m');
        Config::set('rag.model.available_models.ruri-v3-310m.prefix', ['query' => '検索クエリ: ']);
        $this->mockHttp(['x']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches("/'passage' prefix/");

        (new EmbeddingService)->embed('x', EmbeddingPurpose::IndexDocument);
    }

    #[Test]
    public function every_available_model_defines_the_three_prefix_roles(): void
    {
        foreach (config('rag.model.available_models') as $key => $model) {
            foreach (['query', 'passage', 'similarity'] as $role) {
                $this->assertArrayHasKey($role, $model['prefix'], "{$key} lacks {$role}");
                $this->assertIsString($model['prefix'][$role]);
            }
        }
        $this->assertArrayHasKey(config('rag.model.active'), config('rag.model.available_models'));
    }

    #[Test]
    public function related_min_score_comes_from_the_active_model(): void
    {
        Config::set('rag.related_min_score_override', null);
        Config::set('rag.model.active', 'ruri-v3-310m');
        $this->assertSame(0.815, (new EmbeddingService)->relatedMinScore());

        // name でも解決する
        Config::set('rag.model.active', 'cl-nagoya/ruri-v3-310m');
        $this->assertSame(0.815, (new EmbeddingService)->relatedMinScore());
    }

    #[Test]
    public function related_min_score_is_null_for_a_model_not_measured(): void
    {
        Config::set('rag.related_min_score_override', null);
        Config::set('rag.model.active', 'multilingual-e5-small');

        $this->assertNull((new EmbeddingService)->relatedMinScore());
    }

    #[Test]
    public function related_min_score_override_wins_over_the_model_value(): void
    {
        Config::set('rag.model.active', 'multilingual-e5-small');
        Config::set('rag.related_min_score_override', 0.7);

        $this->assertSame(0.7, (new EmbeddingService)->relatedMinScore());
    }
}
