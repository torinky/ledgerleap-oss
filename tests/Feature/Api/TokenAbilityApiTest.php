<?php

namespace Tests\Feature\Api;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * REST の口は、API キーの能力で読みと書きを分ける（#654）。
 *
 * ドメイン形式とパス形式は同じ routes/api-content.php を読む。片方だけ外れないよう、両方で確かめる。
 */
class TokenAbilityApiTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private const REFUSED = 'This API token is not allowed to perform this request.';

    private User $user;

    private Ledger $ledger;

    /** @var array<int, string> */
    private array $bases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Queue::fake();
        config(['tenancy.central_domains' => ['127.0.0.1']]);

        /** @var Tenant $tenant */
        $tenant = tenant();
        $tenant->domains()->firstOrCreate(['domain' => 'token-ability.localhost']);
        $this->bases = [
            'http://token-ability.localhost/api/v1',
            "http://127.0.0.1/{$tenant->id}/api/v1",
        ];

        $this->user = User::factory()->create();
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        $folder = $this->grantTenantAccess($this->user, $tenant);
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'tenant_id' => $tenant->id]);
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $tenant->id,
            'content' => ['test'],
            'content_attached' => [],
        ]);
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: bool, 2: bool, 3: bool}>
     */
    public static function abilities(): array
    {
        // 能力 => [読める, 書ける, outside-spaces を読める]
        return [
            'read only' => [['read:*'], true, false, true],
            'mcp' => [['mcp:*'], false, false, true],
            'all' => [['*'], true, true, true],
            'etl' => [['etl:*'], false, false, false],
        ];
    }

    /**
     * @param  array<int, string>  $abilities
     */
    #[Test]
    #[DataProvider('abilities')]
    public function rest_routes_follow_the_token_ability(array $abilities, bool $reads, bool $writes, bool $outside): void
    {
        $token = $this->user->createToken('key', $abilities)->plainTextToken;

        foreach ($this->bases as $base) {
            $this->assertAbility($reads, $token, 'GET', "{$base}/search?q=test");
            $this->assertAbility($reads, $token, 'POST', "{$base}/search");
            $this->assertAbility($reads, $token, 'GET', "{$base}/ledger-defines");
            $this->assertAbility($reads, $token, 'GET', "{$base}/ledgers");
            $this->assertAbility($reads, $token, 'GET', "{$base}/ledgers/{$this->ledger->id}");
            $this->assertAbility($writes, $token, 'POST', "{$base}/ledgers");
            $this->assertAbility($writes, $token, 'PATCH', "{$base}/ledgers/{$this->ledger->id}");
        }

        $this->assertAbility($outside, $token, 'GET', 'http://127.0.0.1/api/v1/outside-spaces?q=test');
        $this->assertAbility(true, $token, 'GET', 'http://127.0.0.1/api/v1/tenants');
    }

    #[Test]
    public function a_session_user_is_not_limited_by_token_abilities(): void
    {
        $this->actingAs($this->user);

        $this->assertAbility(true, null, 'GET', "{$this->bases[0]}/ledgers");
        $this->assertAbility(true, null, 'POST', "{$this->bases[0]}/ledgers");
    }

    /**
     * 能力で拒まれたかどうかだけを見る。通ったあとの入力やフォルダの権限の検査は、ほかの試験が見る。
     */
    private function assertAbility(bool $allowed, ?string $token, string $method, string $url): void
    {
        tenancy()->end();
        if ($token !== null) {
            auth()->forgetGuards();
            $this->withToken($token);
        }

        $response = $this->json($method, $url);
        $message = (string) $response->json('message');

        if (! $allowed) {
            $response->assertForbidden();
            $this->assertStringContainsString(self::REFUSED, $message, "{$method} {$url}");

            return;
        }

        $this->assertStringNotContainsString(self::REFUSED, $message, "{$method} {$url}");
        $this->assertContains($response->status(), $method === 'GET' ? [200] : [200, 403, 422], "{$method} {$url}");
    }
}
