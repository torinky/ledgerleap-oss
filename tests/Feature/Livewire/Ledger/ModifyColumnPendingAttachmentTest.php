<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Livewire\Ledger\ModifyColumn;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 スプリント 4b: 編集画面での添付待ちの取り下げ。
 */
class ModifyColumnPendingAttachmentTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $editorUser;

    protected LedgerDefine $ledgerDefine;

    protected Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        $this->editorUser = User::factory()->create();

        $role = Role::firstOrCreate(['name' => 'pending-attachment-editor', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']));
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'update_ledgers', 'guard_name' => 'web']));
        $this->editorUser->assignRole($role);

        $fileColumn = new ColumnDefine((object) [
            'id' => 0,
            'name' => 'Attachment',
            'type' => 'files',
            'order' => 1,
            'required' => false,
            'unique' => false,
            'options' => [],
            'group' => 'Files',
            'file' => null,
            'sort_index' => null,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [$fileColumn],
        ]);

        if ($this->ledgerDefine->folder) {
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $this->ledgerDefine->folder_id,
                'permission' => FolderPermissionType::WRITE,
                'modifier_id' => $this->editorUser->id,
            ]);
        }

        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => []],
            'content_attached' => [0 => []],
        ]);
    }

    #[Test]
    public function editor_who_did_not_run_the_import_can_cancel_a_pending_attachment(): void
    {
        $pending = LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $this->ledger->id,
            'column_id' => 0,
            'filename' => '写真1.jpg',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        $this->actingAs($this->editorUser);

        Livewire::test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])
            ->assertSet('pendingAttachmentsByColumn.0.0.filename', '写真1.jpg')
            ->call('cancelPendingAttachment', $pending->id)
            ->assertHasNoErrors();

        $this->assertSame(
            LedgerImportAttachmentStatus::CANCELLED,
            $pending->fresh()->status
        );

        $this->assertDatabaseHas((new Activity)->getTable(), [
            'event' => 'pending_attachment_cancelled',
            'subject_id' => $this->ledger->id,
            'causer_id' => $this->editorUser->id,
        ]);
    }

    #[Test]
    public function cancelled_pending_attachment_no_longer_appears_in_the_pending_list(): void
    {
        $pending = LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $this->ledger->id,
            'column_id' => 0,
            'filename' => '写真1.jpg',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        $this->actingAs($this->editorUser);

        Livewire::test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])
            ->call('cancelPendingAttachment', $pending->id)
            ->assertSet('pendingAttachmentsByColumn', []);
    }

    #[Test]
    public function a_pending_attachment_belonging_to_another_record_cannot_be_cancelled(): void
    {
        $otherLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => []],
            'content_attached' => [0 => []],
        ]);

        $pendingOnOtherLedger = LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $otherLedger->id,
            'column_id' => 0,
            'filename' => '他レコードの添付.jpg',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        $this->actingAs($this->editorUser);

        Livewire::test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])
            ->call('cancelPendingAttachment', $pendingOnOtherLedger->id);

        $this->assertSame(
            LedgerImportAttachmentStatus::PENDING,
            $pendingOnOtherLedger->fresh()->status,
            '別レコードの添付待ちを取り下げてはならない'
        );
    }

    #[Test]
    public function a_user_without_edit_permission_cannot_cancel_a_pending_attachment(): void
    {
        $pending = LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $this->ledger->id,
            'column_id' => 0,
            'filename' => '写真1.jpg',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        // 閲覧権限だけを持つ利用者（編集画面を開くこと自体は view 権限で通る実装のため、
        // Livewire アクションの再検証（Gate::denies('update', ...)）を直接確かめる）。
        $viewerRole = Role::firstOrCreate(['name' => 'pending-attachment-viewer', 'guard_name' => 'web']);
        $viewerRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']));
        $viewerUser = User::factory()->create();
        $viewerUser->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $this->ledgerDefine->folder_id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $this->editorUser->id,
        ]);

        $this->actingAs($viewerUser);

        Livewire::test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])
            ->call('cancelPendingAttachment', $pending->id);

        $this->assertSame(
            LedgerImportAttachmentStatus::PENDING,
            $pending->fresh()->status,
            '編集権限の無い利用者は取り下げられない'
        );
    }
}
