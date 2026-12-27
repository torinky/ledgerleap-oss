<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳フォーム v2 の添付の一覧（#526 F5）の、サーバ側の入口。
 * 保存済みの行の内容と、処理の状態の追いかけと再試行が、このレコードの添付だけに働くことを確かめる。
 */
class FormAttachmentTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $editor;

    protected Ledger $ledger;

    protected Ledger $otherLedger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        $this->editor = User::factory()->create(['name' => '点検 一郎']);
        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        $role = Role::findOrCreate('form-attachment-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $this->editor->assignRole($role);

        $folder = Folder::create(['title' => 'F5', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->editor->id, 'modifier_id' => $this->editor->id]);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->editor->id,
        ]);

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [new ColumnDefine((object) [
                'id' => 0, 'name' => '写真', 'type' => 'files', 'order' => 1, 'required' => false,
                'unique' => false, 'options' => [], 'group' => '添付', 'file' => null, 'sort_index' => null,
            ])],
        ]);

        $this->ledger = $this->ledgerWithFile($define, 'abc123.jpg', '擦れ跡.jpg', AttachedFileStatus::OCR_FAILED);
        $this->otherLedger = $this->ledgerWithFile($define, 'zzz999.jpg', '別の記録.jpg', AttachedFileStatus::COMPLETED);

        $this->actingAs($this->editor);
    }

    private function ledgerWithFile(LedgerDefine $define, string $hash, string $name, AttachedFileStatus $status): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => [$hash => $name]],
        ]);

        AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $define->id,
            'column_id' => 0,
            'filename' => $name,
            'hashedbasename' => $hash,
            'mime' => 'image/jpeg',
            'size' => 2048,
            'status' => $status,
            'creator_id' => $this->editor->id,
        ]);

        return $ledger;
    }

    #[Test]
    public function saved_rows_carry_the_name_the_uploader_and_the_status_group(): void
    {
        $rows = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->instance()->formAttachmentRows(0);

        $this->assertCount(1, $rows);
        $this->assertSame('擦れ跡.jpg', $rows[0]['name']);
        $this->assertSame('点検 一郎', $rows[0]['by']);
        $this->assertSame('err', $rows[0]['group']);
        $this->assertSame(2048, $rows[0]['size']);
        $this->assertNotNull($rows[0]['thumb'], 'OCR の失敗でも、画像のサムネイルは作れているので出す');
    }

    #[Test]
    public function an_image_whose_thumbnail_failed_or_has_not_started_gets_a_type_tile_not_a_thumbnail(): void
    {
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id]);

        foreach ([AttachedFileStatus::THUMBNAIL_FAILED, AttachedFileStatus::INITIAL_PROCESSING] as $status) {
            $file->update(['status' => $status]);

            $this->assertNull($component->instance()->formAttachmentRows(0)[0]['thumb'], "{$status->value} の画像にサムネイルは出さない（種類の札にする）");
        }
    }

    #[Test]
    public function the_state_poll_returns_only_files_of_this_record(): void
    {
        $own = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $foreign = AttachedFile::where('ledger_id', $this->otherLedger->id)->firstOrFail();

        $states = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->instance()->refreshAttachmentStates([$own->id, $foreign->id, 999999]);

        $this->assertSame([$own->id], array_keys($states));
        $this->assertSame('err', $states[$own->id]['group']);
    }

    #[Test]
    public function retry_works_on_own_files_and_refuses_files_of_other_records(): void
    {
        $own = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $foreign = AttachedFile::where('ledger_id', $this->otherLedger->id)->firstOrFail();

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id]);

        $this->assertNull($component->instance()->retryAttachment($foreign->id));
        $this->assertSame(AttachedFileStatus::COMPLETED, $foreign->fresh()->status, '他の記録の添付は触らない');

        $state = $component->instance()->retryAttachment($own->id);
        $this->assertNotNull($state);
        $this->assertNotSame('err', $state['group'], 'やり直した添付は失敗の群に残らない');
    }

    #[Test]
    public function a_user_without_update_permission_cannot_open_the_form_or_retry(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer);

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->assertForbidden();
    }

    #[Test]
    public function saving_tells_the_attachment_list_to_swap_unsaved_rows_for_saved_ones(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('saveDirectly')
            ->assertDispatched('ll-attachments-saved', fn (string $event, array $params): bool => ($params['formId'] ?? '') !== '');
    }

    #[Test]
    public function removing_an_attachment_changes_nothing_until_the_record_is_saved(): void
    {
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $contentBefore = $this->ledger->fresh()->content;

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('handleFileRemoval', 0, 'abc123.jpg');

        $this->assertNotSoftDeleted('attached_files', ['id' => $file->id]);
        $this->assertSame($contentBefore, $this->ledger->fresh()->content, '保存するまで、記録の内容は変わらない');
    }

    #[Test]
    public function cancelling_a_removal_keeps_the_attachment_when_the_record_is_saved(): void
    {
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('handleFileRemoval', 0, 'abc123.jpg')
            ->call('cancelFileRemoval', 0, 'abc123.jpg')
            ->call('saveDirectly');

        $this->assertNotSoftDeleted('attached_files', ['id' => $file->id]);
        $this->assertArrayHasKey('abc123.jpg', $this->ledger->fresh()->content[0]);
    }

    #[Test]
    public function the_files_column_renders_a_camera_input_for_narrow_widths(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->assertSeeHtml('data-ll-files-camera')
            ->assertSeeHtml('capture="environment"')
            ->assertSee(__('ledger.form_v2.files.take_photo'));
    }

    #[Test]
    public function the_save_confirm_lists_the_attachment_marked_for_removal(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('handleFileRemoval', 0, 'abc123.jpg')
            ->call('openSaveConfirm', 'save')
            ->assertSet('confirmingEdit', true)
            ->assertSee('擦れ跡.jpg')
            ->assertSee(__('ledger.form_v2.confirm_files_removed', ['names' => '擦れ跡.jpg']));
    }

    #[Test]
    public function cancelling_a_pending_attachment_asks_in_a_dialog_that_says_it_stays_in_the_activity_log(): void
    {
        LedgerImportAttachment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $this->ledger->id,
            'column_id' => 0,
            'filename' => '準備中.pdf',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'ledger_import_id' => 555,
        ]);

        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // ブラウザ標準の confirm() でなく、このアプリのダイアログ（モック #cancel-pending-modal）。活動記録に残ることを先に伝える
        $this->assertStringContainsString('data-ll-pending-cancel-modal', $html);
        $this->assertStringContainsString('data-ll-pending-cancel-apply', $html);
        $this->assertStringNotContainsString('confirm(', $html);
        $this->assertStringContainsString('取り下げたことは活動記録に残ります', $html);
    }

    #[Test]
    public function a_removal_is_a_soft_delete_at_save_and_the_stored_file_stays_for_rollback(): void
    {
        Storage::fake('public');
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        Storage::disk('public')->put($file->path, 'bytes');

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('handleFileRemoval', 0, 'abc123.jpg')
            ->call('saveDirectly');

        $this->assertSoftDeleted('attached_files', ['id' => $file->id]);
        Storage::disk('public')->assertExists($file->path);
    }

    #[Test]
    public function cancelling_a_removal_ignores_a_name_this_record_does_not_hold(): void
    {
        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->call('handleFileRemoval', 0, 'abc123.jpg')
            ->call('cancelFileRemoval', 0, 'zzz999.jpg');

        $this->assertSame(['abc123.jpg'], $component->get('deletedContent')[0], '他の記録の名前では、積みを戻さない');
    }

    #[Test]
    public function every_save_button_is_locked_while_an_upload_is_in_progress(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // 保存系のボタン（広い幅と狭い幅の両方）を、1 つずつ取り出して、すべてがロールの条件を持つことを確かめる。
        // 属性の値の中の「>」（uploadingTotal() > 0）で、タグを途中で切らない。
        preg_match_all('/<button\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*data-ll-save-action(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/s', $html, $buttons);
        $this->assertNotEmpty($buttons[0]);
        foreach ($buttons[0] as $tag) {
            $this->assertStringContainsString('x-bind:disabled="uploadingTotal() > 0', $tag, '保存系のボタンが、アップロード中でも無効にならない: '.$tag);
        }
        $this->assertStringContainsString('data-ll-upload-block', $html, '押せない理由を、保存バーに出す');
    }

    #[Test]
    public function a_client_cannot_point_the_form_at_another_record_by_rewriting_the_ledger_id(): void
    {
        $foreign = AttachedFile::where('ledger_id', $this->otherLedger->id)->firstOrFail();

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id]);

        // ledgerId は #[Locked]。ブラウザからの書き換えは拒まれる。
        $thrown = false;
        try {
            $component->set('ledgerId', $this->otherLedger->id);
        } catch (CannotUpdateLockedPropertyException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'ledgerId を書き換えられてはならない');
    }

    #[Test]
    public function the_attachment_actions_follow_the_opened_record_even_if_ledger_id_were_rewritten(): void
    {
        $foreign = AttachedFile::where('ledger_id', $this->otherLedger->id)->firstOrFail();
        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id]);

        // 万一書き換えられた場合の多層防御を確かめる。Livewire の外から、無理に別の記録の ID を入れる。
        $instance = $component->instance();
        (new \ReflectionProperty($instance, 'ledgerId'))->setValue($instance, $this->otherLedger->id);

        $this->assertSame([], $instance->refreshAttachmentStates([$foreign->id]), '開いた記録（ledgerRecord）でなく ledgerId で絞っていると、他の記録の添付が返る');
        $this->assertNull($instance->retryAttachment($foreign->id));
        $this->assertSame([], $instance->formAttachmentRows(0) === [] ? [] : array_filter($instance->formAttachmentRows(0), fn ($row) => $row['id'] === $foreign->id));
    }

    #[Test]
    public function retry_only_runs_for_files_that_failed(): void
    {
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $file->update(['status' => AttachedFileStatus::COMPLETED]);

        $result = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->instance()->retryAttachment($file->id);

        $this->assertNull($result, '完了済みの添付は、再処理に戻さない');
        $this->assertSame(AttachedFileStatus::COMPLETED, $file->fresh()->status);
    }

    #[Test]
    public function retry_is_refused_when_the_user_may_no_longer_update(): void
    {
        $file = AttachedFile::where('ledger_id', $this->ledger->id)->firstOrFail();
        $component = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id]);

        Gate::before(fn ($user, $ability) => $ability === 'update' ? false : null);

        $this->assertNull($component->instance()->retryAttachment($file->id));
        $this->assertSame(AttachedFileStatus::OCR_FAILED, $file->fresh()->status, '更新の権限が無ければ、状態を変えない');
    }
}
