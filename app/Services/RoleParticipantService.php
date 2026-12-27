<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves the individual users who effectively participate in a given role,
 * whether assigned directly or via organization membership (including ancestor organizations).
 */
class RoleParticipantService
{
    /**
     * @return LengthAwarePaginator<User>
     */
    public function getParticipantUsers(Role $role, ?string $searchQuery = null): LengthAwarePaginator
    {
        $query = $this->participantsQuery($role)
            ->with(['organizations.roles', 'organizations.ancestors.roles', 'roles']);

        if (filled($searchQuery)) {
            $query->where(function (Builder $q) use ($searchQuery) {
                $q->where('name', 'like', '%'.$searchQuery.'%')
                    ->orWhere('email', 'like', '%'.$searchQuery.'%');
            });
        }

        $users = $query->orderBy('name')->paginate(10, ['*'], 'role_participant_page');

        $users->getCollection()->transform(function (User $user) use ($role) {
            $user->is_direct_participant = $user->roles->contains('id', $role->id);

            $user->grounding_organizations = $user->organizations->filter(
                fn (Organization $organization) => $organization->getAllRoles()->contains('id', $role->id)
            )->values();

            return $user;
        });

        return $users;
    }

    /**
     * 参加者の人数。参加者の画面と同じ条件で数える（マイポータルの「管理しているロール」、SC34）。
     */
    public function countParticipants(Role $role): int
    {
        return $this->participantsQuery($role)->count();
    }

    /**
     * 直接の付与か、所属（祖先の組織を含む）を通じてロールを持つ利用者。
     *
     * @return Builder<User>
     */
    private function participantsQuery(Role $role): Builder
    {
        return User::query()
            ->where(function (Builder $q) use ($role) {
                $q->whereHas('roles', fn (Builder $subQ) => $subQ->where('roles.id', $role->id));

                $q->orWhereHas('organizations', function (Builder $orgQuery) use ($role) {
                    $orgQuery->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('roles.id', $role->id));
                    $orgQuery->orWhereHas('ancestors.roles', fn (Builder $roleQuery) => $roleQuery->where('roles.id', $role->id));
                });
            });
    }
}
