<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\GetLedgerDetailTool;
use App\Mcp\Tools\SearchLedgersTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * stdio MCP は環境変数 MCP_TENANT で 1 テナントに固定する（ADR 3 決定 5、#478）。
 *
 * stdio はテナントを解決するミドルウェアを持たない。利用者を特定したあとに
 * MCP_TENANT のテナントを初期化し、その外の中身をツールに渡さない。
 * stdio のプロセスは 1 つの認証状態で複数のツール呼び出しを続けるため、
 * 最初の固定が失敗したあとの呼び出しも固定を通ることを確かめる。
 */
class StdioTenantPinTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private User $user;

    private string $token;

    private Tenant $ownTenant;

    private Tenant $otherTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->ownTenant = tenant();
        $this->otherTenant = Tenant::factory()->create();

        $this->user = User::factory()->create();
        // 記録を読むには view_ledgers も要る。フォルダーの権限は各テストで与える
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        $this->token = $this->user->createToken('stdio-tenant-pin', ['mcp:*'])->plainTextToken;
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN');
        putenv('MCP_TENANT');
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function it_fails_when_mcp_tenant_is_not_set(): void
    {
        tenancy()->end();
        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT');

        $response = (new GetLedgerDetailTool(Mockery::mock(LedgerService::class)))
            ->handle(new Request(['ledger_id' => 1]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('MCP_TENANT environment variable is not set', $response->content());
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_fails_when_mcp_tenant_is_empty(): void
    {
        // .env.example をコピーしただけの状態は `MCP_TENANT=` になる。空も未設定と同じ扱いにする。
        tenancy()->end();
        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT=');

        $response = (new GetLedgerDetailTool(Mockery::mock(LedgerService::class)))
            ->handle(new Request(['ledger_id' => 1]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('MCP_TENANT environment variable is not set', $response->content());
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_fails_when_the_user_does_not_belong_to_mcp_tenant(): void
    {
        tenancy()->end();
        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT='.$this->otherTenant->id);

        $response = (new GetLedgerDetailTool(Mockery::mock(LedgerService::class)))
            ->handle(new Request(['ledger_id' => 1]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('does not belong to tenant', $response->content());
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_keeps_failing_on_later_calls_after_the_pin_failed(): void
    {
        // stdio は 1 つの認証状態で呼び出しを続ける。最初の呼び出しで利用者が
        // 設定されるため、2 回目以降は「認証済み」の分岐を通る。
        tenancy()->end();
        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT');

        $tool = new GetLedgerDetailTool(Mockery::mock(LedgerService::class));

        $first = $tool->handle(new Request(['ledger_id' => 1]));
        $second = $tool->handle(new Request(['ledger_id' => 1]));

        $this->assertTrue($first->isError());
        $this->assertTrue($second->isError());
        $this->assertStringContainsString('MCP_TENANT environment variable is not set', $second->content());
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_pins_the_tenant_and_keeps_the_other_tenant_out_of_the_detail(): void
    {
        $ownFolder = $this->grantTenantAccess($this->user, $this->ownTenant);
        $ownLedger = $this->createLedgerFor($this->ownTenant, $ownFolder);
        $otherLedger = $this->createLedgerFor($this->otherTenant);

        tenancy()->end();

        // 固定する前は TenantScope が効かず、他テナントの台帳も見える。
        $this->assertNotNull(Ledger::query()->find($otherLedger->id));

        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT='.$this->ownTenant->id);

        $response = (new GetLedgerDetailTool(Mockery::mock(LedgerService::class)))
            ->handle(new Request(['ledger_id' => $otherLedger->id]));

        $this->assertTrue($response->isError());
        $this->assertSame(trans('ledger.error.ledger_not_found'), (string) $response->content());
        $this->assertTrue(tenancy()->initialized);
        $this->assertSame((string) $this->ownTenant->id, (string) tenant('id'));

        // 固定したあとは、テナントの外の台帳が出ず、中の台帳は出る。
        $this->assertNull(Ledger::query()->find($otherLedger->id));
        $this->assertNotNull(Ledger::query()->find($ownLedger->id));
    }

    #[Test]
    public function it_keeps_the_other_tenant_out_of_the_search(): void
    {
        // 利用者は 2 つのテナントに所属する。固定しなければ片方の中身が見える。
        $ownFolder = $this->grantTenantAccess($this->user, $this->ownTenant);
        $otherFolder = $this->grantTenantAccess($this->user, $this->otherTenant);
        $ownLedger = $this->createLedgerFor($this->ownTenant, $ownFolder, ['shared keyword own']);
        $otherLedger = $this->createLedgerFor($this->otherTenant, $otherFolder, ['shared keyword other']);

        tenancy()->end();
        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT='.$this->ownTenant->id);

        $response = (new SearchLedgersTool(app(LedgerService::class)))
            ->handle(new Request(['q' => 'shared keyword', 'include_content' => true]));

        $this->assertFalse($response->isError());
        $data = json_decode((string) $response->content(), true);
        $ids = array_column($data['ledgers'] ?? [], 'id');

        $this->assertContains($ownLedger->id, $ids);
        $this->assertNotContains($otherLedger->id, $ids);
    }

    #[Test]
    public function it_keeps_the_initialized_tenant_when_mcp_tenant_is_set(): void
    {
        // MCP HTTP はミドルウェアがテナントを初期化する。ここに MCP_TENANT が
        // 残っていても読み直さないため、所属しないテナントを指していても通る。
        $ownFolder = $this->grantTenantAccess($this->user, $this->ownTenant);
        $ownLedger = $this->createLedgerFor($this->ownTenant, $ownFolder);

        putenv('MCP_AUTH_TOKEN='.$this->token);
        putenv('MCP_TENANT='.$this->otherTenant->id);

        $response = (new GetLedgerDetailTool(app(LedgerService::class)))
            ->handle(new Request(['ledger_id' => $ownLedger->id]));

        $this->assertFalse($response->isError());
        $this->assertStringContainsString((string) $ownLedger->id, (string) $response->content());
        $this->assertSame((string) $this->ownTenant->id, (string) tenant('id'));
    }

    /**
     * 指定したテナントの台帳を作る。
     *
     * @param  array<int, string>  $content  台帳の内容
     */
    private function createLedgerFor(Tenant $tenant, ?Folder $folder = null, array $content = ['test keyword']): Ledger
    {
        $folder ??= Folder::factory()->create(['tenant_id' => $tenant->id]);

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $tenant->id,
        ]);

        return Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $tenant->id,
            'content' => $content,
            'content_attached' => [],
        ]);
    }
}
