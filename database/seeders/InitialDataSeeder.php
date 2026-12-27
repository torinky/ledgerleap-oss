<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * どの環境でも必要になる初期データ（ロールと権限、通知の種類）だけを入れる。
 *
 * 利用者、組織、台帳などの見本は入れない。見本が要る開発環境では DatabaseSeeder を使う。
 * スペースを作るたびに呼ばれるため、何度流しても結果が変わらないようにする。
 */
class InitialDataSeeder extends Seeder
{
    public function run(): void
    {
        // RolesAndPermissionsSeeder はロールの権限を初期値へ戻す。
        // 2 つ目以降のスペースを作るときに、管理者が変えた権限を消さないよう、未投入のときだけ流す
        if (! $this->rolesAreSeeded()) {
            $this->call(RolesAndPermissionsSeeder::class);
        }

        Role::query()->firstOrCreate(['name' => 'All Users', 'guard_name' => 'web']);

        $this->call(NotificationTypeSeeder::class);
    }

    private function rolesAreSeeded(): bool
    {
        return Role::query()
            ->where('name', Role::SUPER_ADMIN)
            ->where('guard_name', 'web')
            ->whereHas('permissions')
            ->exists();
    }
}
