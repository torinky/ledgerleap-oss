<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\LedgerLeapServer;
use App\Mcp\Tools\ClaimWorkflowTaskTool;
use App\Mcp\Tools\CreateLedgerTool;
use App\Mcp\Tools\ExecuteApprovalTool;
use App\Mcp\Tools\GetFoldersTool;
use App\Mcp\Tools\UpdateLedgerTool;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * MCP のツールは、API キーの能力で読みと書きを分ける（#654）。
 */
class TokenAbilityMcpTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /** 状態を変えるツール。ここに無いツールは #[IsReadOnly] を付ける。 */
    private const WRITE_TOOLS = [
        CreateLedgerTool::class,
        UpdateLedgerTool::class,
        ExecuteApprovalTool::class,
        ClaimWorkflowTaskTool::class,
    ];

    private const READ_ONLY_REFUSAL = 'The token is read-only and cannot call a tool that changes data';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN');
        parent::tearDown();
    }

    #[Test]
    public function every_registered_tool_is_classified_as_read_or_write(): void
    {
        $tools = (new \ReflectionClass(LedgerLeapServer::class))->getDefaultProperties()['tools'];

        $undeclared = array_filter(
            $tools,
            fn (string $tool): bool => (new \ReflectionClass($tool))->getAttributes(IsReadOnly::class) === [],
        );

        $this->assertEqualsCanonicalizing(self::WRITE_TOOLS, array_values($undeclared));
    }

    #[Test]
    public function a_read_only_token_is_refused_by_every_write_tool(): void
    {
        Sanctum::actingAs($this->user, ['read:*']);

        foreach (self::WRITE_TOOLS as $tool) {
            $response = $this->callTool(app($tool));
            $this->assertTrue($response->isError(), $tool);
            $this->assertStringContainsString(self::READ_ONLY_REFUSAL, (string) $response->content(), $tool);
        }

        $this->assertFalse($this->callTool(app(GetFoldersTool::class))->isError());
    }

    #[Test]
    public function mcp_and_all_tokens_reach_the_write_tools(): void
    {
        foreach (['mcp:*', '*'] as $ability) {
            Sanctum::actingAs($this->user, [$ability]);

            foreach (self::WRITE_TOOLS as $tool) {
                // 引数が無いので入力の誤りで止まる。能力では止まらないことを見る。
                $content = (string) $this->callTool(app($tool))->content();
                $this->assertStringNotContainsString(self::READ_ONLY_REFUSAL, $content, $tool);
                $this->assertStringNotContainsString('MCP access permissions', $content, $tool);
            }
        }
    }

    #[Test]
    public function a_tool_that_declares_nothing_is_treated_as_a_write_tool(): void
    {
        $undeclared = new class
        {
            use AuthenticatedMcpTool;

            public function handle(Request $request): Response
            {
                $user = $this->authenticateOrError();

                return $user instanceof Response ? $user : Response::text('reached');
            }
        };

        Sanctum::actingAs($this->user, ['read:*']);
        $this->assertTrue($this->callTool($undeclared)->isError());

        Sanctum::actingAs($this->user, ['mcp:*']);
        $this->assertFalse($this->callTool($undeclared)->isError());
    }

    #[Test]
    public function stdio_keeps_refusing_writes_after_a_read_succeeded(): void
    {
        // stdio は 1 つの認証状態で呼び出しを続ける。読みが通ったあとも、書きの能力を確かめ直す。
        putenv('MCP_AUTH_TOKEN='.$this->user->createToken('key', ['read:*'])->plainTextToken);

        $this->assertFalse($this->callTool(app(GetFoldersTool::class))->isError());

        $response = $this->callTool(app(CreateLedgerTool::class));
        $this->assertTrue($response->isError());
        $this->assertStringContainsString(self::READ_ONLY_REFUSAL, (string) $response->content());
    }

    private function callTool(object $tool): Response
    {
        return app()->call([$tool, 'handle'], ['request' => new Request([])]);
    }
}
