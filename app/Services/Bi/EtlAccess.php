<?php

namespace App\Services\Bi;

use App\Models\User;
use App\Services\UserService;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * ETL 向けの口を呼べるかを決める（IMP-06c、Gate transfer-ledger-records）。
 *
 * 転送の口は利用者のフォルダ権限で絞らないため、呼べる主体を二重に絞る
 * （2026-09-25 のユーザー判断 a と b）。
 *
 * a. トークンの能力に etl:* を明示していること。管理画面で発行したトークンは既定の ['*'] で、
 *    Sanctum の can('etl:*') は '*' を持つトークンにも真を返す。そのため can() を使わず、
 *    能力の一覧に etl:* そのものがあるかを見る。セッションの認証（トークンが無い）も通さない。
 * b. 利用者が transfer_ledger_records の権限を持つこと。ETL 用のロールに付ける。
 *
 * 接続元の制限とトークンの期限（設計書 §8.3）は、このチケットの範囲に入れていない。
 */
class EtlAccess
{
    public const ABILITY = 'etl:*';

    public const PERMISSION = 'transfer_ledger_records';

    public function __construct(private readonly UserService $userService) {}

    public function allows(User $user): bool
    {
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        if (! in_array(self::ABILITY, (array) $token->abilities, true)) {
            return false;
        }

        return $this->userService->hasPermission($user, self::PERMISSION);
    }
}
