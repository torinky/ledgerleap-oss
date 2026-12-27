<?php

namespace App\Observers;

use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;

class RoleFolderPermissionObserver
{
    protected WritableFolderRepository $writableFolderRepository;

    protected TenantAccessService $tenantAccessService;

    protected UserService $userService;

    public function __construct(WritableFolderRepository $writableFolderRepository, TenantAccessService $tenantAccessService, UserService $userService)
    {
        $this->writableFolderRepository = $writableFolderRepository;
        $this->tenantAccessService = $tenantAccessService;
        $this->userService = $userService;
    }

    public function created(RoleFolderPermission $roleFolderPermission): void
    {
        $this->tenantAccessService->clearAllCache();
        $this->userService->clearFolderPermissionCache();
        $this->clearFolderCacheForRoleUsers($roleFolderPermission->role);
    }

    public function updated(RoleFolderPermission $roleFolderPermission): void
    {
        $this->tenantAccessService->clearAllCache();
        $this->userService->clearFolderPermissionCache();
        $this->clearFolderCacheForRoleUsers($roleFolderPermission->role);

        if ($roleFolderPermission->wasChanged('role_id')) {
            $this->clearFolderCacheForRoleUsers(Role::find($roleFolderPermission->getOriginal('role_id')));
        }
    }

    public function deleted(RoleFolderPermission $roleFolderPermission): void
    {
        // LogsActivityトレイトがdeletedイベントを処理する際にキャッシュクリアが二重に発生するため、ここでは呼び出さない
        // $this->tenantAccessService->clearAllCache();
        $this->tenantAccessService->clearAllCache();
        $this->userService->clearFolderPermissionCache();
        $this->clearFolderCacheForRoleUsers($roleFolderPermission->role);
    }

    /**
     * WritableFolderRepository はユーザーごとのタグなしキーでキャッシュするため、
     * Role::booted() と同じくロールの直接割当ユーザーを辿って個別にクリアする。
     * 組織経由でこのロールを実効的に持つユーザーへの波及は対象外（Role::booted() と同じ既知の限界）。
     */
    private function clearFolderCacheForRoleUsers(?Role $role): void
    {
        $role?->users()->each(
            fn (User $user) => $this->writableFolderRepository->clearAllCache($user)
        );
    }
}
