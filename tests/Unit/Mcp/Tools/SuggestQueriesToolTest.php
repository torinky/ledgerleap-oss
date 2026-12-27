<?php

namespace Tests\Unit\Mcp\Tools;

use App\Mcp\Tools\SuggestQueriesTool;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\SearchKeywordService;
use Laravel\Mcp\Request;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class SuggestQueriesToolTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private SearchKeywordService $keywordService;

    private SuggestQueriesTool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // MCP の入口は、ツールを動かす前にテナントを初期化する（#478）。
        // このテストはツールの組み立てだけを見るため、固定済みの状態から始める。
        tenancy()->end();
        tenancy()->initialize(Tenant::factory()->create(['id' => 'tenant-1']));

        $this->keywordService = Mockery::mock(SearchKeywordService::class);
        $this->app->instance(SearchKeywordService::class, $this->keywordService);

        $this->tool = new SuggestQueriesTool;

        Sanctum::actingAs(User::factory()->make(), ['mcp:*']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function it_returns_suggestions_for_valid_query(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('部品', 'tenant-1', 10)
            ->andReturn([
                ['query_text' => '部品 交換', 'search_count' => 10, 'match_rate' => 0.5, 'score' => 2.5],
                ['query_text' => '部品 修理', 'search_count' => 5, 'match_rate' => 0.5, 'score' => 1.5],
            ]);

        $response = $this->tool->handle(new Request([
            'q' => '部品',
            'tenant_id' => 'tenant-1',
        ]));

        $this->assertFalse($response->isError());
        $data = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('部品', $data['q']);
        $this->assertSame(10, $data['limit']);
        $this->assertSame(2, $data['count']);
        $this->assertCount(2, $data['suggestions']);
        $this->assertSame('部品 交換', $data['suggestions'][0]['query_text']);
        $this->assertStringContainsString('部品', $data['__summary__']);
    }

    #[Test]
    public function it_returns_error_when_q_is_empty(): void
    {
        $response = $this->tool->handle(new Request([
            'q' => '',
            'tenant_id' => 'tenant-1',
        ]));

        $this->assertTrue($response->isError());
    }

    #[Test]
    public function it_uses_the_current_tenant_when_tenant_id_is_omitted(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('部品', 'tenant-1', 10)
            ->andReturn([]);

        $response = $this->tool->handle(new Request([
            'q' => '部品',
        ]));

        $this->assertFalse($response->isError());
    }

    #[Test]
    public function it_respects_limit_parameter(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('部品', 'tenant-1', 5)
            ->andReturn([]);

        $response = $this->tool->handle(new Request([
            'q' => '部品',
            'tenant_id' => 'tenant-1',
            'limit' => 5,
        ]));

        $this->assertFalse($response->isError());
        $data = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(5, $data['limit']);
    }

    #[Test]
    public function it_clamps_limit_to_maximum_of_50(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('部品', 'tenant-1', 50)
            ->andReturn([]);

        $response = $this->tool->handle(new Request([
            'q' => '部品',
            'tenant_id' => 'tenant-1',
            'limit' => 100,
        ]));

        $this->assertFalse($response->isError());
        $data = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(50, $data['limit']);
    }

    #[Test]
    public function it_returns_empty_summary_when_no_suggestions(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('xyz', 'tenant-1', 10)
            ->andReturn([]);

        $response = $this->tool->handle(new Request([
            'q' => 'xyz',
            'tenant_id' => 'tenant-1',
        ]));

        $this->assertFalse($response->isError());
        $data = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $data['count']);
        $this->assertSame([], $data['suggestions']);
    }
}
