<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 利用者の表示の設定（users.ui_preferences）への書き込み。
 *
 * 台帳リスト、マイポータル、プロフィールが同じ 1 つの JSON に書く。行をロックして今の値を読み直し、
 * 渡したキーだけを替えるので、同時に保存したほかの設定を古い値で上書きしない。
 * User の saved イベントは権限のキャッシュを破棄するため、イベントを起こさない更新で書く。
 */
class UserPreferences
{
    /**
     * @param  array<string, mixed>  $set  替えるキーと値
     * @param  array<int, string>  $remove  外すキー
     */
    public function patch(User $user, array $set, array $remove = []): void
    {
        $preferences = DB::connection($user->getConnectionName())->transaction(function () use ($user, $set, $remove): array {
            $stored = User::query()->whereKey($user->getKey())->lockForUpdate()->toBase()->value('ui_preferences');
            $current = is_string($stored) ? json_decode($stored, true) : null;
            $next = array_diff_key(array_replace(is_array($current) ? $current : [], $set), array_flip($remove));

            User::query()->whereKey($user->getKey())->update(['ui_preferences' => json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

            return $next;
        });

        $user->setAttribute('ui_preferences', $preferences);
        $user->syncOriginalAttribute('ui_preferences');
    }
}
