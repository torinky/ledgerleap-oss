<?php

namespace Tests\Feature\Api;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class LedgerReadUpdateApiTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $writerUser;

    private User $viewerUser;

    private User $inspectorUser;

    private Folder $folder;

    private LedgerDefine $workflowLedgerDefine;

    private LedgerDefine $directLedgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        Queue::fake();

        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->getTenant()->domains()->where('domain', 'localhost')->exists()) {
            $this->getTenant()->domains()->create(['domain' => 'localhost']);
        }

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        $writerRole = Role::findOrCreate('writer', 'web')->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $viewerRole = Role::findOrCreate('viewer', 'web')->givePermissionTo(['view_ledgers', 'update_ledgers']);

        $this->writerUser = User::factory()->create()->assignRole($writerRole);
        $this->viewerUser = User::factory()->create()->assignRole($viewerRole);
        $this->inspectorUser = User::factory()->create()->assignRole($writerRole);

        $this->folder = Folder::factory()->create(['title' => 'API Folder']);

        RoleFolderPermission::create([
            'role_id' => $writerRole->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
        ]);

        $this->workflowLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
        ]);

        $this->directLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
        ]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    #[Test]
    public function it_returns_a_single_ledger_for_update_confirmation(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'latest_diff_id' => 40,
            'content' => [0 => 'Current value'],
        ]);

        $response = $this->getJson(route('api.v1.ledgers.show', $ledger));

        $response->assertOk()
            ->assertJsonPath('data.id', $ledger->id)
            ->assertJsonPath('data.workflow.status', WorkflowStatus::NONE->value)
            ->assertJsonPath('data.workflow.editable', true)
            ->assertJsonPath('data.content_by_column_id.0', 'Current value')
            ->assertJsonPath('data.column_definitions.0.id', 0)
            ->assertJsonPath('data.version', 1)
            // #502 スプリント 1: 更新の版は latest_diff_id
            ->assertJsonPath('data.latest_diff_id', 40);
    }

    #[Test]
    public function user_without_read_permission_cannot_view_a_single_ledger(): void
    {
        $this->actingAs($this->viewerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Current value'],
        ]);

        $response = $this->getJson(route('api.v1.ledgers.show', $ledger));

        $response->assertForbidden();
    }

    #[Test]
    public function it_updates_a_non_workflow_ledger_via_patch(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Before update'],
            'content_attached' => [],
        ]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => 'After update'],
            'comment' => 'API patch update',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.workflow.status', WorkflowStatus::NONE->value)
            ->assertJsonPath('data.content_by_column_id.0', 'After update')
            ->assertJsonPath('meta.returned_to_draft', false);

        $ledger->refresh();

        $this->assertSame('After update', $ledger->content[0]);
        $this->assertSame(2, $ledger->version);
        $this->assertNotNull($ledger->latest_diff_id);
    }

    #[Test]
    public function it_returns_a_pending_inspection_ledger_to_draft_when_updated(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'version' => 1,
            'content' => [0 => 'Before review fix'],
            'content_attached' => [],
        ]);

        $latestDiff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'content' => [0 => 'Before review fix'],
            'column_define' => $this->workflowLedgerDefine->column_define,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'version' => 1,
            'inspector_id' => $this->inspectorUser->id,
            'requested_at' => now()->subHour(),
            'comments' => '確認して修正してください',
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
        ]);

        $ledger->update(['latest_diff_id' => $latestDiff->id]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => 'After review fix'],
            'comment' => '差し戻し内容を反映',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.workflow.status', WorkflowStatus::DRAFT->value)
            ->assertJsonPath('data.workflow.returns_to_draft_on_save', false)
            ->assertJsonPath('data.content_by_column_id.0', 'After review fix')
            ->assertJsonPath('meta.previous_status', WorkflowStatus::PENDING_INSPECTION->value)
            ->assertJsonPath('meta.current_status', WorkflowStatus::DRAFT->value)
            ->assertJsonPath('meta.returned_to_draft', true);

        $ledger->refresh();

        $this->assertSame(WorkflowStatus::DRAFT, $ledger->status);
        $this->assertSame('After review fix', $ledger->content[0]);
        $this->assertNotSame($latestDiff->id, $ledger->latest_diff_id);
    }

    #[Test]
    public function it_rejects_updates_to_approved_ledgers(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::APPROVED,
            'version' => 1,
            'content' => [0 => 'Approved content'],
        ]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => 'Should fail'],
        ]);

        $response->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This ledger is approved and cannot be updated via the initial REST update contract.'
            );
    }

    #[Test]
    public function updating_needs_both_update_ledgers_and_a_writable_folder(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'Before update'],
        ]);
        $patch = fn () => $this->patchJson(route('api.v1.ledgers.update', $ledger), ['content_patch' => [0 => 'After update']]);

        // update_ledgers はあるが、フォルダに書けない
        $this->actingAs($this->viewerUser, 'sanctum');
        $patch()->assertForbidden();

        // フォルダに書けるが、update_ledgers が無い
        Role::findByName('writer', 'web')->revokePermissionTo('update_ledgers');
        $this->actingAs($this->writerUser->fresh(), 'sanctum');
        $patch()->assertForbidden();
        $this->assertSame('Before update', Ledger::find($ledger->id)->content[0]);

        // 更新と書き込みができても、記録を読めなければ更新できない
        $writer = Role::findByName('writer', 'web');
        $writer->givePermissionTo('update_ledgers');
        $writer->revokePermissionTo('view_ledgers');
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        $this->actingAs($this->writerUser->fresh(), 'sanctum');
        $patch()->assertForbidden();
        $this->assertSame('Before update', Ledger::find($ledger->id)->content[0]);

        $writer->givePermissionTo('view_ledgers');
        app(TenantAccessService::class)->clearAllCache();
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->actingAs($this->writerUser->fresh(), 'sanctum');
        $patch()->assertOk();
    }

    #[Test]
    public function it_rejects_unknown_column_ids_in_content_patch(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::DRAFT,
            'version' => 1,
            'content' => [0 => 'Before update'],
        ]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [999 => 'Unknown column'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['content_patch']);
    }

    #[Test]
    public function it_rejects_tag_update_inputs_for_the_initial_rest_contract(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->workflowLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::DRAFT,
            'version' => 1,
            'content' => [0 => 'Before update'],
        ]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => 'After update'],
            'tag_operation' => 'replace',
            'tag_values' => ['urgent'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['tag_operation', 'tag_values']);
    }

    #[Test]
    public function it_rejects_a_patch_with_409_and_the_import_number_while_a_csv_import_is_running(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->directLedgerDefine->id,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => 'Before update'],
            'content_attached' => [],
        ]);
        $run = LedgerImportRun::create([
            'tenant_id' => $this->getTenant()->id,
            'ledger_define_id' => $this->directLedgerDefine->id,
            'user_id' => $this->viewerUser->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => LedgerImportStatus::RUNNING,
            'started_at' => now(),
        ]);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => 'After update'],
            'expected_latest_diff_id' => 999,
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('ledger_import_id', $run->id)
            ->assertJsonPath('message', __('ledger.mcp.import_in_progress', ['id' => $run->id]));
        $ledger->refresh();
        $this->assertSame('Before update', $ledger->content[0]);
        $this->assertSame(1, $ledger->version);
        $this->assertSame(0, LedgerDiff::where('ledger_id', $ledger->id)->count());

        // 取り込みが終われば更新できる
        $run->update(['status' => LedgerImportStatus::COMPLETED, 'finished_at' => now()]);
        $this->patchJson(route('api.v1.ledgers.update', $ledger), ['content_patch' => [0 => 'After update']])->assertOk();
    }

    #[Test]
    public function it_updates_when_the_expected_latest_diff_id_matches(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = $this->versionedLedger(['0' => '件名A']);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => '件名B'],
            'expected_latest_diff_id' => (int) $ledger->latest_diff_id,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.content_by_column_id.0', '件名B');

        $this->assertSame('件名B', Ledger::find($ledger->id)->content[0]);
    }

    #[Test]
    public function it_returns_409_with_the_conflict_details_when_the_latest_diff_id_moved(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = $this->versionedLedger(['0' => '件名A', '1' => '会議室A']);
        $stale = (int) $ledger->latest_diff_id;

        // 別の利用者が開催場所だけを先に保存した
        app(LedgerService::class)->saveDirectly(
            $ledger->id,
            $ledger->ledger_define_id,
            [0 => '件名A', 1 => '会議室B'],
            [],
            $this->inspectorUser->id,
        );
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;
        $this->assertNotSame($stale, $current);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => '件名B'],
            'expected_latest_diff_id' => $stale,
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('error', 'ledger_edit_conflict')
            ->assertJsonPath('message', __('ledger.edit_conflict.api_message'))
            ->assertJsonPath('expected_latest_diff_id', $stale)
            ->assertJsonPath('current_latest_diff_id', $current)
            ->assertJsonPath('changed_by.name', $this->inspectorUser->name)
            ->assertJsonPath('changed_by.source', 'edit')
            ->assertJsonPath('changed_by.ledger_import_id', 0)
            ->assertJsonFragment(['id' => 1, 'name' => '開催場所', 'kind' => 'theirs'])
            // patch で触った列は「自分だけが変更」になる（相手は触っていない）
            ->assertJsonFragment(['id' => 0, 'name' => '件名', 'kind' => 'mine'])
            // 画面の比較画面への導線は API に出さない
            ->assertJsonMissingPath('compare_url');

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('件名A', $fresh->content[0]);
        $this->assertSame('会議室B', $fresh->content[1]);
        $this->assertSame($current, (int) $fresh->latest_diff_id);
    }

    #[Test]
    public function it_updates_without_a_version_like_before_when_the_argument_is_omitted(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = $this->versionedLedger(['0' => '件名A']);
        $this->assertNotNull($ledger->latest_diff_id);

        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => '件名B'],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.content_by_column_id.0', '件名B');
    }

    #[Test]
    public function it_treats_a_missing_version_as_zero_and_conflicts_when_the_ledger_has_one(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $ledger = $this->versionedLedger(['0' => '件名A', '1' => '会議室A']);
        $current = (int) $ledger->latest_diff_id;

        // 版を読まずに更新しようとした（期待値 0）。今の行には版があるので衝突になる
        $response = $this->patchJson(route('api.v1.ledgers.update', $ledger), [
            'content_patch' => [0 => '件名B'],
            'expected_latest_diff_id' => 0,
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('error', 'ledger_edit_conflict')
            ->assertJsonPath('expected_latest_diff_id', 0)
            ->assertJsonPath('current_latest_diff_id', $current)
            // 読んだ時点の内容が分からないため、patch で触った列だけを「両方が変更」として返す
            ->assertJsonCount(1, 'changed_columns')
            ->assertJsonFragment(['id' => 0, 'name' => '件名', 'kind' => 'both']);

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('件名A', $fresh->content[0]);
        $this->assertSame($current, (int) $fresh->latest_diff_id);
    }

    #[Test]
    public function patching_a_later_column_of_a_short_stored_record_keeps_every_value_in_place(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');
        $ledger = $this->shortStoredLedger();

        $this->patchJson(route('api.v1.ledgers.update', $ledger), ['content_patch' => [8 => 'Z']])->assertOk();

        $content = Ledger::find($ledger->id)->content;
        $this->assertSame('A', $content[0]);
        $this->assertSame('B', $content[1]);
        $this->assertSame('', $content[2]);
        $this->assertSame('Z', $content[8]);
    }

    /**
     * 2 列で保存した記録の台帳定義へ、あとから列 ID 8 を足す。保存済みの content は 2 要素のまま残る（#595）。
     */
    private function shortStoredLedger(): Ledger
    {
        $ledger = $this->versionedLedger([0 => 'A', 1 => 'B']);
        $ledger->define->update(['column_define' => [
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'required' => false],
            ['id' => 1, 'name' => '開催場所', 'type' => 'text', 'order' => 2, 'required' => false],
            ['id' => 8, 'name' => '備考', 'type' => 'text', 'order' => 3, 'required' => false],
        ]]);
        $this->assertCount(2, json_decode((string) DB::table('ledgers')->where('id', $ledger->id)->value('content'), true));

        return $ledger;
    }

    /**
     * 2 列の台帳をサービスで作り、版の行を持つ状態で返す。
     *
     * @param  array<int|string, string>  $content
     */
    private function versionedLedger(array $content): Ledger
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'required' => false],
                ['id' => 1, 'name' => '開催場所', 'type' => 'text', 'order' => 2, 'required' => false],
            ],
        ]);

        return app(LedgerService::class)->saveDirectly(null, $define->id, $content, [], $this->writerUser->id);
    }
}
