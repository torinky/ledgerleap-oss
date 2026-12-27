<?php

namespace App\Services\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\User;
use App\Services\UserService;
use App\Services\WorkflowService;

/**
 * 記録の読む画面（ドロワーと全画面）の操作の帯に出す、ワークフローの操作を決める（G2-b3、#636）。
 *
 * RecordBodyController が持っていた判定を、全画面の詳細と共有するために取り出した。
 * ここは「出してよい操作」を返すだけで、実行は WorkflowService が改めて判定する。
 * 閲覧の権限は見ない。呼び出し側が閲覧を通した記録だけを渡すこと。
 */
class RecordActions
{
    /**
     * 読むドロワーに出す操作の一覧。ワークフローが有効な台帳だけ、承認申請、承認、戻す、引き受けを、WorkflowService の判定で返す。引き受けは、自分が作ったレコードの権限者にも出す（理由はダイアログが言う）。
     *
     * @return list<string> request_approval、approve、return、claim のいずれか
     */
    public function forUser(User $user, Ledger $ledger): array
    {
        if (! $ledger->define?->workflow_enabled) {
            return [];
        }

        $workflow = app(WorkflowService::class);
        $actions = [];
        if ($workflow->canRequestApproval($user, $ledger)) {
            $actions[] = 'request_approval';
        }
        if ($workflow->canApprove($user, $ledger)) {
            $actions[] = 'approve';
        }
        // 戻すは、担当に加えて、フォルダーの点検（点検待ち）か承認（承認待ち）の権限も要る。WorkflowService::returnToDraft の実行側と同じにそろえ、
        // 出したのに断られるボタンを出さない。canReturnToDraft は担当だけを見るので、ここで足す（旧の画面の判定は変えない）。
        if ($workflow->canReturnToDraft($user, $ledger) && $this->hasReturnPermission($user, $ledger)) {
            $actions[] = 'return';
        }

        // 引き受けは、引き受けられる人に出す。加えて、自分が作ったレコードで、その段の権限はある人（点検や承認を担える人）にも出す。
        // 押すとダイアログが理由を 1 行で出し、実行は無効（#664）。閲覧だけの人など権限が無い人には、状態によらず出さない（帯は操作を出さない約束）。
        // 判定は WorkflowService::claimDenial の 1 つだけ。
        $denial = $workflow->claimDenial($user, $ledger);
        if ($denial === null || ($denial === 'applicant' && $this->hasReturnPermission($user, $ledger))) {
            $actions[] = 'claim';
        }

        return $actions;
    }

    private function hasReturnPermission(User $user, Ledger $ledger): bool
    {
        $folder = $ledger->define?->folder;
        if (! $folder) {
            return false;
        }

        $required = $ledger->status === WorkflowStatus::PENDING_INSPECTION ? FolderPermissionType::INSPECT : FolderPermissionType::APPROVE;

        return app(UserService::class)->hasFolderPermission($user, $folder, $required);
    }
}
