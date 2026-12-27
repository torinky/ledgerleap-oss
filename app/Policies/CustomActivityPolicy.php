<?php

namespace App\Policies;

use App\Models\CustomActivity;
use App\Models\User;
use App\Services\Activity\ActivityRowScope;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;

class CustomActivityPolicy
{
    use HandlesAuthorization;

    protected $userService;

    public function __construct(UserService $userService)
    {
        //        dd('ActivityLogPolicy::__construct called');
        $this->userService = $userService;
    }

    /**
     * ユーザーがアクティビティログを表示できるかどうかの判定
     */
    public function viewAny(User $user): bool
    {
        // ADR 5（Issue #474）: 行の範囲は ActivityRowScope が絞るため、画面自体は開ける。
        // 見える行は、監査なら全て、それ以外は書けるフォルダ、管理対象、本人の検索記録に限られる。
        return app(ActivityRowScope::class)->canViewAny($user);
    }

    public function view(User $user, ?CustomActivity $activity = null): bool
    {
        return app(ActivityRowScope::class)->canViewAny($user);
    }
}
