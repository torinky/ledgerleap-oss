<?php

namespace App\Policies;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class LedgerPolicy
{
    use HandlesAuthorization;

    protected $userService;

    private LedgerDefinePolicy $ledgerDefinePolicy;

    public function __construct(UserService $userService, LedgerDefinePolicy $ledgerDefinePolicy)
    {
        $this->userService = $userService;
        $this->ledgerDefinePolicy = $ledgerDefinePolicy;
    }

    public function viewAny(User $user): bool
    {
        return $this->userService->hasPermission($user, 'view_ledgers');
    }

    /**
     * 定義が見えない記録は、更新と同じ理由で見せない。
     */
    public function view(User $user, Ledger $ledger): bool
    {
        $define = $ledger->getRelationValue('define');

        return $define instanceof LedgerDefine && $this->ledgerDefinePolicy->ledgerView($user, $define);
    }

    public function create(User $user, LedgerDefine $ledgerDefine): bool
    {
        return $this->ledgerDefinePolicy->ledgerCreate($user, $ledgerDefine);
    }

    /**
     * 定義が見えない記録（他テナントの記録をテナント外から引いたときなど）は、更新も削除もさせない。
     * 以前は、定義が null のまま下の検査へ渡り、TypeError で 500 になっていた（#532 F10）。
     */
    public function update(User $user, Ledger $ledger): bool
    {
        $define = $ledger->getRelationValue('define');

        return $define instanceof LedgerDefine && $this->ledgerDefinePolicy->ledgerUpdate($user, $define);
    }

    public function delete(User $user, Ledger $ledger): bool
    {
        $define = $ledger->getRelationValue('define');

        return $define instanceof LedgerDefine && $this->ledgerDefinePolicy->ledgerDelete($user, $define);
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @return Response|bool
     */
    public function restore(User $user, Ledger $ledger)
    {
        return $this->ledgerDefinePolicy->ledgerRestore($user, $ledger->define);
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @return Response|bool
     */
    public function forceDelete(User $user, Ledger $ledger)
    {
        return $this->ledgerDefinePolicy->ledgerForceDelete($user, $ledger->define);
    }
}
