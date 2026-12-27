<?php

namespace App\Policies;

use App\Models\User;
use App\Services\SuperAdminAppointmentService;
use App\Services\UserService;

class UserPolicy
{
    private UserService $userService;

    private RolePolicy $rolePolicy;

    private SuperAdminAppointmentService $appointment;

    public function __construct(UserService $userService, RolePolicy $rolePolicy, SuperAdminAppointmentService $appointment)
    {
        $this->userService = $userService;
        $this->rolePolicy = $rolePolicy;
        $this->appointment = $appointment;
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_users', 'manage_users']);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, User $model): bool
    {
        return $this->userService->hasPermission($user, ['view_users', 'manage_users']);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, ['create_users', 'manage_users']);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, User $model): bool
    {
        return $this->userService->hasPermission($user, ['update_users', 'manage_users'])
            && $this->appointment->canManageAccount($user, $model);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ?User $model = null): bool
    {
        return $this->userService->hasPermission($user, ['delete_users', 'manage_users'])
            && ($model === null || $this->appointment->canManageAccount($user, $model));
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, User $model): bool
    {
        return $this->userService->hasPermission($user, ['restore_users', 'manage_users'])
            && $this->appointment->canManageAccount($user, $model);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, User $model): bool
    {
        return $this->userService->hasPermission($user, ['force_delete_users', 'manage_users'])
            && $this->appointment->canManageAccount($user, $model);
    }

    /**
     * 実効権限ビューア（#324）の閲覧可否を判定する。
     *
     * UserResource の viewAny()/view() とは独立した、専用のアクセス境界を持つ。
     * `view_users`/`manage_users` を持たないプロジェクト管理者（A4）にも、
     * 自分が ADMIN 権限を持つフォルダ経由で管理しているロールの参加者に限り、
     * 閲覧専用のこのページへのアクセスを許可する（#327 で確立した管理範囲の考え方を踏襲）。
     */
    public function viewEffectivePermissions(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return true;
        }

        if ($this->userService->hasPermission($user, ['view_users', 'manage_users'])) {
            return true;
        }

        return $this->managesAnyRoleOf($user, $model);
    }

    /**
     * $user が ADMIN 権限を持つフォルダを経由して、$target が実効的に持つロールの
     * いずれかを管理しているかどうかを判定する。
     *
     * 実際の判定は`RolePolicy::managesRolesViaFolderAdmin()`に委譲する（#332フォローアップ）。
     */
    private function managesAnyRoleOf(User $user, User $target): bool
    {
        $targetRoleIds = $this->userService->getAllUniqueRolesForUser($target)->pluck('id');

        return $this->rolePolicy->managesRolesViaFolderAdmin($user, $targetRoleIds);
    }
}
