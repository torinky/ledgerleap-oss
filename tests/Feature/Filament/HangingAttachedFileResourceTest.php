<?php

namespace Tests\Feature\Filament;

use App\Enums\AttachedFileStatus;
use App\Filament\Resources\HangingAttachedFileResource;
use App\Filament\Resources\HangingAttachedFileResource\Pages\ListHangingAttachedFiles;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(HangingAttachedFileResource::class)]
class HangingAttachedFileResourceTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = true;

    protected Tenant $tenant;

    protected User $adminUser;

    protected User $orgAdminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->bootstrap();

        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = tenant();
        tenancy()->initialize($this->tenant);

        // 権限を作る（Super Admin は全権限、Organization Admin は manage_attachments のみ）
        foreach (
            [
                'manage_attachments' => '添付ファイルの高度な管理（VLM再処理等）ができる',
                'bulk_retry_attachments' => '添付ファイルをまとめて再処理できる',
            ] as $name => $description
        ) {
            Permission::updateOrCreate(['name' => $name, 'guard_name' => 'web'], ['description' => $description]);
        }

        $superAdminRole = Role::updateOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $superAdminRole->givePermissionTo(['manage_attachments', 'bulk_retry_attachments']);

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($superAdminRole);

        // 閲覧・行単位のみの運用者（一括なし）
        $orgAdminRole = Role::updateOrCreate(['name' => 'Organization Admin', 'guard_name' => 'web']);
        $orgAdminRole->givePermissionTo(['manage_attachments']);

        $this->orgAdminUser = User::factory()->create();
        $this->orgAdminUser->assignRole($orgAdminRole);

        // 両ユーザーにテナントアクセスを付与
        $this->grantTenantAccess($this->adminUser, $this->tenant);
        $this->grantTenantAccess($this->orgAdminUser, $this->tenant);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    private function makeLedgerContext(): array
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        return [$folder, $ledgerDefine, $user, $ledger];
    }

    private function makeFile(array $context, array $overrides): AttachedFile
    {
        [$folder, $ledgerDefine, $user, $ledger] = $context;
        $tid = $this->tenant->id;
        $hashed = bin2hex(random_bytes(8)).'.png';

        $defaults = [
            'tenant_id' => $tid,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'column_id' => 9,
            'filename' => 'hand_writing_01.png',
            'hashedbasename' => $hashed,
            'mime' => 'image/png',
            'path' => "tenants/{$tid}/Ledger/Attachments/{$ledgerDefine->id}/{$hashed}",
            'size' => 1000,
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'retry_count' => 0,
            'last_retried_at' => null,
        ];

        $row = array_merge($defaults, $overrides);
        $row['created_at'] = $row['created_at']->format('Y-m-d H:i:s');
        $row['updated_at'] = $row['updated_at']->format('Y-m-d H:i:s');
        if (isset($row['processing_finalized_at']) && $row['processing_finalized_at'] !== null) {
            $row['processing_finalized_at'] = $row['processing_finalized_at']->format('Y-m-d H:i:s');
        }

        $id = DB::table('attached_files')->insertGetId($row);

        return AttachedFile::query()->where('attached_files.id', $id)->firstOrFail();
    }

    #[Test]
    public function it_lists_stuck_records_beyond_threshold(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->assertCanSeeTableRecords([$file]);
    }

    #[Test]
    public function filename_click_dispatches_open_file_inspector(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->callTableColumnAction('filename', $file->id)
            ->assertDispatched('open-file-inspector', id: $file->id);
    }

    #[Test]
    public function footer_embeds_file_inspector_component(): void
    {
        $this->actingAs($this->adminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->assertSee('attached-file.file-inspector', false);
    }

    #[Test]
    public function table_shows_threshold_notice(): void
    {
        $this->actingAs($this->adminUser);

        $minutes = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->assertSee(__('attached_file.hang_monitor.threshold_notice', ['minutes' => $minutes]), false);
    }

    #[Test]
    public function empty_state_mentions_fix_on_status_inconsistency_tab(): void
    {
        $this->actingAs($this->adminUser);

        $component = Livewire::test(ListHangingAttachedFiles::class)
            ->set('activeTab', 'status_inconsistency')
            ->loadTable();

        $html = $component->html();
        $this->assertStringContainsString(
            __('attached_file.hang_monitor.empty_status_inconsistency'),
            $html,
        );
    }

    #[Test]
    public function inspector_cannot_open_file_from_inaccessible_tenant(): void
    {
        $context = $this->makeLedgerContext();

        $otherTenant = Tenant::create(['id' => 'other-tenant-for-inspector-guard-test']);
        $otherHashed = bin2hex(random_bytes(8)).'.png';
        $otherId = DB::table('attached_files')->insertGetId([
            'tenant_id' => $otherTenant->id,
            'ledger_id' => $context[3]->id,
            'ledger_define_id' => $context[1]->id,
            'column_id' => 9,
            'filename' => 'other_tenant_inspector.png',
            'hashedbasename' => $otherHashed,
            'mime' => 'image/png',
            'path' => "tenants/{$otherTenant->id}/Ledger/Attachments/{$context[1]->id}/{$otherHashed}",
            'size' => 1000,
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $context[2]->id,
            'modifier_id' => $context[2]->id,
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'created_at' => CarbonImmutable::now()->subHours(3)->format('Y-m-d H:i:s'),
            'updated_at' => CarbonImmutable::now()->subHours(3)->format('Y-m-d H:i:s'),
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'retry_count' => 0,
            'last_retried_at' => null,
        ]);

        $this->actingAs($this->adminUser);

        // 本番の Filament パネルはテナンシーを初期化しない。
        // TenantScope が効いた状態だと openInspector 内の find() が別テナント行を
        // そもそも返さず、in_array ガードに到達しないため、ここで文脈を外して検証する。
        tenancy()->end();

        try {
            Livewire::test(ListHangingAttachedFiles::class)
                ->call('openInspector', $otherId)
                ->assertNotDispatched('open-file-inspector');
        } finally {
            tenancy()->initialize($this->tenant);
        }
    }

    #[Test]
    public function it_does_not_list_records_within_threshold(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subMinutes(5),
            'updated_at' => CarbonImmutable::now()->subMinutes(5),
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->assertDontSee($file->filename);
    }

    #[Test]
    public function it_filters_records_by_tab_category(): void
    {
        $context = $this->makeLedgerContext();
        $stuck = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'filename' => 'stuck_01.png',
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);
        $inconsistent = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'vlm',
            'filename' => 'inconsistent_01.png',
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $this->actingAs($this->adminUser);

        // すべてタブではカテゴリ列が各行で正しく表示される（categoryOf の純 PHP 判定）。
        // 「処理中停滞」はタブバーと行のカテゴリ列の 2 箇所に現れる。
        // categoryOf が enum を誤比較して null を返す回帰時は行の分が消え、1 回だけになる。
        $component = Livewire::test(ListHangingAttachedFiles::class)
            ->set('activeTab', 'all')
            ->loadTable()
            ->assertSee('stuck_01.png')
            ->assertSee('inconsistent_01.png');

        $html = $component->html();
        $this->assertSame(2, substr_count($html, __('attached_file.hang_monitor.category.stuck_processing')));
        $this->assertSame(2, substr_count($html, __('attached_file.hang_monitor.category.status_inconsistency')));

        // stuck_processing タブでは停滞レコードだけが見える
        Livewire::test(ListHangingAttachedFiles::class)
            ->set('activeTab', 'stuck_processing')
            ->loadTable()
            ->assertCanSeeTableRecords([$stuck])
            ->assertDontSee($inconsistent->filename);

        // status_inconsistency タブでは表記不整合レコードだけが見える
        Livewire::test(ListHangingAttachedFiles::class)
            ->set('activeTab', 'status_inconsistency')
            ->loadTable()
            ->assertCanSeeTableRecords([$inconsistent])
            ->assertDontSee($stuck->filename);
    }

    #[Test]
    public function it_hides_records_from_tenant_without_access(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        // アクセス可能テナントから除外する
        $this->allowTenantAccess();

        $this->actingAs($this->adminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->assertDontSee($file->filename);
    }

    #[Test]
    public function it_keeps_boundary_outside_tenant_context(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        // 別テナントに属するレコードを作る（テナント文脈外でも見えないこと）
        $otherTenant = Tenant::create(['id' => 'other-tenant-for-hanging-resource-test']);
        $otherHashed = bin2hex(random_bytes(8)).'.png';
        DB::table('attached_files')->insert([
            'tenant_id' => $otherTenant->id,
            'ledger_id' => $context[3]->id,
            'ledger_define_id' => $context[1]->id,
            'column_id' => 9,
            'filename' => 'other_tenant_file.png',
            'hashedbasename' => $otherHashed,
            'mime' => 'image/png',
            'path' => "tenants/{$otherTenant->id}/Ledger/Attachments/{$context[1]->id}/{$otherHashed}",
            'size' => 1000,
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $context[2]->id,
            'modifier_id' => $context[2]->id,
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'created_at' => CarbonImmutable::now()->subHours(3)->format('Y-m-d H:i:s'),
            'updated_at' => CarbonImmutable::now()->subHours(3)->format('Y-m-d H:i:s'),
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'retry_count' => 0,
            'last_retried_at' => null,
        ]);

        $this->actingAs($this->adminUser);

        tenancy()->end();

        try {
            Livewire::test(ListHangingAttachedFiles::class)
                ->loadTable()
                ->assertDontSee('other_tenant_file.png');
        } finally {
            tenancy()->initialize($this->tenant);
        }
    }

    #[Test]
    public function can_view_any_requires_manage_attachments(): void
    {
        $viewer = User::factory()->create();

        $this->grantTenantAccess($viewer, $this->tenant);
        $this->actingAs($viewer);

        $this->assertFalse(HangingAttachedFileResource::canViewAny());

        $this->actingAs($this->adminUser);

        $this->assertTrue(HangingAttachedFileResource::canViewAny());
    }

    #[Test]
    public function row_retry_dispatches_processing_and_increments_retry_count(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'mime' => 'application/pdf',
        ]);

        $this->actingAs($this->adminUser);

        Queue::fake();

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->callTableAction('retry', $file->id);

        Queue::assertPushed(ProcessAttachedFile::class);

        $this->assertSame(1, $file->fresh()->retry_count);
    }

    #[Test]
    public function row_retry_is_available_for_status_inconsistency_files(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'vlm',
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'mime' => 'application/pdf',
        ]);

        $this->actingAs($this->adminUser);

        Queue::fake();

        Livewire::test(ListHangingAttachedFiles::class)
            ->set('activeTab', 'status_inconsistency')
            ->loadTable()
            ->callTableAction('retry', $file->id);

        Queue::assertPushed(ProcessAttachedFile::class);

        $this->assertSame(1, $file->fresh()->retry_count);
    }

    #[Test]
    public function bulk_retry_requires_bulk_retry_attachments(): void
    {
        $context = $this->makeLedgerContext();
        $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        // 一括権限の無い運用者では一括アクションが出ない
        $this->actingAs($this->orgAdminUser);

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->assertActionDoesNotExist('bulkRetry');
    }

    #[Test]
    public function bulk_retry_rejects_selection_over_limit(): void
    {
        $context = $this->makeLedgerContext();
        $files = collect();
        for ($i = 0; $i < 25; $i++) {
            $files->push($this->makeFile($context, [
                'status' => AttachedFileStatus::VLM_PROCESSING->value,
                'processing_finalized_at' => null,
                'created_at' => CarbonImmutable::now()->subHours(3),
                'updated_at' => CarbonImmutable::now()->subHours(3),
                'filename' => "bulk_{$i}.png",
                'mime' => 'application/pdf',
            ]));
        }

        $this->actingAs($this->adminUser);

        Queue::fake();

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->callTableBulkAction('bulkRetry', $files->pluck('id')->all());

        Queue::assertNothingPushed();

        foreach ($files as $file) {
            $this->assertSame(0, $file->fresh()->retry_count);
        }
    }

    #[Test]
    public function bulk_retry_dispatches_all_within_limit(): void
    {
        $context = $this->makeLedgerContext();
        $files = collect();
        for ($i = 0; $i < 3; $i++) {
            $files->push($this->makeFile($context, [
                'status' => AttachedFileStatus::VLM_PROCESSING->value,
                'processing_finalized_at' => null,
                'created_at' => CarbonImmutable::now()->subHours(3),
                'updated_at' => CarbonImmutable::now()->subHours(3),
                'filename' => "bulk_ok_{$i}.png",
                'mime' => 'application/pdf',
            ]));
        }

        $this->actingAs($this->adminUser);

        Queue::fake();

        Livewire::test(ListHangingAttachedFiles::class)
            ->loadTable()
            ->callTableBulkAction('bulkRetry', $files->pluck('id')->all());

        Queue::assertPushed(ProcessAttachedFile::class, 3);

        foreach ($files as $file) {
            $this->assertSame(1, $file->fresh()->retry_count);
        }
    }
}
