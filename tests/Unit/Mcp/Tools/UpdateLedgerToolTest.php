<?php

namespace Tests\Unit\Mcp\Tools;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Exceptions\LedgerImportInProgressException;
use App\Mcp\Tools\UpdateLedgerTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportRun;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

#[CoversClass(UpdateLedgerTool::class)]
class UpdateLedgerToolTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private UpdateLedgerTool $tool;

    private User $user;

    private Folder $folder;

    private LedgerDefine $directLedgerDefine;

    private LedgerDefine $workflowLedgerDefine;

    private Role $role;

    private LedgerService $ledgerService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->ledgerService = Mockery::mock(LedgerService::class);
        $this->tool = new UpdateLedgerTool($this->ledgerService);

        $this->user = User::factory()->create();
        $token = $this->user->createToken('test-token', ['mcp:*']);
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);

        $this->folder = Folder::factory()->create();
        Permission::findOrCreate('update_ledgers', 'web');
        Permission::findOrCreate('view_ledgers', 'web');
        $this->role = Role::findOrCreate('updater', 'web')->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $this->user->assignRole($this->role);
        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->directLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
        ]);
        $this->workflowLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN=');
        Mockery::close();

        parent::tearDown();
    }

    #[Test]
    public function it_previews_changed_columns_without_saving_when_dry_run_is_enabled(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Before update'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->expects()
            ->previewLedgerUpdateForApi($ledger, [
                'content_patch' => [0 => 'After update'],
                'comment' => 'Preview only',
            ], null)
            ->andReturn([
                'ledger' => $ledger,
                'content_patch' => [0 => 'After update'],
                'comment' => 'Preview only',
                'new_content' => [0 => 'After update'],
                'changed_columns' => [[
                    'column_id' => 0,
                    'column_name' => 'test_field',
                    'before' => 'Before update',
                    'after' => 'After update',
                ]],
                'previous_status' => WorkflowStatus::NONE->value,
                'returns_to_draft_on_save' => false,
            ]);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After update"}',
            'comment' => 'Preview only',
            'dry_run' => true,
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($content['dry_run']);
        $this->assertSame('After update', $content['content_after_patch'][0]);
        $this->assertSame('Before update', $content['changed_columns'][0]['before']);
        $this->assertSame('After update', $content['changed_columns'][0]['after']);
    }

    #[Test]
    public function it_updates_non_workflow_ledgers_and_returns_summary_metadata(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Before update'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);
        $updatedLedger = clone $ledger;
        $updatedLedger->content = [0 => 'After update'];
        $updatedLedger->version = 2;

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->expects()
            ->previewLedgerUpdateForApi($ledger, [
                'content_patch' => [0 => 'After update'],
                'comment' => 'Apply update',
            ], null)
            ->andReturn([
                'ledger' => $ledger,
                'content_patch' => [0 => 'After update'],
                'comment' => 'Apply update',
                'new_content' => [0 => 'After update'],
                'changed_columns' => [[
                    'column_id' => 0,
                    'column_name' => 'test_field',
                    'before' => 'Before update',
                    'after' => 'After update',
                ]],
                'previous_status' => WorkflowStatus::NONE->value,
                'returns_to_draft_on_save' => false,
            ]);
        $this->expectLedgerUpdate($ledger, [
            'content_patch' => [0 => 'After update'],
            'comment' => 'Apply update',
        ], $updatedLedger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After update"}',
            'comment' => 'Apply update',
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($content['dry_run']);
        $this->assertSame('After update', $content['ledger']['content_by_column_id'][0]);
        $this->assertSame(WorkflowStatus::NONE->value, $content['meta']['current_status']);
        $this->assertFalse($content['meta']['returned_to_draft']);
        $this->assertSame(1, $content['meta']['change_count']);
    }

    #[Test]
    public function it_returns_pending_inspection_ledgers_to_draft_when_updated(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'version' => 1,
            'content' => [0 => 'Before review fix'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);
        $updatedLedger = clone $ledger;
        $updatedLedger->status = WorkflowStatus::DRAFT;
        $updatedLedger->content = [0 => 'After review fix'];

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->expects()
            ->previewLedgerUpdateForApi($ledger, [
                'content_patch' => [0 => 'After review fix'],
                'comment' => '差し戻し内容を反映',
            ], null)
            ->andReturn([
                'ledger' => $ledger,
                'content_patch' => [0 => 'After review fix'],
                'comment' => '差し戻し内容を反映',
                'new_content' => [0 => 'After review fix'],
                'changed_columns' => [[
                    'column_id' => 0,
                    'column_name' => 'test_field',
                    'before' => 'Before review fix',
                    'after' => 'After review fix',
                ]],
                'previous_status' => WorkflowStatus::PENDING_INSPECTION->value,
                'returns_to_draft_on_save' => true,
            ]);
        $this->expectLedgerUpdate($ledger, [
            'content_patch' => [0 => 'After review fix'],
            'comment' => '差し戻し内容を反映',
        ], $updatedLedger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After review fix"}',
            'comment' => '差し戻し内容を反映',
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(WorkflowStatus::DRAFT->value, $content['ledger']['workflow']['status']);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION->value, $content['meta']['previous_status']);
        $this->assertTrue($content['meta']['returned_to_draft']);
    }

    #[Test]
    public function it_returns_pending_approval_ledgers_to_draft_when_updated(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_APPROVAL,
            'version' => 1,
            'content' => [0 => 'Before approval fix'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);
        $updatedLedger = clone $ledger;
        $updatedLedger->status = WorkflowStatus::DRAFT;
        $updatedLedger->content = [0 => 'After approval fix'];

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->expects()
            ->previewLedgerUpdateForApi($ledger, [
                'content_patch' => [0 => 'After approval fix'],
                'comment' => '承認前の修正を反映',
            ], null)
            ->andReturn([
                'ledger' => $ledger,
                'content_patch' => [0 => 'After approval fix'],
                'comment' => '承認前の修正を反映',
                'new_content' => [0 => 'After approval fix'],
                'changed_columns' => [[
                    'column_id' => 0,
                    'column_name' => 'test_field',
                    'before' => 'Before approval fix',
                    'after' => 'After approval fix',
                ]],
                'previous_status' => WorkflowStatus::PENDING_APPROVAL->value,
                'returns_to_draft_on_save' => true,
            ]);
        $this->expectLedgerUpdate($ledger, [
            'content_patch' => [0 => 'After approval fix'],
            'comment' => '承認前の修正を反映',
        ], $updatedLedger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After approval fix"}',
            'comment' => '承認前の修正を反映',
        ]));

        $this->assertFalse($response->isError());

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(WorkflowStatus::DRAFT->value, $content['ledger']['workflow']['status']);
        $this->assertSame(WorkflowStatus::PENDING_APPROVAL->value, $content['meta']['previous_status']);
        $this->assertTrue($content['meta']['returned_to_draft']);
    }

    #[Test]
    public function it_rejects_invalid_column_ids(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before update'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->expects()
            ->previewLedgerUpdateForApi($ledger, [
                'content_patch' => [999 => 'Unknown column'],
                'comment' => null,
            ], null)
            ->andThrow(ValidationException::withMessages([
                'content_patch' => ['Unknown column definition id(s): 999'],
            ]));

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"999":"Unknown column"}',
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('Unknown column definition id(s): 999', $response->content());
    }

    #[Test]
    public function it_rejects_tag_update_inputs_for_the_initial_mcp_contract(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before update'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->expectLedgerLookup($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After update"}',
            'tag_operation' => 'replace',
            'tag_values' => ['urgent'],
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('タグ更新はまだ初期のMCP更新契約ではサポートされていません', $response->content());
    }

    #[Test]
    public function it_rejects_updates_and_previews_without_view_ledgers(): void
    {
        $this->assertUpdatesAndPreviewsDeniedWithout('view_ledgers');
    }

    #[Test]
    public function it_rejects_updates_and_previews_without_update_ledgers(): void
    {
        $this->assertUpdatesAndPreviewsDeniedWithout('update_ledgers');
    }

    private function assertUpdatesAndPreviewsDeniedWithout(string $permission): void
    {
        $this->role->revokePermissionTo($permission);
        app(TenantAccessService::class)->clearAllCache();
        app(UserService::class)->flushAllUserPermissionsCache();
        $service = app(LedgerService::class);
        $ledger = $service->saveDirectly(null, $this->directLedgerDefine->id, [0 => 'Before'], [], $this->user->id);

        foreach ([false, true] as $dryRun) {
            $response = (new UpdateLedgerTool($service))->handle(new Request([
                'ledger_id' => $ledger->id,
                'content_patch' => '{"0":"After"}',
                'dry_run' => $dryRun,
            ]));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('アクセス権限がありません', (string) $response->content());
        }
        $this->assertSame('Before', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function it_rejects_updates_without_write_permission(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before update'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->expectLedgerLookup($ledger);
        // update_ledgers は残し、フォルダの権限だけを外す
        RoleFolderPermission::query()->where('role_id', $this->role->id)->delete();
        app(UserService::class)->flushAllUserPermissionsCache();

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After update"}',
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('アクセス権限がありません', $response->content());
    }

    #[Test]
    public function it_rejects_approved_ledgers(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::APPROVED,
            'content' => [0 => 'Approved content'],
            'content_attached' => [0 => []],
        ])->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'latestDiff',
        ]);

        $this->expectLedgerLookup($ledger);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"Should fail"}',
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('承認済み', $response->content());
    }

    #[Test]
    public function it_rejects_update_and_dry_run_with_the_import_number_while_a_csv_import_is_running(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before'],
            'content_attached' => [0 => []],
        ])->load(['define', 'define.folder', 'define.folder.ancestors', 'define.tags', 'latestDiff']);

        foreach ([false, true] as $dryRun) {
            $this->expectLedgerLookup($ledger);
            // 判定は LedgerService の入口にあり、プレビューも更新も同じ例外を投げる
            $this->ledgerService->expects('previewLedgerUpdateForApi')
                ->andThrow(new LedgerImportInProgressException(77));
            $this->ledgerService->shouldNotReceive('updateLedgerForApi');

            $response = $this->tool->handle(new Request([
                'ledger_id' => $ledger->id,
                'content_patch' => '{"0":"After"}',
                'dry_run' => $dryRun,
            ]));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('#77', $response->content());
            $this->assertStringContainsString(trans('ledger.mcp.import_in_progress', ['id' => 77]), $response->content());
        }
    }

    #[Test]
    public function the_service_entrance_refuses_preview_and_update_while_a_csv_import_is_running_and_writes_nothing(): void
    {
        $service = app(LedgerService::class);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Before'],
            'content_attached' => [],
        ]);
        $run = LedgerImportRun::create([
            'tenant_id' => $ledger->tenant_id,
            'ledger_define_id' => $this->directLedgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);

        foreach (['previewLedgerUpdateForApi' => [$ledger, ['content_patch' => [0 => 'After']]], 'updateLedgerForApi' => [$this->user, $ledger, ['content_patch' => [0 => 'After']]]] as $method => $args) {
            try {
                $service->{$method}(...$args);
                $this->fail("{$method} did not refuse.");
            } catch (LedgerImportInProgressException $e) {
                $this->assertSame($run->id, $e->ledgerImportId);
            }
        }
        $this->assertSame('Before', $ledger->fresh()->content[0]);
        $this->assertSame(0, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function it_updates_when_the_expected_latest_diff_id_matches(): void
    {
        $service = app(LedgerService::class);
        $ledger = $service->saveDirectly(null, $this->directLedgerDefine->id, [0 => 'Before'], [], $this->user->id);

        $response = (new UpdateLedgerTool($service))->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After"}',
            'expected_latest_diff_id' => (int) $ledger->latest_diff_id,
        ]));

        $this->assertFalse($response->isError());
        $this->assertSame('After', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function it_reports_expected_and_current_ids_and_writes_nothing_when_the_diff_id_moved(): void
    {
        $service = app(LedgerService::class);
        $ledger = $service->saveDirectly(null, $this->directLedgerDefine->id, [0 => 'Before'], [], $this->user->id);
        $stale = (int) $ledger->latest_diff_id;

        // 別の利用者が先に保存した
        $other = User::factory()->create();
        $service->saveDirectly($ledger->id, $this->directLedgerDefine->id, [0 => 'Theirs'], [], $other->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;

        $response = (new UpdateLedgerTool($service))->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"Mine"}',
            'expected_latest_diff_id' => $stale,
        ]));

        $this->assertTrue($response->isError());

        $message = $response->content();
        $this->assertStringContainsString('期待 '.$stale, $message);
        $this->assertStringContainsString('現在 '.$current, $message);
        $this->assertStringContainsString(trans('ledger.import_change_source.edit'), $message);
        $this->assertStringContainsString('test_field', $message);
        $this->assertStringContainsString('GetLedgerDetailTool', $message);

        $this->assertSame('Theirs', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(2, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function it_reports_the_same_conflict_for_dry_run_and_writes_nothing(): void
    {
        $service = app(LedgerService::class);
        $ledger = $service->saveDirectly(null, $this->directLedgerDefine->id, [0 => 'Before'], [], $this->user->id);
        $stale = (int) $ledger->latest_diff_id;
        $service->saveDirectly($ledger->id, $this->directLedgerDefine->id, [0 => 'Theirs'], [], User::factory()->create()->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;

        $response = (new UpdateLedgerTool($service))->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"Mine"}',
            'dry_run' => true,
            'expected_latest_diff_id' => $stale,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('期待 '.$stale, $response->content());
        $this->assertStringContainsString('現在 '.$current, $response->content());
        $this->assertSame('Theirs', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(2, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function it_updates_without_the_version_argument_like_before(): void
    {
        $service = app(LedgerService::class);
        $ledger = $service->saveDirectly(null, $this->directLedgerDefine->id, [0 => 'Before'], [], $this->user->id);
        $service->saveDirectly($ledger->id, $this->directLedgerDefine->id, [0 => 'Theirs'], [], User::factory()->create()->id);

        $response = (new UpdateLedgerTool($service))->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"Mine"}',
        ]));

        $this->assertFalse($response->isError());
        $this->assertSame('Mine', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(3, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function it_rejects_a_non_numeric_expected_latest_diff_id_without_checking_the_version(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before'],
            'content_attached' => [0 => []],
        ])->load(['define', 'define.folder', 'define.folder.ancestors', 'define.tags', 'latestDiff']);

        $this->expectLedgerLookup($ledger);
        $this->ledgerService->shouldNotReceive('previewLedgerUpdateForApi');
        $this->ledgerService->shouldNotReceive('updateLedgerForApi');

        $response = $this->tool->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"0":"After"}',
            'expected_latest_diff_id' => 'abc',
        ]));

        $this->assertTrue($response->isError());
        $this->assertSame(trans('ledger.mcp.expected_latest_diff_id_invalid'), (string) $response->content());
    }

    #[Test]
    public function patching_a_later_column_of_a_short_stored_record_keeps_every_value_in_place(): void
    {
        $service = app(LedgerService::class);
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '場所', 'type' => 'text', 'order' => 2],
            ],
        ]);
        $ledger = $service->saveDirectly(null, $define->id, [0 => 'A', 1 => 'B'], [], $this->user->id);
        $define->update(['column_define' => [
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
            ['id' => 1, 'name' => '場所', 'type' => 'text', 'order' => 2],
            ['id' => 8, 'name' => '備考', 'type' => 'text', 'order' => 3],
        ]]);

        $response = (new UpdateLedgerTool($service))->handle(new Request([
            'ledger_id' => $ledger->id,
            'content_patch' => '{"8":"Z"}',
        ]));

        $this->assertFalse($response->isError());
        $content = Ledger::find($ledger->id)->content;
        $this->assertSame('B', $content[1]);
        $this->assertSame('', $content[2]);
        $this->assertSame('Z', $content[8]);
    }

    private function expectLedgerLookup(Ledger $ledger): void
    {
        $this->ledgerService->expects('getLedgerForApi')
            ->withArgs(
                fn ($candidate) => $candidate instanceof Ledger
                    && $candidate->getKey() === $ledger->getKey()
            )
            ->andReturn($ledger);
    }

    /**
     * @param  array{content_patch: array<int, string>, comment: ?string}  $payload
     */
    private function expectLedgerUpdate(Ledger $ledger, array $payload, Ledger $updatedLedger, ?int $expectedLatestDiffId = null): void
    {
        $this->ledgerService->expects('updateLedgerForApi')
            ->withArgs(
                fn ($user, $candidate, $candidatePayload, $candidateExpected = null) => $user instanceof User
                    && $candidate instanceof Ledger
                    && $candidate->getKey() === $ledger->getKey()
                    && $candidatePayload === $payload
                    && $candidateExpected === $expectedLatestDiffId
            )
            ->andReturn($updatedLedger);
    }
}
