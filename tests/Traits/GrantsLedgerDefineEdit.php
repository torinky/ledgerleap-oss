<?php

namespace Tests\Traits;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * 台帳定義の列を編集できる利用者にするヘルパ（#561）。
 *
 * `LedgerDefine\ModifyColumn` は書き込みの操作ごとに `LedgerDefinePolicy::update` を判定し直す。
 * 定義の更新の機能権限と、置き場所への書き込みの段の両方を与える。
 * 権限の有無そのものを検証するクラスでは使わない。
 */
trait GrantsLedgerDefineEdit
{
    protected function grantLedgerDefineEdit(User $user, Folder $folder): void
    {
        Permission::findOrCreate('update_ledger_defines', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::findOrCreate('ledger-define-editor', 'web')->givePermissionTo('update_ledger_defines');
        $user->assignRole($role);

        RoleFolderPermission::firstOrCreate(
            ['role_id' => $role->id, 'folder_id' => $folder->id],
            ['permission' => FolderPermissionType::WRITE->value, 'modifier_id' => $user->id],
        );

        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();
    }
}
