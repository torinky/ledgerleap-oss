<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Rules\AlwaysCheckedRule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 自分が持たない権限を、Super Admin 以外が付けられないようにする。
 *
 * 付けられると、自分やほかの人に全権限を持たせて、Super Admin と同じことができてしまう。
 */
class PermissionGrantService
{
    public function __construct(private readonly SuperAdminAppointmentService $appointment) {}

    /** 操作中の利用者が付けられる権限か。コマンドのように、操作する人がいない処理は止めない。 */
    public function canGrant(Permission $permission): bool
    {
        return $this->appointment->holdsAll([$permission]);
    }

    /** 利用者とロールの、権限の選択欄に使う。すでに付いている権限を残す保存は妨げない。 */
    public function permissionSelectionRule(User|Role|null $target): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($target): void {
            $held = $target ? $target->permissions()->pluck('permissions.id')->all() : [];

            foreach (Permission::query()->whereKey(array_diff((array) $value, $held))->get() as $permission) {
                if (! $this->canGrant($permission)) {
                    $fail(__('permission.grant_denied'));

                    return;
                }
            }
        };
    }

    /** この権限を消せるか。Super Admin のロールから権限が抜けると、管理できる人がいなくなる。 */
    public function canDelete(Permission $permission): bool
    {
        return $this->appointment->canAppoint() || ! $permission->roles()->where('name', Role::SUPER_ADMIN)->exists();
    }

    /** 権限の編集画面の、ロールの選択欄に使う。Super Admin のロールから外すことも止める。 */
    public function roleSelectionRule(?Permission $permission): ValidationRule
    {
        return new AlwaysCheckedRule(function (string $attribute, mixed $value, Closure $fail) use ($permission): void {
            $held = $permission ? $permission->roles()->pluck('roles.id')->all() : [];
            $canGrant = $permission ? $this->canGrant($permission) : $this->appointment->canAppoint();

            if (! $canGrant && array_diff((array) $value, $held) !== []) {
                $fail(__('permission.grant_denied'));
            }

            $removed = Role::query()->whereKey(array_diff($held, (array) $value))->get();
            if (! $removed->every(fn (Role $role): bool => $this->appointment->canUnassign($role))) {
                $fail(__('role.super_admin_appointment_denied'));
            }
        });
    }

    /** 権限名の欄に使う。名前を変えると、付いている相手の権限の中身が入れ替わる。 */
    public function permissionNameRule(?Permission $permission): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($permission): void {
            if ($permission && $value !== $permission->name && ! $this->appointment->canAppoint()) {
                $fail(__('permission.rename_denied'));
            }
        };
    }
}
