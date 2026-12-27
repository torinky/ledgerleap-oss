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
 * 記録を読める利用者にするヘルパ（view_ledgers とフォルダーの READ）。
 *
 * `$viewLedgers` と `$folder` で片方だけを与え、もう片方が無い利用者も作れる。
 */
trait GrantsLedgerRead
{
    protected function grantLedgerRead(User $user, ?Folder $folder, bool $viewLedgers = true, FolderPermissionType $permission = FolderPermissionType::READ): Role
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::findOrCreate('ledger-reader-'.$user->id, 'web');
        $role->syncPermissions($viewLedgers ? [Permission::findOrCreate('view_ledgers', 'web')] : []);
        $user->assignRole($role);
        RoleFolderPermission::query()->where('role_id', $role->id)->delete();
        if ($folder !== null) {
            RoleFolderPermission::create([
                'role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $permission, 'modifier_id' => $user->id,
            ]);
        }

        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();

        return $role;
    }
}
