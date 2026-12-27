<?php

namespace Tests\Feature\Mcp;

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Mcp\Resources\LedgerAttachmentBinaryResource;
use App\Mcp\Servers\LedgerLeapServer;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

#[CoversClass(LedgerAttachmentBinaryResource::class)]
#[CoversClass(LedgerLeapServer::class)]
class LedgerAttachmentBinaryResourceTest extends TestCase
{
    use InteractsWithAuthentication;
    use RefreshDatabaseWithTenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user, ['mcp:*']);
        Auth::setUser($this->user);

        Storage::fake('public');
    }

    #[Test]
    public function it_reads_attachment_binary_content_via_resources_read(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachmentPath = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledger->ledger_define_id.'/hash-blob.pdf';
        $binaryContent = "%PDF-1.4\n%LedgerLeap binary attachment test\n";

        Storage::disk('public')->put($attachmentPath, $binaryContent);

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'receipt.pdf',
            'hashedbasename' => 'hash-blob.pdf',
            'column_id' => 1,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => $attachmentPath,
            'status' => AttachedFileStatus::COMPLETED,
        ]);
        $this->grantLedgerRead($ledger);

        $response = $this->runServerMethod('resources/read', [
            'uri' => sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', $tenantId, $ledger->id, $attachment->id),
        ]);

        $this->assertArrayHasKey('result', $response);
        $this->assertFalse($response['result']['isError'] ?? false);
        $this->assertArrayHasKey('contents', $response['result']);
        $this->assertCount(1, $response['result']['contents']);
        $this->assertSame(
            sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', $tenantId, $ledger->id, $attachment->id),
            $response['result']['contents'][0]['uri']
        );
        $this->assertSame('application/pdf', $response['result']['contents'][0]['mimeType']);
        $this->assertSame(base64_encode($binaryContent), $response['result']['contents'][0]['blob']);
    }

    #[Test]
    public function it_returns_an_error_when_the_tenant_does_not_match_the_current_tenant(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachmentPath = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledger->ledger_define_id.'/hash-tenant-mismatch.pdf';
        Storage::disk('public')->put($attachmentPath, '%PDF-1.4 tenant mismatch test');

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'tenant-mismatch.pdf',
            'hashedbasename' => 'hash-tenant-mismatch.pdf',
            'column_id' => 1,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => $attachmentPath,
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        $response = $this->runServerMethod('resources/read', [
            'uri' => sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', 'other-tenant', $ledger->id, $attachment->id),
        ]);

        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('tenant mismatch', $response['error']['message']);
    }

    #[Test]
    public function it_rejects_attachment_binaries_in_a_folder_the_user_cannot_read(): void
    {
        [$ledger, $attachment] = $this->createLedgerWithBinary('hash-unreadable.pdf');

        $response = $this->runServerMethod('resources/read', [
            'uri' => $this->blobUri($ledger, $attachment),
        ]);

        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('not readable', $response['error']['message']);
    }

    #[Test]
    public function it_fails_closed_when_tenancy_is_not_initialized(): void
    {
        [$ledger, $attachment] = $this->createLedgerWithBinary('hash-stdio.pdf');
        tenancy()->end();

        $response = $this->runServerMethod('resources/read', [
            'uri' => $this->blobUri($ledger, $attachment),
        ]);

        // 入口（AuthenticatedMcpTool）が先にテナントを固定しようとし、MCP_TENANT が無いので落ちる。
        // リソース側の未初期化ガードは、入口を通らない呼び出しへの備えである。
        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('Tenant initialization failed', (string) ($response['error']['message'] ?? ''));
        $this->assertFalse(tenancy()->initialized);
    }

    #[Test]
    public function it_returns_an_error_when_the_attachment_file_is_missing(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachmentPath = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledger->ledger_define_id.'/missing-blob.pdf';

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'missing-blob.pdf',
            'hashedbasename' => 'missing-blob.pdf',
            'column_id' => 1,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => $attachmentPath,
            'status' => AttachedFileStatus::COMPLETED,
        ]);
        $this->grantLedgerRead($ledger);

        $response = $this->runServerMethod('resources/read', [
            'uri' => sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', $tenantId, $ledger->id, $attachment->id),
        ]);

        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('could not be found', $response['error']['message']);
    }

    #[Test]
    public function it_returns_an_authentication_error_when_the_user_is_not_authenticated(): void
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachmentPath = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledger->ledger_define_id.'/hash-unauthenticated.pdf';
        Storage::disk('public')->put($attachmentPath, '%PDF-1.4 unauthenticated test');

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => 'unauthenticated.pdf',
            'hashedbasename' => 'hash-unauthenticated.pdf',
            'column_id' => 1,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => $attachmentPath,
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        $previousToken = getenv('MCP_AUTH_TOKEN');
        $this->actingAsGuest();
        putenv('MCP_AUTH_TOKEN=this-token-does-not-exist');

        try {
            $response = $this->runServerMethod('resources/read', [
                'uri' => sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', $tenantId, $ledger->id, $attachment->id),
            ]);
        } finally {
            if ($previousToken === false) {
                putenv('MCP_AUTH_TOKEN');
            } else {
                putenv('MCP_AUTH_TOKEN='.$previousToken);
            }
        }

        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('Authentication failed', $response['error']['message']);
    }

    /**
     * @return array{0: Ledger, 1: AttachedFile}
     */
    private function createLedgerWithBinary(string $hashedBasename): array
    {
        $tenantId = (string) tenant('id');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenantId,
            'content_attached' => [],
        ]);

        $attachmentPath = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledger->ledger_define_id.'/'.$hashedBasename;
        Storage::disk('public')->put($attachmentPath, '%PDF-1.4 confidential');

        $attachment = AttachedFile::factory()->forLedger($ledger)->create([
            'tenant_id' => $tenantId,
            'filename' => $hashedBasename,
            'hashedbasename' => $hashedBasename,
            'column_id' => 1,
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => $attachmentPath,
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        return [$ledger, $attachment];
    }

    private function blobUri(Ledger $ledger, AttachedFile $attachment): string
    {
        return sprintf('ledgerleap://ledger/%s/%s/attachments/%s/blob', $ledger->tenant_id, $ledger->id, $attachment->id);
    }

    /**
     * 利用者へ view_ledgers を持つロールを付け、台帳のフォルダに READ を与える。
     */
    private function grantLedgerRead(Ledger $ledger): void
    {
        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('attachment-binary-test-role', 'web')->givePermissionTo('view_ledgers');
        $this->user->assignRole($role);

        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'folder_id' => $ledger->define->folder_id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function runServerMethod(string $method, array $params = []): array
    {
        $server = new class(new FakeTransporter) extends LedgerLeapServer
        {
            public function runForTest(JsonRpcRequest $request): iterable|JsonRpcResponse
            {
                return $this->runMethodHandle($request, $this->createContext());
            }
        };

        $server->start();

        $request = new JsonRpcRequest(
            id: uniqid('mcp-', true),
            method: $method,
            params: $params,
        );

        try {
            $response = $server->runForTest($request);
        } catch (JsonRpcException $exception) {
            return $exception->toJsonRpcResponse()->toArray();
        }

        if (is_iterable($response)) {
            foreach ($response as $message) {
                if ($message instanceof JsonRpcResponse && array_key_exists('id', $message->toArray())) {
                    return $message->toArray();
                }
            }
        }

        return $response->toArray();
    }
}
