<?php

namespace Tests\Unit\Mcp\Resources;

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Mcp\Resources\LedgerAttachmentResource;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Ledger\LedgerAttachmentResourceService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class LedgerAttachmentResourceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private LedgerAttachmentResource $resource;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user, ['mcp:*']);
        Auth::setUser($this->user);

        $this->resource = new LedgerAttachmentResource(
            app(LedgerAttachmentResourceService::class)
        );
    }

    #[Test]
    public function it_returns_attachment_envelope_for_the_current_tenant(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [
                1 => [
                    'hash-123' => [
                        'name' => 'invoice.json',
                        'mime' => 'application/json',
                        'size' => 4096,
                        'source' => 'vlm',
                        'meta' => [
                            'content' => '{"invoice":"INV-001"}',
                        ],
                        'pages' => [
                            ['page_index' => 1],
                        ],
                        'text_blocks' => [],
                        'key_value_pairs' => [
                            ['key' => 'invoice', 'value' => 'INV-001'],
                        ],
                    ],
                ],
            ],
        ]);

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'invoice.json',
            'hashedbasename' => 'hash-123',
            'column_id' => 1,
            'mime' => 'application/json',
            'original_mime_type' => 'application/json',
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => '# invoice INV-001',
            'vlm_structured_data' => [
                'pages' => [
                    ['page_index' => 1],
                ],
                'text_blocks' => [],
                'key_value_pairs' => [
                    ['key' => 'invoice', 'value' => 'INV-001'],
                ],
            ],
            'finalized_source' => 'vlm',
        ]);
        $this->grantRole(['view_ledgers'], $ledger);

        $response = $this->resource->handle(new Request([
            'tenant' => $tenantId,
            'ledger' => $ledger->id,
            'attachment' => $attachment->id,
        ]));

        $this->assertFalse($response->isError());
        $payload = json_decode($response->content()->__toString(), true);

        $this->assertSame('ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}', $payload['resource_template']);
        $this->assertSame("ledgerleap://ledger/{$tenantId}/{$ledger->id}/attachments/{$attachment->id}", $payload['resource_uri']);
        $this->assertSame('mcp_resource', $payload['access_guide']['resource_type']);
        $this->assertSame('resources/read', $payload['access_guide']['read_via']);
        $this->assertSame($payload['resource_uri'], $payload['access_guide']['uri']);
        $this->assertStringContainsString('MCP resource URI', $payload['access_guide']['instructions'][0]);
        $this->assertStringContainsString('resources/read', $payload['access_guide']['instructions'][1]);
        $this->assertStringContainsString('resources/read(uri="ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}")', $payload['access_guide']['instructions'][1]);
        $this->assertStringContainsString('MCP トークン', $payload['access_guide']['instructions'][2]);
        $this->assertStringContainsString('routes.download', $payload['access_guide']['instructions'][5]);
        $this->assertStringContainsString('認証済みセッション前提', $payload['access_guide']['instructions'][6]);
        $this->assertStringContainsString('ログイン HTML', $payload['access_guide']['instructions'][6]);
        $this->assertSame(7, count($payload['access_guide']['instructions']));
        $this->assertSame($attachment->id, $payload['attachment_id']);
        $this->assertSame('invoice.json', $payload['filename']);
        $this->assertSame('primary', $payload['role']);
        $this->assertSame(1, $payload['order']);
        $this->assertSame('vlm', $payload['source']);
        $this->assertSame('application/json', $payload['mime_type']);
        $this->assertSame(['text', 'markdown', 'structured', 'json'], $payload['available_formats']);
        $this->assertSame('text', $payload['delivery_mode']);
        $this->assertSame('# invoice INV-001', $payload['payloads']['text']['text']);
        $this->assertTrue($payload['payloads']['structured']['available']);
        $this->assertSame([['page_index' => 1]], $payload['payloads']['structured']['pages']);
        $this->assertFalse($payload['payloads']['visual']['available']);
        $this->assertTrue($payload['routes']['download']['available']);
        $this->assertTrue($payload['routes']['inspector']['available']);
    }

    #[Test]
    public function it_rejects_tenant_mismatch_for_attachment_resources(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'invoice.json',
            'hashedbasename' => 'hash-123',
            'column_id' => 1,
            'mime' => 'application/json',
            'original_mime_type' => 'application/json',
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        $otherTenant = Tenant::factory()->create();
        tenancy()->initialize($otherTenant);

        $response = $this->resource->handle(new Request([
            'tenant' => $tenantId,
            'ledger' => $ledger->id,
            'attachment' => $attachment->id,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('tenant mismatch', $response->content());
        $this->assertStringContainsString((string) $otherTenant->id, $response->content());
    }

    #[Test]
    public function it_rejects_attachments_in_a_folder_the_user_cannot_read(): void
    {
        [$ledger, $attachment] = $this->createLedgerWithAttachment();

        $response = $this->handle($ledger, $attachment);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('not readable', $response->content());
        $this->assertStringNotContainsString('INV-001', $response->content());
    }

    #[Test]
    public function it_does_not_treat_the_audit_permission_as_attachment_read_access(): void
    {
        [$ledger, $attachment] = $this->createLedgerWithAttachment();
        $this->grantRole(['view_activity_logs']);

        $response = $this->handle($ledger, $attachment);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('not readable', $response->content());
    }

    #[Test]
    public function it_fails_closed_when_tenancy_is_not_initialized(): void
    {
        [$ledger, $attachment] = $this->createLedgerWithAttachment();
        tenancy()->end();

        $response = $this->handle($ledger, $attachment);

        // 入口（AuthenticatedMcpTool）が先にテナントを固定しようとし、MCP_TENANT が無いので落ちる。
        // リソース側の未初期化ガードは、入口を通らない呼び出しへの備えである。
        $this->assertTrue($response->isError());
        $this->assertStringContainsString('Tenant initialization failed', (string) $response->content());
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_rejects_unauthenticated_attachment_resource_requests(): void
    {
        Auth::shouldReceive('user')->andReturn(null);
        putenv('MCP_AUTH_TOKEN=');

        $response = $this->resource->handle(new Request([
            'tenant' => 'tenant-a',
            'ledger' => 1,
            'attachment' => 1,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('MCP_AUTH_TOKEN environment variable is not set', $response->content());
    }

    /**
     * @return array{0: Ledger, 1: AttachedFile}
     */
    private function createLedgerWithAttachment(): array
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'invoice.json',
            'hashedbasename' => 'hash-123',
            'column_id' => 1,
            'mime' => 'application/json',
            'original_mime_type' => 'application/json',
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => '# invoice INV-001',
            'finalized_source' => 'vlm',
        ]);

        return [$ledger, $attachment];
    }

    private function handle(Ledger $ledger, AttachedFile $attachment): Response
    {
        return $this->resource->handle(new Request([
            'tenant' => (string) $ledger->tenant_id,
            'ledger' => $ledger->id,
            'attachment' => $attachment->id,
        ]));
    }

    /**
     * 利用者へ権限を持つロールを付け、台帳のフォルダに READ を与える。
     *
     * @param  list<string>  $permissions  ロールに付ける権限名
     * @param  Ledger|null  $readableLedger  READ を与える台帳。null ならフォルダ権限を与えない
     */
    private function grantRole(array $permissions, ?Ledger $readableLedger = null): void
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate('attachment-resource-test-role', 'web')->givePermissionTo($permissions);
        $this->user->assignRole($role);

        if ($readableLedger !== null) {
            DB::table('role_folder_permissions')->insertOrIgnore([
                'role_id' => $role->id,
                'folder_id' => $readableLedger->define->folder_id,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $this->user->id,
            ]);
        }

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($this->user);
    }
}
