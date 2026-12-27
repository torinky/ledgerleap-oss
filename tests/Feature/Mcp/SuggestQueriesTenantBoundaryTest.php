<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\SuggestQueriesTool;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\SearchKeywordService;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Request;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 検索語の候補は、所属するテナントの検索語だけを返す（#480）。
 *
 * 引数の tenant_id は現在のテナントと一致しなければならない。
 * stdio の現在のテナントは、起動時に MCP_TENANT が初期化して決める（#478）。
 */
#[CoversClass(SuggestQueriesTool::class)]
class SuggestQueriesTenantBoundaryTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private User $user;

    private Tenant $ownTenant;

    private Tenant $otherTenant;

    private SearchKeywordService&MockInterface $keywordService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->ownTenant = tenant();
        $this->otherTenant = Tenant::factory()->create();

        $this->user = User::factory()->create();
        $this->grantTenantAccess($this->user, $this->ownTenant);
        Sanctum::actingAs($this->user, ['mcp:*']);
        Auth::setUser($this->user);

        $this->keywordService = Mockery::mock(SearchKeywordService::class);
        $this->app->instance(SearchKeywordService::class, $this->keywordService);
    }

    protected function tearDown(): void
    {
        putenv('MCP_TENANT');
        parent::tearDown();
    }

    #[Test]
    public function it_rejects_another_tenant_id_when_the_tenant_is_initialized(): void
    {
        $this->keywordService->shouldNotReceive('suggestQueries');

        $response = (new SuggestQueriesTool)->handle(new Request([
            'q' => '案件',
            'tenant_id' => (string) $this->otherTenant->id,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('not accessible', (string) $response->content());
    }

    #[Test]
    public function it_rejects_another_tenant_id_when_mcp_tenant_pins_the_tenant(): void
    {
        tenancy()->end();
        putenv('MCP_TENANT='.$this->ownTenant->id);
        $this->keywordService->shouldNotReceive('suggestQueries');

        $response = (new SuggestQueriesTool)->handle(new Request([
            'q' => '案件',
            'tenant_id' => (string) $this->otherTenant->id,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('not accessible', (string) $response->content());
    }

    #[Test]
    public function it_returns_suggestions_for_the_tenant_pinned_by_mcp_tenant(): void
    {
        tenancy()->end();
        putenv('MCP_TENANT='.$this->ownTenant->id);
        $this->keywordService->expects('suggestQueries')
            ->with('案件', (string) $this->ownTenant->id, 10)
            ->andReturn([]);

        $response = (new SuggestQueriesTool)->handle(new Request([
            'q' => '案件',
            'tenant_id' => (string) $this->ownTenant->id,
        ]));

        $this->assertFalse($response->isError());
    }

    #[Test]
    public function it_uses_the_current_tenant_when_tenant_id_is_omitted(): void
    {
        $this->keywordService->expects('suggestQueries')
            ->with('案件', (string) $this->ownTenant->id, 10)
            ->andReturn([]);

        $response = (new SuggestQueriesTool)->handle(new Request([
            'q' => '案件',
        ]));

        $this->assertFalse($response->isError());
    }
}
