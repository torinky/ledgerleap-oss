<?php

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\RollbackService;
use App\Services\UserService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

/**
 * 添付は、いったん保存したら実ファイルを消さない。外した添付は論理削除にとどめ、
 * 過去の版へのロールバックで元に戻せる（台帳フォーム再設計 #526、ロールバックの設計 W3-2-1 §7.1）。
 */
beforeEach(function () {
    $this->tenant = Tenant::firstOrCreate(['id' => 'test-tenant']);
    $this->tenant->domains()->firstOrCreate(['domain' => 'test.localhost']);
    tenancy()->initialize($this->tenant);

    $this->rootFolder = Folder::factory()->create(['title' => 'Root', 'tenant_id' => $this->tenant->id]);
    $this->rootFolder->saveAsRoot();

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $role = Role::findOrCreate('retention-editor', 'web');
    $this->user->assignRole($role);
    RoleFolderPermission::create([
        'role_id' => $role->id,
        'folder_id' => $this->rootFolder->id,
        'permission' => FolderPermissionType::WRITE->value,
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
    ]);
    app(UserService::class)->clearUserPermissionsCache($this->user);

    $this->define = LedgerDefine::create([
        'title' => 'Retention Test',
        'folder_id' => $this->rootFolder->id,
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
        'column_define' => [['id' => 0, 'name' => 'FileField', 'type' => 'files', 'order' => 0]],
        'tenant_id' => $this->tenant->id,
    ]);
});

test('a removed attachment is soft deleted and its file stays, so a rollback to the older version brings it back', function () {
    Bus::fake();
    Storage::fake('public');

    $hash = 'cafebabe12345678.pdf';
    $ledger = Ledger::create([
        'ledger_define_id' => $this->define->id,
        'content' => [0 => [$hash => 'keep.pdf']],
        'content_attached' => [0 => [$hash => ['meta' => ['content' => '本文']]]],
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
        'status' => WorkflowStatus::DRAFT,
        'version' => 1,
        'tenant_id' => $this->tenant->id,
    ]);
    $file = AttachedFile::factory()->forLedger($ledger)->create([
        'column_id' => 0,
        'hashedbasename' => $hash,
        'filename' => 'keep.pdf',
        'status' => AttachedFileStatus::COMPLETED,
        'contain_content' => true,
    ]);
    Storage::disk('public')->put($file->path, 'pdf bytes');

    $diffV1 = LedgerDiff::create([
        'ledger_id' => $ledger->id,
        'ledger_define_id' => $this->define->id,
        'content' => $ledger->content,
        'column_define' => $this->define->column_define,
        'version' => 1,
        'status' => WorkflowStatus::DRAFT,
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
        'completed_inspector_role_ids' => [],
        'completed_approver_role_ids' => [],
    ]);
    $ledger->update(['latest_diff_id' => $diffV1->id]);

    // 版 2: 添付を外す（保存で論理削除。実ファイルは消さない）
    $file->delete();
    $ledger->update(['content' => [0 => []], 'content_attached' => [0 => []], 'version' => 2]);

    expect(AttachedFile::withTrashed()->find($file->id)->trashed())->toBeTrue();
    Storage::disk('public')->assertExists($file->path);

    // 版 1 へロールバック
    app(RollbackService::class)->execute($ledger->refresh(), $diffV1, $this->user, '戻す', 2);

    $ledger->refresh();
    expect($ledger->content[0])->toHaveKey($hash);
    expect($ledger->content_attached[0] ?? [])->toHaveKey($hash); // 外した添付の項目も復元される（本文は再処理で取り戻す）
    expect(AttachedFile::find($file->id))->not->toBeNull(); // 論理削除した添付の行が戻る
    Storage::disk('public')->assertExists($file->path);
});
