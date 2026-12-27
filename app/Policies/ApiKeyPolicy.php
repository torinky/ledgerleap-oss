<?php

namespace App\Policies;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\SuperAdminAppointmentService;
use App\Services\UserService;

/**
 * 管理画面の API キー（#672）。利用者の管理と同じ権限に合わせる。
 * 本人がプロフィールで自分のキーを扱う道は、ここを通らず、自分のキーだけを引いて守る。
 */
class ApiKeyPolicy
{
    public function __construct(
        private readonly UserService $users,
        private readonly SuperAdminAppointmentService $appointment,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->users->hasPermission($user, ['view_users', 'update_users', 'manage_users']);
    }

    /** ほかの人のキーを止める。発行は持ち主の UserPolicy::update を見る。 */
    public function stop(User $user, ?ApiKey $key = null): bool
    {
        return $this->users->hasPermission($user, ['update_users', 'manage_users'])
            && ($key?->owner === null || $this->appointment->canManageAccount($user, $key->owner));
    }
}
