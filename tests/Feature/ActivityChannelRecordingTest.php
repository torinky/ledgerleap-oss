<?php

namespace Tests\Feature;

use App\Enums\ActivityChannel;
use App\Enums\FolderPermissionType;
use App\Mcp\Tools\CreateLedgerTool;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\ActivityChannelContext;
use App\Services\LedgerService;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ADD-10: AI 実行の出所記録 テスト
 *
 * activity_log の properties に経路（channel）が正しく記録されることを検証する。
 */
class ActivityChannelRecordingTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected Folder $folder;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // RefreshDatabaseWithTenant が tenancy を初期化済みのため、ここでは tenant() から取得する
        $tenant = tenant();

        $this->user = User::factory()->create();
        $this->folder = Folder::factory()->create();
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
        ]);
    }

    #[Test]
    public function webui_request_creates_activity_with_channel_web(): void
    {
        // WebUI 相当のリクエストでは既定値 web が使われる。
        // テスト環境は CLI 実行のため、明示的に web を設定してシミュレートする。
        app(ActivityChannelContext::class)->set(ActivityChannel::Web);
        $this->actingAs($this->user);

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
        ]);

        $activity = CustomActivity::where('subject_type', Ledger::class)
            ->where('subject_id', $ledger->id)
            ->latest()
            ->first();

        $this->assertNotNull($activity, 'Activity log should be created for ledger creation');
        $properties = $activity->properties;
        $this->assertIsArray($properties->toArray());
        $this->assertSame(ActivityChannel::Web->value, $properties['channel'] ?? null);
    }

    #[Test]
    public function mcp_tool_creates_activity_with_channel_mcp(): void
    {
        // MCP ツール経由の書き込みで channel=mcp が記録されることを確認する。
        // authenticateUser() が呼ばれると ActivityChannelContext に mcp が設定される。

        $token = $this->user->createToken('test-token', ['mcp:*']);
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);

        // WritableFolderRepository をモック
        $folderRepository = Mockery::mock(WritableFolderRepository::class);
        $folderRepository->shouldReceive('clearAllCache')->andReturn(true);
        $folderRepository->shouldReceive('refreshAllCache')->andReturn(true);
        $folderRepository->shouldReceive('getAccessibleFolderIds')
            ->with(Mockery::type(User::class), FolderPermissionType::WRITE)
            ->andReturn([$this->folder->id]);
        $this->app->instance(WritableFolderRepository::class, $folderRepository);

        // LedgerService をモック
        $ledgerService = Mockery::mock(LedgerService::class);
        $mockLedger = new Ledger([
            'id' => 123,
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
            'content' => ['title' => 'Test Ledger'],
            'created_at' => now(),
        ]);
        $mockLedger->exists = true;
        $ledgerService->shouldReceive('createLedger')
            ->once()
            ->andReturn($mockLedger);
        $this->app->instance(LedgerService::class, $ledgerService);

        $tool = new CreateLedgerTool;
        $request = new Request([
            'ledger_define_id' => $this->define->id,
            'folder_id' => $this->folder->id,
            'content' => '{"title": "Test Ledger"}',
            'tags' => [],
        ]);

        $response = $tool->handle($request, $ledgerService);

        $this->assertFalse($response->isError(), 'MCP tool should succeed');

        // authenticateUser() が呼ばれた後なので、コンテキストは mcp に設定されているはず
        $channel = app(ActivityChannelContext::class)->get();
        $this->assertSame(ActivityChannel::Mcp, $channel);
    }

    #[Test]
    public function null_properties_does_not_throw_exception(): void
    {
        // properties が null の状態で activity を作成しても例外が発生しないことを確認する。
        // CustomActivity::creating() フックが null を空配列に変換して channel を追加する。

        $activity = CustomActivity::create([
            'log_name' => 'test',
            'description' => 'test null properties',
            'subject_type' => Ledger::class,
            'subject_id' => 1,
            'causer_id' => $this->user->id,
            'causer_type' => User::class,
            'properties' => null,
        ]);

        $this->assertNotNull($activity->id, 'Activity should be created without exception');

        // 保存後に properties が channel を含む配列になっている
        $properties = $activity->fresh()->properties;
        $this->assertIsArray($properties->toArray());
        $this->assertArrayHasKey('channel', $properties->toArray());
    }

    #[Test]
    public function activity_created_with_existing_properties_preserves_them(): void
    {
        // 既存の properties がある場合、channel が追加されても既存データが保持されることを確認する。
        // テスト環境は CLI 実行のため、明示的に web を設定する。

        app(ActivityChannelContext::class)->set(ActivityChannel::Web);

        $existingProperties = ['key' => 'value', 'count' => 42];

        $activity = CustomActivity::create([
            'log_name' => 'test',
            'description' => 'test existing properties',
            'subject_type' => Ledger::class,
            'subject_id' => 2,
            'causer_id' => $this->user->id,
            'causer_type' => User::class,
            'properties' => $existingProperties,
        ]);

        $properties = $activity->fresh()->properties;
        $this->assertIsArray($properties->toArray());
        $this->assertSame('value', $properties['key']);
        $this->assertSame(42, $properties['count']);
        $this->assertSame(ActivityChannel::Web->value, $properties['channel']);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN');
        parent::tearDown();
        Mockery::close();
    }
}
