<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\SuperAdminAppointmentService;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Database\Eloquent\Builder;

class RolePolicy
{
    use HandlesAuthorization;

    private UserService $userService;

    private WritableFolderRepository $writableFolderRepository;

    public function __construct(UserService $userService, WritableFolderRepository $writableFolderRepository, private readonly SuperAdminAppointmentService $appointment)
    {
        $this->userService = $userService;
        $this->writableFolderRepository = $writableFolderRepository;
    }

    public function viewAny(User $user)
    {
        return $this->userService->hasPermission($user, ['view_roles', 'manage_roles']);
    }

    public function view(User $user)
    {
        return $this->userService->hasPermission($user, ['view_roles', 'manage_roles']);
    }

    public function create(User $user)
    {
        return $this->userService->hasPermission($user, ['create_roles', 'manage_roles']);
    }

    public function update(User $user, ?Role $role = null)
    {
        // Super Admin のロールから権限を外されると、Super Admin 全員が締め出される
        return $this->userService->hasPermission($user, ['update_roles', 'manage_roles'])
            && ($role?->name !== Role::SUPER_ADMIN || $this->appointment->isSuperAdmin($user));
    }

    public function delete(User $user, ?Role $role = null)
    {
        // Super Admin のロールが無くなると、システム全体を管理できる人がいなくなる
        if ($role?->name === Role::SUPER_ADMIN) {
            return false;
        }

        return $this->userService->hasPermission($user, ['delete_roles', 'manage_roles']);
    }

    /**
     * ロールの参加者（組織・ユーザー）の閲覧可否を判定する（#332）。
     *
     * `view_roles`/`manage_roles`を持たないプロジェクト管理者（A4）にも、
     * 自分がADMIN権限を持つフォルダに紐づくロールに限り、参加者の閲覧を許可する
     * （#327/#324で確立した管理範囲の考え方を踏襲）。
     */
    public function viewParticipants(User $user, Role $role): bool
    {
        if ($this->userService->hasPermission($user, ['view_roles', 'manage_roles'])) {
            return true;
        }

        return $this->managesRolesViaFolderAdmin($user, [$role->id]);
    }

    /**
     * $user がADMIN権限を持つフォルダ経由で、指定したロール群のいずれかを
     * 管理しているかどうかを判定する（#332フォローアップ）。
     *
     * `viewParticipants()`と`UserPolicy::managesAnyRoleOf()`が同じ判定を
     * 独立に再実装し、ずれるリスクを避けるための共通口（#332で修正した
     * `AdministeredRoles::canAccess()`/`table()`の不一致と同じ失敗モード）。
     */
    public function managesRolesViaFolderAdmin(User $user, iterable $roleIds): bool
    {
        $roleIds = collect($roleIds);

        if ($roleIds->isEmpty()) {
            return false;
        }

        $manageableFolderIds = $this->writableFolderRepository->getManageableFolderIds($user);

        if (empty($manageableFolderIds)) {
            return false;
        }

        return RoleFolderPermission::whereIn('role_id', $roleIds)
            ->whereIn('folder_id', $manageableFolderIds)
            ->exists();
    }

    /**
     * ロール一覧を無制限（全ロール）に閲覧できるかどうか（#332フォローアップ）。
     *
     * `AdministeredRoles::canAccess()`/`table()`、`MyPortal::prepareAdministeredRoles()`が
     * それぞれ独自に同種の判定を行っていたため、この1箇所に集約する。
     * `view_users`/`manage_users`保有者（UserResource経由で全ユーザー・全ロールに実質到達できる
     * システムオーナー・組織管理者）も無制限閲覧者に含める。これを含めないと、
     * 問い合わせ対応でこの画面へ到達はできる（`canAccess()`が許可）のに一覧が常に空になる、
     * という#332で解決したかった問題そのものが再発する。
     */
    public function hasUnrestrictedRoleVisibility(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_roles', 'manage_roles', 'view_users', 'manage_users']);
    }

    /**
     * 閲覧者に見えるロールの絞り込みクエリを返す（#332フォローアップ）。
     *
     * 無制限閲覧者は全ロール、それ以外は`getManageableFolderIds()`に紐づくロールのみ。
     */
    public function visibleRolesQuery(User $user): Builder
    {
        $query = Role::query();

        if ($this->hasUnrestrictedRoleVisibility($user)) {
            return $query;
        }

        $manageableFolderIds = $this->writableFolderRepository->getManageableFolderIds($user);

        return $query->whereHas('folderPermissions', fn ($q) => $q->whereIn('folder_id', $manageableFolderIds));
    }
}
