<?php

use App\Models\Permission;
use App\Services\UserService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * シーダーを流さない環境でも要る初期データを入れる。
 *
 * テーブルの構造は `database/schema/*.sql` にまとめてあり、`schema:dump` はデータを含めない。
 * 以前のマイグレーションが入れていた行を、ここへ集めた。
 * `schema:dump --prune` で再びまとめるときは、このファイルを残す。
 * 既に行がある DB では何も変えない。
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'view_activity_logs' => 'すべてのフォルダの活動履歴と変更内容を監査できる（閲覧のみ）',
        'transfer_ledger_records' => '転送の口から、転送の対象に選ばれた台帳レコードを取り出せる（ETL 用）',
        'manage_ledger_transfer' => '台帳を転送の対象にするか、どの分類で送るかを切り替えられる',
    ];

    private const NOTIFICATION_TYPES = [
        'import_completed' => 'CSV 取り込みの完了',
        'import_failed' => 'CSV 取り込みの失敗',
        'import_attach_completed' => 'CSV 取り込みの添付待ちの片付け',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['description' => $description],
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();

        $now = now();

        foreach (self::NOTIFICATION_TYPES as $name => $description) {
            DB::table('notification_types')->insertOrIgnore([
                'name' => $name,
                'description' => $description,
                'model' => 'App\\Models\\LedgerImportRun',
                'route' => null,
                'folder_relation' => null,
                'event' => $name,
                'default_notify' => true,
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 転送の件数を数え終えた地点は 1 行だけ持つ。
        // 先に入れておき、同時に実行したときの二重作成を防ぐ。
        if (DB::table('bi_activity_transfer_watermarks')->doesntExist()) {
            DB::table('bi_activity_transfer_watermarks')->insert([
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // 利用中の設定を消さないよう、入れた行は残す。もう一度 up() を実行しても重複しない。
    }
};
