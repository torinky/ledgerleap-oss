<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\GetFoldersTool;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Sanctum\NewAccessToken;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * stdio の MCP は、HTTP と同じくキーの期限を見て、最後に使った日時を残す（#655）。
 */
class StdioTokenExpiryTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Carbon::setTestNow('2026-12-26 09:00:00');
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN');
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function an_expired_token_is_refused_and_leaves_no_trace_of_use(): void
    {
        $token = $this->issue(now()->subMinute());

        $this->assertExpired($this->callTool());
        $this->assertNull($token->accessToken->fresh()->last_used_at);
    }

    #[Test]
    public function the_global_expiration_setting_applies_as_it_does_over_http(): void
    {
        config(['sanctum.expiration' => 60]);
        $this->issue();
        $this->assertFalse($this->callTool()->isError());

        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertExpired($this->callTool());
    }

    #[Test]
    public function each_call_moves_last_used_at_and_checks_the_expiry_again(): void
    {
        $token = $this->issue(now()->addHour());

        $this->assertFalse($this->callTool()->isError());
        $this->assertEquals(now(), $token->accessToken->fresh()->last_used_at);

        Carbon::setTestNow(now()->addMinutes(30));
        $this->assertFalse($this->callTool()->isError());
        $this->assertEquals(now(), $token->accessToken->fresh()->last_used_at);

        // 動いている間に期限が切れたら、次の呼び出しから拒む。
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertExpired($this->callTool());
    }

    #[Test]
    public function a_token_revoked_while_the_server_runs_is_refused(): void
    {
        $token = $this->issue();
        $this->assertFalse($this->callTool()->isError());

        $token->accessToken->delete();

        $response = $this->callTool();
        $this->assertTrue($response->isError());
        $this->assertStringContainsString('invalid or has been revoked', (string) $response->content());
    }

    private function issue(?Carbon $expiresAt = null): NewAccessToken
    {
        $token = User::factory()->create()->createToken('stdio', ['read:*'], $expiresAt);
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);

        return $token;
    }

    private function callTool(): Response
    {
        return app()->call([app(GetFoldersTool::class), 'handle'], ['request' => new Request([])]);
    }

    private function assertExpired(Response $response): void
    {
        $this->assertTrue($response->isError());
        $this->assertStringContainsString('The provided token has expired', (string) $response->content());
    }
}
