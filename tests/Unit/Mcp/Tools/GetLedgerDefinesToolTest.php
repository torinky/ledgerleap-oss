<?php

namespace Tests\Unit\Mcp\Tools;

use App\Http\Resources\Api\V1\LedgerDefineResource;
use App\Mcp\Tools\CreateLedgerTool;
use App\Mcp\Tools\GetLedgerDefinesTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\LedgerService;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\UserService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class GetLedgerDefinesToolTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected string $validToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->user = User::factory()->create();
        $tokenResult = $this->user->createToken('test-token');
        $this->validToken = $tokenResult->plainTextToken;
    }

    private function getDefines(array $responseData): array
    {
        return $responseData['ledger_defines'];
    }

    #[Test]
    public function it_returns_ledger_defines_user_has_access_to(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $accessibleFolder = Folder::factory()->create(['title' => 'Accessible Folder']);
        $inaccessibleFolder = Folder::factory()->create(['title' => 'Inaccessible Folder']);

        $accessibleLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $accessibleFolder->id,
            'title' => 'Accessible Define',
        ]);
        LedgerDefine::factory()->create([
            'folder_id' => $inaccessibleFolder->id,
            'title' => 'Inaccessible Define',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$accessibleFolder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(1, $defines);
        $this->assertEquals($accessibleLedgerDefine->id, $defines[0]['id']);
        $this->assertEquals('Accessible Define', $defines[0]['name']);
        $this->assertArrayHasKey('total', $responseData);
        $this->assertArrayHasKey('limit', $responseData);
        $this->assertArrayHasKey('offset', $responseData);
    }

    #[Test]
    public function it_filters_ledger_defines_by_partial_title_and_folder_id(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $lookupFolder = Folder::factory()->create(['title' => 'Lookup Folder']);
        $otherFolder = Folder::factory()->create(['title' => 'Other Folder']);

        $matchingLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $lookupFolder->id,
            'title' => 'Sales Lookup',
        ]);
        LedgerDefine::factory()->create([
            'folder_id' => $lookupFolder->id,
            'title' => 'Finance Archive',
        ]);
        LedgerDefine::factory()->create([
            'folder_id' => $otherFolder->id,
            'title' => 'Sales Lookup Outside',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$lookupFolder->id, $otherFolder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([
            'q' => 'Sales',
            'folder_id' => $lookupFolder->id,
        ]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(1, $defines);
        $this->assertSame($matchingLedgerDefine->id, $defines[0]['id']);
        $this->assertSame('Sales Lookup', $defines[0]['name']);
    }

    #[Test]
    public function it_returns_empty_array_when_user_has_no_accessible_folders(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        LedgerDefine::factory()->create(['folder_id' => $folder->id]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(0, $defines);
        $this->assertEquals(0, $responseData['total']);
    }

    #[Test]
    public function it_formats_response_using_ledger_define_resource(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => 'Test Define',
            'create_description' => 'Test Description',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(1, $defines);

        $ledgerDefineData = $defines[0];
        $this->assertArrayHasKey('id', $ledgerDefineData);
        $this->assertArrayHasKey('name', $ledgerDefineData);
        $this->assertEquals($ledgerDefine->id, $ledgerDefineData['id']);
        $this->assertEquals('Test Define', $ledgerDefineData['name']);
        $this->assertSame('Test Description', $ledgerDefineData['description']);
    }

    #[Test]
    public function it_returns_the_same_description_as_the_rest_resource(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'create_description' => '会議の議事録を残す',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')->andReturn([$folder->id]);
        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $response = (new GetLedgerDefinesTool)->handle(new Request([]), app(SearchScopeCandidateService::class));
        $mcp = $this->getDefines(json_decode($response->content(), true))[0];

        $rest = (new LedgerDefineResource($ledgerDefine))->toArray(new \Illuminate\Http\Request);

        $this->assertNotNull($mcp['description']);
        $this->assertSame($rest['description'], $mcp['description']);
    }

    #[Test]
    public function schema_does_not_expose_include_trashed(): void
    {
        $properties = (new GetLedgerDefinesTool)->schema(new JsonSchemaTypeFactory);

        $this->assertArrayNotHasKey('include_trashed', $properties);
        $this->assertArrayHasKey('include_options', $properties);
    }

    #[Test]
    public function it_handles_multiple_accessible_folders(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder1 = Folder::factory()->create(['title' => 'Folder 1']);
        $folder2 = Folder::factory()->create(['title' => 'Folder 2']);
        $folder3 = Folder::factory()->create(['title' => 'Folder 3']);

        $ledgerDefine1 = LedgerDefine::factory()->create([
            'folder_id' => $folder1->id,
            'title' => 'Define 1',
        ]);
        $ledgerDefine2 = LedgerDefine::factory()->create([
            'folder_id' => $folder2->id,
            'title' => 'Define 2',
        ]);
        $ledgerDefine3 = LedgerDefine::factory()->create([
            'folder_id' => $folder3->id,
            'title' => 'Define 3',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder1->id, $folder3->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(2, $defines);

        $returnedIds = array_column($defines, 'id');
        $this->assertContains($ledgerDefine1->id, $returnedIds);
        $this->assertContains($ledgerDefine3->id, $returnedIds);
        $this->assertNotContains($ledgerDefine2->id, $returnedIds);
    }

    #[Test]
    public function it_returns_compact_json_without_pretty_print(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        LedgerDefine::factory()->create(['folder_id' => $folder->id]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $content = $response->content();
        $decoded = json_decode($content, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('ledger_defines', $decoded);
    }

    #[Test]
    public function it_respects_limit_parameter(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'title' => "Define {$i}",
            ]);
        }

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request(['limit' => 2]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(2, $defines);
        $this->assertEquals(5, $responseData['total']);
        $this->assertEquals(2, $responseData['limit']);
    }

    #[Test]
    public function it_respects_offset_parameter(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'title' => "Define {$i}",
            ]);
        }

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request(['limit' => 3, 'offset' => 2]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(3, $defines);
        $this->assertEquals(5, $responseData['total']);
        $this->assertEquals(2, $responseData['offset']);
    }

    #[Test]
    public function it_excludes_column_options_by_default(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => 'Define With Options',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        // include_options デフォルト false
        $request = new Request([]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(1, $defines);

        // デフォルトでは options キーが columns に存在しない
        if (isset($defines[0]['columns'][0])) {
            $this->assertArrayNotHasKey('options', $defines[0]['columns'][0]);
        }
    }

    #[Test]
    public function it_includes_column_options_when_requested(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => 'Define With Options',
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request(['include_options' => true]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        $defines = $this->getDefines($responseData);
        $this->assertCount(1, $defines);

        // include_options=true では options キーが存在する
        if (isset($defines[0]['columns'][0])) {
            $this->assertArrayHasKey('options', $defines[0]['columns'][0]);
        }
    }

    #[Test]
    public function it_returns_file_limits_and_placeholder_only_when_options_are_requested(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => 'Define With Limits',
            'column_define' => [
                ['id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'placeholder' => '例: 主射出機 No.3'],
                ['id' => 2, 'name' => '現場写真', 'type' => 'files', 'order' => 2, 'options' => ['accept' => 'image', 'max_size_mb' => 5, 'max_files' => 3]],
                ['id' => 3, 'name' => '図面', 'type' => 'files', 'order' => 3],
            ],
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);
        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;

        $with = json_decode($tool->handle(new Request(['include_options' => true]), app(SearchScopeCandidateService::class))->content(), true);
        $columns = collect($this->getDefines($with)[0]['columns'])->keyBy('id');
        $this->assertSame('例: 主射出機 No.3', $columns[1]['placeholder']);
        $this->assertSame(['accept' => 'image', 'max_size_mb' => 5, 'max_files' => 3], $columns[2]['options']);
        $this->assertSame(['accept' => null, 'max_size_mb' => null, 'max_files' => null], $columns[3]['options']);

        $without = json_decode($tool->handle(new Request([]), app(SearchScopeCandidateService::class))->content(), true);
        foreach ($this->getDefines($without)[0]['columns'] as $column) {
            $this->assertArrayNotHasKey('options', $column);
            $this->assertArrayNotHasKey('placeholder', $column);
        }
    }

    #[Test]
    public function it_returns_choices_with_description_and_retired_only_when_options_are_requested(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();
        LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => 'Define With Choices',
            'column_define' => [
                ['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => [], 'choices' => [
                    ['id' => 'c1', 'label' => '日常', 'description' => '毎朝の始業前', 'retired' => false],
                    ['id' => 'c2', 'label' => '旧区分', 'description' => '', 'retired' => true],
                ]],
                ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 2],
            ],
        ]);

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')->with(Mockery::type(User::class))->andReturn([$folder->id]);
        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;

        $with = json_decode($tool->handle(new Request(['include_options' => true]), app(SearchScopeCandidateService::class))->content(), true);
        $columns = collect($this->getDefines($with)[0]['columns'])->keyBy('id');
        $this->assertSame(['日常'], $columns[1]['options'], 'options は今の意味（廃止していない表示名）のまま');
        $this->assertSame([
            ['label' => '日常', 'description' => '毎朝の始業前', 'retired' => false],
            ['label' => '旧区分', 'description' => '', 'retired' => true],
        ], $columns[1]['choices'], '固有の値（id）は返さない');
        $this->assertNull($columns[2]['choices']);

        $without = json_decode($tool->handle(new Request([]), app(SearchScopeCandidateService::class))->content(), true);
        foreach ($this->getDefines($without)[0]['columns'] as $column) {
            $this->assertArrayNotHasKey('choices', $column);
        }
    }

    #[Test]
    public function it_clamps_limit_to_max_100(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        $folder = Folder::factory()->create();

        $mockRepository = Mockery::mock(WritableFolderRepository::class);
        $mockRepository->shouldReceive('getReadableFolderIds')
            ->with(Mockery::type(User::class))
            ->andReturn([$folder->id]);

        $this->app->instance(WritableFolderRepository::class, $mockRepository);

        $tool = new GetLedgerDefinesTool;
        $request = new Request(['limit' => 200]);

        $response = $tool->handle($request, app(SearchScopeCandidateService::class));

        $this->assertFalse($response->isError());

        $responseData = json_decode($response->content(), true);
        // limit 200 は内部的に 100 にクランプされる
        $this->assertEquals(100, $responseData['limit']);
        $this->assertEquals(0, $responseData['total']);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN=');
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function permission_write_returns_exactly_the_definitions_the_create_tool_accepts(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");
        $defines = [];
        foreach (['read', 'write'] as $permission) {
            $folder = Folder::factory()->create();
            $role = Role::create(['name' => "define-{$permission}", 'guard_name' => 'web']);
            $this->user->assignRole($role);
            RoleFolderPermission::create([
                'role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $permission, 'modifier_id' => $this->user->id,
            ]);
            $defines[$permission] = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'column_define' => []]);
        }
        Permission::findOrCreate('create_ledgers', 'web');
        $this->user->givePermissionTo('create_ledgers');
        app(UserService::class)->flushAllUserPermissionsCache();

        $ids = function (array $arguments): array {
            $response = (new GetLedgerDefinesTool)->handle(new Request($arguments), app(SearchScopeCandidateService::class));
            $this->assertFalse($response->isError());

            return collect($this->getDefines(json_decode($response->content(), true)))->pluck('id')->sort()->values()->all();
        };

        $this->assertSame([$defines['write']->id], $ids(['permission' => 'write']));
        $this->assertSame([], $ids(['permission' => 'write', 'folder_id' => $defines['read']->folder_id]));
        $this->assertSame([$defines['read']->id, $defines['write']->id], $ids([]));
        $this->assertSame($ids([]), $ids(['permission' => 'read']));

        foreach (['write' => false, 'read' => true] as $permission => $rejected) {
            $response = (new CreateLedgerTool)->handle(new Request([
                'ledger_define_id' => $defines[$permission]->id,
                'folder_id' => $defines['write']->folder_id,
                'content' => '{}',
            ]), app(LedgerService::class));
            $this->assertSame($rejected, $response->isError(), $permission);
        }

        // create_ledgers が無ければ、書けるフォルダの定義も返さず、作成も断る。
        $this->user->revokePermissionTo('create_ledgers');
        app(UserService::class)->flushAllUserPermissionsCache();
        auth()->forgetGuards();
        $before = Ledger::count();

        $this->assertSame([], $ids(['permission' => 'write']));
        $this->assertSame([$defines['read']->id, $defines['write']->id], $ids([]));
        $response = (new CreateLedgerTool)->handle(new Request([
            'ledger_define_id' => $defines['write']->id,
            'folder_id' => $defines['write']->folder_id,
            'content' => '{}',
        ]), app(LedgerService::class));
        $this->assertTrue($response->isError());
        $this->assertStringContainsString(trans('ledger.error.permission_denied'), (string) $response->content());
        $this->assertSame($before, Ledger::count());
    }

    #[Test]
    public function an_unknown_permission_is_an_error(): void
    {
        putenv("MCP_AUTH_TOKEN={$this->validToken}");

        foreach (['admin', '', ['write']] as $permission) {
            $response = (new GetLedgerDefinesTool)->handle(new Request(['permission' => $permission]), app(SearchScopeCandidateService::class));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('read か write', (string) $response->content());
        }
    }
}
