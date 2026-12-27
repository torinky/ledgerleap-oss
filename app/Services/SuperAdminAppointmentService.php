<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Rules\AlwaysCheckedRule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * システム全体の管理者（Super Admin）を指名できる人を、Super Admin だけに限る。
 *
 * ロールは利用者へ直接付ける以外に、組織への付与、組織への所属、組織の親の変更でも行き渡る。
 * 画面ごとに判定がずれないよう、どの経路もここで判定する。
 */
class SuperAdminAppointmentService
{
    public function __construct(private readonly UserService $userService) {}

    /** 操作中の利用者が指名できるか。コマンドや AD 同期のように、操作する人がいない処理は止めない。 */
    public function canAppoint(): bool
    {
        $actor = Auth::user();

        return ! $actor instanceof User || $this->isSuperAdmin($actor);
    }

    /** 組織から受け継いだ分も含めて、Super Admin か。 */
    public function isSuperAdmin(User $user): bool
    {
        return $this->userService->getAllUniqueRolesForUser($user)->contains('name', Role::SUPER_ADMIN);
    }

    /** 所属した人が Super Admin になる組織か（親の組織から受け継ぐ分を含む）。 */
    public function organizationGrantsSuperAdmin(Organization $organization): bool
    {
        return $organization->getAllRoles()->contains('name', Role::SUPER_ADMIN);
    }

    /**
     * 操作中の利用者が、これらの権限をすべて持つか。Super Admin と、操作する人がいない処理では問わない。
     *
     * @param  iterable<int, Permission>  $permissions
     */
    public function holdsAll(iterable $permissions): bool
    {
        if ($this->canAppoint()) {
            return true;
        }

        $actor = Auth::user();

        return $actor instanceof User
            && collect($permissions)->every(fn (Permission $permission): bool => $this->userService->hasPermission($actor, $permission->name));
    }

    /** このロールを付けられるか。自分が持たない権限を、ロールを通して付けることも止める。 */
    public function canAssign(Role $role): bool
    {
        return $this->canAppoint() || ($role->name !== Role::SUPER_ADMIN && $this->holdsAll($role->permissions));
    }

    /**
     * このロールを外せるか。
     *
     * Super Admin が 1 人もいなくなると、画面からは指名し直せない。
     * 外された人のアカウントは保護されなくなるため、乗っ取りの足がかりにもなる。
     */
    public function canUnassign(Role $role): bool
    {
        return $role->name !== Role::SUPER_ADMIN || $this->canAppoint();
    }

    /**
     * この人のアカウントを扱えるか。
     *
     * パスワード、メールアドレス、API キーを扱えると、その人としてログインして指名できてしまう。
     * 守るのは Super Admin だけ。ほかの人は、自分より広い権限を持っていても、組織の管理者が扱える。
     */
    public function canManageAccount(User $actor, User $account): bool
    {
        return $this->isSuperAdmin($actor) || ! $this->isSuperAdmin($account);
    }

    /** この組織に人を加えられるか。加わった人は組織のロールを受け継ぐ。 */
    public function canAddTo(Organization $organization): bool
    {
        return $this->canAppoint() || $organization->getAllRoles()->every(fn (Role $role): bool => $this->canAssign($role));
    }

    /** この組織から人を外せるか。 */
    public function canRemoveFrom(Organization $organization): bool
    {
        return $this->canAppoint() || ! $this->organizationGrantsSuperAdmin($organization);
    }

    /**
     * AD 同期の照合に使う値（組織コードと組織名）を変えられるか。
     *
     * 別の部署のコードに付け替えると、次の同期でその部署の全員がこの組織に入り、ロールを受け継ぐ。
     */
    public function canChangeIdentity(Organization $organization): bool
    {
        return $this->canAddTo($organization) && $this->canRemoveFrom($organization);
    }

    /** この組織を消せるか、戻せるか。配下の組織も一緒に消える。 */
    public function canDelete(Organization $organization): bool
    {
        return $this->canRemoveFrom($organization)
            && ($this->canAppoint() || Organization::withTrashed()->whereDescendantOf($organization)
                ->whereHas('roles', fn ($query) => $query->where('name', Role::SUPER_ADMIN))->doesntExist());
    }

