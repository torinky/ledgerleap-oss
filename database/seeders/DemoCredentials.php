<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * デモシーダーが作るユーザーの資格情報を 1 箇所に集める。
 *
 * 各シーダーが個別に `User::firstOrCreate()` でパスワードを書いていたため、
 * 再実行しても既存ユーザーのパスワードが更新されず、シーダーが案内する値と
 * 実際の値が食い違う状態が起きていた（2026-08-01 に `sales1@example.com` で確認）。
 * `firstOrCreate()` は既存行を見つけた時点で第 2 引数を無視するためである。
 * さらに Phase26DemoSeeder だけが別のパスワードを使っており、同じメールアドレスが
 * 先にどのシーダーで作られたかによって値が変わっていた。
 *
 * 何度実行しても同じ結果になるよう、ユーザーの作成はすべてこのクラスを通す。
 */
class DemoCredentials
{
    /**
     * デモユーザー共通のパスワード。
     *
     * 開発とデモ環境専用である。本番のユーザー作成経路はこのクラスを使わない。
     */
    public const PASSWORD = 'demo1234';

    /**
     * デモユーザーを作成する。既に存在する場合は名前とパスワードを揃え直す。
     *
     * 名前も更新するのは、シーダーの定義を正とするためである。
     * 手で変えた表示名が残っていると、案内と画面が食い違う原因になる。
     *
     * @param  string  $email  メールアドレス（同一性の判定に使う）
     * @param  string  $name  表示名
     */
    public static function makeUser(string $email, string $name): User
    {
        $user = User::withTrashed()->firstWhere('email', $email);

        if ($user === null) {
            return User::create([
                'email' => $email,
                'name' => $name,
                'password' => Hash::make(self::PASSWORD),
            ]);
        }

        if ($user->trashed()) {
            $user->restore();
        }

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make(self::PASSWORD),
        ])->save();

        return $user;
    }
}
