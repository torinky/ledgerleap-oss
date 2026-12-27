<?php

namespace App\Policies;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;

class TenantPolicy
{
    use HandlesAuthorization;

    private UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_tenants', 'manage_tenants']);
    }

    public function view(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_tenants', 'manage_tenants']);
    }

    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, ['create_tenants', 'manage_tenants']);
    }

    public function update(User $user): bool
    {
        return $this->userService->hasPermission($user, ['update_tenants', 'manage_tenants']);
    }

    public function delete(User $user): bool
    {
        return $this->userService->hasPermission($user, ['delete_tenants', 'manage_tenants']);
    }
}
