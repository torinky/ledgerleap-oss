<?php

namespace Tests\Unit\Mcp\Tools;

use App\Enums\AttachedFileStatus;
use App\Enums\WorkflowStatus;
use App\Mcp\Tools\GetLedgerDetailTool;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\LedgerService;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerRead;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(GetLedgerDetailTool::class)]
class GetLedgerDetailToolTest extends TestCase
{
    use GrantsLedgerRead, RefreshDatabaseWithTenant;

    private GetLedgerDetailTool $tool;

    private User $user;

    private Folder $folder;

    private LedgerDefine $ledgerDefine;

    private WritableFolderRepository $folderRepository;

    private LedgerService $ledgerService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->ledgerService = Mockery::mock(LedgerService::class);

        $this->user = User::factory()->create();
        $token = $this->user->createToken('test-token', ['mcp:*']);
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);

        $this->folderRepository = Mockery::mock(WritableFolderRepository::class);
        $this->folderRepository->allows()->clearAllCache(Mockery::any())->andReturnNull();
        $this->folderRepository->allows()->refreshAllCache(Mockery::any())->andReturnNull();
        $this->app->instance(WritableFolderRepository::class, $this->folderRepository);

        $this->folder = Folder::factory()->create();
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
        ]);

        $this->grantLedgerRead($this->user, $this->folder);

        $this->tool = new GetLedgerDetailTool($this->ledgerService);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN=');
        Mockery::close();

        parent::tearDown();
    }

    #[Test]
    public function it_returns_single_ledger_detail_in_summary_format(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'latest_diff_id' => 40,
            'content' => [0 => 'Current value'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->ledgerService->expects()
            ->getLedgerForApi(Mockery::on(fn ($arg) => $arg instanceof Ledger && $arg->id === $ledger->id))
            ->andReturn($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'format' => 'summary',
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Current value', $content['ledger']['content_by_column_id'][0]);
        $this->assertSame(WorkflowStatus::NONE->value, $content['ledger']['workflow']['status']);
        // #502 スプリント 1: MCP の詳細も更新の版を返す
        $this->assertSame(40, $content['ledger']['latest_diff_id']);
        $this->assertArrayHasKey('__summary__', $content);
        $this->assertSame('Current value', $content['summary']['title']);

        // content_attached がレスポンスに含まれない
        $this->assertArrayNotHasKey('content_attached', $content['ledger']);

        // attachments[] がメタデータ付きで含まれる
        $this->assertArrayHasKey('attachments', $content['ledger']);
    }

    #[Test]
    public function it_returns_single_ledger_detail_in_raw_format(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Raw current value'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->ledgerService->expects()
            ->getLedgerForApi(Mockery::on(fn ($arg) => $arg instanceof Ledger && $arg->id === $ledger->id))
            ->andReturn($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'format' => 'raw',
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('ledger', $content);
        $this->assertArrayNotHasKey('__summary__', $content);
        $this->assertSame('Raw current value', $content['ledger']['content_by_column_id'][0]);

        // content_attached がレスポンスに含まれない
        $this->assertArrayNotHasKey('content_attached', $content['ledger']);

        // attachments[] がメタデータ付きで含まれる
        $this->assertArrayHasKey('attachments', $content['ledger']);
    }

    #[Test]
    public function it_rejects_unreadable_ledger_detail_requests(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Current value'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->ledgerService->expects()
            ->getLedgerForApi(Mockery::on(fn ($arg) => $arg instanceof Ledger && $arg->id === $ledger->id))
            ->andReturn($ledger);

        $this->grantLedgerRead($this->user, null);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('アクセス権限がありません', $response->content());
    }

    #[Test]
    public function it_includes_attachment_payloads_when_requested(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'test'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => 'test.pdf',
            'hashedbasename' => 'hash123',
            'mime' => 'application/pdf',
            'size' => 1024,
            'tenant_id' => $this->getTenant()->id,
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => 'test content',
            'finalized_source' => 'vlm',
        ]);

        $ledger->setRelation('attachedFiles', collect([$attachedFile]));
        $ledger->content_attached = (object) [
            '1' => [
                'hash123' => [
                    'name' => 'test.pdf',
                    'size' => 1024,
                    'mime' => 'application/pdf',
                ],
            ],
        ];

        $this->ledgerService->expects()
            ->getLedgerForApi(Mockery::on(fn ($arg) => $arg instanceof Ledger && $arg->id === $ledger->id))
            ->andReturn($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'format' => 'summary',
            'include_attachment_payloads' => true,
        ]));

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('attachments', $content['ledger']);
        $this->assertCount(1, $content['ledger']['attachments']);
        $this->assertArrayHasKey('payloads', $content['ledger']['attachments'][0]);
        $this->assertArrayHasKey('resource_uri', $content['ledger']['attachments'][0]);
        $this->assertArrayNotHasKey('content_attached', $content['ledger']);
    }

    #[Test]
    public function it_selectively_expands_attachment_payloads_by_ids(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'test'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $attach1 = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => 'file1.pdf',
            'hashedbasename' => 'hash1',
            'mime' => 'application/pdf',
            'size' => 1024,
            'tenant_id' => $this->getTenant()->id,
            'status' => AttachedFileStatus::COMPLETED,
            'vlm_markdown' => 'content 1',
            'finalized_source' => 'vlm',
        ]);

        $attach2 = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => 'file2.pdf',
            'hashedbasename' => 'hash2',
            'mime' => 'application/pdf',
            'size' => 2048,
            'tenant_id' => $this->getTenant()->id,
            'status' => AttachedFileStatus::COMPLETED,
        ]);

        $ledger->setRelation('attachedFiles', collect([$attach1, $attach2]));
        $ledger->content_attached = (object) [
            '1' => [
                'hash1' => ['name' => 'file1.pdf', 'size' => 1024, 'mime' => 'application/pdf'],
                'hash2' => ['name' => 'file2.pdf', 'size' => 2048, 'mime' => 'application/pdf'],
            ],
        ];

        $this->ledgerService->expects()
            ->getLedgerForApi(Mockery::on(fn ($arg) => $arg instanceof Ledger && $arg->id === $ledger->id))
            ->andReturn($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'format' => 'summary',
            'attachment_ids' => [$attach1->id],
        ]));

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('attachments', $content['ledger']);
        $this->assertCount(2, $content['ledger']['attachments']);

        // 指定された attach1 は payloads あり
        $this->assertArrayHasKey('payloads', $content['ledger']['attachments'][0]);
        $this->assertArrayHasKey('resource_uri', $content['ledger']['attachments'][0]);

        // 指定されていない attach2 は payloads なし（メタデータのみ）
        $this->assertArrayNotHasKey('payloads', $content['ledger']['attachments'][1]);
        $this->assertArrayNotHasKey('resource_uri', $content['ledger']['attachments'][1]);

        $this->assertArrayNotHasKey('content_attached', $content['ledger']);
    }

    #[Test]
    public function it_returns_batch_details_for_multiple_ledger_ids(): void
    {
        $ledgerOne = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Ledger One'],
            'content_attached' => [0 => []],
        ]);

        $ledgerTwo = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Ledger Two'],
            'content_attached' => [0 => []],
        ]);

        $missingId = $ledgerTwo->id + 10000;

        $response = $this->tool->handle(new Request([
            'ledger_ids' => [$ledgerOne->id, $ledgerTwo->id, $missingId],
            'format' => 'summary',
        ]));

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(3, $content['total_requested']);
        $this->assertSame(2, $content['total_found']);
        $this->assertCount(3, $content['ledgers']);

        $first = $content['ledgers'][0];
        $this->assertSame($ledgerOne->id, $first['ledger_id']);
        $this->assertSame('Ledger One', $first['summary']['title']);
        $this->assertArrayHasKey('attachments', $first['ledger']);

        $second = $content['ledgers'][1];
        $this->assertSame($ledgerTwo->id, $second['ledger_id']);
        $this->assertSame('Ledger Two', $second['summary']['title']);

        $third = $content['ledgers'][2];
        $this->assertSame($missingId, $third['ledger_id']);
        $this->assertArrayHasKey('error', $third);
        $this->assertArrayNotHasKey('ledger', $third);
    }

    #[Test]
    public function it_reports_permission_error_for_unreadable_ledger_in_batch_mode(): void
    {
        $readableLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Readable'],
            'content_attached' => [0 => []],
        ]);

        $otherFolder = Folder::factory()->create();
        $otherDefine = LedgerDefine::factory()->create([
            'folder_id' => $otherFolder->id,
            'workflow_enabled' => false,
        ]);
        $unreadableLedger = Ledger::factory()->create([
            'ledger_define_id' => $otherDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Unreadable'],
            'content_attached' => [0 => []],
        ]);

        $response = $this->tool->handle(new Request([
            'ledger_ids' => [$readableLedger->id, $unreadableLedger->id],
            'format' => 'summary',
        ]));

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);

        $readable = $content['ledgers'][0];
        $this->assertArrayHasKey('summary', $readable);

        $unreadable = $content['ledgers'][1];
        $this->assertArrayHasKey('error', $unreadable);
        $this->assertArrayNotHasKey('ledger', $unreadable);
    }

    #[Test]
    public function it_rejects_batch_requests_exceeding_the_id_limit(): void
    {
        $response = $this->tool->handle(new Request([
            'ledger_ids' => range(1, 21),
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('20', $response->content());
    }
}
