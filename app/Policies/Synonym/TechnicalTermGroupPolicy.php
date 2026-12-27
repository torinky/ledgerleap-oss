<?php

namespace App\Policies\Synonym;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;

class TechnicalTermGroupPolicy
{
    use HandlesAuthorization;

    private UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_technical_terms', 'manage_technical_terms']);
    }

    public function view(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_technical_terms', 'manage_technical_terms']);
    }

    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, ['create_technical_terms', 'manage_technical_terms']);
    }

    public function update(User $user): bool
    {
        return $this->userService->hasPermission($user, ['update_technical_terms', 'manage_technical_terms']);
    }

    public function delete(User $user): bool
    {
        return $this->userService->hasPermission($user, ['delete_technical_terms', 'manage_technical_terms']);
    }
}
