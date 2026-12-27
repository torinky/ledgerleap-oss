<?php

namespace Tests\Feature\Api;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Mcp\Tools\ClaimWorkflowTaskTool;
use App\Mcp\Tools\ExecuteApprovalTool;
use App\Mcp\Tools\GetFolderStatsTool;
use App\Mcp\Tools\GetLedgerDetailTool;
use App\Mcp\Tools\GetLedgerStatsTool;
use App\Mcp\Tools\GetPendingApprovalsTool;
use App\Mcp\Tools\GetRelatedLedgersTool;
use App\Mcp\Tools\GetWorkflowHistoryTool;
use App\Mcp\Tools\SearchLedgersTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\UserService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerRead;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の中身を返す REST と MCP は、画面と同じく view_ledgers とフォルダーの READ の両方を求める。
 */
class LedgerReadPermissionTest extends TestCase
{
    use GrantsLedgerRead, RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Queue::fake();
        config(['tenancy.central_domains' => ['127.0.0.1']]);
        $this->getTenant()->domains()->firstOrCreate(['domain' => 'localhost']);

        $this->user = User::factory()->create();
        $this->folder = Folder::factory()->create();
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
                ['id' => 1, 'name' => '期限', 'type' => 'text', 'order' => 2],
            ],
        ]);
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'creator_id' => User::factory()->create()->id,
            'status' => WorkflowStatus::PENDING_APPROVAL,
            'content' => [0 => '記録の名前', 1 => '2020-01-01'],
        ]);
        $diff = LedgerDiff::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->define->id,
            'status' => WorkflowStatus::PENDING_APPROVAL,
            'approver_id' => $this->user->id,
        ]);
        DB::table('ledgers')->where('id', $this->ledger->id)->update(['latest_diff_id' => $diff->id]);
    }

    /** @return array<string, array{bool, bool}> */
    public static function readers(): array
    {
        return [
            'view_ledgers だけ無い' => [false, true],
            'READ だけ無い' => [true, false],
            '両方ある' => [true, true],
        ];
    }

    private function actAsReader(bool $viewLedgers, bool $read, FolderPermissionType $permission = FolderPermissionType::READ): void
    {
        // スペースには入れる利用者にする。READ が無い場合は、別のフォルダーだけを読める
        $this->grantLedgerRead($this->user, $read ? $this->folder : Folder::factory()->create(), $viewLedgers, $permission);
        $this->user = User::findOrFail($this->user->id);
        Sanctum::actingAs($this->user, ['*']);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $this->assertFalse($response->isError(), (string) $response->content());

        return json_decode((string) $response->content(), true, 512, JSON_THROW_ON_ERROR);
    }

    #[Test]
    #[DataProvider('readers')]
    public function rest_returns_records_only_with_both(bool $viewLedgers, bool $read): void
    {
        $this->actAsReader($viewLedgers, $read);
        $both = $viewLedgers && $read;

        [$show, $index, $search, $count] = [
            route('api.v1.ledgers.show', $this->ledger), route('api.v1.ledgers.index'),
            route('api.v1.search'), route('api.v1.search', ['mode' => 'count']),
        ];

        $this->getJson($show)->assertStatus($both ? 200 : 403);
        $this->getJson($index)->assertOk()
            ->assertJsonPath('total', $both ? 1 : 0)->assertJsonCount($both ? 1 : 0, 'ledgers');
        $this->getJson($search)->assertOk()
            ->assertJsonPath('meta.total', $both ? 1 : 0)->assertJsonCount($both ? 1 : 0, 'data');
        $this->getJson($count)->assertOk()
            ->assertJsonPath('meta.total', $both ? 1 : 0);
    }

    #[Test]
    #[DataProvider('readers')]
    public function mcp_returns_records_only_with_both(bool $viewLedgers, bool $read): void
    {
        $this->actAsReader($viewLedgers, $read);
        $both = $viewLedgers && $read;
        $id = $this->ledger->id;

        $this->assertSame($both ? 1 : 0, $this->decode(app(SearchLedgersTool::class)->handle(new Request(['mode' => 'count'])))['total'] ?? null);
        $this->assertSame($both ? 1 : 0, $this->decode(app(GetLedgerStatsTool::class)->handle(new Request(['format' => 'raw', 'period' => 'today'])))['total_created']);

        foreach ([GetLedgerDetailTool::class, GetRelatedLedgersTool::class, GetWorkflowHistoryTool::class] as $tool) {
            $response = app($tool)->handle(new Request(['ledger_id' => $id, 'include_semantic' => false]));
            $this->assertSame(! $both, $response->isError(), $tool.': '.$response->content());
            if (! $both) {
                $this->assertStringContainsString('アクセス権限がありません', (string) $response->content());
            }
        }
        $batch = $this->decode(app(GetLedgerDetailTool::class)->handle(new Request(['ledger_ids' => [$id]])))['ledgers'][0];
        $this->assertArrayHasKey($both ? 'ledger' : 'error', $batch);
    }

    #[Test]
    public function folder_stats_keep_the_structure_counts_without_view_ledgers(): void
    {
        $this->actAsReader(false, true);

        $stats = $this->decode(app(GetFolderStatsTool::class)->handle(new Request(['format' => 'raw'])));

        $this->assertSame(1, $stats['total_ledgers']);
    }

    #[Test]
    public function mcp_workflow_actions_need_the_view_permission_first(): void
    {
        // 承認の権限は READ を含む。欠けているのは view_ledgers だけ
        $this->actAsReader(false, true, FolderPermissionType::APPROVE);
        $service = app(WorkflowService::class);

        foreach (['approve', 'return_to_draft'] as $action) {
            $response = app(ExecuteApprovalTool::class)->handle(new Request(['ledger_id' => $this->ledger->id, 'action' => $action]), $service);
            $this->assertTrue($response->isError());
            $this->assertStringContainsString('アクセス権限がありません', (string) $response->content());
        }
        $response = app(ClaimWorkflowTaskTool::class)->handle(new Request(['ledger_id' => $this->ledger->id]), $service);
        $this->assertStringContainsString('アクセス権限がありません', (string) $response->content());
        $this->assertSame(WorkflowStatus::PENDING_APPROVAL, Ledger::find($this->ledger->id)->status);
    }

    #[Test]
    #[DataProvider('readers')]
    public function pending_tasks_show_the_name_and_hide_the_value_like_the_web_task_list(bool $viewLedgers, bool $read): void
    {
        $this->actAsReader($viewLedgers, $read);

        $tasks = $this->decode(app(GetPendingApprovalsTool::class)->handle(new Request(['format' => 'summary']), app(WorkflowService::class)));
        $task = $tasks['tasks'][0];

        $this->assertSame('記録の名前', $task['title']);
        $this->assertSame($viewLedgers && $read ? '2020-01-01' : null, $task['deadline']);
    }

    #[Test]
    #[DataProvider('readers')]
    public function pending_titles_use_only_level_one_columns(bool $viewLedgers, bool $read): void
    {
        $this->define->update(['column_define' => [
            ['id' => 0, 'name' => '内部番号', 'type' => 'auto_number', 'order' => 1, 'display_level' => 3],
            ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'display_level' => 1],
        ]]);
        $this->ledger->update(['content' => ['内部-123', '公開する件名']]);
        $this->actAsReader($viewLedgers, $read);

        $tasks = $this->decode(app(GetPendingApprovalsTool::class)->handle(new Request(['format' => 'summary']), app(WorkflowService::class)));

        $this->assertSame('公開する件名', $tasks['tasks'][0]['title']);
    }

    #[Test]
    public function editable_follows_the_update_permission_in_rest_and_mcp(): void
    {
        $role = $this->grantLedgerRead($this->user, $this->folder, true, FolderPermissionType::WRITE);
        Permission::findOrCreate('update_ledgers', 'web');
        Ledger::query()->whereKey($this->ledger->id)->update(['status' => WorkflowStatus::DRAFT->value]);

        foreach ([false, true] as $canUpdate) {
            $canUpdate ? $role->givePermissionTo('update_ledgers') : null;
            app(UserService::class)->flushAllUserPermissionsCache();
            Sanctum::actingAs(User::findOrFail($this->user->id), ['*']);

            $this->getJson(route('api.v1.ledgers.show', $this->ledger))->assertOk()
                ->assertJsonPath('data.workflow.editable', $canUpdate);
            $detail = $this->decode(app(GetLedgerDetailTool::class)->handle(new Request(['ledger_id' => $this->ledger->id])));
            $this->assertSame($canUpdate, $detail['ledger']['workflow']['editable']);
        }

        Ledger::query()->whereKey($this->ledger->id)->update(['status' => WorkflowStatus::APPROVED->value]);
        $this->getJson(route('api.v1.ledgers.show', $this->ledger))->assertOk()->assertJsonPath('data.workflow.editable', false);
    }

    #[Test]
    public function editable_does_not_add_a_query_per_record(): void
    {
        $role = $this->grantLedgerRead($this->user, $this->folder, true, FolderPermissionType::WRITE);
        $role->givePermissionTo(Permission::findOrCreate('update_ledgers', 'web'));
        app(UserService::class)->flushAllUserPermissionsCache();
        $ids = Ledger::factory()->count(4)->create(['ledger_define_id' => $this->define->id])->modelKeys();

        $permissionQueries = function (array $ledgerIds): int {
            app(UserService::class)->flushAllUserPermissionsCache();
            app(UserService::class)->clearFolderPermissionCache();
            Sanctum::actingAs(User::findOrFail($this->user->id), ['*']);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->decode(app(GetLedgerDetailTool::class)->handle(new Request(['ledger_ids' => $ledgerIds])));

            return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'role_folder_permissions'))->count();
        };

        $one = $permissionQueries([$ids[0]]);
        $this->assertGreaterThan(0, $one);
        $this->assertSame($one, $permissionQueries($ids));
    }
}
