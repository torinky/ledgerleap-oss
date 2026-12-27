<?php

namespace App\Policies\Synonym;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;

class TansiPolicy
{
    use HandlesAuthorization;

    private UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_synonyms']);
    }

    public function view(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_synonyms']);
    }

    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_synonyms']);
    }

    public function update(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_synonyms']);
    }

    public function delete(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_synonyms']);
    }
}
