<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;

class TagPolicy
{
    use HandlesAuthorization;

    private UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_tags', 'manage_tags']);
    }

    public function view(User $user): bool
    {
        return $this->userService->hasPermission($user, ['view_tags', 'manage_tags']);
    }

    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, ['create_tags', 'manage_tags']);
    }

    public function update(User $user, ?Tag $tag = null): bool
    {
        // 分類（システムが付けたタグ）は LedgerTransferSettingService だけが付け替える（IMP-06c）。
        if ($tag?->isSystemSourced()) {
            return false;
        }

        return $this->userService->hasPermission($user, ['update_tags', 'manage_tags']);
    }

    public function delete(User $user, ?Tag $tag = null): bool
    {
        // 分類（システムが付けたタグ）は LedgerTransferSettingService だけが付け替える（IMP-06c）。
        if ($tag?->isSystemSourced()) {
            return false;
        }

        return $this->userService->hasPermission($user, ['delete_tags', 'manage_tags']);
    }
}
