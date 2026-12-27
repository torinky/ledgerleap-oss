<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * 所属とロールを変えたいときの問い合わせ先（プロフィール v2、#671）。
 *
 * 利用者の編集を通す UserPolicy::update と同じ権限（update_users か manage_users）を持つ人から 1 人を選ぶ。
 * 情報の責任者（ChangeContactService）とは別で、所属とロールを付ける窓口を指す。
 * 所属かロールがある人には、同じ組織の人、名前順の順に選び、システム管理者は最後にする。
 * どちらも無い人には、システム管理者を先に出す（承認したメモの問い A）。
 */
class MembershipContactService
{
    private const PERMISSIONS = ['update_users', 'manage_users'];

    /**
     * 本人は選ばない。ほかに誰もいなければ null。
     *
     * @return array{name: string, email: string, super: bool}|null
     */
    public function for(User $user): ?array
    {
        $organizationIds = $user->organizations->pluck('id');
        $unplaced = $organizationIds->isEmpty() && $user->getAllUniqueRoles()->isEmpty();
        $rank = fn (User $candidate): array => [
            $candidate->roles->contains('name', Role::SUPER_ADMIN) === $unplaced ? 0 : 1,
            $candidate->organizations->pluck('id')->intersect($organizationIds)->isNotEmpty() ? 0 : 1,
        ];

        // 直接持つ、所属組織が持つ、所属組織の祖先が持つのいずれか。ID を寄せてから引く（ChangeContactService::holders と同じ形）。
        $roleIds = Role::query()->where('name', Role::SUPER_ADMIN)->pluck('id')
            ->merge(Role::query()->whereHas('permissions', fn (Builder $query) => $query->whereIn('name', self::PERMISSIONS))->pluck('id'));
        $hasRole = fn (Builder $query) => $query->whereIn('roles.id', $roleIds);
        $userIds = User::query()->whereHas('roles', $hasRole)->pluck('id')
            ->merge(User::query()->whereHas('organizations.roles', $hasRole)->pluck('id'))
            ->merge(User::query()->whereHas('organizations.ancestors.roles', $hasRole)->pluck('id'));

        $contact = User::query()->with(['roles', 'organizations'])
            ->whereKeyNot($user->getKey())
            ->whereIn('id', $userIds->unique())
            ->get()
            ->sort(fn (User $a, User $b) => ($rank($a) <=> $rank($b))
                ?: ChangeContactService::compareNames((string) $a->name, (string) $b->name)
                ?: ($a->id <=> $b->id))
            ->first();

        return $contact ? [
            'name' => ChangeContactService::displayName($contact),
            'email' => (string) $contact->email,
            'super' => $contact->roles->contains('name', Role::SUPER_ADMIN),
        ] : null;
    }
}