    /** 組織の親を変えられるか。所属する人が受け継ぐロールの、増える分と減る分を見る。 */
    public function canMove(Organization $organization, ?Organization $parent): bool
    {
        if ($this->canAppoint()) {
            return true;
        }

        $before = $organization->getAllRoles();
        $after = $organization->roles->merge($parent?->getAllRoles() ?? [])->unique('id');

        return $after->diff($before)->every(fn (Role $role): bool => $this->canAssign($role))
            && $before->diff($after)->every(fn (Role $role): bool => $this->canUnassign($role));
    }

    /** ロールの選択欄に使う。付け外しした分だけを見るので、いまのロールを残す保存は妨げない。 */
    public function roleSelectionRule(User|Organization|null $target): ValidationRule
    {
        return $this->rule(function (array $roleIds) use ($target): bool {
            $held = $target ? $target->roles()->pluck('roles.id')->all() : [];

            return $this->roles(array_diff($roleIds, $held))->every(fn (Role $role): bool => $this->canAssign($role))
                && $this->roles(array_diff($held, $roleIds))->every(fn (Role $role): bool => $this->canUnassign($role));
        });
    }

    /** 組織コードと組織名の欄に使う。 */
    public function identityRule(?Organization $organization, string $field): ValidationRule
    {
        return $this->rule(fn (array $values): bool => $organization === null
            || $values === array_filter([$organization->getOriginal($field)], filled(...))
            || $this->canChangeIdentity($organization));
    }

    /** 所属先の組織の選択欄に使う。 */
    public function membershipRule(): ValidationRule
    {
        return $this->rule(fn (array $ids): bool => $this->organizations($ids)
            ->every(fn (Organization $organization): bool => $this->canAddTo($organization)));
    }

    /** 親の組織の選択欄に使う。 */
    public function parentRule(Organization $moving): ValidationRule
    {
        return $this->rule(fn (array $ids): bool => $this->canMove($moving, $this->organizations($ids)->first()));
    }

    /** 子にする組織の選択欄に使う。 */
    public function childrenRule(Organization $parent): ValidationRule
    {
        return $this->rule(fn (array $ids): bool => $this->organizations($ids)
            ->every(fn (Organization $child): bool => $this->canMove($child, $parent)));
    }

    /** スペースの管理者の欄に使う。すでに Super Admin の人なら、新しい指名にならない。 */
    public function tenantAdminRule(): ValidationRule
    {
        return $this->rule(fn (array $emails): bool => User::query()
            ->whereIn('email', $emails)
            ->whereHas('roles', fn ($query) => $query->where('name', Role::SUPER_ADMIN))
            ->exists());
    }

    /** ロール名の欄に使う。改名で別のロールを Super Admin にすり替えられるのを防ぐ。 */
    public function roleNameRule(?Role $role): ValidationRule
    {
        return $this->rule(fn (array $names): bool => $names === [$role?->name]
            || ! in_array(Role::SUPER_ADMIN, [...$names, $role?->name], true));
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return Collection<int, Role>
     */
    private function roles(array $ids): Collection
    {
        return Role::query()->whereKey($ids)->with('permissions')->get();
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return Collection<int, Organization>
     */
    private function organizations(array $ids): Collection
    {
        return Organization::query()->whereKey($ids)->get()->toBase()->whereInstanceOf(Organization::class);
    }

    /** @param  callable(array<int, mixed>): bool  $isAllowed  Super Admin 以外が、この値を選んでよいか */
    private function rule(callable $isAllowed): ValidationRule
    {
        return new AlwaysCheckedRule(function (string $attribute, mixed $value, Closure $fail) use ($isAllowed): void {
            if (! $this->canAppoint() && ! $isAllowed(array_filter((array) $value, filled(...)))) {
                $fail(__('role.super_admin_appointment_denied'));
            }
        });
    }
}
