<?php

namespace App\Policies;

use App\Models\AutoLink;
use App\Models\User;
use App\Services\UserService;

/**
 * 自動リンク定義に対する認可を判定する。
 *
 * 判定は `manage_auto_links` 権限の有無のみで行い、フォルダ単位の認可は持たない。
 * `auto_link_scopes` はパターンを適用する範囲を決めるものであり、誰が編集できるかは決めない。
 * パターンの喪失は定義を作り直せば回復でき、`AutoLink` の `LogsActivity` が変更者と時刻を残す。
 * この 2 点から、認可を段階的に強める根拠が現時点で無い。
 *
 * 権限の判定には必ず {@see UserService::hasPermission()} を用いる。
 * Spatie の `$user->can('権限名')` は直付けのロールと権限しか見ないため、
 * 組織のロール経由で付与された権限を取りこぼす。
 * LedgerLeap は組織のロールのみで運用することを基本としている。
 */
class AutoLinkPolicy
{
    protected UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, AutoLink $autoLink): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, AutoLink $autoLink): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, AutoLink $autoLink): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, AutoLink $autoLink): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, AutoLink $autoLink): bool
    {
        return $this->userService->hasPermission($user, 'manage_auto_links');
    }
}
