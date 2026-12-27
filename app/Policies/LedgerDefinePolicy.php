<?php

namespace App\Policies;

use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class LedgerDefinePolicy
{
    use HandlesAuthorization;

    protected $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    /**
     * Determine whether the user can view any ledger defines.
     *
     * @return Response|bool
     */
    public function viewAny(User $user)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の閲覧権限があるか確認
        if ($this->userService->hasPermission($user, 'view_ledger_defines')) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can view the ledger define.
     *
     * @return Response|bool
     */
    public function view(User $user, ?LedgerDefine $ledgerDefine = null)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の閲覧権限があるか確認
        if ($this->userService->hasPermission($user, 'view_ledger_defines')) {
            if (is_null($ledgerDefine)) {
                return true;
            }
            // さらに、フォルダが閲覧可能かどうかも確認
            if ($ledgerDefine->folder && $this->userService->isReadableFolderForUser($user, $ledgerDefine->folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 台帳定義の参考資料（旧: 背景画像）を取得できるか。
     *
     * 参考資料は入力する人が見るものなので、定義の更新権限ではなく、定義の置かれたフォルダを読めるかで判定する。
     * view_ledger_defines（定義の一覧と詳細画面）には結び付けない。
     */
    public function viewReference(User $user, LedgerDefine $ledgerDefine): bool
    {
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isReadableFolderForUser($user, $folder);
    }

    /**
     * Determine whether the user can create ledger defines.
     *
     * @return Response|bool
     */
    public function create(User $user, ?Folder $folder = null)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の作成権限があるか確認
        if (! $this->userService->hasPermission($user, 'create_ledger_defines')) {
            return false;
        }
        if ($folder && $this->userService->isWritableFolderForUser($user, $folder)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can update the ledger define.
     *
     * @return Response|bool
     */
    public function update(User $user, LedgerDefine $ledgerDefine)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の更新権限があるか確認
        if ($this->userService->hasPermission($user, ['manage_ledger_defines', 'update_ledger_defines'])) {
            // さらに、対象のフォルダが管理可能かどうかも確認
            if ($ledgerDefine->folder && $this->userService->isWritableFolderForUser($user, $ledgerDefine->folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user can delete the ledger define.
     *
     * @return Response|bool
     */
    public function delete(User $user, LedgerDefine $ledgerDefine)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の削除権限があるか確認
        if ($this->userService->hasPermission($user, 'delete_ledger_defines')) {
            // さらに、対象のフォルダが管理可能かどうかも確認
            if ($ledgerDefine->folder && $this->userService->isWritableFolderForUser($user, $ledgerDefine->folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user can restore the ledger define.
     *
     * @return Response|bool
     */
    public function restore(User $user, LedgerDefine $ledgerDefine)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の復元権限があるか確認
        if ($this->userService->hasPermission($user, 'restore_ledger_defines')) {
            // さらに、対象のフォルダが管理可能かどうかも確認
            if ($ledgerDefine->folder && $this->userService->isWritableFolderForUser($user, $ledgerDefine->folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user can permanently delete the ledger define.
     *
     * @return Response|bool
     */
    public function forceDelete(User $user, LedgerDefine $ledgerDefine)
    {
        // ユーザーが所属する組織の権限も含めて、台帳定義の完全削除権限があるか確認
        if ($this->userService->hasPermission($user, 'force_delete_ledger_defines')) {
            // さらに、対象のフォルダが管理可能かどうかも確認
            if ($ledgerDefine->folder && $this->userService->isWritableFolderForUser($user, $ledgerDefine->folder)) {
                return true;
            }
        }

        return false;
    }

    public function ledgerView(User $user, LedgerDefine $ledgerDefine)
    {
        return $this->ledgerViewDenial($user, $ledgerDefine) === null;
    }

    /**
     * 台帳を読めない理由（読めるなら null）。ledgerView の中身を理由で分けたもので、画面の理由の文の出し分けに使う。
     * 'feature' = 台帳を見る機能の権限（view_ledgers）が無い、'folder' = 置かれたフォルダーを読めない。
     */
    public function ledgerViewDenial(User $user, LedgerDefine $ledgerDefine): ?string
    {
        if (! $this->userService->hasPermission($user, 'view_ledgers')) {
            return 'feature';
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return 'folder';
        }

        return $this->userService->isReadableFolderForUser($user, $folder) ? null : 'folder';
    }

    public function ledgerCreate(User $user, LedgerDefine $ledgerDefine): bool
    {
        //        dd('LedgerPolicy@create called');
        if (! $this->userService->hasPermission($user, 'create_ledgers')) {
            return false;
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isWritableFolderForUser($user, $folder);
    }

    public function ledgerUpdate(User $user, LedgerDefine $ledgerDefine): bool
    {
        if (! $this->userService->hasPermission($user, 'update_ledgers')) {
            return false;
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isWritableFolderForUser($user, $folder);
    }

    public function ledgerDelete(User $user, LedgerDefine $ledgerDefine): bool
    {
        if (! $this->userService->hasPermission($user, 'delete_ledgers')) {
            return false;
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isWritableFolderForUser($user, $folder);
    }

    public function ledgerRestore(User $user, LedgerDefine $ledgerDefine): bool
    {
        if (! $this->userService->hasPermission($user, 'restore_ledgers')) {
            return false;
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isWritableFolderForUser($user, $folder);
    }

    public function ledgerForceDelete(User $user, LedgerDefine $ledgerDefine): bool
    {
        if (! $this->userService->hasPermission($user, 'delete_ledgers')) {
            return false;
        }
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return false;
        }

        return $this->userService->isWritableFolderForUser($user, $folder);
    }
}
